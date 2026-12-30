<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds normalized unit and player on-ice summaries by game and strength.
 */
class SumNhlGameStrengthUnits
{
    /** @var array<int,string> Invocation-local event/shift exposure; never persisted or shared between runs. */
    private array $eventExposurePayloads = [];

    /** @var array<int,array> Independent source rosters for this invocation only. */
    private array $eventRosters = [];

    /**
     * Create the strength summary service for one NHL game.
     */
    public function __construct(
        private readonly int|string $gameId,
        private readonly NhlPbpEventNormalizer|null $normalizer = null
    )
    {
    }

    /**
     * Sum normalized strength-aware on-ice totals for one game.
     */
    public function sum(): int
    {
        return DB::transaction(fn (): int => $this->persist());
    }

    /** Replace obsolete strength keys atomically with the recomputed game population. */
    private function persist(): int
    {
        $gameId = (int) $this->gameId;
        $this->eventExposurePayloads = [];
        $this->eventRosters = app(NhlEventRosterAttribution::class)->load(
            $gameId, DB::table('play_by_plays')->where('nhl_game_id', $gameId)->get(), createUnits: true
        );
        $now = Carbon::now();
        $unitRows = $this->unitRows($gameId, $now);

        if ($unitRows->isEmpty()) {
            return 0;
        }

        DB::table('nhl_unit_game_strength_summaries')->upsert(
            $unitRows->all(),
            ['nhl_game_id', 'unit_id', 'strength'],
            array_diff(array_keys($unitRows->first()), ['nhl_game_id', 'unit_id', 'strength', 'created_at'])
        );
        $this->removeObsolete('nhl_unit_game_strength_summaries', 'unit_id', $gameId, $unitRows);

        $playerRows = $this->playerRows($gameId, $now);

        if ($playerRows->isNotEmpty()) {
            DB::table('nhl_player_game_strength_summaries')->upsert(
                $playerRows->all(),
                ['nhl_game_id', 'player_id', 'strength'],
                array_diff(array_keys($playerRows->first()), ['nhl_game_id', 'player_id', 'strength', 'created_at'])
            );
            $this->removeObsolete('nhl_player_game_strength_summaries', 'player_id', $gameId, $playerRows);
        }

        return $unitRows->count() + $playerRows->count();
    }

    /** Align the retained all-strength summary with the same verified event participants. */
    public function legacyRows(Collection $rows): Collection
    {
        if ($rows->contains(fn ($row) => (int) $row['nhl_game_id'] !== (int) $this->gameId)) {
            throw new \InvalidArgumentException('Legacy summary rows must belong to the attribution game.');
        }
        if ($this->eventRosters === []) {
            return $rows;
        }
        $payloads = $rows->keyBy('unit_id')->all();
        $template = $rows->first();
        $old = DB::table('event_unit_shifts as e')->join('nhl_unit_shifts as s', 's.id', '=', 'e.unit_shift_id')
            ->where('s.nhl_game_id', (int) $this->gameId)->whereIn('e.event_id', array_keys($this->eventRosters))
            ->get(['e.event_id', 's.unit_id', 's.team_id']);
        foreach ($old as $link) {
            foreach ($this->legacyCounts($this->eventRosters[$link->event_id]['event'], (int) $link->team_id) as $field => $count) {
                $payloads[$link->unit_id][$field] -= $count;
            }
        }
        foreach ($this->eventRosters as $roster) {
            foreach ($roster['groups'] as $group) {
                $id = $group['unit_id'];
                if (! isset($payloads[$id])) {
                    $payloads[$id] = $template;
                    foreach (array_keys($template) as $field) {
                        if (! in_array($field, ['nhl_game_id', 'unit_id', 'team_id', 'team_abbrev', 'created_at', 'updated_at'], true)) {
                            $payloads[$id][$field] = 0;
                        }
                    }
                    $payloads[$id]['unit_id'] = $id;
                    $payloads[$id]['team_id'] = $group['team_id'];
                    $payloads[$id]['team_abbrev'] = $group['team_abbrev'];
                }
                foreach ($this->legacyCounts($roster['event'], $group['team_id']) as $field => $count) {
                    $payloads[$id][$field] += $count;
                }
            }
        }
        foreach ($payloads as &$payload) {
            $payload['fot'] = $payload['fow'] + $payload['fol'];
        }
        unset($payload);

        return collect(array_values($payloads));
    }

