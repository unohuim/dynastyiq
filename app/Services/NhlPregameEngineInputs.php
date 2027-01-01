<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\NhlGamePredictionPreparing;
use App\Jobs\BuildNhlPreparedPredictionInputsJob;
use App\Jobs\QueueNhlPreparedPredictionInputsJob;
use App\Jobs\RunNhlGamePredictionJob;
use App\Models\NhlModelRun;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Pregame-owned finished inputs; operational predictions only hydrate their immutable saved parts. */
final class NhlPregameEngineInputs
{
    public const VERSION = 1;

    public const URGENT_QUEUE = 'pregame-urgent';

    /** All stages of a targeted context repair inherit its urgent queue without changing worker settings. */
    public static function queueForRun(int $runId): string
    {
        $options = DB::table('nhl_pregame_context_runs')->where('id', $runId)->value('options');

        return data_get(json_decode($options ?? '{}', true), 'urgent') ? self::URGENT_QUEUE : 'projections';
    }

    /** Send a coalesced dependency request, without collecting or calculating any pregame evidence. */
    public function requestUrgent(NhlModelRun $model, int $gameId, bool $boxscore = false, array $overrides = []): void
    {
        $key = 'nhl:urgent-pregame:'.$model->id.':'.$gameId.':'.hash('sha256', json_encode([$boxscore, $overrides], JSON_THROW_ON_ERROR));
        if (Cache::add($key, true, 15)) {
            try {
                QueueNhlPreparedPredictionInputsJob::dispatch((int) $model->id, $gameId, null, false, true, $boxscore, $overrides);
            } catch (\Throwable $error) {
                Cache::forget($key);
                throw $error;
            }
        }
    }

    /** Stable participant identity excludes evidence refresh clocks and display-name spelling changes. */
    public function lineupIdentity(array $record): string
    {
        $players = [];
        foreach ($record['players'] ?? [] as $id => $player) {
            $players[(int) $id] = [(int) $player['team'], $player['role'], $player['line_key'] ?? null];
        }
        ksort($players);
        $starters = array_map('intval', $record['starters'] ?? []);
        ksort($starters);
        $slots = [];
        foreach ($record['lineups'] ?? [] as $team => $lineup) {
            foreach ($lineup['players'] ?? [] as $player) {
                $slots[] = [(int) $team, (int) $player['nhl_player_id'], $player['lineup_role'] ?? null,
                    $player['line_key'] ?? null, $player['slot_index'] ?? null];
            }
        }
        sort($slots);

        return hash('sha256', json_encode([$players, $starters, $slots], JSON_THROW_ON_ERROR));
    }

    /** Read target-context publication identities, never aggregate historical statistics. */
    private function contextEvidence(NhlModelRun $model, object $game): array
    {
        $teams = DB::table('nhl_team_game_pregame_contexts')->where('model_run_id', $model->id)
            ->where('nhl_game_id', $game->nhl_game_id)->orderBy('id')->get(['id', 'run_id', 'source_cutoff_at', 'updated_at']);
        $players = DB::table('nhl_player_game_pregame_contexts')->where('model_run_id', $model->id)
            ->where('nhl_game_id', $game->nhl_game_id)->orderBy('nhl_player_id')->get(['id', 'run_id', 'nhl_player_id', 'source_cutoff_at', 'updated_at']);
        $teamRuns = $teams->pluck('run_id');
        $commits = DB::table('nhl_pregame_context_run_games')->where('nhl_game_id', $game->nhl_game_id)
            ->whereIn('run_id', $teamRuns->merge($players->pluck('run_id'))->unique())->orderBy('run_id')
            ->get(['run_id', 'state', 'comparisons_completed_at']);
        $stamps = [];
        foreach ($players as $player) {
            $runId = $player->run_id;
            unset($player->run_id);
            // Preserve unchanged parent-run identities; additions have their own comparison commit.
            $evidence = $teamRuns->contains($runId) ? $player
                : [$player, $commits->where('run_id', $runId)->values()];
            $stamps[(int) $player->nhl_player_id] = hash('sha256', json_encode($evidence, JSON_THROW_ON_ERROR));
        }
        $commits = $commits->whereIn('run_id', $teamRuns)->values();

        return ['team' => hash('sha256', json_encode([$teams, $commits], JSON_THROW_ON_ERROR)), 'players' => $stamps];
    }

