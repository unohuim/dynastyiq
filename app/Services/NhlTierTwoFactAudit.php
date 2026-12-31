<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Read-only verification of game-derived records against stored source evidence. */
class NhlTierTwoFactAudit
{
    public const TYPES = ['shot_facts', 'game_summaries', 'on_ice', 'units'];

    /**
     * Resolve current unmatched attempts without replacing an explicitly selected relationship.
     *
     * @param int|null $eventId NHL provider event number, not a database primary key.
     * @param int|null $playId Internal play_by_plays primary key retained by legacy diagnostics.
     */
    public function exposurePlayers(int $gameId, ?int $playerId = null, ?int $eventId = null, ?int $playId = null, ?string $strength = null): array
    {
        $rows = DB::table('nhl_shot_attempts_facts as fact')
            ->join('play_by_plays as play', 'play.id', '=', 'fact.play_by_play_id')
            ->leftJoin('players as player', 'player.nhl_id', '=', 'fact.shooter_player_id')
            ->where('fact.nhl_game_id', $gameId)->where('play.nhl_game_id', $gameId)->whereNull('play.withdrawn_at')
            ->where('fact.is_shot_attempt', true)
            ->when($playerId !== null, fn ($query) => $query->where('fact.shooter_player_id', $playerId))
            ->when($eventId !== null, fn ($query) => $query->where('play.nhl_event_id', (string) $eventId))
            ->when($playId !== null, fn ($query) => $query->where('play.id', $playId))
            ->when($strength !== null, fn ($query) => $query->whereRaw("CASE WHEN UPPER(fact.strength) IN ('EV', 'PP', 'PK') THEN UPPER(fact.strength) ELSE UPPER(fact.strength_bucket) END = ?", [$strength]))
            ->where(fn ($query) => $query->whereNull('fact.period_type')->orWhere('fact.period_type', '<>', 'SO'))
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('nhl_game_summaries as summary')
                ->whereColumn('summary.nhl_game_id', 'fact.nhl_game_id')
                ->whereColumn('summary.nhl_player_id', 'fact.shooter_player_id')->where('summary.toi', '>', 0))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('nhl_player_game_strength_summaries as strength')
                ->whereColumn('strength.nhl_game_id', 'fact.nhl_game_id')
                ->whereColumn('strength.nhl_player_id', 'fact.shooter_player_id')->where('strength.toi', '>', 0)
                ->whereRaw("strength.strength = CASE WHEN UPPER(fact.strength) IN ('EV', 'PP', 'PK') THEN UPPER(fact.strength) ELSE UPPER(fact.strength_bucket) END"))
            ->orderBy('fact.shooter_player_id')
            ->get(['fact.id as fact_id', 'fact.shooter_player_id as nhl_player_id', 'fact.strength', 'fact.strength_bucket',
                'player.first_name', 'player.last_name', 'play.id as play_by_play_id', 'play.nhl_event_id', 'play.period',
                'play.seconds_in_game', 'play.time_in_period', 'play.time_remaining', 'play.metadata', 'play.desc_key']);
        $normalizer = app(NhlPbpEventNormalizer::class);
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
        if (! $game) {
            return [];
        }

        return $rows->reject(fn ($row) => $normalizer->isPenaltyShotAttempt($row))->groupBy('nhl_player_id')
            ->map(fn ($attempts, $id) => ['nhl_player_id' => (int) $id,
                'name' => trim(($attempts->first()->first_name ?? '').' '.($attempts->first()->last_name ?? '')) ?: null,
                'attempts' => $attempts->map(fn ($row) => ['fact_id' => (int) $row->fact_id,
                    'event_id' => $row->nhl_event_id === null ? null : (int) $row->nhl_event_id,
                    'play_by_play_id' => (int) $row->play_by_play_id,
                    'strength' => in_array(strtoupper((string) $row->strength), ['EV', 'PP', 'PK'], true)
                        ? strtoupper($row->strength) : strtoupper((string) $row->strength_bucket),
                    'clock' => $this->evidenceClock($row->period, $row->seconds_in_game, $row->time_in_period, $row->time_remaining, $game)])->values()->all()])->values()->all();
    }

    /** Read one event's current stored evidence; never rerun an audit or mutate its publication. */
    public function eventEvidence(int $gameId, int $eventId, ?int $playerId = null): array
    {
        $ownTransaction = DB::transactionLevel() === 0;

        return DB::transaction(function () use ($gameId, $eventId, $playerId, $ownTransaction): array {
            if ($ownTransaction && DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }
            $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
            abort_unless($game, 404, 'The stored game is unavailable.');
            $plays = DB::table('play_by_plays')->where('nhl_game_id', $gameId)
                ->orderBy('seconds_in_game')->orderBy('sort_order')->orderBy('id')->get();
            $matching = $plays->where('nhl_event_id', (string) $eventId);
            abort_if($matching->isEmpty(), 404, 'The stored event is unavailable for this game.');
            abort_if($matching->count() !== 1, 409, 'Multiple stored events have this NHL event ID; resolve their identity before comparing units.');
            $event = $matching->first();
            $penaltyTimeline = NhlPenaltyTimeline::forGame($plays, $game);
            $eventState = $penaltyTimeline->forEvent((int) $event->id);
            $comparisonEvent = clone $event;
            if (($eventState['quality'] ?? null) === 'pass') {
                $comparisonEvent->strength = $eventState['teams'][(int) $event->event_owner_team_id] ?? $event->strength;
            }
            $comparisonEvent->metadata = ['penalty_state' => ['version' => NhlPenaltyTimeline::VERSION,
                'quality' => $eventState['quality'] ?? 'unknown']];
            $units = DB::table('nhl_unit_shifts as us')->join('nhl_units as u', 'u.id', '=', 'us.unit_id')
                ->where('us.nhl_game_id', $gameId)->get(['us.*', 'u.unit_type'])->keyBy('id');
            $links = DB::table('event_unit_shifts')->where('event_id', $event->id)->orderBy('unit_shift_id')->get()->groupBy('unit_shift_id');
            $linked = $units->only($links->keys()->all());
            $members = DB::table('nhl_unit_players as up')->join('players as p', 'p.id', '=', 'up.player_id')
                ->whereIn('up.unit_id', $linked->pluck('unit_id')->unique())
                ->orderBy('p.nhl_id')
                ->get(['up.unit_id', 'p.nhl_id', 'p.first_name', 'p.last_name'])->groupBy('unit_id');
            $playerEvidence = null;
            if ($playerId !== null) {
                $fact = DB::table('nhl_shot_attempts_facts')->where('nhl_game_id', $gameId)
                    ->where('play_by_play_id', $event->id)->where('shooter_player_id', $playerId)->first();
                abort_unless($fact, 422, 'This player has no stored attempt for the selected event.');
                $player = DB::table('players')->where('nhl_id', $playerId)->first(['first_name', 'last_name']);
                $exposure = DB::table('nhl_player_game_strength_summaries')->where('nhl_game_id', $gameId)
                    ->where('nhl_player_id', $playerId)->orderBy('strength')->get(['strength', 'toi']);
                $attemptStrength = in_array(strtoupper((string) $fact->strength), ['EV', 'PP', 'PK'], true)
                    ? strtoupper($fact->strength) : strtoupper((string) $fact->strength_bucket);
                $playerEvidence = ['nhl_player_id' => $playerId, 'name' => $player ? trim($player->first_name.' '.$player->last_name) : null,
                    'attempt_strength' => $attemptStrength, 'event_strength' => $event->strength,
                    'matching_exposure_seconds' => (int) $exposure->where('strength', $attemptStrength)->sum('toi'),
                    'exposure' => $exposure->map(fn ($row) => ['strength' => $row->strength, 'seconds' => (int) $row->toi])->all(),
                    'shifts' => DB::table('nhl_shifts')->where('nhl_game_id', $gameId)->where('nhl_player_id', $playerId)
                        ->where('period', $event->period)->where('shift_start_seconds', '<=', $event->seconds_in_game)
                        ->where('shift_end_seconds', '>=', $event->seconds_in_game)->orderBy('shift_start_seconds')->get()
                        ->map(fn ($shift) => ['start' => $this->evidenceClock($shift->period, $shift->shift_start_seconds, $shift->start_time, null, $game),
                            'end' => $this->evidenceClock($shift->period, $shift->shift_end_seconds, $shift->end_time, null, $game)])->all()];
                $linked = $linked->filter(fn ($unit) => ($members[$unit->unit_id] ?? collect())->contains('nhl_id', $playerId));
                $links = $links->only($linked->keys()->all());
            }
            $second = $event->seconds_in_game === null ? null : (int) $event->seconds_in_game;
            // Full-period goalie shifts must not widen event context to an entire period.
            $skaters = $linked->reject(fn ($unit) => $unit->unit_type === 'G');
            $starts = $skaters->pluck('start_game_seconds')->map(fn ($value) => (int) $value);
            $ends = $skaters->pluck('end_game_seconds')->map(fn ($value) => (int) $value);
            $from = min($second ?? PHP_INT_MAX, $starts->min() ?? PHP_INT_MAX);
            $to = max($second ?? 0, $ends->max() ?? 0);
            $hasClock = $second !== null || $skaters->isNotEmpty();
            $nearby = $plays->filter(function ($play) use ($from, $to, $hasClock): bool {
                if ($play->withdrawn_at !== null) {
                    return false;
                }
                if ($play->type_desc_key === 'penalty') {
                    return ! $hasClock || $play->seconds_in_game === null
                        || ((int) $play->seconds_in_game <= $to + 120
                            && (int) $play->seconds_in_game + max(0, (int) $play->duration) * 60 >= $from - 120);
                }

                // Include goals and manpower transitions throughout potentially overlapping penalties,
                // not only the last two minutes before the selected shift.
                return $hasClock && $play->seconds_in_game !== null
                    && (int) $play->seconds_in_game >= $from - 120 && (int) $play->seconds_in_game <= $to + 120;
            });
            $penaltyStart = $nearby->where('type_desc_key', 'penalty')->whereNotNull('seconds_in_game')->min('seconds_in_game');
            if ($hasClock && $penaltyStart !== null) {
                $nearby = $plays->filter(fn ($play) => $play->withdrawn_at === null
                    && (($play->seconds_in_game !== null && (int) $play->seconds_in_game >= min($from - 120, (int) $penaltyStart)
                            && (int) $play->seconds_in_game <= $to + 120)
                        || ($play->type_desc_key === 'penalty' && $play->seconds_in_game === null)));
            }
            $roles = ['shooting_player_id', 'scoring_player_id', 'goalie_in_net_player_id', 'blocking_player_id',
                'committed_by_player_id', 'drawn_by_player_id', 'hitting_player_id', 'hittee_player_id'];
            $playerIds = $nearby->concat([$event])->flatMap(fn ($play) => collect($roles)->map(fn ($role) => $play->{$role}))->filter()->unique();
            $players = DB::table('players')->whereIn('nhl_id', $playerIds)->get(['nhl_id', 'first_name', 'last_name'])->keyBy('nhl_id');
            $person = fn ($id) => ['nhl_player_id' => (int) $id, 'name' => isset($players[$id])
                ? trim($players[$id]->first_name.' '.$players[$id]->last_name) : null];
            $describe = function ($play) use ($roles, $person, $game, $penaltyTimeline): array {
                $code = (string) $play->situation_code;

                return ['event_id' => (int) $play->nhl_event_id, 'type' => $play->type_desc_key,
                    'description' => $play->desc_key, 'team_id' => $play->event_owner_team_id === null ? null : (int) $play->event_owner_team_id,
                    'team' => (int) $play->event_owner_team_id === (int) $game->home_team_id ? $game->home_team_abbrev
                        : ((int) $play->event_owner_team_id === (int) $game->away_team_id ? $game->away_team_abbrev : null),
                    'clock' => $this->evidenceClock($play->period, $play->seconds_in_game, $play->time_in_period, $play->time_remaining, $game),
                    'strength' => $play->strength, 'situation_code' => $code ?: null,
                    'manpower' => preg_match('/^[01][0-6][0-6][01]$/', $code)
                        ? ['away_skaters' => (int) $code[1], 'home_skaters' => (int) $code[2],
                            'away_goalie' => $code[0] === '1', 'home_goalie' => $code[3] === '1'] : null,
                    'participants' => collect($roles)->filter(fn ($role) => $play->{$role} !== null)
                        ->mapWithKeys(fn ($role) => [$role => $person($play->{$role})])->all(),
                    'duration_minutes' => $play->duration === null ? null : (int) $play->duration,
                    'penalty_type' => $play->penalty_type_code, 'sort_order' => $play->sort_order,
                    'withdrawn_at' => $play->withdrawn_at, 'penalty_state' => $penaltyTimeline->forEvent((int) $play->id)];
            };
            $raw = DB::table('nhl_shifts')->where('nhl_game_id', $gameId)
                ->whereIn('nhl_player_id', $members->flatten(1)->pluck('nhl_id')->unique())
                ->orderBy('shift_start_seconds')->get();
            $normalizer = app(NhlPbpEventNormalizer::class);
            $unitEvidence = $links->map(function ($rows, $id) use ($units, $members, $raw, $event, $comparisonEvent, $second, $game, $normalizer): array {
                $unit = $units[$id] ?? null;
                if (! $unit) {
                    return ['unit_shift_id' => (int) $id, 'available' => false, 'link_count' => $rows->count()];
                }
                $comparisonSecond = $second === null ? null : $normalizer->exposureSecond($comparisonEvent, $unit, $units,
                    (int) $game->home_team_id, (int) $game->away_team_id);
                $strength = $comparisonSecond === null ? null : $this->strength($unit, $comparisonSecond, $units);
                $sameTeam = $event->event_owner_team_id !== null && $unit->team_id !== null
                    ? (int) $event->event_owner_team_id === (int) $unit->team_id : null;
                $expected = $sameTeam === null ? null : ($sameTeam ? $comparisonEvent->strength
                    : (['EV' => 'EV', 'PP' => 'PK', 'PK' => 'PP'][$comparisonEvent->strength] ?? null));
                $inside = $second === null ? null : $second >= (int) $unit->start_game_seconds && $second <= (int) $unit->end_game_seconds;
                $consensus = $unit->unit_type === 'G' && $comparisonSecond !== null
                    ? $normalizer->teamStrengthAt($units, (int) $unit->team_id, $comparisonSecond) : $strength;

                return ['unit_shift_id' => (int) $id, 'unit_id' => (int) $unit->unit_id, 'available' => true,
                    'team' => $unit->team_abbrev, 'unit_type' => $unit->unit_type, 'link_count' => $rows->count(),
                    'start' => $this->evidenceClock($unit->period, $unit->start_game_seconds, $unit->start_time, null, $game),
                    'end' => $this->evidenceClock($unit->period, $unit->end_game_seconds, $unit->end_time, null, $game),
                    'duration_seconds' => (int) $unit->seconds, 'event_inside_shift' => $inside,
                    'event_offset_seconds' => $second === null ? null : $second - (int) $unit->start_game_seconds,
                    'comparison_second' => $comparisonSecond, 'uses_prior_second' => $comparisonSecond !== $second,
                    'strength_intervals' => $unit->unit_type === 'G' && $comparisonSecond !== null
                        ? $units->filter(fn ($other) => (int) $other->team_id === (int) $unit->team_id
                            && in_array($other->unit_type, ['PP', 'PK'], true)
                            && $other->start_game_seconds <= $comparisonSecond && $other->end_game_seconds > $comparisonSecond)
                            ->map(fn ($other) => ['unit_shift_id' => (int) $other->id, 'strength' => $other->unit_type,
                                'start' => $this->evidenceClock($other->period, $other->start_game_seconds, $other->start_time, null, $game),
                                'end' => $this->evidenceClock($other->period, $other->end_game_seconds, $other->end_time, null, $game)])->values()->all() : [],
                    'event_strength_for_team' => $expected, 'unit_strength' => $strength,
                    'strength_agrees' => $consensus !== null && $strength !== null && in_array($expected, ['EV', 'PP', 'PK'], true) ? $strength === $expected : null,
                    'members' => ($members[$unit->unit_id] ?? collect())->map(function ($player) use ($raw, $unit, $game): array {
                        return ['nhl_player_id' => (int) $player->nhl_id, 'name' => trim($player->first_name.' '.$player->last_name),
                            'shifts' => $raw->filter(fn ($shift) => (int) $shift->nhl_player_id === (int) $player->nhl_id
                                && $shift->team_abbrev === $unit->team_abbrev
                                && $shift->shift_start_seconds <= $unit->end_game_seconds && $shift->shift_end_seconds >= $unit->start_game_seconds)
                                ->map(fn ($shift) => ['start' => $this->evidenceClock($shift->period, $shift->shift_start_seconds, $shift->start_time, null, $game),
                                    'end' => $this->evidenceClock($shift->period, $shift->shift_end_seconds, $shift->end_time, null, $game)])->values()->all()];
                    })->values()->all()];
            })->values()->all();

            return ['game' => ['game_id' => $gameId, 'date' => $game->game_date, 'away' => $game->away_team_abbrev, 'home' => $game->home_team_abbrev],
                'read_at' => now()->toIso8601String(), 'event' => $describe($event), 'units' => $unitEvidence, 'player' => $playerEvidence,
                'timeline' => $nearby->unique('id')->map(fn ($play) => [...$describe($play),
                    'nominal_penalty_end_seconds' => $play->type_desc_key === 'penalty' && $play->seconds_in_game !== null && $play->duration !== null
                        ? (int) $play->seconds_in_game + (int) $play->duration * 60 : null,
                    'nominal_penalty_end' => $play->type_desc_key === 'penalty' && $play->seconds_in_game !== null && $play->duration !== null
                        ? $this->evidenceClock((int) $game->game_type === 3
                            ? intdiv((int) $play->seconds_in_game + (int) $play->duration * 60, 1200) + 1
                            : min(4, intdiv((int) $play->seconds_in_game + (int) $play->duration * 60, 1200) + 1),
                            (int) $play->seconds_in_game + (int) $play->duration * 60, null, null, $game) : null])->values()->all()];
        });
    }

    /** Prefer recorded clocks; derive missing regulation/OT clocks only when the period is known. */
    private function evidenceClock($period, $seconds, ?string $elapsed, ?string $remaining, object $game): array
    {
        $period = $period === null ? null : (int) $period;
        $seconds = $seconds === null ? null : (int) $seconds;
        $length = ($period !== null && $period <= 3) || (int) $game->game_type === 3 ? 1200 : 300;
        $local = $period !== null && $seconds !== null ? $seconds - ($period - 1) * 1200 : null;
        $format = fn (int $value) => sprintf('%02d:%02d', intdiv($value, 60), $value % 60);
        $derived = $local !== null && $period > 0 && ($period <= 4 || (int) $game->game_type === 3) && $local >= 0 && $local <= $length;

        return ['period' => $period, 'seconds_in_game' => $seconds, 'elapsed' => $elapsed ?? ($derived ? $format($local) : null),
            'remaining' => $remaining ?? ($derived ? $format($length - $local) : null)];
    }

    /** Inspect one completed game and one dataset, without invoking builders or providers. */
    public function assess(int $gameId, string $type): array
    {
        $ownTransaction = DB::transactionLevel() === 0;
        $checkedAt = now()->format('Y-m-d\TH:i:s.vP');

        return DB::transaction(function () use ($gameId, $type, $ownTransaction, $checkedAt): array {
            if ($ownTransaction && DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }

            return [...$this->readGame($gameId, $type), 'checked_at' => $checkedAt];
        });
    }

    /** Keep all source, graph and summary reads inside the same game snapshot. */
    private function readGame(int $gameId, string $type): array
    {
        if (! in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException('Choose a Tier 2 dataset.');
        }
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
        if ($game === null || ! in_array($game->game_state, ['FINAL', 'OFF'], true)) {
            throw new \DomainException('Tier 2 checks require a completed stored game.');
        }
        $issues = $unknown = $blocked = $prerequisites = [];
        $required = $type === 'shot_facts' ? ['schedule', 'pbp'] : ['schedule', 'pbp', 'boxscore', 'shifts', 'players'];
        foreach ($required as $source) {
            $finding = app(NhlTierOneHealth::class)->assessGame($game, onlySource: $source)['sources'][$source];
            if ($finding['coverage'] !== 'complete' || $finding['quality'] !== 'pass') {
                $blocked[] = 'Tier 1 '.$source.': '.implode('; ', [...$finding['issues'], ...$finding['unchecked']]);
                $prerequisites[] = ['tier' => 1, 'dataset' => $source, 'game_id' => $gameId,
                    'detail' => implode('; ', [...$finding['issues'], ...$finding['unchecked']])];
            }
        }
        $plays = DB::table('play_by_plays')->where('nhl_game_id', $gameId)->whereNull('withdrawn_at')
            ->where(fn ($query) => $query->whereNull('period_type')->orWhere('period_type', '<>', 'SO'))
            ->orderBy('seconds_in_game')->orderBy('id')->get();
        $penalties = NhlPenaltyTimeline::forGame($plays, $game);
        foreach ($plays as $play) {
            $state = $penalties->forEvent((int) $play->id);
            if (! $state || app(NhlPbpEventNormalizer::class)->isPenaltyShotAttempt($play)) {
                continue;
            }
            if ($state['quality'] !== 'pass') {
                $unknown[] = NhlPenaltyTimeline::describeIssues($state['issues']).'.';
                continue;
            }
            $expected = $state['teams'][(int) $play->event_owner_team_id] ?? null;
            if ($expected !== null && $play->strength !== $expected) {
                $issues[] = 'Event '.$play->nhl_event_id.' stored strength disagrees with the penalty timeline.';
                $play->strength = $expected;
            }
            $metadata = is_string($play->metadata) ? (json_decode($play->metadata, true) ?: []) : ($play->metadata ?? []);
            $play->metadata = [...$metadata, 'penalty_state' => ['version' => NhlPenaltyTimeline::VERSION, 'quality' => 'pass',
                ...array_intersect_key($state, array_flip(['expiry_endpoint', 'expiry_adjustment', 'assessment_expiry_endpoint', 'goal_expiry_endpoint', 'minor_continuation', 'manpower_corroboration']))]];
        }
        $sourceUnconfirmed = $unknown !== [];
        [$records, $complete] = match ($type) {
            'shot_facts' => $this->shots($gameId, $plays, $issues),
            'game_summaries' => $this->summaries($gameId, $plays, $issues, $unknown),
            'units', 'on_ice' => $this->onIce($gameId, $type, $plays, $issues, $unknown, $game),
        };
        if ($blocked !== [] && $records === 0) {
            $complete = false;
        }
        $unknown = array_merge($unknown, $blocked);

        return ['game_id' => $gameId, 'date' => (string) $game->game_date, 'home' => $game->home_team_abbrev,
            'away' => $game->away_team_abbrev, 'checked_at' => now()->format('Y-m-d\TH:i:s.vP'),
            'coverage' => $complete ? 'complete' : ($records > 0 ? 'partial' : 'missing'),
            'quality' => $issues !== [] ? 'fail' : ($unknown !== [] || ! $complete ? 'unchecked' : 'pass'),
            'records' => $records, 'issue_count' => count($issues), 'issues' => array_slice(array_values(array_unique($issues)), 0, 30),
            'unchecked' => array_slice(array_values(array_unique($unknown)), 0, 20),
            'blocked' => $blocked !== [], 'prerequisites' => $prerequisites, 'repairable' => $blocked === [] && (! $complete || $issues !== []
                || (! $sourceUnconfirmed && $unknown !== [] && in_array($type, ['units', 'on_ice'], true))),
            'check_version' => 1];
    }

    /** Verify attempt identity and classification, including retained corrections and withdrawals. */
    private function shots(int $gameId, Collection $plays, array &$issues): array
    {
        $normalizer = app(NhlPbpEventNormalizer::class);
        $expected = $plays->filter(fn ($play): bool => in_array($play->type_desc_key,
            ['goal', 'shot-on-goal', 'missed-shot', 'blocked-shot'], true) || $normalizer->isPenaltyShotAttempt($play))->keyBy('id');
        $facts = DB::table('nhl_shot_attempts_facts')->where('nhl_game_id', $gameId)->get();
        $actual = $facts->keyBy('play_by_play_id');
        $complete = true;
        foreach ($expected as $id => $play) {
            if (! isset($actual[$id])) {
                $issues[] = 'Event '.$play->nhl_event_id.' has no shot-attempt fact.';
                $complete = false;
                continue;
            }
            $fact = $actual[$id];
            $penaltyShot = $normalizer->isPenaltyShotAttempt($play);
            $values = ['team_id' => $play->event_owner_team_id,
                'shooter_player_id' => $play->shooting_player_id ?? $play->scoring_player_id,
                'goalie_player_id' => $play->goalie_in_net_player_id,
                'strength' => $play->strength, 'seconds_in_game' => $play->seconds_in_game,
                'is_shot_attempt' => true, 'is_goal' => $play->type_desc_key === 'goal',
                'is_shot_on_goal' => $penaltyShot || in_array($play->type_desc_key, ['goal', 'shot-on-goal'], true),
                'is_unblocked_attempt' => $penaltyShot || $play->type_desc_key !== 'blocked-shot',
                'shot_distance' => $play->shot_distance, 'shot_angle' => $play->shot_angle];
            foreach ($values as $field => $value) {
                if (! $this->same($fact->{$field}, $value, in_array($field, ['shot_distance', 'shot_angle'], true) ? 0.005 : 0)) {
                    $issues[] = 'Event '.$play->nhl_event_id.': '.$field.' differs from stored PBP.';
                }
            }
            if ($fact->fact_version !== 'shot_attempt_facts_v2') {
                $issues[] = 'Event '.$play->nhl_event_id.' uses an obsolete shot-fact version.';
            }
        }
        if ($facts->count() !== $actual->count() || $actual->keys()->diff($expected->keys())->isNotEmpty()) {
            $issues[] = 'Shot facts contain duplicate, withdrawn, shootout or non-attempt event identities.';
        }

        return [$facts->count(), $complete];
    }

    /** Verify participation, official arithmetic and individual counts independently of on-ice totals. */
    private function summaries(int $gameId, Collection $plays, array &$issues, array &$unknown): array
    {
        $rows = DB::table('nhl_game_summaries')->where('nhl_game_id', $gameId)->get()->keyBy('nhl_player_id');
        $boxes = DB::table('nhl_boxscores')->where('nhl_game_id', $gameId)->get();
        $complete = $boxes->isNotEmpty();
        if ($boxes->isEmpty()) {
            $unknown[] = 'Official participants are unavailable; expected summary population is unknown.';
        }
        $normalizer = app(NhlPbpEventNormalizer::class);
        $requiredBoxes = $boxes->filter(function ($box): bool {
            foreach (['toi_seconds', 'goals', 'assists', 'sog', 'shots_against', 'saves', 'goals_against'] as $field) {
                if ((float) ($box->{$field} ?? 0) > 0) {
                    return true;
                }
            }

            return false;
        });
        if ($boxes->isNotEmpty() && $requiredBoxes->isEmpty()) {
            $unknown[] = 'No official participant has recorded exposure or game activity.';
        }
        foreach ($requiredBoxes as $box) {
            $row = $rows[$box->nhl_player_id] ?? null;
            if ($row === null) {
                $issues[] = 'Player '.$box->nhl_player_id.' has no game summary.';
                $complete = false;
                continue;
            }
            if ((int) $row->nhl_team_id !== (int) $box->nhl_team_id) {
                $issues[] = 'Player '.$box->nhl_player_id.' summary team differs from the game boxscore.';
            }
            if (strtoupper((string) $box->position) === 'G') {
                continue;
            }
            $player = (int) $box->nhl_player_id;
            $goals = $plays->filter(fn ($play): bool => $play->type_desc_key === 'goal' && (int) $play->scoring_player_id === $player)->count();
            $assists = $plays->filter(fn ($play): bool => $play->type_desc_key === 'goal'
                && in_array($player, [(int) $play->assist1_player_id, (int) $play->assist2_player_id], true))->count();
            $attempts = $plays->filter(fn ($play): bool => (int) ($play->shooting_player_id ?? $play->scoring_player_id) === $player
                && $normalizer->isShotAttempt($play));
            foreach (['g' => $goals, 'a' => $assists, 'pts' => $goals + $assists, 'sat' => $attempts->count(),
                'sog' => $attempts->filter(fn ($play): bool => $normalizer->isShotOnGoal($play))->count()] as $field => $expected) {
                if ((int) $row->{$field} !== $expected) {
                    $issues[] = 'Player '.$player.': '.$field.' differs from distinct active PBP events.';
                }
            }
        }
        if ($rows->count() > 0 && $rows->keys()->diff($boxes->pluck('nhl_player_id'))->isNotEmpty()) {
            $issues[] = 'Game summaries include participants absent from the official boxscore.';
        }
        foreach (app(CompareNhlPbPBoxscore::class)->compare($gameId) as $delta) {
            $issues[] = 'Player '.($delta['nhl_player_id'] ?? 'unknown').': '.$delta['field']
                .' summary '.$delta['summary_value'].' versus official '.$delta['boxscore_value'].'.';
        }

        return [$rows->count(), $complete];
    }

    /** Reconstruct distinct event populations and exposure, checking the graph against raw shifts. */
    private function onIce(int $gameId, string $type, Collection $plays, array &$issues, array &$unknown, object $game): array
    {
        $shifts = DB::table('nhl_shifts')->where('nhl_game_id', $gameId)->get();
        $eventRosters = app(NhlEventRosterAttribution::class)->load($gameId, $plays, $game, $shifts);
        $eventUnitIds = collect($eventRosters)->flatMap(fn ($row) => array_column($row['groups'], 'unit_id'))->filter()->unique();
        $units = DB::table('nhl_unit_shifts as us')->join('nhl_units as u', 'u.id', '=', 'us.unit_id')
            ->where('us.nhl_game_id', $gameId)->get(['us.*', 'u.unit_type'])->keyBy('id');
        $members = DB::table('nhl_unit_players as up')->join('players as p', 'p.id', '=', 'up.player_id')
            ->whereIn('up.unit_id', $units->pluck('unit_id')->merge($eventUnitIds)->unique())->get(['up.unit_id', 'p.nhl_id'])->groupBy('unit_id');
        $links = DB::table('event_unit_shifts as link')->join('play_by_plays as p', 'p.id', '=', 'link.event_id')
            ->where('p.nhl_game_id', $gameId)->get(['link.event_id', 'link.unit_shift_id']);
        $raw = $shifts->groupBy('nhl_player_id');
        $htmlSource = DB::table('nhl_game_source_statuses')->where('nhl_game_id', $gameId)->where('source', 'html-pbp')->first();
        $boxscores = DB::table('nhl_boxscores')->where('nhl_game_id', $gameId)->get();
        $toiSource = DB::table('nhl_game_source_statuses')->where('nhl_game_id', $gameId)->where('source', 'html-toi')->first();
        $rosterFingerprint = VerifyNhlHtmlPlayByPlay::participantRosterFingerprint($boxscores);
        $participantTeams = $boxscores->mapWithKeys(fn ($row) => [(int) $row->nhl_player_id => (int) $row->nhl_team_id])->all();
        $complete = $shifts->isNotEmpty() && $units->isNotEmpty();
        if ($shifts->isEmpty()) {
            $unknown[] = 'Raw shifts are unavailable; on-ice participation and exposure cannot be verified.';
        }
        $spans = $unitSpans = $playerShiftIds = $unitShiftIds = [];
        foreach ($units as $unit) {
            $start = (int) $unit->start_game_seconds;
            $end = (int) $unit->end_game_seconds;
            if ($end <= $start || (int) $unit->seconds !== $end - $start) {
                $issues[] = 'Unit shift '.$unit->id.' has invalid interval arithmetic.';
            }
            $players = $members[$unit->unit_id] ?? collect();
            if ($players->isEmpty()) {
                $issues[] = 'Unit shift '.$unit->id.' has no identifiable members.';
                $complete = false;
            }
            foreach ($players as $player) {
                $covered = [];
                foreach ($raw[$player->nhl_id] ?? [] as $shift) {
                    if ($shift->team_abbrev === $unit->team_abbrev) {
                        $covered[] = [max($start, (int) $shift->shift_start_seconds), min($end, (int) $shift->shift_end_seconds)];
                    }
                }
                if ($this->seconds($covered) !== max(0, $end - $start)) {
                    $issues[] = 'Player '.$player->nhl_id.' lacks raw shift coverage for unit shift '.$unit->id.'.';
                }
            }
            $cuts = [$start, $end];
            if ($unit->unit_type === 'G') {
                foreach ($units as $other) {
                    if ($other->team_id === $unit->team_id && in_array($other->unit_type, ['PP', 'PK'], true)) {
                        foreach ([$other->start_game_seconds, $other->end_game_seconds] as $cut) {
                            if ($cut > $start && $cut < $end) {
                                $cuts[] = (int) $cut;
                            }
                        }
                    }
                }
            }
            $cuts = array_values(array_unique($cuts));
            sort($cuts);
            for ($i = 0; $i < count($cuts) - 1; $i++) {
                $strength = $this->strength($unit, $cuts[$i], $units);
                $unitSpans[$unit->id][] = [$cuts[$i], $cuts[$i + 1], $strength];
                foreach ($players as $player) {
                    $spans[$player->nhl_id.':'.$strength][] = [$cuts[$i], $cuts[$i + 1]];
                    $playerShiftIds[$player->nhl_id.':'.$strength][$unit->id] = true;
                }
                $unitShiftIds[$unit->unit_id.':'.$strength][$unit->id] = true;
            }
        }
        $normalizer = app(NhlPbpEventNormalizer::class);
        $events = $plays->keyBy('id');
        $participants = $counts = $seen = $unitCounts = [];
        $lastSecond = (int) $units->max('end_game_seconds');
        foreach ($links as $link) {
            $event = $events[$link->event_id] ?? null;
            $unit = $units[$link->unit_shift_id] ?? null;
            $identity = $link->event_id.':'.$link->unit_shift_id;
            if (isset($seen[$identity])) {
                $issues[] = 'Duplicate event/unit link '.$identity.'.';
            }
            $seen[$identity] = true;
            if ($event === null || $unit === null) {
                $issues[] = 'Event/unit link '.$identity.' refers to a withdrawn, shootout or foreign record.';
                continue;
            }
            if ($normalizer->isPenaltyShotAttempt($event)) {
                $issues[] = 'Penalty-shot event '.$event->nhl_event_id.' has normal on-ice unit links.';
                continue;
            }
            if ((int) ($event->period ?? 0) <= 0 || (int) ($unit->period ?? 0) <= 0) {
                $unknown[] = 'Event '.$event->nhl_event_id.' or unit shift '.$unit->id.' lacks a known period.';
                continue;
            }
            if ((int) $event->period !== (int) $unit->period) {
                $issues[] = 'Event '.$event->nhl_event_id.' in period '.$event->period.' is linked to unit shift '.$unit->id.' from period '.$unit->period.'.';
                continue;
            }
            $second = (int) $event->seconds_in_game;
            if ($second < $unit->start_game_seconds || $second > $unit->end_game_seconds) {
                $issues[] = 'Event '.$event->nhl_event_id.' is outside unit shift '.$unit->id.'.';
                continue;
            }
            if (isset($eventRosters[$event->id])) {
                continue; // This valid link is interval evidence; the independent event roster owns its counters.
            }
            $comparisonSecond = $normalizer->exposureSecond($event, $unit, $units,
                (int) $game->home_team_id, (int) $game->away_team_id);
            $strength = $this->strength($unit, $comparisonSecond, $units);
            if ($unit->unit_type === 'G'
                && array_filter($this->eventCounts($event, (int) $event->event_owner_team_id === (int) $unit->team_id, 0, $normalizer)) !== []
                && $normalizer->teamStrengthAt($units, (int) $unit->team_id, $comparisonSecond) === null) {
                $unknown[] = 'Event '.$event->nhl_event_id.' has no unique same-team skater strength for goalie exposure.';
            }
            $countGoalie = $comparisonSecond >= $unit->start_game_seconds
                && ($comparisonSecond < $unit->end_game_seconds
                    || ($comparisonSecond === (int) $unit->end_game_seconds && $second === $lastSecond));
            $for = (int) $event->event_owner_team_id === (int) $unit->team_id;
            if ($normalizer->isShotAttempt($event) && in_array($event->strength, ['EV', 'PP', 'PK'], true)) {
                $expectedStrength = $for ? $event->strength : (['EV' => 'EV', 'PP' => 'PK', 'PK' => 'PP'][$event->strength]);
                if ($strength !== $expectedStrength) {
                    $issues[] = 'Event '.$event->nhl_event_id.' disagrees with '.$strength.' unit exposure.';
                }
            }
            foreach ($members[$unit->unit_id] ?? [] as $player) {
                $participants[$event->id][(int) $player->nhl_id] = true;
                if ($unit->unit_type === 'G' && ! $countGoalie) {
                    continue;
                }
                $key = $player->nhl_id.':'.$strength;
                $unique = $key.':'.$event->id;
                if (isset($counts[$unique])) {
                    continue;
                }
                $counts[$unique] = $this->eventCounts($event, $for, (int) $player->nhl_id, $normalizer);
            }
            if ($unit->unit_type !== 'G' || $countGoalie) {
                $unitKey = $unit->unit_id.':'.$strength.':'.$event->id;
                if (isset($unitCounts[$unitKey])) {
                    $issues[] = 'Event '.$event->nhl_event_id.' is linked repeatedly to the same unit and strength.';
                }
                $unitCounts[$unitKey] = array_diff_key($this->eventCounts($event, $for, 0, $normalizer),
                    array_flip(['individual_g', 'individual_a', 'individual_pts']));
            }
        }
        foreach ($eventRosters as $eventId => $roster) {
            $event = $roster['event'];
            foreach ($roster['players'] as $id => $player) {
                $participants[$eventId][$id] = true;
                $counts[$id.':'.$player['strength'].':'.$eventId] = $this->eventCounts(
                    $event, $player['team_id'] === (int) $event->event_owner_team_id, $id, $normalizer
                );
            }
            foreach ($roster['groups'] as $group) {
                $id = $group['unit_id'];
                $actual = collect($members[$id] ?? [])->pluck('nhl_id')->map(fn ($value) => (int) $value)->sort()->values()->all();
                if ($id === null || $actual !== $group['player_ids']) {
                    $issues[] = 'Event '.$event->nhl_event_id.' has no matching canonical event-roster combination.';
                    $complete = false;
                    continue;
                }
                $unitCounts[$id.':'.$group['strength'].':'.$eventId] = array_diff_key($this->eventCounts(
                    $event, $group['team_id'] === (int) $event->event_owner_team_id, 0, $normalizer
                ), array_flip(['individual_g', 'individual_a', 'individual_pts']));
            }
        }
        foreach ($plays as $event) {
            if (isset($eventRosters[$event->id])) {
                continue;
            }
            if ($normalizer->isPenaltyShotAttempt($event) || ! in_array($event->type_desc_key,
                ['goal', 'shot-on-goal', 'missed-shot', 'blocked-shot', 'hit', 'faceoff', 'penalty'], true)) {
                continue;
            }
            $second = (int) $event->seconds_in_game;
            $stoppage = app(NhlPbpEventNormalizer::class)->usesEndingExposure($event);
            $expected = $interior = $boundary = $candidates = [];
            foreach ($shifts as $shift) {
                if ((int) $shift->period !== (int) $event->period) {
                    continue;
                }
                $from = (int) $shift->shift_start_seconds;
                $to = (int) $shift->shift_end_seconds;
                $player = (int) $shift->nhl_player_id;
                if ($from < $second && $to > $second) {
                    $interior[$player] = true;
                }
                if ($from <= $second && $to >= $second && $to > $from) {
                    $candidates[$player] = true;
                    if ($from === $second || $to === $second) {
                        $boundary[$player] = true;
                    }
                }
                // Match the linker's start-inclusive ordinary-event intervals.
                if (($stoppage ? $from < $second && $to >= $second
                    : $from <= $second && $to > $second)) {
                    $expected[$player] = true;
                }
            }
            $htmlRoster = $this->confirmedParticipantRoster($event, $htmlSource, $rosterFingerprint, $participantTeams, $game, $shifts);
            if ($htmlRoster !== null) {
                $supported = app(NhlEventRosterAttribution::class)->supportedTeams($event, $htmlRoster, $participantTeams, $shifts);
                $excluded = app(NhlEventRosterAttribution::class)->excludedPlayers($event, $htmlRoster, $shifts, $boxscores, $game, $toiSource);
                foreach (array_diff_key($interior, $htmlRoster) as $player => $_) {
                    $issues[] = 'Player '.$player.': NHL event roster excludes this player despite positive raw exposure at event '.$event->nhl_event_id.'.';
                }
                foreach ($boundary as $player => $_) {
                    if (! isset($supported[$participantTeams[$player] ?? 0])) {
                        continue;
                    }
                    if (isset($htmlRoster[$player])) {
                        $expected[$player] = true;
                    } elseif (! isset($interior[$player])) {
                        unset($expected[$player]);
                    }
                }
                foreach ($htmlRoster as $player => $_) {
                    if (! isset($candidates[$player]) && ! isset($excluded[$player])) {
                        $issues[] = 'Player '.$player.': NHL event roster lists this player outside the raw shifts at event '.$event->nhl_event_id.'.';
                    }
                }
            }
            if ($expected === []) {
                $unknown[] = 'Event '.$event->nhl_event_id.' has no unambiguous raw-shift participants.';
                continue;
            }
            foreach (array_diff_key($expected, $participants[$event->id] ?? []) as $player => $_) {
                $issues[] = 'Player '.$player.' is missing an on-ice link for event '.$event->nhl_event_id.'.';
                $complete = false;
            }
            foreach (array_diff_key($participants[$event->id] ?? [], $expected) as $player => $_) {
                if (! isset($candidates[$player])) {
                    $issues[] = 'Player '.$player.' has an event link outside every raw shift at event '.$event->nhl_event_id.'.';
                } elseif ($htmlRoster !== null && ! isset($htmlRoster[$player])) {
                    $issues[] = 'Player '.$player.' disagrees with the NHL event roster at event '.$event->nhl_event_id.'.';
                } else {
                    $unknown[] = 'Event '.$event->nhl_event_id.' has an ambiguous shift-boundary participant '.$player.'.';
                }
            }
        }
        foreach ($raw as $player => $playerShifts) {
            $expectedSeconds = $this->seconds($playerShifts->map(fn ($shift): array => [(int) $shift->shift_start_seconds, (int) $shift->shift_end_seconds])->all());
            $derived = [];
            $strengthSeconds = 0;
            foreach ($spans as $key => $intervals) {
                if (str_starts_with($key, $player.':')) {
                    $derived = array_merge($derived, $intervals);
                    $strengthSeconds += $this->seconds($intervals);
                }
            }
            if ($strengthSeconds !== $this->seconds($derived)) {
                $issues[] = 'Player '.$player.' has overlapping strength exposure.';
            }
            if ($expectedSeconds > 0 && $derived === []) {
                $issues[] = 'Player '.$player.' has raw ice time but no unit exposure.';
                $complete = false;
            } elseif ($this->seconds($derived) !== $expectedSeconds) {
                $issues[] = 'Player '.$player.' unit exposure differs from the raw shift intervals.';
            }
        }
        if ($type === 'units') {
            return [$units->count() + $links->count(), $complete];
        }
        $rows = DB::table('nhl_player_game_strength_summaries')->where('nhl_game_id', $gameId)->get()->keyBy(fn ($row): string => $row->nhl_player_id.':'.$row->strength);
        $totals = [];
        foreach ($counts as $key => $values) {
            $key = substr($key, 0, strrpos($key, ':'));
            foreach ($values as $field => $value) {
                $totals[$key][$field] = ($totals[$key][$field] ?? 0) + $value;
            }
        }
        $playerKeys = array_unique([...array_keys($spans), ...array_keys($totals)]);
        foreach ($playerKeys as $key) {
            $intervals = $spans[$key] ?? [];
            $row = $rows[$key] ?? null;
            if ($row === null) {
                $issues[] = 'Player/strength '.$key.' has no on-ice summary.';
                $complete = false;
                continue;
            }
            $expected = ['toi' => $this->seconds($intervals), 'shifts' => count($playerShiftIds[$key] ?? []),
                ...array_fill_keys(array_keys($this->eventCounts((object) [], true, 0, $normalizer)), 0), ...($totals[$key] ?? [])];
            foreach ($expected as $field => $value) {
                if ((int) $row->{$field} !== (int) $value) {
                    $issues[] = 'Player/strength '.$key.': '.$field.' stored '.$row->{$field}.' versus reconstructed '.$value.'.';
                }
            }
            $ipp = ($expected['gf'] ?? 0) > 0 ? $expected['individual_pts'] / $expected['gf'] : 0;
            if (! $this->same($row->ipp, $ipp, 0.0001) || $ipp > 1) {
                $issues[] = 'Player/strength '.$key.' has incorrect stored IPP.';
            }
        }
        if ($rows->keys()->diff($playerKeys)->isNotEmpty()) {
            $issues[] = 'On-ice summaries contain player/strength rows without unit exposure.';
        }
        $unitRows = DB::table('nhl_unit_game_strength_summaries')->where('nhl_game_id', $gameId)->get()
            ->keyBy(fn ($row): string => $row->unit_id.':'.$row->strength);
        $expectedUnits = [];
        $unitTotals = $legacyTotals = [];
        foreach ($unitCounts as $key => $values) {
            [$unitId, $strength] = explode(':', $key);
            foreach ($values as $field => $value) {
                $unitTotals[$unitId.':'.$strength][$field] = ($unitTotals[$unitId.':'.$strength][$field] ?? 0) + $value;
                $legacyTotals[$unitId][$field] = ($legacyTotals[$unitId][$field] ?? 0) + $value;
            }
        }
        $zeroCounts = array_fill_keys(array_keys(array_diff_key($this->eventCounts((object) [], true, 0, $normalizer),
            array_flip(['individual_g', 'individual_a', 'individual_pts']))), 0);
        foreach ($units as $unit) {
            foreach ($unitSpans[$unit->id] ?? [] as [$from, $to, $strength]) {
                $key = $unit->unit_id.':'.$strength;
                $expectedUnits[$key] = ($expectedUnits[$key] ?? 0) + $to - $from;
            }
        }
        foreach (array_keys($unitTotals) as $key) {
            $expectedUnits[$key] ??= 0;
        }
        foreach ($expectedUnits as $key => $toi) {
            if (! isset($unitRows[$key])) {
                $issues[] = 'Unit/strength '.$key.' has no summary.';
                $complete = false;
            } elseif ((int) $unitRows[$key]->toi !== $toi) {
                $issues[] = 'Unit/strength '.$key.' has inconsistent ice time.';
            }
            if (isset($unitRows[$key])) {
                foreach (array_merge($zeroCounts, $unitTotals[$key] ?? [], ['shifts' => count($unitShiftIds[$key] ?? [])]) as $field => $value) {
                    if ((int) $unitRows[$key]->{$field} !== $value) {
                        $issues[] = 'Unit/strength '.$key.': '.$field.' differs from distinct event links.';
                    }
                }
            }
        }
        if ($unitRows->keys()->diff(array_keys($expectedUnits))->isNotEmpty()) {
            $issues[] = 'Unit strength summaries include obsolete rows without interval exposure.';
        }
        $legacy = DB::table('nhl_unit_game_summaries')->where('nhl_game_id', $gameId)->get()->keyBy('unit_id');
        $legacyUnits = $units->groupBy('unit_id');
        foreach ($eventUnitIds as $unitId) {
            if (! $legacyUnits->has($unitId)) {
                $legacyUnits[$unitId] = collect();
            }
        }
        foreach ($legacyUnits as $unitId => $intervals) {
            if (! isset($legacy[$unitId])) {
                $issues[] = 'Unit '.$unitId.' has no all-strength game summary.';
                $complete = false;
            } elseif ((int) $legacy[$unitId]->toi !== (int) $intervals->sum('seconds')) {
                $issues[] = 'Unit '.$unitId.' all-strength summary has inconsistent ice time.';
            }
            if (isset($legacy[$unitId])) {
                foreach (array_merge($zeroCounts, $legacyTotals[$unitId] ?? [], ['shifts' => $intervals->count()]) as $field => $value) {
                    if ((int) $legacy[$unitId]->{$field} !== $value) {
                        $issues[] = 'Unit '.$unitId.': '.$field.' all-strength summary differs from distinct event links.';
                    }
                }
            }
        }
        if ($legacy->keys()->diff($legacyUnits->keys())->isNotEmpty()) {
            $issues[] = 'All-strength unit summaries include obsolete rows without interval exposure.';
        }

        return [$rows->count() + $unitRows->count() + $legacy->count(), $complete];
    }

    /**
     * Use independent saved HTML evidence only while its source, event and identity mapping still match.
     *
     * @param array<int,int> $participantTeams
     * @param iterable<object> $rawShifts Same-game raw exposure for penalty-roster admission.
     * @return array<int,bool>|null
     */
    private function confirmedParticipantRoster(object $event, ?object $source, string $rosterFingerprint, array $participantTeams, object $game, iterable $rawShifts): ?array
    {
        return app(NhlEventRosterAttribution::class)->confirmed(
            $event, $source, $rosterFingerprint, $participantTeams, $game, $rawShifts
        );
    }

    /** Classify a goalie span using team manpower intervals, not the goalie's unit type. */
    private function strength(object $unit, int $second, Collection $units): string
    {
        if (in_array($unit->unit_type, ['PP', 'PK'], true)) {
            return $unit->unit_type;
        }
        if ($unit->unit_type === 'G') {
            foreach ($units as $other) {
                if ((int) $other->team_id === (int) $unit->team_id && in_array($other->unit_type, ['PP', 'PK'], true)
                    && $other->start_game_seconds <= $second && $other->end_game_seconds > $second) {
                    return $other->unit_type;
                }
            }
        }

        return 'EV';
    }

    /** Count a distinct event from one participant's team perspective. */
    private function eventCounts(object $event, bool $for, int $player, NhlPbpEventNormalizer $normalizer): array
    {
        $type = $event->type_desc_key ?? '';
        $goal = $type === 'goal';
        $sog = $normalizer->isShotOnGoal($event);
        $sat = $normalizer->isShotAttempt($event);
        $unblocked = $normalizer->isUnblockedShotAttempt($event);
        $g = $goal && $for && $player === (int) ($event->scoring_player_id ?? 0);
        $a = $goal && $for && ! $g && in_array($player, [(int) ($event->assist1_player_id ?? 0), (int) ($event->assist2_player_id ?? 0)], true);
        $zone = strtoupper((string) ($event->zone_code ?? ''));
        $faceoff = $type === 'faceoff';
        $hasDraw = isset($event->fo_winning_player_id);
        $penalty = $type === 'penalty';
        $pim = $penalty ? $normalizer->normalizedPenaltyMinutes($event) : 0;

        return ['gf' => (int) ($goal && $for), 'ga' => (int) ($goal && ! $for),
            'sf' => (int) ($sog && $for), 'sa' => (int) ($sog && ! $for), 'satf' => (int) ($sat && $for), 'sata' => (int) ($sat && ! $for),
            'ff' => (int) ($unblocked && $for), 'fa' => (int) ($unblocked && ! $for),
            'bf' => (int) ($type === 'blocked-shot' && ! $for), 'ba' => (int) ($type === 'blocked-shot' && $for),
            'hf' => (int) (isset($event->hitting_player_id) && $for), 'ha' => (int) (isset($event->hitting_player_id) && ! $for),
            'fow' => (int) ($hasDraw && $for), 'fol' => (int) ($hasDraw && ! $for), 'fot' => (int) $hasDraw,
            'ozs' => (int) ($faceoff && ((in_array($zone, ['O', 'OZ'], true) && $for) || (in_array($zone, ['D', 'DZ'], true) && ! $for))),
            'dzs' => (int) ($faceoff && ((in_array($zone, ['D', 'DZ'], true) && $for) || (in_array($zone, ['O', 'OZ'], true) && ! $for))),
            'nzs' => (int) ($faceoff && in_array($zone, ['N', 'NZ'], true)),
            'pim_f' => $for ? $pim : 0, 'pim_a' => $for ? 0 : $pim,
            'penalties_f' => (int) ($penalty && $for), 'penalties_a' => (int) ($penalty && ! $for),
            'individual_g' => (int) $g, 'individual_a' => (int) $a, 'individual_pts' => (int) ($g || $a)];
    }

    /** Union exposure so overlapping derived intervals cannot certify double-counted ice time. */
    private function seconds(array $intervals): int
    {
        usort($intervals, fn ($left, $right): int => $left[0] <=> $right[0]);
        $total = $end = 0;
        foreach ($intervals as [$from, $to]) {
            if ($to > max($from, $end)) {
                $total += $to - max($from, $end);
                $end = $to;
            }
        }

        return $total;
    }

    /** Compare nullable source values without treating an unknown value as zero. */
    private function same(mixed $actual, mixed $expected, float $tolerance = 0): bool
    {
        if ($actual === null || $expected === null) {
            return $actual === $expected;
        }

        return is_numeric($actual) && (is_numeric($expected) || is_bool($expected))
            ? abs((float) $actual - (float) $expected) <= $tolerance : (string) $actual === (string) $expected;
    }
}