    /** Preserve the legacy owner-strength split while changing only event membership. */
    private function legacyCounts(object $event, int $team): array
    {
        $counts = app(NhlEventRosterAttribution::class)->counts($event, $team);
        $counts['f'] = (int) ($event->type_desc_key === 'penalty' && ($event->desc_key ?? null) === 'fighting'
            && (int) $event->event_owner_team_id === $team);
        foreach (['EV', 'PP', 'PK'] as $strength) {
            foreach (['gf', 'ga', 'sf', 'sa'] as $field) {
                $counts[strtolower($strength).'_'.$field] = ($event->strength ?? null) === $strength ? $counts[$field] : 0;
            }
        }

        return $counts;
    }

    /**
     * @return Collection<int,array<string,mixed>>
     */
    private function unitRows(int $gameId, Carbon $now): Collection
    {
        $strengthExpression = $this->unitStrengthExpression();
        $normalizer = $this->normalizer ?? app(NhlPbpEventNormalizer::class);
        $sogPredicate = $normalizer->boxscoreSogSqlPredicate('p');
        $shotAttemptPredicate = $normalizer->shotAttemptSqlPredicate('p');
        $unblockedShotAttemptPredicate = $normalizer->unblockedShotAttemptSqlPredicate('p');
        $penaltyMinutesExpression = $normalizer->penaltyMinutesSqlExpression('p');

        $shiftAgg = DB::query()->fromSub($this->strengthShifts($gameId), 'us')
            ->join('nhl_units as u', 'u.id', '=', 'us.unit_id')
            ->where('us.nhl_game_id', $gameId)
            ->groupBy('us.unit_id', DB::raw($strengthExpression))
            ->selectRaw(<<<SQL
                us.unit_id,
                ? as nhl_game_id,
                MAX(us.team_id) as team_id,
                MAX(us.team_abbrev) as team_abbrev,
                {$strengthExpression} as strength,
                SUM(us.seconds) as toi,
                COUNT(DISTINCT us.id) as shifts
            SQL, [$gameId]);

        $eventAgg = DB::query()->fromSub($this->eventExposures($gameId), 'eus')
            ->joinSub($this->strengthShifts($gameId), 'us', 'us.id', '=', 'eus.unit_shift_id')
            ->join('nhl_units as u', 'u.id', '=', 'us.unit_id')
            ->join('play_by_plays as p', 'p.id', '=', 'eus.event_id')->whereNull('p.withdrawn_at')
            ->where('us.nhl_game_id', $gameId)
            ->whereRaw("(u.unit_type <> 'G' OR eus.exposure_second BETWEEN us.start_game_seconds AND
                CASE WHEN us.end_game_seconds = us.last_second THEN us.end_game_seconds ELSE us.end_game_seconds - 1 END)")
            ->groupBy('us.unit_id', DB::raw($strengthExpression))
            ->selectRaw(<<<SQL
                us.unit_id,
                {$strengthExpression} as strength,
                SUM(CASE WHEN p.type_desc_key = 'faceoff' AND (
                    (UPPER(COALESCE(p.zone_code,'')) IN ('O','OZ') AND p.event_owner_team_id = us.team_id) OR
                    (UPPER(COALESCE(p.zone_code,'')) IN ('D','DZ') AND p.event_owner_team_id <> us.team_id)
                ) THEN 1 ELSE 0 END) as ozs,
                SUM(CASE WHEN p.type_desc_key = 'faceoff' AND UPPER(COALESCE(p.zone_code,'')) IN ('N','NZ') THEN 1 ELSE 0 END) as nzs,
                SUM(CASE WHEN p.type_desc_key = 'faceoff' AND (
                    (UPPER(COALESCE(p.zone_code,'')) IN ('D','DZ') AND p.event_owner_team_id = us.team_id) OR
                    (UPPER(COALESCE(p.zone_code,'')) IN ('O','OZ') AND p.event_owner_team_id <> us.team_id)
                ) THEN 1 ELSE 0 END) as dzs,
                SUM(CASE WHEN COALESCE(p.period_type,'') <> 'SO' AND p.type_desc_key = 'goal' AND p.event_owner_team_id = us.team_id THEN 1 ELSE 0 END) as gf,
                SUM(CASE WHEN COALESCE(p.period_type,'') <> 'SO' AND p.type_desc_key = 'goal' AND p.event_owner_team_id <> us.team_id THEN 1 ELSE 0 END) as ga,
                SUM(CASE WHEN {$sogPredicate} AND p.event_owner_team_id = us.team_id THEN 1 ELSE 0 END) as sf,
                SUM(CASE WHEN {$sogPredicate} AND p.event_owner_team_id <> us.team_id THEN 1 ELSE 0 END) as sa,
                SUM(CASE WHEN {$shotAttemptPredicate} AND p.event_owner_team_id = us.team_id THEN 1 ELSE 0 END) as satf,
                SUM(CASE WHEN {$shotAttemptPredicate} AND p.event_owner_team_id <> us.team_id THEN 1 ELSE 0 END) as sata,
                SUM(CASE WHEN {$unblockedShotAttemptPredicate} AND p.event_owner_team_id = us.team_id THEN 1 ELSE 0 END) as ff,
                SUM(CASE WHEN {$unblockedShotAttemptPredicate} AND p.event_owner_team_id <> us.team_id THEN 1 ELSE 0 END) as fa,
                SUM(CASE WHEN p.type_desc_key = 'blocked-shot' AND p.event_owner_team_id <> us.team_id THEN 1 ELSE 0 END) as bf,
                SUM(CASE WHEN p.type_desc_key = 'blocked-shot' AND p.event_owner_team_id = us.team_id THEN 1 ELSE 0 END) as ba,
                SUM(CASE WHEN p.hitting_player_id IS NOT NULL AND p.event_owner_team_id = us.team_id THEN 1 ELSE 0 END) as hf,
                SUM(CASE WHEN p.hitting_player_id IS NOT NULL AND p.event_owner_team_id <> us.team_id THEN 1 ELSE 0 END) as ha,
                SUM(CASE WHEN p.fo_winning_player_id IS NOT NULL AND p.event_owner_team_id = us.team_id THEN 1 ELSE 0 END) as fow,
                SUM(CASE WHEN p.fo_winning_player_id IS NOT NULL AND p.event_owner_team_id <> us.team_id THEN 1 ELSE 0 END) as fol,
                SUM(CASE WHEN p.type_desc_key = 'penalty' AND p.event_owner_team_id = us.team_id THEN {$penaltyMinutesExpression} ELSE 0 END) as pim_f,
                SUM(CASE WHEN p.type_desc_key = 'penalty' AND p.event_owner_team_id <> us.team_id THEN {$penaltyMinutesExpression} ELSE 0 END) as pim_a,
                SUM(CASE WHEN p.type_desc_key = 'penalty' AND p.event_owner_team_id = us.team_id THEN 1 ELSE 0 END) as penalties_f,
                SUM(CASE WHEN p.type_desc_key = 'penalty' AND p.event_owner_team_id <> us.team_id THEN 1 ELSE 0 END) as penalties_a
            SQL);

        $rows = DB::query()
            ->fromSub($shiftAgg, 's')
            ->leftJoinSub($eventAgg, 'e', function ($join): void {
                $join->on('e.unit_id', '=', 's.unit_id')
                    ->on('e.strength', '=', 's.strength');
            })
            ->selectRaw(<<<'SQL'
                s.*,
                COALESCE(e.ozs,0) ozs, COALESCE(e.nzs,0) nzs, COALESCE(e.dzs,0) dzs,
                COALESCE(e.gf,0) gf, COALESCE(e.ga,0) ga,
                COALESCE(e.sf,0) sf, COALESCE(e.sa,0) sa,
                COALESCE(e.satf,0) satf, COALESCE(e.sata,0) sata,
                COALESCE(e.ff,0) ff, COALESCE(e.fa,0) fa,
                COALESCE(e.bf,0) bf, COALESCE(e.ba,0) ba,
                COALESCE(e.hf,0) hf, COALESCE(e.ha,0) ha,
                COALESCE(e.fow,0) fow, COALESCE(e.fol,0) fol,
                COALESCE(e.pim_f,0) pim_f, COALESCE(e.pim_a,0) pim_a,
                COALESCE(e.penalties_f,0) penalties_f, COALESCE(e.penalties_a,0) penalties_a
            SQL)
            ->get()
            ->map(fn ($row): array => $this->summaryPayload($row, $now));

        return $this->applyEventRosters($gameId, $rows, $now);
    }