    /** The full identity changes when a selected game's scalar inputs are repaired. */
    private function contextStamp(NhlModelRun $model, object $game): string
    {
        return hash('sha256', json_encode($this->contextEvidence($model, $game), JSON_THROW_ON_ERROR));
    }

    /** Worker admission creates a game-owned final-input task in existing durable preparation storage. */
    public function admit(NhlModelRun $model, object $game, int $populationId, bool $urgent = false, bool $boxscore = false,
        array $overrides = []): int
    {
        $population = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($populationId);
        $record = app(NhlCustomGamePredictionInputs::class)->anticipatedParticipants($game,
            $boxscore || in_array($game->game_state, ['OFF', 'FINAL'], true), $overrides);
        $lineup = $this->lineupIdentity($record);
        $stamp = $this->contextStamp($model, $game);
        $definition = app(NhlPreparedPredictionInputs::class)->definition($model);
        $scope = hash('sha256', json_encode([self::VERSION, $definition, $game->nhl_game_id, $populationId, $lineup], JSON_THROW_ON_ERROR));
        $source = hash('sha256', json_encode([$population->source_signature, $stamp], JSON_THROW_ON_ERROR));
        $id = DB::transaction(function () use ($model, $game, $population, $scope, $source, $record, $lineup, $stamp, $urgent, $definition, $boxscore, $overrides): int {
            DB::table(NhlPreparedPredictionStorage::BUILDS)->insertOrIgnore([
                'model_run_id' => $model->id, 'nhl_game_id' => $game->nhl_game_id, 'reference_id' => $population->id,
                'kind' => 'engine', 'scope_key' => $scope, 'definition_hash' => $definition,
                'source_signature' => $source, 'source_cutoff_at' => $population->source_cutoff_at,
                'season_id' => $game->season_id, 'status' => 'queued', 'phase' => 'engine_inputs',
                'metadata' => json_encode(['record' => $record, 'lineup_identity' => $lineup, 'context_stamp' => $stamp,
                    'urgent' => $urgent, 'boxscore' => $boxscore, 'overrides' => $overrides, 'context_evidence' => $this->contextEvidence($model, $game), 'engine_input_version' => self::VERSION], JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $build = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('scope_key', $scope)->where('source_signature', $source)
                ->lock(NhlPreparedPredictionStorage::buildLock())->first();
            if ($urgent) {
                $metadata = json_decode($build->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                $metadata['urgent'] = true;
                DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $build->id)->update([
                    'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR)]);
            }
            if (in_array($build->status, ['queued', 'running', 'waiting'], true)) {
                app(NhlPreparedPredictionInputs::class)->dispatchBuild((int) $build->id, $urgent);
            }
            DB::afterCommit(fn () => app(NhlPregameContextOrchestrator::class)->bindPreparedTiming((int) $build->id));

            return (int) $build->id;
        });

        return $id;
    }

    /** Read current ready input parts; missing evidence is delegated, never calculated here. */
    public function read(NhlModelRun $model, object $game, bool $boxscore = false, array $overrides = [], ?array $record = null, bool $notify = true): array
    {
        $storage = app(NhlPreparedPredictionStorage::class);
        if (! $storage->available()) {
            throw new DomainException('Install the prepared pregame-input migrations before predicting.');
        }
        $record ??= app(NhlCustomGamePredictionInputs::class)->anticipatedParticipants($game,
            $boxscore || in_array($game->game_state, ['OFF', 'FINAL'], true), $overrides);
        $at = CarbonImmutable::now('UTC');
        if ($game->start_time_utc !== null) {
            $at = $at->min(CarbonImmutable::parse($game->start_time_utc, 'UTC'));
        }
        $build = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('model_run_id', $model->id)
            ->where('nhl_game_id', $game->nhl_game_id)->where('kind', 'engine')->where('status', 'prepared')->where('stale', false)
            ->where('definition_hash', app(NhlPreparedPredictionInputs::class)->definition($model))
            ->where('metadata->engine_input_version', self::VERSION)->where('metadata->lineup_identity', $this->lineupIdentity($record))
            ->where('metadata->context_stamp', $this->contextStamp($model, $game))
            ->where('source_cutoff_at', '<=', $at->toDateTimeString())->orderByDesc('source_cutoff_at')->orderByDesc('id')->first();
        $population = $build === null ? null : DB::table(NhlPreparedPredictionStorage::BUILDS)->find($build->reference_id);
        $reference = $population === null ? null : DB::table(NhlPreparedPredictionStorage::BUILDS)->find($population->reference_id);
        if ($build === null || $population === null || $population->stale || $population->status !== 'prepared'
            || $reference === null || $reference->stale || $reference->status !== 'prepared'
            || app(NhlPreparedPredictionInputs::class)->sourcesPending($model, $population)) {
            $failed = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('model_run_id', $model->id)
                ->where('nhl_game_id', $game->nhl_game_id)->where('kind', 'engine')->where('stale', false)
                ->where('definition_hash', app(NhlPreparedPredictionInputs::class)->definition($model))
                ->where('metadata->lineup_identity', $this->lineupIdentity($record))
                ->where('metadata->context_stamp', $this->contextStamp($model, $game))
                ->orderByDesc('id')->first(['id', 'status', 'last_error']);
            if ($failed?->status === 'failed') {
                throw new DomainException('Pregame input build #'.$failed->id.' failed: '.$failed->last_error.'. Retry it in Pregame.');
            }
            if ($notify) {
                $this->requestUrgent($model, (int) $game->nhl_game_id, $boxscore, $overrides);
            }
            throw new NhlGamePredictionPreparing((int) $game->nhl_game_id, 'pregame', 15);
        }
        $template = $storage->get((int) $build->id, 'engine_template', 'game:'.$game->nhl_game_id);
        $input = $template['input'];
        $requests = [];
        foreach ($record['players'] as $id => $player) {
            $requests[$id] = ['build_id' => (int) $build->id, 'role' => 'engine_player', 'slot' => hash('sha256', 'player:'.$id)];
        }
        $players = $storage->many($requests);
        foreach (['away' => $game->away_team_id, 'home' => $game->home_team_id] as $venue => $team) {
            $input['teams'][$venue]['players'] = [];
            $input['teams'][$venue]['lineup'] = $record['lineups'][$team] ?? null;
            $input['teams'][$venue]['lineup_source'] = $record['lineup_sources'][$team] ?? 'historical_participants';
            foreach ($record['players'] as $id => $player) {
                if ((int) $player['team'] === (int) $team) {
                    $input['teams'][$venue]['players'][$id] = [...$players[$id], 'name' => $player['name'],
                        'line_key' => $player['line_key'] ?? null];
                }
            }
        }
        $game->prediction_cutoff_at = $input['source_cutoff_at'];
        $game->future_context_fallback = (bool) ($input['context_refresh_needed'] ?? false);

        return ['game' => $game, 'model' => $model, 'input' => $input, 'metadata' => $template['metadata'],
            'matchup' => $template['matchup'] ?? null, 'goalies' => $template['goalies'] ?? [],
            'source_fingerprint' => hash('sha256', $build->scope_key.':'.$build->source_signature)];
    }

    /** Read-only completion check for scheduler, status and publication wakeup races. */
    public function ready(NhlModelRun $model, object $game): bool
    {
        try {
            $this->read($model, $game, false, [], null, false);

            return true;
        } catch (NhlGamePredictionPreparing|DomainException) {
            return false;
        }
    }

    /** Reuse only committed, matching team snapshots for targeted scalar-player repair. */
    public function reusableTeams(NhlModelRun $model, object $game, ?string $cutoff = null): \Illuminate\Support\Collection
    {
        $rows = DB::table('nhl_team_game_pregame_contexts as c')->where('c.model_run_id', $model->id)
            ->where('c.nhl_game_id', $game->nhl_game_id)->where('c.context_version', NhlPregameContextBuilder::VERSION)
            ->whereIn('c.nhl_team_id', [$game->away_team_id, $game->home_team_id])
            ->when($cutoff !== null, fn ($q) => $q->where('c.source_cutoff_at', $cutoff))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('nhl_pregame_context_run_games as w')
                ->whereColumn('w.run_id', 'c.run_id')->whereColumn('w.nhl_game_id', 'c.nhl_game_id')
                ->where('w.state', 'complete')->whereNotNull('w.comparisons_completed_at'))->get('c.*');

        return $rows->count() === 2 && $rows->pluck('source_cutoff_at')->unique()->count() === 1 ? $rows : collect();
    }

    /** Pregame workers request only missing scalar participants, never a model-wide prediction repair. */
    public function requestScalar(NhlModelRun $model, object $game, array $record, bool $urgent): void
    {
        if (substr((string) $game->game_date, 0, 10) > now('America/Toronto')->toDateString()) {
            return;
        }
        $teams = $this->reusableTeams($model, $game);
        $coverage = ['ready' => false, 'teams_ready' => $teams->count() === 2, 'missing_players' => []];
        $cutoff = $teams->count() === 2 ? (string) $teams->first()->source_cutoff_at
            : CarbonImmutable::parse($game->start_time_utc, 'UTC')->min(CarbonImmutable::now('UTC'))->toDateTimeString();
        $players = DB::table('nhl_player_game_pregame_contexts as c')->where('c.model_run_id', $model->id)
            ->where('c.nhl_game_id', $game->nhl_game_id)->where('c.context_version', NhlPregameContextBuilder::VERSION)
            ->whereIn('c.team_context_id', $teams->pluck('id'))->where('c.source_cutoff_at', $cutoff)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('nhl_pregame_context_run_games as w')
                ->whereColumn('w.run_id', 'c.run_id')->whereColumn('w.nhl_game_id', 'c.nhl_game_id')
                ->where('w.state', 'complete')->whereNotNull('w.comparisons_completed_at'))
            ->tap(fn ($q) => app(NhlPregameContextBuilder::class)->wherePlayerShotMetricsPresent($q, 'c.id'))
            ->get(['c.nhl_player_id', 'c.nhl_team_id'])->mapWithKeys(fn ($row) => [$row->nhl_player_id.':'.$row->nhl_team_id => true]);
        $expected = $record['players'];
        foreach ($record['starters'] ?? [] as $team => $id) {
            if ($id) {
                $expected[$id] = ['team' => $team];
            }
        }
        foreach ($expected as $id => $player) {
            if (! $players->has($id.':'.$player['team'])) {
                $coverage['missing_players'][] = ['nhl_player_id' => (int) $id, 'nhl_team_id' => (int) $player['team']];
            }
        }
        if ($coverage['teams_ready'] && $coverage['missing_players'] === []) {
            return;
        }
        $evidence = ['kind' => 'prepared_sources_v1', 'cutoff_at' => $cutoff,
            'fingerprint' => hash('sha256', app(NhlPreparedPredictionInputs::class)->definition($model).$cutoff.$this->lineupIdentity($record)),
            'players' => $record['players'], 'starters' => $record['starters'], 'participants' => $record];
        app(NhlPregameContextOrchestrator::class)->queuePredictionContexts($model,
            [$game->nhl_game_id => $evidence], [$game->nhl_game_id => $record], [$game->nhl_game_id => $coverage], $urgent);
    }

    /** Advance one game's final assembly on a pregame worker, reusing unchanged player parts. */
    public function advance(int $id, ?int $generation = null): bool
    {
        return DB::transaction(function () use ($id, $generation): bool {
            $build = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->lock(NhlPreparedPredictionStorage::buildLock())->first();
            if ($generation !== null && ! app(NhlPreparedPredictionInputs::class)->deliveryCurrent($id, $generation)) {
                return true;
            }
            if ($build !== null && ! $build->stale && $build->status === 'prepared') {
                DB::afterCommit(fn () => app(NhlPregameContextOrchestrator::class)->recordPreparedTiming($id));

                return true;
            }
            if ($build === null || $build->stale || in_array($build->status, ['failed', 'paused', 'superseded'], true)) {
                return true;
            }
            $population = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($build->reference_id);
            if ($population === null || $population->stale) {
                DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update([
                    'status' => 'superseded', 'stale' => true, 'last_error' => 'The saved historical inputs changed.', 'updated_at' => now()]);

                return true;
            }
            $model = NhlModelRun::query()->findOrFail($build->model_run_id);
            if ($population->status === 'failed') {
                DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update([
                    'status' => 'failed', 'last_error' => $population->last_error ?: 'Historical input preparation failed.', 'updated_at' => now()]);
                DB::afterCommit(fn () => $this->wake((int) $build->nhl_game_id));

                return true;
            }
            if ($population->status !== 'prepared' || app(NhlPreparedPredictionInputs::class)->sourcesPending($model, $population)) {
                DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update([
                    'status' => 'waiting', 'phase' => $population->status === 'prepared' ? 'sources' : 'pregame',
                    'last_error' => 'Waiting for saved historical pregame inputs.', 'updated_at' => now()]);

                return true;
            }
            $metadata = json_decode($build->metadata, true, flags: JSON_THROW_ON_ERROR);
            $game = DB::table('nhl_games')->where('nhl_game_id', $build->nhl_game_id)->first();
            if ($this->contextStamp($model, $game) !== $metadata['context_stamp']) {
                DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update([
                    'status' => 'superseded', 'stale' => true, 'last_error' => 'Scalar pregame inputs changed; preparing their replacement.', 'updated_at' => now()]);
                QueueNhlPreparedPredictionInputsJob::dispatch((int) $model->id, (int) $game->nhl_game_id, null, false,
                    (bool) $metadata['urgent'], (bool) ($metadata['boxscore'] ?? false), $metadata['overrides'] ?? [])->afterCommit();

                return true;
            }
            $record = $metadata['record'];
            $storage = app(NhlPreparedPredictionStorage::class);
            $prior = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('model_run_id', $model->id)
                ->where('nhl_game_id', $game->nhl_game_id)->where('kind', 'engine')->where('reference_id', $population->id)
                ->where('status', 'prepared')->where('stale', false)
                ->where('metadata->context_evidence->team', $metadata['context_evidence']['team'])
                ->where('metadata->engine_input_version', self::VERSION)->orderByDesc('id')->first();
            $cached = [];
            $template = null;
            if ($prior !== null) {
                $template = $storage->get((int) $prior->id, 'engine_template', 'game:'.$game->nhl_game_id);
                $priorMetadata = json_decode($prior->metadata, true, flags: JSON_THROW_ON_ERROR);
                $priorRecord = $priorMetadata['record'];
                foreach ($record['players'] as $playerId => $player) {
                    $previous = $priorRecord['players'][$playerId] ?? null;
                    if ($previous !== null && (int) $previous['team'] === (int) $player['team'] && $previous['role'] === $player['role']
                        && ($priorMetadata['context_evidence']['players'][$playerId] ?? null) === ($metadata['context_evidence']['players'][$playerId] ?? null)) {
                        $cached[$playerId] = $storage->get((int) $prior->id, 'engine_player', 'player:'.$playerId);
                    }
                }
            }
            $missing = array_diff_key($record['players'], $cached);
            if ($missing !== [] || $template === null) {
                $selected = $record;
                $selected['players'] = $missing;
                $assembled = app(NhlPreparedPredictionInputs::class)->assemble($model, $game, false, [], false, $selected, true, (int) $population->id);
                foreach ($assembled['input']['teams'] as $side) {
                    $cached += $side['players'];
                }
                $template ??= ['input' => $assembled['input'], 'metadata' => $assembled['metadata']];
                $template['metadata'] = array_replace($template['metadata'], $assembled['metadata']);
            }
            $freshness = app(NhlCustomGamePredictionInputs::class)->preparedContextFreshness(
                (int) $model->id, $game, $record, (string) $population->source_cutoff_at);
            $template['input'] = array_replace($template['input'], array_intersect_key($freshness,
                array_flip(['context_source_date', 'context_refresh_needed'])));
            $template['metadata'] = array_replace($template['metadata'], array_intersect_key($freshness,
                array_flip(['context_mode', 'context_run_ids'])));
            $reference = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($population->reference_id);
            $ratings = $storage->get((int) $reference->id, 'goalies', 'ratings');
            foreach (['away' => $game->away_team_id, 'home' => $game->home_team_id] as $venue => $team) {
                $side = &$template['input']['teams'][$venue];
                $side['starting_goalie_id'] = $record['starters'][$team] ?? null;
                $template['goalies'][$venue] = app(NhlGoalieProjectionRefresh::class)->goalie($model,
                    $side['starting_goalie_id'], $game->{$venue.'_team_abbrev'}, $template['input']['retained_bucket_keys'], $ratings);
                $side['goalie_confidence_buckets'] = $this->goalieConfidence((int) $reference->id, (int) ($record['starters'][$team] ?? 0));
                $side['players'] = [];
                $side['pp_offense_l20'] = 0.0;
                $side['pp_offense_sources'] = [];
                foreach ($record['players'] as $playerId => $player) {
                    if ((int) $player['team'] !== (int) $team) {
                        continue;
                    }
                    $value = $cached[$playerId];
                    $side['pp_offense_l20'] += $value['pp_goals_per_game'];
                    $side['pp_offense_sources'][$playerId] = $value['pp_goals_source'];
                    unset($value['line_key']);
                    $storage->put($id, 'engine_player', 'player:'.$playerId, $value, (int) $playerId);
                }
                unset($side);
            }
            if (app(NhlPreparedPredictionInputs::class)->sourcesPending($model, $population)
                || $this->contextStamp($model, $game) !== $metadata['context_stamp']) {
                throw new DomainException('Pregame evidence changed during final input publication.');
            }
            $template['matchup'] = app(NhlPreparedPredictionInputs::class)->matchup((int) $population->id, $game);
            $template['input']['days_away'] = app(NhlGamePredictionPayload::class)->predictionDaysAway(
                (string) $game->game_date, null, (int) $game->nhl_game_id, (int) $model->id, $template['input']['source_cutoff_at']);
            $template['input']['prepared_population_id'] = (int) $population->id;
            $template['input']['prepared_reference_id'] = (int) $reference->id;
            $storage->put($id, 'engine_template', 'game:'.$game->nhl_game_id, $template);
            DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update([
                'status' => 'prepared', 'phase' => 'complete', 'cursor' => count($cached), 'total' => count($record['players']),
                'published_at' => now(), 'last_error' => null, 'updated_at' => now()]);
            DB::afterCommit(function () use ($game, $model, $id): void {
                app(NhlPregameContextOrchestrator::class)->recordPreparedTiming($id);
                $this->wake((int) $game->nhl_game_id);
                app(NhlPregameContextOrchestrator::class)->engineInputsPublished((int) $model->id, (int) $game->nhl_game_id);
            });

            return true;
        });
    }

    /** Read only frozen confidence parts for a selected starter; never rebuild goalie diagnostics. */
    private function goalieConfidence(int $referenceId, int $goalieId): ?array
    {
        if ($goalieId <= 0) {
            return null;
        }
        $reference = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($referenceId);
        foreach (json_decode($reference->checkpoint ?? '[]', true, flags: JSON_THROW_ON_ERROR) as $path) {
            if ($path[0] === 'preparedGoalieConfidence' && (int) ($path[1] ?? 0) === $goalieId) {
                return app(NhlPreparedPredictionStorage::class)->get($referenceId, 'checkpoint', json_encode($path, JSON_THROW_ON_ERROR));
            }
        }

        return [];
    }

    /** Publication resumes only waiting predictions for this game, preserving each request generation. */
    public function wake(int $gameId): void
    {
        DB::table('nhl_game_prediction_run_games')->where('nhl_game_id', $gameId)->where('status', 'queued')
            ->where('phase', 'pregame')->whereNull('claim_token')->orderBy('id')->get(['id', 'generation'])->each(function ($item): void {
                RunNhlGamePredictionJob::dispatch((int) $item->id, (int) $item->generation);
            });
    }
}
