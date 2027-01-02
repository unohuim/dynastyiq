<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\BuildNhlPlayerPregameTrendsJob;
use App\Jobs\QueueNhlPlayerPregameTrendsJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Throwable;

/** Optional model-independent player context; never participates in prediction readiness. */
class NhlPlayerPregameTrends
{
    public const TABLE = 'nhl_player_game_pregame_trends';
    public const VERSION = 'player_trends_v1';
    public const PRODUCER = 'player_trends';
    public const FINDINGS_VERSION = 'player_trend_findings_v1';
    public const STORY_VERSION = 'pregame_stories_v1';
    public const MILESTONE_VERSION = NhlPlayerPregameMilestones::VERSION;
    public const VERSIONS = [self::VERSION, self::STORY_VERSION, self::MILESTONE_VERSION];

    /** A rolling deployment can serve predictions before this extension is installed. */
    public function available(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /** Optional admission cannot fail or extend its caller's mandatory preparation. */
    public function notify(int $gameId, string $cutoff): void
    {
        DB::afterCommit(function () use ($gameId, $cutoff): void {
            try {
                if ($this->available()) {
                    QueueNhlPlayerPregameTrendsJob::dispatch($gameId, $cutoff);
                }
            } catch (Throwable $error) {
                report($error);
            }
        });
    }

    /** Resolve the requested version's authoritative subjects, preserving unchanged completed extension rows. */
    public function requestGame(int $gameId, string $cutoff, bool $repair = false, string $version = self::VERSION): array
    {
        if (! $this->available() || ! in_array($version, self::VERSIONS, true)) {
            return [];
        }
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->where('game_type', 2)->first();
        if ($game === null) {
            return [];
        }
        $at = CarbonImmutable::parse($cutoff, 'UTC')->min(CarbonImmutable::now('UTC'));
        if ($game->start_time_utc !== null) {
            $at = $at->min(CarbonImmutable::parse($game->start_time_utc, 'UTC'));
        }
        $record = app(NhlCustomGamePredictionInputs::class)->anticipatedParticipants($game, in_array($game->game_state, ['OFF', 'FINAL'], true));
        $players = in_array($version, [self::STORY_VERSION, self::MILESTONE_VERSION], true)
            ? app(NhlPregameStoryFacts::class)->participants($game, $record, $at)
            : array_filter($record['players'], fn ($p): bool => in_array($p['role'], ['F', 'D'], true));
        if ($version === self::MILESTONE_VERSION) {
            $players = array_filter($players, fn ($p): bool => in_array($p['role'], ['F', 'D', 'G'], true)
                && ! in_array($p['admission']['current']['lineup_role'] ?? '', ['scratch', 'not_selected'], true));
        }
        if ($players === []) {
            $this->admissionFailed($gameId, 'No authoritative skater roster is available for optional trends.');

            return [];
        }
        ksort($players);
        $cohort = hash('sha256', json_encode(array_map(fn ($p): array => [(int) $p['team'], $p['role']], $players), JSON_THROW_ON_ERROR));
        $ids = [];
        foreach ($players as $playerId => $player) {
            $ids[] = DB::transaction(function () use ($gameId, $at, $cohort, $players, $playerId, $player, $repair, $version): int {
                $identity = ['nhl_game_id' => $gameId, 'nhl_player_id' => (int) $playerId,
                    'source_cutoff_at' => $at, 'version' => $version];
                DB::table(self::TABLE)->insertOrIgnore([...$identity, 'team_id' => $player['team'], 'player_name' => $player['name'],
                    'cohort_hash' => $cohort, 'cohort_size' => count($players), 'admitted_at' => now('UTC'), 'queued_at' => now('UTC'),
                    'payload' => in_array($version, [self::STORY_VERSION, self::MILESTONE_VERSION], true) ? json_encode(['admission' => $player['admission']], JSON_THROW_ON_ERROR) : null,
                    'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
                $row = DB::table(self::TABLE)->where($identity)->lockForUpdate()->first();
                $saved = json_decode($row->payload ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                $sourcesChanged = $version !== self::MILESTONE_VERSION && in_array($row->status, ['complete', 'partial'], true) && isset($saved['source_identity'], $saved['source_game_ids'])
                    && $saved['source_identity'] !== $this->sourceIdentity($saved['source_game_ids']);
                $admissionChanged = in_array($version, [self::STORY_VERSION, self::MILESTONE_VERSION], true) && (($saved['admission']['signature'] ?? null) !== $player['admission']['signature']
                    || ($saved['admission']['team_owner'] ?? null) !== $player['admission']['team_owner']
                    || ($saved['admission']['displaced_player_ids'] ?? []) !== ($player['admission']['displaced_player_ids'] ?? []));
                $supportChanged = $version === self::STORY_VERSION && isset($saved['support_identity'])
                    && $saved['support_identity'] !== app(NhlPregameStoryFacts::class)->supportIdentity($row);
                $milestonesChanged = $version === self::MILESTONE_VERSION && isset($saved['support_identity'])
                    && $saved['support_identity'] !== app(NhlPlayerPregameMilestones::class)->supportIdentity($row);
                $restart = $milestonesChanged || $admissionChanged || $supportChanged || (int) $row->team_id !== (int) $player['team'] || $sourcesChanged
                    || ($repair && in_array($row->status, ['partial', 'failed'], true));
                $values = ['cohort_hash' => $cohort, 'cohort_size' => count($players), 'admitted_at' => now('UTC'), 'player_name' => $player['name']];
                if ($admissionChanged) {
                    $previous = ($saved['admission']['signature'] ?? null) === $player['admission']['signature']
                        ? ($saved['admission']['previous'] ?? null) : ($saved['admission']['current'] ?? null);
                    $values['payload'] = json_encode([...$saved, 'admission' => [...$player['admission'], 'previous' => $previous]], JSON_THROW_ON_ERROR);
                }
                if ($restart) {
                    $values += ['team_id' => $player['team'], 'status' => 'queued', 'generation' => (int) $row->generation + 1,
                        'recoveries' => 0, 'queued_at' => now('UTC'), 'lease_token' => null, 'lease_expires_at' => null,
                        'dispatched_at' => null,
                        'started_at' => null, 'completed_at' => null, 'last_error' => null, 'updated_at' => now('UTC')];
                }
                DB::table(self::TABLE)->where('id', $row->id)->update($values);

                return (int) $row->id;
            });
        }
        if ($ids !== []) {
            $this->dispatchPending();
            $this->publishGameFor($ids[0]);
            Cache::forget('nhl:optional-player-trend-admission:'.$gameId);
        }

        return $ids;
    }

    /** Operational admission evidence is shared cache metadata, never statistical source data. */
    public function admissionFailed(int $gameId, string $error): void
    {
        try {
            Cache::put('nhl:optional-player-trend-admission:'.$gameId, mb_substr($error, 0, 500), 86400);
        } catch (Throwable $failure) {
            report($failure);
        }
    }

    /** Claim one generation briefly, then calculate without retaining any prediction or parent lock. */
    public function build(int $id, int $generation): void
    {
        if (! $this->available()) {
            return;
        }
        $token = (string) Str::uuid();
        $row = DB::transaction(function () use ($id, $generation, $token): ?object {
            $row = DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first();
            if ($row === null || ! in_array($row->version, self::VERSIONS, true) || (int) $row->generation !== $generation || $row->status !== 'queued') {
                return null;
            }
            DB::table(self::TABLE)->where('id', $id)->update(['status' => 'running', 'lease_token' => $token,
                'lease_expires_at' => now('UTC')->addSeconds(90), 'started_at' => now('UTC'),
                'worker_host' => gethostname() ?: 'unknown', 'worker_pid' => getmypid(), 'updated_at' => now('UTC')]);

            return $row;
        });
        if ($row === null) {
            return;
        }
        try {
            $payload = DB::transaction(function () use ($row): array {
                if (DB::getDriverName() === 'pgsql') {
                    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                }

                return match ($row->version) {
                    self::STORY_VERSION => app(NhlPregameStoryFacts::class)->calculate($row),
                    self::MILESTONE_VERSION => app(NhlPlayerPregameMilestones::class)->calculate($row),
                    default => $this->calculate($row),
                };
            });
            if (($row->version !== self::MILESTONE_VERSION && $this->sourceIdentity($payload['source_game_ids']) !== $payload['source_identity'])
                || ($row->version === self::MILESTONE_VERSION && $payload['support_identity'] !== app(NhlPlayerPregameMilestones::class)->supportIdentity($row))
                || ($row->version === self::STORY_VERSION && ($payload['support_identity'] ?? null) !== app(NhlPregameStoryFacts::class)->supportIdentity($row))) {
                throw new \DomainException('Trend sources changed before optional publication.');
            }
            if ($row->version === self::VERSION) {
                $payload['findings'] = $this->findings($payload);
                $payload['findings_version'] = self::FINDINGS_VERSION;
            }
            $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
            DB::table(self::TABLE)->where('id', $id)->where('generation', $generation)->where('lease_token', $token)
                ->where('lease_expires_at', '>', now('UTC'))->update(['status' => $payload['complete'] ? 'complete' : 'partial',
                    'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'source_hash' => $hash,
                    'completed_at' => now('UTC'), 'lease_token' => null, 'lease_expires_at' => null,
                    'last_error' => null, 'updated_at' => now('UTC')]);
        } catch (Throwable $error) {
            $this->failed($id, $generation, $error->getMessage());
            throw $error;
        }
    }

    /** Failure is confined to this optional generation; saved payloads remain available for inspection. */
    public function failed(int $id, int $generation, string $message): void
    {
        if ($this->available()) {
            DB::table(self::TABLE)->where('id', $id)->where('generation', $generation)->whereIn('status', ['queued', 'running'])
                ->update(['status' => 'failed', 'lease_token' => null, 'lease_expires_at' => null,
                    'last_error' => mb_substr($message, 0, 1000), 'updated_at' => now('UTC')]);
        }
    }

    /** Admit at most two optional calculations; never flood the prediction queue with a roster burst. */
    public function dispatchPending(): void
    {
        if (! $this->available()) {
            return;
        }
        Cache::lock('nhl:optional-player-trend-admission', 10)->get(function (): void {
            $active = DB::table(self::TABLE)->whereIn('version', self::VERSIONS)
                ->whereIn('status', ['queued', 'running'])->whereNotNull('dispatched_at')->count();
            $rows = DB::table(self::TABLE)->whereIn('version', self::VERSIONS)->where('status', 'queued')
                ->whereNull('dispatched_at')->orderBy('id')->limit(max(0, 2 - $active))->get(['id', 'generation']);
            foreach ($rows as $row) {
                if (DB::table(self::TABLE)->where('id', $row->id)->where('generation', $row->generation)
                    ->whereNull('dispatched_at')->where('status', 'queued')->update(['dispatched_at' => now('UTC'), 'queued_at' => now('UTC')])) {
                    try {
                        BuildNhlPlayerPregameTrendsJob::dispatch((int) $row->id, (int) $row->generation);
                    } catch (Throwable $error) {
                        DB::table(self::TABLE)->where('id', $row->id)->where('generation', $row->generation)
                            ->update(['dispatched_at' => null, 'last_error' => 'Optional dispatch failed; awaiting retry.']);
                        report($error);
                    }
                }
            }
        });
    }

    /** Fixed consumer comparison segments, independent of any SAT model's Train definition. */
    public function baseline(int $teamGame): array
    {
        return match (true) {
            $teamGame <= 21 => ['quarter' => 1, 'historical_weight' => 1.0, 'season_weight' => 0.0, 'season_through_gp' => 0],
            $teamGame <= 42 => ['quarter' => 2, 'historical_weight' => 0.5, 'season_weight' => 0.5, 'season_through_gp' => 21],
            $teamGame <= 63 => ['quarter' => 3, 'historical_weight' => 0.0, 'season_weight' => 1.0, 'season_through_gp' => 42],
            default => ['quarter' => 4, 'historical_weight' => 0.0, 'season_weight' => 1.0, 'season_through_gp' => 63],
        };
    }

    /** Build only this player's bounded strictly-prior facts; historical Pregame rows are not inputs. */
    public function calculate(object $row): array
    {
        extract($this->selection($row), EXTR_SKIP);
        $selected = $historical->merge($season)->merge(collect($windows)->flatten(1))->unique('nhl_game_id')->values();
        $sourceBefore = $this->sourceIdentity($selected->pluck('nhl_game_id')->all());
        $clocks = $this->teamClocks($selected->pluck('nhl_game_id')->all());
        $units = $this->deploymentUnits((int) $row->nhl_player_id, $selected->pluck('nhl_game_id')->all());
        $a = $this->measure($historical, $exposure, $attempts, $clocks);
        $b = $this->measure($season, $exposure, $attempts, $clocks);
        $issues = [];
        $proof = $this->sourceProof($selected, $issues);
        if (collect($sourceBefore)->contains(fn ($s): bool => $s['pending_token'] !== null)) {
            $proof = array_fill_keys(array_keys($proof), false);
            foreach ($sourceBefore as $source) {
                if ($source['pending_token'] !== null) {
                    $issues[] = ['game_id' => $source['nhl_game_id'], 'dataset' => null, 'reason' => 'awaiting_source_verification'];
                }
            }
        }
        $comparisons = $deployment = [];
        $historicalDeployment = $this->deployment($historical, $units);
        $seasonDeployment = $this->deployment($season, $units);
        foreach ($windows as $key => $window) {
            $recent = $this->measure($window, $exposure, $attempts, $clocks);
            foreach ($recent as $metric => $sample) {
                $base = $this->blend($a[$metric], $b[$metric], $definition);
                $comparisons[] = ['window' => $key, 'metric' => $metric,
                    'unit' => str_ends_with($metric, '_share_pct') ? 'percent' : (str_ends_with($metric, '_per_game') ? 'seconds_per_game' : (str_contains($metric, '_sog_') ? 'shots_on_goal_per_60' : 'shot_attempts_per_60')),
                    'recent' => $sample['value'], 'baseline' => $base,
                    'unavailable_reason' => $sample['missing_games'] > 0 ? 'missing_source_inputs'
                        : ($sample['games'] === 0 ? 'no_recent_appearance' : ($sample['value'] === null ? 'zero_strength_exposure'
                            : ($base === null ? 'baseline_component_unavailable' : null))),
                    'signed_change' => $sample['value'] !== null && $base !== null ? round($sample['value'] - $base, 6) : null,
                    'percentage_change' => $sample['value'] !== null && $base !== null && $base != 0
                        ? round(100 * ($sample['value'] - $base) / abs($base), 4) : null,
                    'percentage_point_change' => str_ends_with($metric, '_share_pct') && $sample['value'] !== null && $base !== null
                        ? round($sample['value'] - $base, 4) : null,
                    'sample' => $sample, 'historical_sample' => $a[$metric], 'season_sample' => $b[$metric]];
            }
            $deployment[$key] = $this->deployment($window, $units);
            $deployment[$key]['partner_changes'] = $this->partnerChanges($deployment[$key], $historicalDeployment, $seasonDeployment, $definition);
        }
        $sourceAfter = $this->sourceIdentity($selected->pluck('nhl_game_id')->all());
        if ($sourceAfter !== $sourceBefore) {
            throw new \DomainException('Trend source evidence changed during calculation; retry this optional record.');
        }
        $bad = collect($comparisons)->contains(fn ($c): bool => $c['sample']['missing_games'] > 0
            || ($definition['historical_weight'] > 0 && $c['historical_sample']['missing_games'] > 0)
            || ($definition['season_weight'] > 0 && $c['season_sample']['missing_games'] > 0));

        return ['version' => self::VERSION, 'player_id' => (int) $row->nhl_player_id, 'team_id' => $targetTeam,
            'team_game_number' => $prior->count() + 1, 'baseline' => [...$definition, 'historical_season_ids' => $seasons],
            'comparisons' => $comparisons, 'deployment' => ['recent' => $deployment,
                'historical' => $historicalDeployment, 'season' => $seasonDeployment],
            'source_game_ids' => $selected->pluck('nhl_game_id')->map('intval')->all(), 'source_identity' => $sourceBefore,
            'proof' => $proof, 'source_issues' => array_slice(array_values(array_unique($issues, SORT_REGULAR)), 0, 50),
            'complete' => ! $bad && ! in_array(false, $proof, true),
            'limits' => ['recent_periods' => 'team_games', 'appearances' => 'positive_toi',
                'deployment' => 'played_forward_lines_defense_pairs_and_special_teams_units', 'player_strength_ratings' => false]];
    }

    /** Shared quarter/window membership; no model owner or duplicate rolling selector. */
    public function selection(object $row): array
    {
        $game = DB::table('nhl_games')->where('nhl_game_id', $row->nhl_game_id)->first();
        $cutoff = CarbonImmutable::parse($row->source_cutoff_at, 'UTC');
        $targetTeam = (int) $row->team_id;
        $prior = DB::table('nhl_games')->where('season_id', $game->season_id)->where('game_type', 2)
            ->whereIn('game_state', ['OFF', 'FINAL'])->where('start_time_utc', '<', $cutoff)
            ->where(fn ($q) => $q->where('home_team_id', $targetTeam)->orWhere('away_team_id', $targetTeam))
            ->orderBy('start_time_utc')->orderBy('nhl_game_id')->get();
        $definition = $this->baseline($prior->count() + 1);
        $year = (int) substr($game->season_id, 0, 4);
        $seasons = array_map(fn ($y): string => (string) $y.($y + 1), range($year - 3, $year - 1));
        [$history, $exposure, $attempts] = app(NhlPregameContextBuilder::class)->playerTrendInputs(
            (int) $row->nhl_player_id,
            $cutoff,
            $definition['historical_weight'] > 0 ? $seasons[0] : (string) $game->season_id
        );
        $history = $history->reject(fn ($r): bool => (int) $r->nhl_game_id === (int) $row->nhl_game_id);
        $teams = $history->pluck('nhl_team_id')->push($targetTeam)->unique()->all();
        $calendar = DB::table('nhl_games')->where('game_type', 2)->whereIn('game_state', ['OFF', 'FINAL'])
            ->where('start_time_utc', '<', $cutoff)->where('season_id', '>=', $definition['historical_weight'] > 0 ? $seasons[0] : $game->season_id)
            ->where(fn ($q) => $q->whereIn('home_team_id', $teams)->orWhereIn('away_team_id', $teams))
            ->orderBy('start_time_utc')->orderBy('nhl_game_id')->get(['nhl_game_id', 'season_id', 'home_team_id', 'away_team_id']);
        $numbers = $counts = [];
        foreach ($calendar as $played) {
            foreach ([$played->home_team_id, $played->away_team_id] as $team) {
                $key = $played->season_id.':'.$team;
                $counts[$key] = ($counts[$key] ?? 0) + 1;
                $numbers[$played->nhl_game_id.':'.$team] = $counts[$key];
            }
        }
        $historical = $history->filter(fn ($r): bool => in_array((string) $r->season_id, $seasons, true));
        $season = $history->filter(fn ($r): bool => (string) $r->season_id === (string) $game->season_id
            && ($numbers[$r->nhl_game_id.':'.$r->nhl_team_id] ?? PHP_INT_MAX) <= $definition['season_through_gp']);
        $windows = [];
        foreach ([5, 10, 20] as $n) {
            $ids = $prior->take(-$n)->pluck('nhl_game_id')->all();
            $windows['last_'.$n] = $history->filter(fn ($r): bool => (int) $r->nhl_team_id === $targetTeam && in_array($r->nhl_game_id, $ids));
        }
        return compact('game', 'cutoff', 'targetTeam', 'prior', 'definition', 'seasons', 'history', 'exposure', 'attempts', 'historical', 'season', 'windows');
    }

    /** Pool individual numerators with the exact matching-strength exposure and appearance denominator. */
    public function measure(Collection $rows, Collection $exposure, Collection $attempts, array $clocks): array
    {
        $out = [];
        foreach (['EV', 'PP', 'PK'] as $lane) {
            $toi = $team = $sat = $sog = $missingTime = $missingShots = $missingClock = 0;
            foreach ($rows as $r) {
                $e = $exposure->get($r->nhl_game_id, collect());
                $seconds = (int) ($e->firstWhere('strength', $lane)->toi ?? 0);
                $facts = $attempts->get($r->nhl_game_id, collect());
                $count = $facts->firstWhere('strength', $lane);
                $missingTime += (int) ($e->isEmpty() || ($r->missing_summary ?? false));
                $invalid = ! ($r->has_shot_facts ?? false) || $facts->contains(fn ($f): bool => ! in_array($f->strength, ['EV', 'PP', 'PK'], true))
                    || ($seconds === 0 && (int) ($count->source_sat ?? 0) > 0) || $e->isEmpty();
                $missingShots += (int) $invalid;
                $clock = $clocks[$r->nhl_game_id.':'.$r->nhl_team_id] ?? null;
                $availableClock = $clock !== null && $seconds <= ($clock[$lane] ?? 0);
                $missingClock += (int) ! $availableClock;
                $toi += $seconds;
                $team += $availableClock ? ($clock[$lane] ?? 0) : 0;
                $sat += (int) ($count->sat ?? 0);
                $sog += (int) ($count->sog ?? 0);
            }
            $sample = ['games' => $rows->count(), 'toi_seconds' => $toi, 'team_seconds' => $team];
            foreach (['sat' => $sat, 'sog' => $sog] as $key => $value) {
                $out[$lane.'_'.$key.'_per_60'] = [...$sample, 'numerator' => $value, 'missing_games' => $missingShots,
                    'value' => $rows->isNotEmpty() && $missingShots === 0 && $toi > 0 ? round(3600 * $value / $toi, 6) : null];
            }
            if ($lane !== 'PK') {
                $out[$lane.'_toi_per_game'] = [...$sample, 'missing_games' => $missingTime,
                    'value' => $rows->isNotEmpty() && $missingTime === 0 ? round($toi / $rows->count(), 6) : null];
                $out[$lane.'_share_pct'] = [...$sample, 'missing_games' => max($missingTime, $missingClock),
                    'value' => $rows->isNotEmpty() && $missingTime === 0 && $missingClock === 0 && $team > 0 ? round(100 * $toi / $team, 6) : null];
            }
        }

        return $out;
    }

    /** Blend the two correctly pooled component rates; absent required components remain unavailable. */
    public function blend(array $history, array $season, array $definition): ?float
    {
        $value = 0.0;
        foreach ([[$definition['historical_weight'], $history], [$definition['season_weight'], $season]] as [$weight, $sample]) {
            if ($weight > 0 && $sample['value'] === null) {
                return null;
            }
            $value += $weight * ($sample['value'] ?? 0);
        }

        return round($value, 6);
    }

    /** Distinct team clock, unioning overlapping forward/defense units rather than summing player minutes. */
    private function teamClocks(array $ids): array
    {
        $out = [];
        if ($ids === []) {
            return $out;
        }
        $base = DB::table('nhl_unit_shifts as s')->join('nhl_units as u', 'u.id', '=', 's.unit_id')
            ->whereIn('s.nhl_game_id', $ids)->whereIn('u.unit_type', ['F', 'D', 'PP', 'PK'])
            ->whereColumn('s.end_game_seconds', '>', 's.start_game_seconds')
            ->selectRaw("s.nhl_game_id, s.team_id, CASE WHEN u.unit_type IN ('F','D') THEN 'EV' ELSE u.unit_type END as lane, s.start_game_seconds as a, s.end_game_seconds as b");
        $partition = 'PARTITION BY nhl_game_id, team_id, lane ORDER BY a, b';
        $ordered = DB::query()->fromSub($base, 'intervals')->select('*')
            ->selectRaw('MAX(b) OVER ('.$partition.' ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING) as previous_end');
        $islands = DB::query()->fromSub($ordered, 'ordered')->select('*')
            ->selectRaw('SUM(CASE WHEN previous_end IS NULL OR a > previous_end THEN 1 ELSE 0 END) OVER ('.$partition.' ROWS UNBOUNDED PRECEDING) as island');
        $merged = DB::query()->fromSub($islands, 'grouped')->groupBy('nhl_game_id', 'team_id', 'lane', 'island')
            ->selectRaw('nhl_game_id, team_id, lane, MIN(a) as a, MAX(b) as b');
        foreach (DB::query()->fromSub($merged, 'merged')->groupBy('nhl_game_id', 'team_id', 'lane')
            ->selectRaw('nhl_game_id, team_id, lane, SUM(b - a) as seconds')->get() as $r) {
            $out[$r->nhl_game_id.':'.$r->team_id][$r->lane] = (int) $r->seconds;
        }

        return $out;
    }

    /** Actual native forward lines/defense pairs/PP units, never an inferred all-five ranking. */
    private function deploymentUnits(int $playerId, array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }
        $rows = DB::table('nhl_unit_game_strength_summaries as s')->join('nhl_units as u', 'u.id', '=', 's.unit_id')
            ->whereIn('s.nhl_game_id', $ids)->where('s.toi', '>', 0)->whereIn('u.unit_type', ['F', 'D', 'PP', 'PK'])
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('nhl_unit_players as m')->join('players as p', 'p.id', '=', 'm.player_id')
                ->whereColumn('m.unit_id', 's.unit_id')->where('p.nhl_id', $playerId))
            ->get(['s.nhl_game_id', 's.team_id', 's.strength', 's.toi', 's.unit_id', 'u.unit_type']);
        $members = DB::table('nhl_unit_players as m')->join('players as p', 'p.id', '=', 'm.player_id')
            ->whereIn('m.unit_id', $rows->pluck('unit_id')->unique())->where('p.nhl_id', '<>', $playerId)
            ->orderBy('p.nhl_id')->get(['m.unit_id', 'p.nhl_id', 'p.full_name'])->groupBy('unit_id');
        foreach ($rows as $r) {
            $r->members = $members->get($r->unit_id, collect())->map(fn ($p): array => ['player_id' => (int) $p->nhl_id, 'name' => $p->full_name])->all();
        }

        return $rows;
    }

    /** Report measured native-group partners and their shared time; do not label them stronger or weaker. */
    private function deployment(Collection $appearances, Collection $units): array
    {
        $identities = $appearances->map(fn ($r): string => $r->nhl_game_id.':'.$r->nhl_team_id)->flip();
        $partners = $combinations = [];
        foreach ($units as $u) {
            if (! $identities->has($u->nhl_game_id.':'.$u->team_id)
                || ($u->strength === 'EV' ? ! in_array($u->unit_type, ['F', 'D'], true) : $u->unit_type !== $u->strength)) {
                continue;
            }
            foreach ($u->members as $member) {
                $key = $u->strength.':'.$member['player_id'];
                $partners[$key] ??= [...$member, 'strength' => $u->strength, 'shared_seconds' => 0];
                $partners[$key]['shared_seconds'] += (int) $u->toi;
            }
            $key = $u->strength.':'.implode(',', array_column($u->members, 'player_id'));
            $combinations[$key] ??= ['strength' => $u->strength, 'group_type' => $u->unit_type,
                'other_members' => $u->members, 'shared_seconds' => 0];
            $combinations[$key]['shared_seconds'] += (int) $u->toi;
        }
        return ['partners' => collect($partners)->sort(fn ($a, $b): int => $b['shared_seconds'] <=> $a['shared_seconds'] ?: $a['player_id'] <=> $b['player_id'])
            ->groupBy('strength')->map(fn ($rows): array => $rows->take(3)->values()->all())->all(),
            'most_used_groups' => collect($combinations)->sortByDesc('shared_seconds')->groupBy('strength')
                ->map(fn ($rows): array => $rows->take(1)->values()->all())->all()];
    }

    /** Describe changes among the leading observed partners, not player quality or an inferred promotion. */
    private function partnerChanges(array $recent, array $history, array $season, array $definition): array
    {
        $out = [];
        foreach (['EV', 'PP', 'PK'] as $strength) {
            $current = collect($recent['partners'][$strength] ?? []);
            $reference = collect();
            $available = $current->isNotEmpty();
            foreach ([[$definition['historical_weight'], $history], [$definition['season_weight'], $season]] as [$weight, $period]) {
                if ($weight > 0) {
                    $partners = collect($period['partners'][$strength] ?? []);
                    $available = $available && $partners->isNotEmpty();
                    $reference = $reference->merge($partners)->unique('player_id');
                }
            }
            $out[$strength] = ['available' => $available,
                'new_leading_partners' => $available ? $current->whereNotIn('player_id', $reference->pluck('player_id'))->values()->all() : [],
                'previous_leading_partners' => $available ? $reference->whereNotIn('player_id', $current->pluck('player_id'))->values()->all() : []];
        }

        return $out;
    }

    /** Existing saved Tier 2 proof, read once per season; no checker or source repair is invoked. */
    private function sourceProof(Collection $rows, array &$issues): array
    {
        $proof = ['usage' => true, 'shots' => true, 'deployment' => true];
        $owner = app(NhlTierTwoFactHealth::class);
        $freshness = [];
        foreach (['game_summaries' => 'nhl_game_summaries', 'shot_facts' => 'nhl_shot_attempts_facts',
            'on_ice' => 'nhl_player_game_strength_summaries', 'units' => 'nhl_unit_shifts'] as $type => $table) {
            $freshness[$type] = DB::table($table)->whereIn('nhl_game_id', $rows->pluck('nhl_game_id')->all())
                ->groupBy('nhl_game_id')->selectRaw('nhl_game_id, MAX(updated_at) as newest')->pluck('newest', 'nhl_game_id')->all();
        }
        $unitTotals = DB::table('nhl_unit_game_strength_summaries')->whereIn('nhl_game_id', $rows->pluck('nhl_game_id')->all())
            ->groupBy('nhl_game_id')->selectRaw('nhl_game_id, MAX(updated_at) as newest')->pluck('newest', 'nhl_game_id');
        foreach ($unitTotals as $id => $at) {
            if ($at !== null && (! isset($freshness['units'][$id]) || CarbonImmutable::parse($at, 'UTC')->gt(CarbonImmutable::parse($freshness['units'][$id], 'UTC')))) {
                $freshness['units'][$id] = $at;
            }
        }
        foreach ($rows->groupBy('season_id') as $season => $games) {
            $saved = $owner->cache()->get($owner->key((string) $season, 2), []);
            foreach ($games as $game) {
                foreach (['usage' => ['game_summaries', 'on_ice', 'units'], 'shots' => ['shot_facts', 'game_summaries', 'on_ice'], 'deployment' => ['units']] as $family => $types) {
                    foreach ($types as $type) {
                        $finding = $saved['rows'][$game->nhl_game_id][$type] ?? [];
                        $valid = ($finding['coverage'] ?? null) === 'complete'
                            && ($finding['quality'] ?? null) === 'pass' && isset($finding['checked_at'])
                            && isset($freshness[$type][$game->nhl_game_id])
                            && CarbonImmutable::parse($finding['checked_at'])->gte(CarbonImmutable::parse($freshness[$type][$game->nhl_game_id], 'UTC'));
                        $proof[$family] = $proof[$family] && $valid;
                        if (! $valid && count($issues) < 100) {
                            $issues[] = ['game_id' => (int) $game->nhl_game_id, 'dataset' => $type,
                                'reason' => $finding === [] ? 'source_checks_unavailable' : (($finding['quality'] ?? '') === 'fail'
                                    ? 'source_quality_failed' : 'source_checks_incomplete_or_stale')];
                        }
                    }
                }
            }
        }
        return $proof;
    }

    /** Observe canonical source publication identities, including outstanding verification tokens. */
    public function sourceIdentity(array $ids): array
    {
        if ($ids === [] || ! Schema::hasTable('nhl_prepared_prediction_sources')) {
            return [];
        }
        return DB::table('nhl_prepared_prediction_sources')->whereIn('nhl_game_id', $ids)->orderBy('nhl_game_id')
            ->get(['nhl_game_id', 'revision', 'pending_token'])->map(fn ($r): array => (array) $r)->all();
    }

    /** Publish only saved descriptive evidence; conflicts retry this job without recalculating completed rows. */
    public function publishGameFor(int $id): void
    {
        if (! $this->available()) {
            return;
        }
        $subject = DB::table(self::TABLE)->find($id);
        if ($subject === null) {
            return;
        }
        if ($subject->version === self::MILESTONE_VERSION) {
            app(NhlPlayerPregameMilestones::class)->publish((int) $subject->nhl_game_id);

            return;
        }
        if ($subject->version === self::STORY_VERSION) {
            app(NhlPregameStoryFacts::class)->publish((int) $subject->nhl_game_id);

            return;
        }
        $latest = DB::table(self::TABLE)->where('nhl_game_id', $subject->nhl_game_id)->where('version', self::VERSION)
            ->orderByDesc('source_cutoff_at')->orderByDesc('admitted_at')->orderByDesc('id')->first();
        $registryAvailable = app(NhlResearchFacts::class)->available();
        $scope = $registryAvailable ? DB::table('nhl_research_fact_scopes')->where('nhl_game_id', $subject->nhl_game_id)->where('producer', self::PRODUCER)->first() : null;
        if ($scope?->data_cutoff_at !== null && CarbonImmutable::parse($scope->data_cutoff_at)->gt(CarbonImmutable::parse($latest->source_cutoff_at))) {
            return;
        }
        $rows = DB::table(self::TABLE)->where('nhl_game_id', $latest->nhl_game_id)->where('version', self::VERSION)
            ->where('source_cutoff_at', $latest->source_cutoff_at)->where('cohort_hash', $latest->cohort_hash)->orderBy('nhl_player_id')->limit(101)->get();
        if ($rows->count() > 100) {
            throw new \DomainException('Optional player-trend cohort exceeds its bounded publication size.');
        }
        $facts = $sources = [];
        $complete = $rows->isNotEmpty() && $rows->count() === (int) $latest->cohort_size
            && $rows->every(fn ($r): bool => $r->status === 'complete');
        foreach ($rows as $r) {
            $payload = $this->saveFindings($r);
            if ($payload === null) {
                $complete = false;
                continue;
            }
            $complete = $complete && ($payload['complete'] ?? false) === true
                && count(array_filter($payload['proof'] ?? [], fn ($value): bool => $value === true)) === 3;
            if (! in_array($r->status, ['complete', 'partial'], true)) {
                continue;
            }
            $sources[] = $r->source_hash;
            foreach (['usage', 'shots', 'deployment'] as $family) {
                if (! ($payload['proof'][$family] ?? false)) {
                    continue;
                }
                $data = ['player_name' => $r->player_name, 'team_id' => (int) $r->team_id, 'team_game_number' => $payload['team_game_number'],
                    'baseline' => $payload['baseline'], 'limits' => $payload['limits'],
                    'findings_version' => self::FINDINGS_VERSION, 'findings' => $payload['findings'][$family]];
                $data += $family === 'deployment' ? ['deployment' => $payload['deployment']]
                    : ['comparisons' => array_values(array_filter($payload['comparisons'], fn ($c): bool => $family === 'shots'
                        ? str_ends_with($c['metric'], '_per_60') : ! str_ends_with($c['metric'], '_per_60')))];
                $facts[] = ['fact_key' => 'player:'.$r->nhl_player_id.':'.$family, 'kind' => 'player_'.$family.'_trend',
                    'subject_type' => 'player', 'nhl_subject_id' => (int) $r->nhl_player_id, 'state' => 'confirmed', 'data' => $data];
            }
        }
        if (! $registryAvailable) {
            $this->notifyPublicPregame((int) $latest->nhl_game_id);

            return;
        }
        $publication = app(NhlResearchFacts::class)->publish((int) $latest->nhl_game_id, self::PRODUCER, (int) ($scope->generation ?? 0), [
            'status' => $complete ? 'complete' : 'partial', 'source_version' => hash('sha256', json_encode($sources, JSON_THROW_ON_ERROR)),
            'rule_version' => self::VERSION.':'.self::FINDINGS_VERSION, 'data_cutoff_at' => CarbonImmutable::parse($latest->source_cutoff_at)->toIso8601String(), 'facts' => $facts]);
        $this->notifyPublicPregame((int) $latest->nhl_game_id);
        if (! $publication['replayed']) {
            DB::afterCommit(fn () => app(NhlDashboardTrendCards::class)->request());
        }
    }

    /** Refresh only public saved presentation; this never rebuilds game expectations or predictions. */
    public function notifyPublicPregame(int $gameId): void
    {
        try {
            $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first(['game_state', 'start_time_utc']);
            if ($game !== null && in_array($game->game_state, ['FUT', 'PRE'], true) && $game->start_time_utc !== null
                && CarbonImmutable::parse($game->start_time_utc, 'UTC')->isFuture()) {
                DB::afterCommit(fn () => app(NhlPublicGamePage::class)->requestPlayerContext($gameId, invalidate: true));
            }
        } catch (Throwable $error) {
            report($error);
        }
    }

    /** Describe saved evidence deterministically; no raw history, significance or predictive claims. */
    public function findings(array $payload): array
    {
        $out = ['usage' => [], 'shots' => [], 'deployment' => []];
        $names = ['EV_toi_per_game' => 'EV ice time per appearance', 'PP_toi_per_game' => 'PP ice time per appearance',
            'EV_share_pct' => 'EV ice-time share', 'PP_share_pct' => 'PP ice-time share',
            'EV_sat_per_60' => 'EV SAT/60', 'PP_sat_per_60' => 'PP SAT/60', 'PK_sat_per_60' => 'PK SAT/60',
            'EV_sog_per_60' => 'EV SOG/60', 'PP_sog_per_60' => 'PP SOG/60', 'PK_sog_per_60' => 'PK SOG/60'];
        $definition = $payload['baseline'] ?? [];
        foreach (array_slice($payload['comparisons'] ?? [], 0, 30) as $value) {
            $metric = $value['metric'] ?? '';
            $window = $value['window'] ?? '';
            $family = str_ends_with($metric, '_per_60') ? 'shots' : 'usage';
            if (($payload['proof'][$family] ?? false) !== true || ! isset($names[$metric])
                || ! in_array($window, ['last_5', 'last_10', 'last_20'], true)
                || ! is_numeric($value['recent'] ?? null) || ! is_numeric($value['baseline'] ?? null)
                || ! is_finite((float) $value['recent']) || ! is_finite((float) $value['baseline'])
                || (float) $value['recent'] < 0 || (float) $value['baseline'] < 0
                || ! $this->confirmedSample($value['sample'] ?? [])) {
                continue;
            }
            foreach (['historical' => 'historical_weight', 'season' => 'season_weight'] as $part => $weight) {
                if (! array_key_exists($weight, $definition) || ($definition[$weight] > 0 && ! $this->confirmedSample($value[$part.'_sample'] ?? []))) {
                    continue 2;
                }
            }
            $recent = (float) $value['recent'];
            $base = (float) $value['baseline'];
            $delta = round($recent - $base, 6);
            $direction = $delta > 0 ? 'increased' : ($delta < 0 ? 'decreased' : 'unchanged');
            $unit = str_ends_with($metric, '_share_pct') ? '%' : (str_ends_with($metric, '_per_game') ? 's' : '');
            $format = fn (float $number): string => $this->formatFindingNumber($number);
            $change = $unit === '%' ? ($delta >= 0 ? '+' : '').$format($delta).' percentage points'
                : ($base > 0 ? ($delta >= 0 ? '+' : '').$format(100 * $delta / $base).'%' : 'relative change unavailable');
            $text = $names[$metric].' '.$direction.' from '.$format($base).$unit.' to '.$format($recent).$unit.' ('.$change.').';
            $out[$family][] = ['key' => $window.':'.$metric, 'direction' => $direction,
                'text' => $text, 'evidence' => ['window' => $window, 'metric' => $metric]];
        }
        if (($payload['proof']['deployment'] ?? false) !== true) {
            return $out;
        }
        foreach (['last_5', 'last_10', 'last_20'] as $window) {
            $recent = $payload['deployment']['recent'][$window] ?? [];
            foreach (['EV', 'PP', 'PK'] as $strength) {
                $change = $recent['partner_changes'][$strength] ?? [];
                $added = count($change['new_leading_partners'] ?? []);
                $removed = count($change['previous_leading_partners'] ?? []);
                if (($change['available'] ?? false) === true && $added + $removed > 0) {
                    $out['deployment'][] = ['key' => $window.':'.$strength.':leading_partners', 'direction' => 'changed',
                        'text' => $strength.' leading partners changed ('.$added.' new, '.$removed.' no longer leading).',
                        'evidence' => ['window' => $window, 'strength' => $strength, 'field' => 'partner_changes']];
                }
                $current = $recent['most_used_groups'][$strength][0] ?? null;
                $references = [];
                $available = $current !== null;
                foreach (['historical' => 'historical_weight', 'season' => 'season_weight'] as $part => $weight) {
                    if (! array_key_exists($weight, $definition)) {
                        $available = false;
                    } elseif ($definition[$weight] > 0) {
                        $group = $payload['deployment'][$part]['most_used_groups'][$strength][0] ?? null;
                        $available = $available && $group !== null;
                        if ($group !== null) {
                            $references[] = $this->groupIdentity($group);
                        }
                    }
                }
                if ($available && $references !== [] && ! in_array($this->groupIdentity($current), $references, true)) {
                    $out['deployment'][] = ['key' => $window.':'.$strength.':most_used_group', 'direction' => 'changed',
                        'text' => 'Most-used '.$strength.' '.($strength === 'EV' ? 'line or pair' : 'unit').' differs from baseline groups.',
                        'evidence' => ['window' => $window, 'strength' => $strength, 'field' => 'most_used_groups']];
                }
            }
        }

        return $out;
    }

    /** Preserve small measured changes without rounding their displayed sign to zero. */
    private function formatFindingNumber(float $number): string
    {
        $precision = $number != 0 && abs($number) < 0.01 ? 6 : 2;

        return rtrim(rtrim(number_format($number, $precision, '.', ''), '0'), '.');
    }

    /** Require an actual appearance sample with no missing inputs, rather than certify a bare rate. */
    private function confirmedSample(array $sample): bool
    {
        return isset($sample['games'], $sample['missing_games']) && (int) $sample['games'] > 0 && (int) $sample['missing_games'] === 0;
    }

    /** Group order is presentation; canonical membership and native type determine a changed unit. */
    private function groupIdentity(array $group): string
    {
        $ids = array_map('intval', array_column($group['other_members'] ?? [], 'player_id'));
        sort($ids);

        return ($group['group_type'] ?? '').':'.implode(',', $ids);
    }

    /** Upgrade descriptions in background using saved values only; fence a concurrent replacement. */
    private function saveFindings(object $row): ?array
    {
        $payload = json_decode($row->payload ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        if (! in_array($row->status, ['complete', 'partial'], true) || ($payload['findings_version'] ?? null) === self::FINDINGS_VERSION) {
            return $payload;
        }
        $payload['findings'] = $this->findings($payload);
        $payload['findings_version'] = self::FINDINGS_VERSION;
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        $hash = hash('sha256', $encoded);
        $saved = DB::table(self::TABLE)->where('id', $row->id)->where('generation', $row->generation)
            ->where('status', $row->status)->where('source_hash', $row->source_hash)
            ->update(['payload' => $encoded, 'source_hash' => $hash, 'updated_at' => now('UTC')]);
        if (! $saved) {
            return null;
        }
        $row->source_hash = $hash;

        return $payload;
    }

    /** Read current target cohorts without raw-source scans, writes or admission. */
    public function inspect(int $gameId, string $version = self::VERSION): array
    {
        if (! $this->available()) {
            return ['available' => false, 'game_id' => $gameId, 'players' => [], 'reason' => 'Trend storage is not installed.'];
        }
        $latest = DB::table(self::TABLE)->where('nhl_game_id', $gameId)->where('version', $version)
            ->orderByDesc('source_cutoff_at')->orderByDesc('admitted_at')->orderByDesc('id')->first();
        $rows = $latest === null ? collect() : DB::table(self::TABLE)->where('nhl_game_id', $gameId)->where('version', $version)
            ->where('source_cutoff_at', $latest->source_cutoff_at)->where('cohort_hash', $latest->cohort_hash)->orderBy('nhl_player_id')->limit(100)->get();
        $result = ['available' => true, 'game_id' => $gameId, 'version' => $version, 'cutoff' => $latest?->source_cutoff_at,
            'expected_players' => (int) ($latest?->cohort_size ?? 0),
            'players' => $rows->map(fn ($r): array => ['id' => (int) $r->id, 'player_id' => (int) $r->nhl_player_id,
                'name' => $r->player_name, 'team_id' => (int) $r->team_id, 'status' => $r->status,
                'generation' => (int) $r->generation, 'payload' => json_decode($r->payload ?? '{}', true),
                'error' => $r->last_error, 'worker' => $r->status === 'running' && $r->lease_expires_at !== null
                    && CarbonImmutable::parse($r->lease_expires_at)->isFuture() ? ['host' => $r->worker_host, 'pid' => $r->worker_pid, 'started_at' => $r->started_at] : null])->all()];
        if ($version === self::VERSION) {
            $result['stories'] = $this->inspect($gameId, self::STORY_VERSION);
            $result['milestones'] = $this->inspect($gameId, self::MILESTONE_VERSION);
        }

        return $result;
    }

    /** Upcoming coverage is separate from mandatory Tier 3 percentages and engine timing. */
    public function summary(string $version = self::VERSION): array
    {
        if (! $this->available()) {
            return ['available' => false, 'games' => [], 'reason' => 'Install the optional player-trend migration.'];
        }
        $games = DB::table('nhl_games')->where('game_type', 2)->whereBetween('game_date', [now('America/Toronto')->toDateString(), now('America/Toronto')->addDays(7)->toDateString()])
            ->orderBy('game_date')->orderBy('nhl_game_id')->limit(100)->get(['nhl_game_id', 'game_date', 'away_team_abbrev', 'home_team_abbrev']);
        $latest = DB::table(self::TABLE)->where('version', $version)->whereIn('nhl_game_id', $games->pluck('nhl_game_id'))
            ->select(['nhl_game_id', 'source_cutoff_at', 'cohort_hash', 'cohort_size'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY nhl_game_id ORDER BY source_cutoff_at DESC, admitted_at DESC, id DESC) as preference');
        $heads = DB::query()->fromSub($latest, 'latest')->where('preference', 1);
        $metadata = DB::table(self::TABLE.' as t')->joinSub($heads, 'h', fn ($join) => $join
            ->on('t.nhl_game_id', '=', 'h.nhl_game_id')->on('t.source_cutoff_at', '=', 'h.source_cutoff_at')->on('t.cohort_hash', '=', 'h.cohort_hash'))
            ->where('t.version', $version)->get(['t.id', 't.generation', 't.nhl_game_id', 't.source_cutoff_at', 't.status', 'h.cohort_size', 't.worker_host', 't.worker_pid', 't.started_at', 't.lease_expires_at'])
            ->groupBy('nhl_game_id');
        $rows = [];
        $errors = Cache::many($games->map(fn ($g): string => 'nhl:optional-player-trend-admission:'.$g->nhl_game_id)->all());
        foreach ($games as $game) {
            $players = $metadata->get($game->nhl_game_id, collect());
            $workers = $players->filter(fn ($r): bool => $r->status === 'running' && $r->lease_expires_at !== null
                && CarbonImmutable::parse($r->lease_expires_at)->isFuture())->map(fn ($r): array => [
                    'id' => (int) $r->id, 'generation' => (int) $r->generation,
                    'host' => $r->worker_host, 'pid' => $r->worker_pid, 'started_at' => $r->started_at])->values()->all();
            $rows[] = ['game_id' => (int) $game->nhl_game_id, 'date' => $game->game_date,
                'matchup' => $game->away_team_abbrev.' @ '.$game->home_team_abbrev, 'players' => (int) ($players->first()?->cohort_size ?? 0),
                'complete' => $players->where('status', 'complete')->count(), 'partial' => $players->where('status', 'partial')->count(),
                'failed' => $players->where('status', 'failed')->count(), 'queued' => $players->where('status', 'queued')->count()
                    + max(0, (int) ($players->first()?->cohort_size ?? 0) - $players->count()),
                'workers' => $workers, 'cutoff' => $players->first()?->source_cutoff_at];
            $rows[array_key_last($rows)]['error'] = $errors['nhl:optional-player-trend-admission:'.$game->nhl_game_id] ?? null;
        }
        $result = ['available' => true, 'version' => $version, 'games' => $rows,
            'research_available' => app(NhlResearchFacts::class)->available()];
        if ($version === self::VERSION) {
            $stories = collect($this->summary(self::STORY_VERSION)['games'])->keyBy('game_id');
            $milestones = collect($this->summary(self::MILESTONE_VERSION)['games'])->keyBy('game_id');
            foreach ($result['games'] as &$game) {
                $game['stories'] = $stories->get($game['game_id']);
                $game['milestones'] = $milestones->get($game['game_id']);
            }
        }

        return $result;
    }

    /** Recover a bounded number of abandoned optional deliveries without touching mandatory work. */
    public function recover(): void
    {
        if (! $this->available()) {
            return;
        }
        $rows = DB::table(self::TABLE)->whereIn('version', self::VERSIONS)->where(fn ($q) => $q
            ->where(fn ($p) => $p->where('status', 'queued')->whereNotNull('dispatched_at')->where('queued_at', '<', now('UTC')->subMinutes(3)))
            ->orWhere(fn ($p) => $p->where('status', 'running')->where('lease_expires_at', '<', now('UTC'))))
            ->orderBy('id')->limit(25)->get();
        foreach ($rows as $row) {
            if ($row->status === 'queued' && $this->hasPendingDelivery((int) $row->id, (int) $row->generation)) {
                continue;
            }
            DB::table(self::TABLE)->where('id', $row->id)->where('generation', $row->generation)->where('status', $row->status)
                ->update(['status' => $row->recoveries >= 3 ? 'failed' : 'queued', 'recoveries' => (int) $row->recoveries + 1,
                    'generation' => (int) $row->generation + 1, 'queued_at' => now('UTC'), 'dispatched_at' => null, 'lease_token' => null, 'lease_expires_at' => null,
                    'last_error' => 'Optional trend delivery stopped; committed prediction inputs are unaffected.', 'updated_at' => now('UTC')]);
        }
        $this->dispatchPending();
    }

    /** Queue backlog and unavailable delivery evidence never count as abandoned execution. */
    protected function hasPendingDelivery(int $id, int $generation): bool
    {
        if (config('queue.connections.'.config('queue.default').'.driver') !== 'redis') {
            return false;
        }
        try {
            $redis = Redis::connection(config('queue.connections.redis.connection', 'default'));
            $key = 'queues:projections';
            if ($redis->llen($key) > 1000 || $redis->zcard($key.':delayed') > 1000) {
                return true;
            }
            foreach ([$redis->lrange($key, 0, 999), $redis->zrange($key.':delayed', 0, 999)] as $rows) {
                foreach ($rows as $raw) {
                    $payload = json_decode($raw, true);
                    if (($payload['data']['commandName'] ?? null) !== BuildNhlPlayerPregameTrendsJob::class) {
                        continue;
                    }
                    $command = $payload['data']['command'] ?? '';
                    if (strlen($command) <= 262144 && preg_match('/s:2:"id";i:(\d+);/', $command, $identity)
                        && (int) $identity[1] === $id
                        && preg_match('/s:10:"generation";i:(\d+);/', $command, $attempt)
                        && (int) $attempt[1] === $generation) {
                        return true;
                    }
                }
            }

            return false;
        } catch (Throwable) {
            return true;
        }
    }

}