    /** Replace event contributions only; timed unit exposure and shift counts remain untouched. */
    private function applyEventRosters(int $gameId, Collection $rows, Carbon $now): Collection
    {
        if ($this->eventRosters === []) {
            return $rows;
        }
        $payloads = $rows->keyBy(fn ($row) => $row['unit_id'].':'.$row['strength'])->all();
        $old = DB::query()->fromSub($this->eventExposures($gameId), 'eus')
            ->joinSub($this->strengthShifts($gameId), 'us', 'us.id', '=', 'eus.unit_shift_id')
            ->join('nhl_units as u', 'u.id', '=', 'us.unit_id')
            ->whereIn('eus.event_id', array_keys($this->eventRosters))
            ->whereRaw("(u.unit_type <> 'G' OR eus.exposure_second BETWEEN us.start_game_seconds AND
                CASE WHEN us.end_game_seconds = us.last_second THEN us.end_game_seconds ELSE us.end_game_seconds - 1 END)")
            ->get(['eus.event_id', 'us.unit_id', 'us.team_id', 'us.summary_strength']);
        $attribution = app(NhlEventRosterAttribution::class);
        foreach ($old as $link) {
            $key = $link->unit_id.':'.$link->summary_strength;
            foreach ($attribution->counts($this->eventRosters[$link->event_id]['event'], (int) $link->team_id) as $field => $count) {
                $payloads[$key][$field] -= $count;
            }
        }
        foreach ($this->eventRosters as $roster) {
            foreach ($roster['groups'] as $group) {
                $key = $group['unit_id'].':'.$group['strength'];
                $payloads[$key] ??= $this->summaryPayload((object) [
                    'nhl_game_id' => $gameId, 'unit_id' => $group['unit_id'], 'strength' => $group['strength'],
                    'team_id' => $group['team_id'], 'team_abbrev' => $group['team_abbrev'], 'toi' => 0, 'shifts' => 0,
                ], $now);
                foreach ($attribution->counts($roster['event'], $group['team_id']) as $field => $count) {
                    $payloads[$key][$field] += $count;
                }
            }
        }
        foreach ($payloads as &$payload) {
            $payload['fot'] = $payload['fow'] + $payload['fol'];
        }
        unset($payload);

        return collect(array_values($payloads));
    }

    /**
     * @return Collection<int,array<string,mixed>>
     */
    private function playerRows(int $gameId, Carbon $now): Collection
    {
        $rows = DB::table('nhl_unit_game_strength_summaries as s')
            ->join('nhl_unit_players as up', 'up.unit_id', '=', 's.unit_id')
            ->join('players as p', 'p.id', '=', 'up.player_id')
            ->where('s.nhl_game_id', $gameId)
            ->groupBy('s.nhl_game_id', 'up.player_id', 'p.nhl_id', 's.strength')
            ->selectRaw(<<<'SQL'
                s.nhl_game_id,
                up.player_id,
                p.nhl_id as nhl_player_id,
                MAX(s.team_id) as team_id,
                MAX(s.team_abbrev) as team_abbrev,
                s.strength,
                SUM(s.toi) as toi,
                SUM(s.shifts) as shifts,
                SUM(s.ozs) as ozs,
                SUM(s.nzs) as nzs,
                SUM(s.dzs) as dzs,
                SUM(s.gf) as gf,
                SUM(s.ga) as ga,
                SUM(s.sf) as sf,
                SUM(s.sa) as sa,
                SUM(s.satf) as satf,
                SUM(s.sata) as sata,
                SUM(s.ff) as ff,
                SUM(s.fa) as fa,
                SUM(s.bf) as bf,
                SUM(s.ba) as ba,
                SUM(s.hf) as hf,
                SUM(s.ha) as ha,
                SUM(s.fow) as fow,
                SUM(s.fol) as fol,
                SUM(s.pim_f) as pim_f,
                SUM(s.pim_a) as pim_a,
                SUM(s.penalties_f) as penalties_f,
                SUM(s.penalties_a) as penalties_a
            SQL)
            ->get();

        $individual = $this->individualPointsByPlayerAndStrength($gameId);

        return $rows->map(function ($row) use ($now, $individual): array {
            $payload = $this->summaryPayload($row, $now);
            $payload['player_id'] = (int) $row->player_id;
            $payload['nhl_player_id'] = (int) $row->nhl_player_id;
            unset($payload['unit_id']);

            $key = $row->nhl_player_id . ':' . $row->strength;
            $points = $individual[$key] ?? ['g' => 0, 'a' => 0, 'pts' => 0, 'gf' => 0];
            $payload['gf'] = $points['gf'];
            $payload['individual_g'] = $points['g'];
            $payload['individual_a'] = $points['a'];
            $payload['individual_pts'] = $points['pts'];
            $payload['ipp'] = ((int) $payload['gf']) > 0
                ? round($points['pts'] / (int) $payload['gf'], 4)
                : 0;

            return $payload;
        });
    }

    /**
     * Count participation and goals from the same distinct player/goal/strength population.
     * Official player scoring totals remain in game summaries and boxscores.
     *
     * @return array<string,array{g:int,a:int,pts:int,gf:int}>
     */
    private function individualPointsByPlayerAndStrength(int $gameId): array
    {
        $points = [];
        $strength = $this->unitStrengthExpression();
        $events = DB::query()->fromSub($this->eventExposures($gameId), 'eus')
            ->joinSub($this->strengthShifts($gameId), 'us', 'us.id', '=', 'eus.unit_shift_id')
            ->join('nhl_units as u', 'u.id', '=', 'us.unit_id')
            ->join('nhl_unit_players as up', 'up.unit_id', '=', 'u.id')
            ->join('players as player', 'player.id', '=', 'up.player_id')
            ->join('play_by_plays as p', 'p.id', '=', 'eus.event_id')->whereNull('p.withdrawn_at')
            ->where('us.nhl_game_id', $gameId)
            ->whereRaw("(u.unit_type <> 'G' OR eus.exposure_second BETWEEN us.start_game_seconds AND
                CASE WHEN us.end_game_seconds = us.last_second THEN us.end_game_seconds ELSE us.end_game_seconds - 1 END)")
            ->where('p.nhl_game_id', $gameId)
            ->where('p.type_desc_key', 'goal')
            ->whereNotIn('p.id', array_keys($this->eventRosters))
            ->whereNotNull('player.nhl_id')
            ->where('player.nhl_id', '>', 0)
            ->whereColumn('p.event_owner_team_id', 'us.team_id')
            ->where(fn ($query) => $query->whereNull('p.period_type')->orWhere('p.period_type', '<>', 'SO'))
            ->select(['p.id as event_id', 'player.nhl_id as nhl_player_id',
                'p.scoring_player_id', 'p.assist1_player_id', 'p.assist2_player_id'])
            ->selectRaw($strength.' as strength')
            ->distinct()
            ->get();

        foreach ($events as $event) {
            $playerId = (int) $event->nhl_player_id;
            $key = $playerId.':'.$event->strength;
            $points[$key] ??= ['g' => 0, 'a' => 0, 'pts' => 0, 'gf' => 0];
            $points[$key]['gf']++;
            if ($playerId === (int) $event->scoring_player_id) {
                $points[$key]['g']++;
                $points[$key]['pts']++;
            } elseif (in_array($playerId, [(int) $event->assist1_player_id, (int) $event->assist2_player_id], true)) {
                $points[$key]['a']++;
                $points[$key]['pts']++;
            }
        }

        foreach ($this->eventRosters as $roster) {
            $event = $roster['event'];
            if ($event->type_desc_key !== 'goal') {
                continue;
            }
            foreach ($roster['players'] as $id => $player) {
                if ($player['team_id'] !== (int) $event->event_owner_team_id) {
                    continue;
                }
                $key = $id.':'.$player['strength'];
                $points[$key] ??= ['g' => 0, 'a' => 0, 'pts' => 0, 'gf' => 0];
                $points[$key]['gf']++;
                if ($id === (int) ($event->scoring_player_id ?? 0)) {
                    $points[$key]['g']++;
                    $points[$key]['pts']++;
                } elseif (in_array($id, [(int) ($event->assist1_player_id ?? 0), (int) ($event->assist2_player_id ?? 0)], true)) {
                    $points[$key]['a']++;
                    $points[$key]['pts']++;
                }
            }
        }

        return $points;
    }

    private function summaryPayload(object $row, Carbon $now): array
    {
        $fow = (int) ($row->fow ?? 0);
        $fol = (int) ($row->fol ?? 0);

        return [
            'nhl_game_id' => (int) $row->nhl_game_id,
            'unit_id' => isset($row->unit_id) ? (int) $row->unit_id : null,
            'team_id' => $row->team_id ? (int) $row->team_id : null,
            'team_abbrev' => $row->team_abbrev ?: null,
            'strength' => (string) $row->strength,
            'toi' => (int) ($row->toi ?? 0),
            'shifts' => (int) ($row->shifts ?? 0),
            'ozs' => (int) ($row->ozs ?? 0),
            'nzs' => (int) ($row->nzs ?? 0),
            'dzs' => (int) ($row->dzs ?? 0),
            'gf' => (int) ($row->gf ?? 0),
            'ga' => (int) ($row->ga ?? 0),
            'sf' => (int) ($row->sf ?? 0),
            'sa' => (int) ($row->sa ?? 0),
            'satf' => (int) ($row->satf ?? 0),
            'sata' => (int) ($row->sata ?? 0),
            'ff' => (int) ($row->ff ?? 0),
            'fa' => (int) ($row->fa ?? 0),
            'bf' => (int) ($row->bf ?? 0),
            'ba' => (int) ($row->ba ?? 0),
            'hf' => (int) ($row->hf ?? 0),
            'ha' => (int) ($row->ha ?? 0),
            'fow' => $fow,
            'fol' => $fol,
            'fot' => $fow + $fol,
            'pim_f' => (int) ($row->pim_f ?? 0),
            'pim_a' => (int) ($row->pim_a ?? 0),
            'penalties_f' => (int) ($row->penalties_f ?? 0),
            'penalties_a' => (int) ($row->penalties_a ?? 0),
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /** Remove only superseded strength rows in this game's derived summary tables. */
    private function removeObsolete(string $table, string $identity, int $gameId, Collection $rows): void
    {
        DB::table($table)->where('nhl_game_id', $gameId)
            ->whereNotIn(DB::raw("CAST({$identity} AS TEXT) || ':' || strength"),
                $rows->map(fn (array $row): string => $row[$identity].':'.$row['strength'])->all())->delete();
    }

    /**
     * Calculate the canonical clock once per original event/shift link, before goalie fragmentation.
     * Reuse only this invocation's compact relation for unit totals and player goal participation.
     */
    private function eventExposures(int $gameId): \Illuminate\Database\Query\Builder
    {
        if (! isset($this->eventExposurePayloads[$gameId])) {
            $originalShifts = DB::table('nhl_unit_shifts as s')
                ->join('nhl_games as game', 'game.nhl_game_id', '=', 's.nhl_game_id')
                ->where('s.nhl_game_id', $gameId)->where('s.seconds', '>', 0)
                ->select(['s.*', 'game.home_team_id', 'game.away_team_id'])
                ->selectRaw('s.start_game_seconds as original_start_game_seconds, s.end_game_seconds as original_end_game_seconds');
            $normalizer = $this->normalizer ?? app(NhlPbpEventNormalizer::class);
            $units = DB::table('nhl_unit_shifts as shift')->join('nhl_units as unit', 'unit.id', '=', 'shift.unit_id')
                ->where('shift.nhl_game_id', $gameId)->whereNotNull('shift.team_id')->whereNotNull('unit.unit_type')
                ->whereNotNull('shift.start_game_seconds')->whereNotNull('shift.end_game_seconds')
                ->get(['shift.team_id', 'shift.start_game_seconds', 'shift.end_game_seconds', 'unit.unit_type']);
            $links = DB::table('event_unit_shifts as eus')
                ->joinSub($originalShifts, 'us', 'us.id', '=', 'eus.unit_shift_id')
                ->join('nhl_units as u', 'u.id', '=', 'us.unit_id')
                ->join('play_by_plays as p', 'p.id', '=', 'eus.event_id')->whereNull('p.withdrawn_at')
                ->get(['eus.event_id', 'eus.unit_shift_id', 'us.team_id', 'u.unit_type', 'p.seconds_in_game']);
            $states = [];
            $contexts = $links->map(function ($link) use ($normalizer, $units, &$states): array {
                $before = $current = null;
                if ($link->unit_type === 'G' && $link->team_id !== null && $link->seconds_in_game !== null) {
                    $team = (int) $link->team_id;
                    $second = (int) $link->seconds_in_game;
                    foreach ([$second - 1, $second] as $at) {
                        if (! array_key_exists($at, $states[$team] ?? [])) {
                            $states[$team][$at] = $normalizer->teamStrengthAt($units, $team, $at);
                        }
                    }
                    $before = $states[$team][$second - 1];
                    $current = $states[$team][$second];
                }

                return ['event_id' => (int) $link->event_id, 'unit_shift_id' => (int) $link->unit_shift_id,
                    'before_strength' => $before, 'current_strength' => $current];
            });
            $context = $this->rowsRelation(json_encode($contexts->all(), JSON_THROW_ON_ERROR),
                ['event_id' => 'bigint', 'unit_shift_id' => 'bigint', 'before_strength' => 'text', 'current_strength' => 'text']);
            $clock = $normalizer->exposureSecondSql('eus.before_strength', 'eus.current_strength');
            $links = DB::query()->fromSub($context, 'eus')
                ->joinSub($originalShifts, 'us', 'us.id', '=', 'eus.unit_shift_id')
                ->join('nhl_units as u', 'u.id', '=', 'us.unit_id')
                ->join('play_by_plays as p', 'p.id', '=', 'eus.event_id')
                ->select(['eus.event_id', 'eus.unit_shift_id'])
                ->selectRaw("CASE WHEN u.unit_type = 'G' THEN {$clock} ELSE p.seconds_in_game END as exposure_second")
                ->get()->map(fn ($row): array => ['event_id' => (int) $row->event_id,
                    'unit_shift_id' => (int) $row->unit_shift_id,
                    'exposure_second' => $row->exposure_second === null ? null : (int) $row->exposure_second]);
            $this->eventExposurePayloads[$gameId] = json_encode($links->all(), JSON_THROW_ON_ERROR);
        }
        return $this->rowsRelation($this->eventExposurePayloads[$gameId],
            ['event_id' => 'bigint', 'unit_shift_id' => 'bigint', 'exposure_second' => 'bigint']);
    }

    /**
     * Bind an invocation-local relation; it is neither a temporary table nor durable source data.
     *
     * @param array<string,string> $columns Internal column names and SQL scalar types.
     */
    private function rowsRelation(string $payload, array $columns): \Illuminate\Database\Query\Builder
    {
        if (DB::getDriverName() === 'pgsql') {
            $definition = collect($columns)->map(fn ($type, $column) => $column.' '.$type)->implode(', ');

            return DB::query()->fromRaw('jsonb_to_recordset(CAST(? AS jsonb)) as exposed_events ('.$definition.')',
                [$payload])->select('exposed_events.*');
        }
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $definition = collect($columns)->map(fn ($type, $column) => $column.' '
                .($type === 'text' ? 'VARCHAR(8)' : 'BIGINT')." PATH '$.".$column."'")->implode(', ');

            return DB::query()->fromRaw("JSON_TABLE(?, '$[*]' COLUMNS (".$definition.')) as exposed_events',
                [$payload])->select('exposed_events.*');
        }
        $selection = collect($columns)->map(fn ($type, $column) => "CAST(json_extract(exposed_events.value, '$.".$column
            ."') AS ".($type === 'text' ? 'TEXT' : 'INTEGER').') as '.$column)->implode(', ');

        return DB::query()->fromRaw('json_each(?) as exposed_events', [$payload])->selectRaw($selection);
    }

    /** Split goalie intervals at actual team manpower boundaries, retaining the original unit identity. */
    private function strengthShifts(int $gameId): \Illuminate\Database\Query\Builder
    {
        return DB::query()->fromRaw(<<<'SQL'
            (WITH game_shifts AS (
                SELECT s.*, u.unit_type, game.home_team_id, game.away_team_id FROM nhl_unit_shifts s
                JOIN nhl_units u ON u.id = s.unit_id
                JOIN nhl_games game ON game.nhl_game_id = s.nhl_game_id
                WHERE s.nhl_game_id = ? AND s.seconds > 0
            ), cuts AS (
                SELECT id, start_game_seconds AS second FROM game_shifts
                UNION SELECT id, end_game_seconds FROM game_shifts
                UNION SELECT g.id, s.start_game_seconds FROM game_shifts g
                    JOIN game_shifts s ON s.team_id = g.team_id AND s.unit_type IN ('PP','PK')
                    WHERE g.unit_type = 'G' AND s.start_game_seconds > g.start_game_seconds
                        AND s.start_game_seconds < g.end_game_seconds
                UNION SELECT g.id, s.end_game_seconds FROM game_shifts g
                    JOIN game_shifts s ON s.team_id = g.team_id AND s.unit_type IN ('PP','PK')
                    WHERE g.unit_type = 'G' AND s.end_game_seconds > g.start_game_seconds
                        AND s.end_game_seconds < g.end_game_seconds
            ), spans AS (
                SELECT id, second, LEAD(second) OVER (PARTITION BY id ORDER BY second) AS next_second FROM cuts
            ) SELECT g.id, g.unit_id, g.nhl_game_id, g.team_id, g.team_abbrev,
                g.home_team_id, g.away_team_id, g.period,
                g.start_game_seconds AS original_start_game_seconds, g.end_game_seconds AS original_end_game_seconds,
                spans.second AS start_game_seconds, spans.next_second AS end_game_seconds,
                spans.next_second - spans.second AS seconds,
                (SELECT MAX(end_game_seconds) FROM game_shifts) AS last_second,
                CASE WHEN g.unit_type IN ('PP','PK') THEN g.unit_type
                    WHEN g.unit_type = 'G' THEN COALESCE((SELECT s.unit_type FROM game_shifts s
                        WHERE s.team_id = g.team_id AND s.unit_type IN ('PP','PK')
                        AND s.start_game_seconds <= spans.second AND s.end_game_seconds > spans.second
                        ORDER BY s.start_game_seconds DESC, s.id DESC LIMIT 1), 'EV')
                    ELSE 'EV' END AS summary_strength
                FROM game_shifts g JOIN spans ON spans.id = g.id
                WHERE spans.next_second > spans.second
            ) AS strength_shifts
            SQL, [$gameId])->select('strength_shifts.*');
    }

    /** Strength is derived from the same interval population for exposure and events. */
    private function unitStrengthExpression(): string
    {
        return 'us.summary_strength';
    }
}
