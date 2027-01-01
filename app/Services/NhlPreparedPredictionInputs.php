<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\NhlPreparedSourcePending;
use App\Jobs\BuildNhlPreparedPredictionInputsJob;
use App\Models\NhlModelRun;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Worker-owned preparation and a read-only operational input boundary over durable components. */
final class NhlPreparedPredictionInputs
{
    public const VERSION = 2;

    private const INITIAL_REVISION = '00000000-0000-0000-0000-000000000000';

    private array $personalHistory = [];

    private array $allowanceHistory = [];

    private array $referenceFamilies = [];

    /** Dispatch the current delivery generation without clearing an older reservation or unique lock. */
    public function dispatchBuild(int $id, bool $urgent = false): void
    {
        $metadata = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->value('metadata');
        $generation = (int) data_get(json_decode($metadata ?? '{}', true), 'delivery.generation', 0);
        BuildNhlPreparedPredictionInputsJob::dispatch($id, $urgent, $generation)->afterCommit();
    }

    /** Establish durable delivery ownership before restoring any potentially large saved history. */
    public function beginDelivery(int $id, int $generation): bool
    {
        return DB::transaction(function () use ($id, $generation): bool {
            $build = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->lock(NhlPreparedPredictionStorage::buildLock())->first();
            if ($build === null || $build->stale || ! in_array($build->status, ['queued', 'running', 'waiting', 'prepared'], true)) {
                return false;
            }
            $metadata = json_decode($build->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            if ((int) data_get($metadata, 'delivery.generation', 0) !== $generation) {
                return false;
            }
            $metadata['delivery'] = array_replace($metadata['delivery'] ?? [], ['generation' => $generation,
                'state' => 'running', 'started_at' => now()->toIso8601String(),
                'deadline_at' => now()->addSeconds(180)->toIso8601String(),
                'phase' => $build->kind === 'engine' ? 'Assembling saved inputs' : 'Loading saved history']);
            DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update([
                'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR)]);

            return true;
        });
    }

    /** A replaced delivery can neither calculate another page nor publish a late failure. */
    public function deliveryCurrent(int $id, int $generation): bool
    {
        $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->first(['metadata', 'status', 'stale']);

        return $row !== null && ! $row->stale && ! in_array($row->status, ['paused', 'superseded'], true)
            && (int) data_get(json_decode($row->metadata ?? '{}', true), 'delivery.generation', 0) === $generation;
    }

    /** Finish only this generation's observation; keep all committed statistical components intact. */
    public function finishDelivery(int $id, int $generation, ?string $error = null): void
    {
        DB::transaction(function () use ($id, $generation, $error): void {
            $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->lock(NhlPreparedPredictionStorage::buildLock())->first();
            if ($row === null || $row->stale || in_array($row->status, ['paused', 'superseded'], true)) {
                return;
            }
            $metadata = json_decode($row->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            if ((int) data_get($metadata, 'delivery.generation', 0) !== $generation) {
                return;
            }
            $metadata['delivery'] = array_replace($metadata['delivery'] ?? [], [
                'state' => $error === null ? ($row->status === 'running' ? 'queued' : $row->status) : 'failed', 'deadline_at' => null,
                'finished_at' => now()->toIso8601String(), 'error' => $error]);
            DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update([
                'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR)]);
        });
    }

    /** Recover bounded expired deliveries independently of another prediction or admission request. */
    public function recoverAbandonedBuilds(?array $ids = null, bool $retryStopped = false): array
    {
        if ($retryStopped && ($ids === null || $ids === [])) {
            throw new \InvalidArgumentException('Retry stopped preparation only by explicitly selected build IDs.');
        }
        $candidates = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('stale', false)
            ->whereIn('status', $retryStopped ? ['queued', 'running', 'failed'] : ['queued', 'running'])->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->where(fn ($q) => $q->when($retryStopped, fn ($stopped) => $stopped->where('status', 'failed'))
                ->orWhere('metadata->delivery->deadline_at', '<=', now()->toIso8601String())
                ->orWhere(fn ($legacy) => $legacy->whereNull('metadata->delivery->deadline_at')
                    ->where('updated_at', '<=', now()->subMinutes(3))))
            ->orderByDesc('metadata->urgent')->orderBy('updated_at')->limit(25)->get();
        $recovered = [];
        foreach ($candidates as $candidate) {
            $generation = (int) data_get(json_decode($candidate->metadata ?? '{}', true), 'delivery.generation', 0);
            if ($this->hasPendingDelivery((int) $candidate->id, $generation)) {
                continue;
            }
            $job = new BuildNhlPreparedPredictionInputsJob((int) $candidate->id);
            $lock = Cache::lock($job->middleware()[0]->getLockKey($job), 180);
            if (! $lock->get()) {
                continue;
            }
            try {
                $result = DB::transaction(function () use ($candidate, $retryStopped): bool {
                    $build = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $candidate->id)
                        ->lock(DB::getDriverName() === 'pgsql' ? 'for no key update nowait' : true)->first();
                    if ($build === null || $build->stale || ! in_array($build->status, $retryStopped ? ['queued', 'running', 'failed'] : ['queued', 'running'], true)) {
                        return false;
                    }
                    $stopped = $build->status === 'failed';
                    if ($stopped && ! str_starts_with($build->last_error ?? '', 'Repeated delivery failure at the same checkpoint.')) {
                        return false;
                    }
                    $metadata = json_decode($build->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                    $deadline = data_get($metadata, 'delivery.deadline_at');
                    if (($deadline !== null && CarbonImmutable::parse($deadline)->isFuture())
                        || (! $stopped && $deadline === null && CarbonImmutable::parse($build->updated_at)->greaterThan(now()->subMinutes(3)))
                        || ($build->claim_token !== null && $build->lease_expires_at !== null && CarbonImmutable::parse($build->lease_expires_at)->isFuture())) {
                        return false;
                    }
                    $model = NhlModelRun::find($build->model_run_id);
                    if ($model === null || (! $this->buildEnabled($model) && ! ($metadata['urgent'] ?? false))
                        || $this->definition($model) !== $build->definition_hash) {
                        return false;
                    }
                    $checkpoint = hash('sha256', json_encode([$build->phase, $build->cursor, $build->checkpoint], JSON_THROW_ON_ERROR));
                    $count = ! $stopped && data_get($metadata, 'delivery.recovery_checkpoint') === $checkpoint
                        ? (int) data_get($metadata, 'delivery.recoveries', 0) + 1 : 1;
                    $generation = (int) data_get($metadata, 'delivery.generation', 0) + 1;
                    $reason = 'Delivery stopped during '.data_get($metadata, 'delivery.phase', $build->phase).'. Saved checkpoint retained.';
                    $metadata['delivery'] = array_replace($metadata['delivery'] ?? [], [
                        'generation' => $generation, 'state' => $count > 3 ? 'failed' : 'queued',
                        'deadline_at' => null, 'recoveries' => $count, 'recovery_checkpoint' => $checkpoint,
                        'recovered_at' => now()->toIso8601String(), 'recovery_reason' => $reason, 'error' => $reason]);
                    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $build->id)->update([
                        'status' => $count > 3 ? 'failed' : 'queued', 'claim_token' => null, 'lease_expires_at' => null,
                        'last_error' => $count > 3 ? 'Repeated delivery failure at the same checkpoint. '.$reason : $reason,
                        'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
                    if ($count > 3) {
                        return false;
                    }
                    $this->dispatchBuild((int) $build->id, (bool) ($metadata['urgent'] ?? false));

                    return true;
                });
                if ($result) {
                    $recovered[] = (int) $candidate->id;
                }
            } catch (\Illuminate\Database\QueryException $error) {
                if (! in_array($error->errorInfo[0] ?? $error->getCode(), ['55P03', '40P01', '40001'], true)) {
                    throw $error;
                }
            } finally {
                $lock->release();
            }
        }

        return $recovered;
    }

    /** Ready or deliberately delayed deliveries retain their place; unavailable queue proof fails closed. */
    private function hasPendingDelivery(int $id, int $generation): bool
    {
        if (config('queue.connections.'.config('queue.default').'.driver') !== 'redis') {
            return false;
        }
        try {
            $redis = \Illuminate\Support\Facades\Redis::connection(config('queue.connections.redis.connection', 'default'));
            foreach (['pregame-urgent', 'projections'] as $queue) {
                $key = 'queues:'.$queue;
                if ($redis->llen($key) > 1000 || $redis->zcard($key.':delayed') > 1000) {
                    return true;
                }
                foreach ([$redis->lrange($key, 0, 999), $redis->zrange($key.':delayed', 0, 999)] as $rows) {
                    foreach ($rows as $raw) {
                        $payload = json_decode($raw, true);
                        if (($payload['data']['commandName'] ?? null) !== BuildNhlPreparedPredictionInputsJob::class) {
                            continue;
                        }
                        $command = $payload['data']['command'] ?? '';
                        if (strlen($command) <= 262144 && preg_match('/s:7:"buildId";i:(\d+);/', $command, $build)
                            && (int) $build[1] === $id) {
                            preg_match('/s:10:"generation";i:(\d+);/', $command, $attempt);
                            if ((int) ($attempt[1] ?? 0) === $generation) {
                                return true;
                            }
                        }
                    }
                }
            }

            return false;
        } catch (\Throwable) {
            return true;
        }
    }

    /** Keep production on its existing reader until an explicit, separately verified model cutover. */
    public function enabled(NhlModelRun $model): bool
    {
        return data_get($model->run_config, 'prepared_prediction_inputs.mode', 'legacy') === 'prepared';
    }

    /** The daily production model is maintained by default; research preparation remains deliberate. */
    public function buildEnabled(NhlModelRun $model): bool
    {
        return (bool) data_get($model->run_config, 'prepared_prediction_inputs.build_enabled',
            mb_strtolower($model->name) === mb_strtolower((string) config('nhl-custom-prediction.default_model_name', 'sat_v2')));
    }

    /** Statistical identity excludes run progress, UI settings and temporary cache lifetimes. */
    public function definition(NhlModelRun $model): string
    {
        $train = array_map('strval', $model->train_season_ids ?? []);
        sort($train);
        $configuration = config('nhl-custom-prediction');
        unset($configuration['batch_games'], $configuration['fit_bucket_batch'], $configuration['preparation_seconds'],
            $configuration['history_batch_games'], $configuration['history_page_seconds']);

        return hash('sha256', json_encode([self::VERSION, $model->id, $model->model_version, $train,
            NhlCustomGamePredictionInputs::conversionProfileIdentity($model),
            array_intersect_key($model->metrics ?? [], array_flip(['profiles_completed_at',
                'rate_projections_started_at', 'rate_projections_completed_at', 'toi_projections_started_at', 'toi_projections_completed_at'])),
            data_get($model->metrics, 'profile_freshness.goalie_faced'), $configuration], JSON_THROW_ON_ERROR));
    }

    /** A profile/diagnostic revision must not refit unchanged Train defensive evidence. */
    private function fitSignature(NhlModelRun $model): string
    {
        $filter = app(NhlPregameContextBuilder::class)->evaluationBucketFilter((int) $model->id, array_map('strval', $model->train_season_ids));
        $sql = app(NhlSatModelEntityProfileBuilder::class)->modelBucketKeySql(
            new \App\Models\NhlExpectedGoalsModel(['feature_config' => $filter['feature_config']]), 'f');

        return hash('sha256', json_encode([$filter['keys'], $sql, config('nhl-custom-prediction.defense.prior_minutes'),
            config('nhl-custom-prediction.defense.fit_iterations'), config('nhl-custom-prediction.defense.fit_tolerance'),
            DB::table('nhl_games as game')->leftJoin(NhlPreparedPredictionStorage::SOURCES.' as source',
                'source.nhl_game_id', '=', 'game.nhl_game_id')->whereIn('game.season_id', $model->train_season_ids)
                ->where('game.game_type', 2)->whereIn('game.game_state', ['OFF', 'FINAL'])
                ->orderBy('game.nhl_game_id')->get(['game.nhl_game_id', 'source.fit_hash'])], JSON_THROW_ON_ERROR));
    }

    /** Hash compact source publications in a worker, never scan historical summaries during prediction. */
    private function sourceSignature(NhlModelRun $model, string $season, string $cutoff, bool $views = false, ?string $viewDate = null, ?array &$manifest = null, ?int $buildId = null): string
    {
        if ($buildId !== null) {
            $own = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($buildId);
            if ($own->kind === 'reference' && data_get(json_decode($own->metadata ?? '{}', true), 'history_snapshot')) {
                $saved = app(NhlPreparedPredictionStorage::class)->get($buildId, 'history_snapshot', 'sources');
                $manifest = array_map(fn ($s): string => $s['history'], $saved['sources']);

                return $saved['signature'];
            }
        }
        $rows = DB::table('nhl_games as game')->leftJoin(NhlPreparedPredictionStorage::SOURCES.' as source',
            'source.nhl_game_id', '=', 'game.nhl_game_id')
            ->when(! $views, fn ($query) => $query->where('game.game_type', 2)
                ->where('game.season_id', '>=', min($model->train_season_ids)))
            ->whereIn('game.game_state', ['OFF', 'FINAL'])
            ->where('game.season_id', '<=', $season)->where('game.start_time_utc', '<', $cutoff)
            ->orderBy('game.start_time_utc')->orderBy('game.nhl_game_id')
            ->get(['game.nhl_game_id', 'game.game_date', 'game.start_time_utc', 'game.home_team_id', 'game.away_team_id',
                'game.home_team_score', 'game.away_team_score', 'game.home_pp_opportunities', 'game.away_pp_opportunities',
                'game.home_pp_goals', 'game.away_pp_goals', 'source.revision']);
        if ($buildId !== null) {
            $snapshot = app(NhlPreparedPredictionHistory::class)->snapshot($buildId);
            $rows = $rows->map(function ($row) use ($snapshot): object {
                $source = $snapshot[$row->nhl_game_id] ?? null;
                if ($source !== null) {
                    foreach (array_keys((array) $row) as $field) {
                        $row->{$field} = $field === 'revision' ? $source['revision'] : $source['game']->{$field};
                    }
                }

                return $row;
            });
        }
        $rows = $rows->map(function ($row): object {
                $row->revision = $row->revision === self::INITIAL_REVISION ? null : $row->revision;

                return $row;
            });

        if ($views) {
            $rows->each(function ($row) use ($viewDate): void {
                $row->matchup_member = $viewDate !== null && substr((string) $row->game_date, 0, 10) < $viewDate;
            });
        }

        if ($manifest !== null) {
            $manifest = $rows->mapWithKeys(fn ($row): array => [(int) $row->nhl_game_id => hash('sha256', json_encode($row, JSON_THROW_ON_ERROR))])->all();
        }

        return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    /** Capture current publication identity for an explicitly approved retained-history recovery. */
    public function currentSourceSignature(int $buildId): string
    {
        $build = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($buildId);

        return $this->sourceSignature(NhlModelRun::findOrFail($build->model_run_id), $build->season_id, $build->source_cutoff_at);
    }

    /** Admit one shared reference and one statistical population; this is never called by a GET. */
    public function request(NhlModelRun $model, object $game, ?string $cutoff = null, bool $urgent = false): ?int
    {
        $storage = app(NhlPreparedPredictionStorage::class);
        if (! $storage->available() || (! $this->buildEnabled($model) && ! $urgent)) {
            return null;
        }
        if ($model->status !== 'complete' || $model->train_season_ids === [] || $model->train_season_ids === null
            || max($model->train_season_ids) >= (string) $game->season_id) {
            return null;
        }
        $asOf = CarbonImmutable::now('UTC');
        $at = $cutoff === null ? $asOf : CarbonImmutable::parse($cutoff, 'UTC')->min($asOf);
        if ($game->start_time_utc !== null) {
            $at = $at->min(CarbonImmutable::parse($game->start_time_utc, 'UTC'));
        }
        $definition = $this->definition($model);
        $train = array_map('strval', $model->train_season_ids);
        $referenceCutoff = CarbonImmutable::parse(substr(max($train), 4, 4).'-09-01 00:00:00', 'UTC')->min($at)->toDateTimeString();
        $reference = $this->admit($model, 'reference', $definition, max($train), $referenceCutoff, null, null, $urgent);
        $population = $this->admit($model, 'pregame', $definition, (string) $game->season_id,
            $at->toDateTimeString(), $reference, (int) $game->nhl_game_id, $urgent);
        if (! DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $population)->where('role', 'game_manifest')
            ->where('entity_id', $game->nhl_game_id)->exists()) {
            $storage->put($population, 'game_manifest', 'game:'.$game->nhl_game_id,
                ['contract_version' => NhlPreparedPredictionContract::VERSION, 'game_id' => (int) $game->nhl_game_id,
                    'definition_hash' => $definition, 'reference_id' => $reference], (int) $game->nhl_game_id);
        }
        $published = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($population);
        if ($published->status === 'prepared' && ! $published->stale) {
            $this->verifyManifests($population, json_decode($published->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR));
        }

        DB::afterCommit(function () use ($reference, $population, $game): void {
            // An existing urgent consumer keeps its priority even when a routine worker readmits it.
            app(NhlPregameDependencies::class)->requestPreparedSources($reference, (int) $game->nhl_game_id);
            app(NhlPregameDependencies::class)->requestPreparedSources($population, (int) $game->nhl_game_id);
        });

        return $population;
    }

    /** Coalesce work by statistical source identity; no slate-wide lock serializes unrelated games. */
    private function admit(NhlModelRun $model, string $kind, string $definition, string $season, string $cutoff, ?int $reference, ?int $game, bool $urgent = false): int
    {
        $target = $game === null ? null : DB::table('nhl_games')->where('nhl_game_id', $game)->first(['game_type', 'game_date']);
        $source = $this->sourceSignature($model, $season, $cutoff, $kind === 'pregame', $target?->game_date);
        $scope = hash('sha256', json_encode([$kind, $definition, $season, $reference, $target?->game_type ?? 2, $cutoff], JSON_THROW_ON_ERROR));
        $id = DB::transaction(function () use ($model, $kind, $definition, $season, $cutoff, $reference, $game, $source, $scope): int {
            if (DB::getDriverName() === 'pgsql') {
                DB::select('SELECT pg_advisory_xact_lock(?, ?)', [hexdec(substr($scope, 0, 7)), hexdec(substr($scope, 7, 7))]);
            }
            $draft = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('scope_key', $scope)->where('stale', false)
                ->whereIn('status', ['queued', 'running', 'waiting', 'paused'])->orderBy('id')->lock(NhlPreparedPredictionStorage::buildLock())->first();
            if ($draft !== null && ($draft->status === 'paused'
                || data_get(json_decode($draft->metadata ?? '{}', true), 'allow_historical_refresh', false))) {
                return (int) $draft->id;
            }
            $frozen = $this->finishedFrozenScope($scope, $kind);
            if ($frozen !== null) {
                return (int) $frozen->id;
            }
            if ($draft !== null) {
                return (int) $draft->id;
            }
            DB::table(NhlPreparedPredictionStorage::BUILDS)->insertOrIgnore(['model_run_id' => $model->id,
                'kind' => $kind, 'scope_key' => $scope, 'definition_hash' => $definition, 'source_signature' => $source,
                'source_cutoff_at' => $cutoff, 'season_id' => $season, 'reference_id' => $reference,
                'nhl_game_id' => $game, 'status' => 'queued', 'phase' => 'queued', 'created_at' => now(), 'updated_at' => now()]);
            $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('scope_key', $scope)->where('source_signature', $source)->first();

            return (int) $row->id;
        });
        $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
        if ($urgent) {
            DB::transaction(function () use ($id): void {
                $current = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->lock(NhlPreparedPredictionStorage::buildLock())->first();
                $metadata = json_decode($current->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                $metadata['urgent'] = true;
                DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update(['metadata' => json_encode($metadata, JSON_THROW_ON_ERROR)]);
            });
        }
        if (in_array($row->status, ['queued', 'running', 'waiting'], true)) {
            $this->recoverAbandonedAdmission($row, $urgent);
            $this->dispatchBuild($id, $urgent);
        }

        return $id;
    }

    /** Reuse only the exact published model/reference/cutoff scope, never an explicit correction pass. */
    private function finishedFrozenScope(string $scope, string $kind): ?object
    {
        if (! in_array($kind, ['reference', 'pregame'], true)) {
            return null;
        }
        $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('scope_key', $scope)->where('kind', $kind)
            ->where('stale', false)->where('status', 'prepared')->where('phase', 'complete')
            ->whereNotNull('checkpoint')->whereNotNull('metadata->history_snapshot')
            ->where(fn ($q) => $q->whereNull('metadata->allow_historical_refresh')->orWhere('metadata->allow_historical_refresh', false))
            ->orderByDesc('id')->first();
        if ($row !== null) {
            // A missing/corrupt retained manifest is an error, never permission to start over.
            app(NhlPreparedPredictionStorage::class)->get((int) $row->id, 'history_snapshot', 'sources');
        }

        return $row;
    }

    /** Recover a redundant unstarted population through its normal execution fence, without replaying history. */
    public function reuseFinishedPopulation(int $id): ?int
    {
        $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
        if ($row === null) {
            return null;
        }
        $job = new BuildNhlPreparedPredictionInputsJob($id, (bool) data_get(json_decode($row->metadata ?? '{}', true), 'urgent'));
        $lock = Cache::lock($job->middleware()[0]->getLockKey($job), 180);
        if (! $lock->get()) {
            return null;
        }
        try {
            return DB::transaction(function () use ($id): ?int {
                $build = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)
                    ->lock(NhlPreparedPredictionStorage::buildLock())->first();

                return $build === null ? null : $this->reuseUnstartedPopulation($build);
            }, 3);
        } finally {
            $lock->release();
        }
    }

    /** Retire only empty duplicate work and readmit its waiting consumers with their original cutoff and options. */
    private function reuseUnstartedPopulation(object $build): ?int
    {
        $metadata = json_decode($build->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        if ($build->kind !== 'pregame' || $build->stale || $build->status !== 'queued' || $build->phase !== 'queued'
            || $build->checkpoint !== null || (int) $build->cursor !== 0 || $build->claim_token !== null
            || ($metadata['allow_historical_refresh'] ?? false)) {
            return null;
        }
        $frozen = $this->finishedFrozenScope($build->scope_key, 'pregame');
        if ($frozen === null || (int) $frozen->model_run_id !== (int) $build->model_run_id
            || $frozen->definition_hash !== $build->definition_hash || (int) $frozen->reference_id !== (int) $build->reference_id
            || $this->definition(NhlModelRun::findOrFail($build->model_run_id)) !== $build->definition_hash) {
            return null;
        }
        $children = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('reference_id', $build->id)
            ->where('stale', false)->orderBy('id')->lock(NhlPreparedPredictionStorage::buildLock())->get();
        if ($children->contains(fn ($child): bool => $child->kind !== 'engine'
            || ! in_array($child->status, ['queued', 'waiting'], true) || $child->claim_token !== null)) {
            return null;
        }
        foreach ($children as $child) {
            $options = json_decode($child->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $owner = app(NhlPregameEngineInputs::class);
            $game = DB::table('nhl_games')->where('nhl_game_id', $child->nhl_game_id)->firstOrFail();
            // Reassemble saved final inputs only. Do not request scalar context or historical preparation again.
            $replacement = $owner->admit(NhlModelRun::findOrFail($child->model_run_id), $game, (int) $frozen->id,
                (bool) ($options['urgent'] ?? false), (bool) ($options['boxscore'] ?? false), $options['overrides'] ?? []);
            if (DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $replacement)->value('status') === 'prepared') {
                DB::afterCommit(fn () => $owner->wake((int) $child->nhl_game_id));
            }
        }
        $ids = [$build->id, ...$children->pluck('id')->all()];
        foreach ($ids as $id) {
            $row = $id === $build->id ? $build : $children->firstWhere('id', $id);
            $state = json_decode($row->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $state['reused_population_id'] = (int) $frozen->id;
            DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update([
                'status' => 'superseded', 'stale' => true, 'metadata' => json_encode($state, JSON_THROW_ON_ERROR),
                'last_error' => 'Reusing finished historical inputs #'.$frozen->id.'. Saved data retained.', 'updated_at' => now()]);
        }

        return (int) $frozen->id;
    }

    /** Retain only a complete committed chronological prefix whose current publications still match. */
    private function retainHistoryResume(object $build, array $state, array $versions, array $paths): void
    {
        $history = $state['forecastWork']['history_sources'] ?? [];
        $boundary = $state['metadata']['prepared_history_cursor'] ?? null;
        if ($history === [] || $boundary === null || ! isset($versions[$boundary[1]])) {
            return;
        }
        foreach ($history as $id => $hash) {
            if (! isset($versions[$id]) || $versions[$id]['pending'] || $versions[$id]['history'] !== $hash) {
                return;
            }
        }
        $game = $versions[$boundary[1]]['game'];
        if ([(string) $game->start_time_utc, (int) $game->nhl_game_id] !== $boundary) {
            throw new DomainException('The saved history cursor disagrees with its source game.');
        }
        app(NhlPreparedPredictionStorage::class)->retainHistoryCheckpoint((int) $build->id, $paths, $game,
            $history, $state['forecastWork']['fit_sources'] ?? [], $build->definition_hash);
    }

    /**
     * Recover a silent stopped delivery only while owning its normal execution fence.
     * Keep the checkpoint and cursor; an old Redis reservation is never edited or cancelled.
     */
    private function recoverAbandonedAdmission(object $row, bool $urgent): void
    {
        if ($row->status !== 'running' || $row->stale || $row->claim_token !== null
            || $row->updated_at === null || CarbonImmutable::parse($row->updated_at)->greaterThan(now()->subMinutes(3))) {
            return;
        }
        $job = new BuildNhlPreparedPredictionInputsJob((int) $row->id, $urgent);
        $lock = Cache::lock($job->middleware()[0]->getLockKey($job), 180);
        if (! $lock->get()) {
            return;
        }
        try {
            DB::transaction(function () use ($row, $job): void {
                $current = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $row->id)->lock(NhlPreparedPredictionStorage::buildLock())->first();
                if ($current === null || $current->status !== 'running' || $current->stale || $current->claim_token !== null
                    || $current->updated_at === null || CarbonImmutable::parse($current->updated_at)->greaterThan(now()->subMinutes(3))) {
                    return;
                }
                DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $row->id)->update([
                    'status' => 'queued', 'updated_at' => now()]);
                app(\Illuminate\Bus\UniqueLock::class)->release($job);
            });
        } finally {
            $lock->release();
        }
    }

    /** Resume only an explicitly selected deadlock failure, preserving every committed field and part. */
    public function retryDeadlockedBuild(int $id): bool
    {
        $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
        if ($row === null) {
            return false;
        }
        $urgent = (bool) data_get(json_decode($row->metadata ?? '{}', true), 'urgent');
        $job = new BuildNhlPreparedPredictionInputsJob($id, $urgent);
        $lock = Cache::lock($job->middleware()[0]->getLockKey($job), 180);
        if (! $lock->get()) {
            return false;
        }
        try {
            return DB::transaction(function () use ($id, $job, $urgent): bool {
                $build = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)
                    ->lock(NhlPreparedPredictionStorage::buildLock())->first();
                if ($build === null || $build->stale || $build->status !== 'failed' || $build->claim_token !== null
                    || (! str_contains($build->last_error ?? '', 'SQLSTATE[40P01]') && ! str_contains($build->last_error ?? '', 'SQLSTATE[40001]'))) {
                    return false;
                }
                $model = NhlModelRun::find($build->model_run_id);
                if ($model === null || $this->definition($model) !== $build->definition_hash) {
                    return false;
                }
                // An already active replacement owns this scope; never launch parallel duplicate work.
                if (DB::table(NhlPreparedPredictionStorage::BUILDS)->where('scope_key', $build->scope_key)->where('id', '<>', $id)
                    ->where('stale', false)->whereIn('status', ['queued', 'running', 'waiting', 'prepared'])->exists()) {
                    return false;
                }
                if ($build->reference_id !== null) {
                    $parent = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($build->reference_id);
                    if ($parent === null || $parent->stale || $parent->status === 'failed') {
                        return false;
                    }
                }
                DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update([
                    'status' => 'queued', 'last_error' => null, 'lease_expires_at' => null, 'updated_at' => now()]);
                app(\Illuminate\Bus\UniqueLock::class)->release($job);
                $this->dispatchBuild($id, $urgent);

                return true;
            });
        } finally {
            $lock->release();
        }
    }

    /** Advance one bounded canonical calculation page under a build-local commit fence. */
    public function advance(int $id, ?int $generation = null): bool
    {
        try {
            return DB::transaction(function () use ($id, $generation): bool {
                $build = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->lock(NhlPreparedPredictionStorage::buildLock())->first();
                if ($generation !== null && ! $this->deliveryCurrent($id, $generation)) {
                    return true;
                }
                if ($build !== null && $build->status === 'prepared' && ! $build->stale) {
                    return $this->advanceTestAdmission($build);
                }
                if ($build === null || ! in_array($build->status, ['queued', 'running'], true) || $build->stale) {
                    return true;
                }
                if ($this->reuseUnstartedPopulation($build) !== null) {
                    return true;
                }
                $model = NhlModelRun::query()->findOrFail($build->model_run_id);
                $viewDate = $build->nhl_game_id === null ? null : DB::table('nhl_games')->where('nhl_game_id', $build->nhl_game_id)->value('game_date');
                if (! $this->buildEnabled($model) && ! data_get(json_decode($build->metadata ?? '{}', true), 'urgent')) {
                    return true;
                }
                $this->inheritPreparedPrefix($build);
                $draft = in_array($build->kind, ['reference', 'pregame'], true);
                $pageManifest = [];
                $pageSource = $this->sourceSignature($model, $build->season_id, $build->source_cutoff_at, $build->kind === 'pregame', $viewDate, $pageManifest, $id);
                $pending = $draft ? [] : $this->pendingSources($model, $build);
                if ($pending !== []) {
                    $metadata = json_decode($build->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                    $metadata['waiting_source_game_ids'] = $pending;
                    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update([
                        'status' => 'waiting', 'phase' => 'sources', 'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
                        'last_error' => 'Waiting for verified source data: '.implode(', ', $pending).'. Checkpoint retained.',
                        'claim_token' => null, 'lease_expires_at' => null, 'updated_at' => now()]);

                    return true;
                }
                if ($this->definition($model) !== $build->definition_hash
                    || (! $draft && $pageSource !== $build->source_signature)) {
                    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)
                        ->update(['stale' => true, 'status' => 'superseded', 'claim_token' => null, 'lease_expires_at' => null,
                            'last_error' => 'Source evidence changed; replacement preparation retains the Test-season request.', 'updated_at' => now()]);

                    return true;
                }
                if ($build->kind === 'pregame' && $build->phase === 'matchup'
                    && data_get(json_decode($build->metadata ?? '{}', true), 'history_snapshot')
                    && ! data_get(json_decode($build->metadata ?? '{}', true), 'allow_historical_refresh', false)) {
                    $phase = app(NhlPreparedPredictionStorage::class)->get($id, 'checkpoint', json_encode(['forecastWork', 'phase'], JSON_THROW_ON_ERROR));
                    if ($phase === 'complete') {
                        return $this->advanceMatchupOnly($build, $model, $pageSource, $pageManifest, $generation);
                    }
                }
                $versions = $this->sourceVersions($id);
                if ($versions !== [] && count(array_filter($versions, fn ($row): bool => $row['pending'])) === count($versions)) {
                    $metadata = json_decode($build->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                    $metadata['waiting_source_game_ids'] = array_keys($versions);
                    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update([
                        'status' => 'waiting', 'phase' => 'sources', 'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
                        'last_error' => 'Waiting for verified source data: '.implode(', ', array_keys($versions)).'. Collected games retained.',
                        'claim_token' => null, 'lease_expires_at' => null, 'updated_at' => now()]);
                    DB::afterCommit(fn () => app(NhlPregameDependencies::class)->requestPreparedSources($id));

                    return true;
                }
                $storage = app(NhlPreparedPredictionStorage::class);
                $reader = app(NhlCustomGamePredictionInputs::class);
                $metadata = json_decode($build->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                unset($metadata['waiting_source_game_ids']);
                $paths = $build->checkpoint === null ? null : json_decode($build->checkpoint, true, flags: JSON_THROW_ON_ERROR);
                if ($paths !== null) {
                    $reader->restoreCheckpointState($storage->state($id, $paths, includeHistoricalAllowances: false));
                } else {
                    $seed = null;
                    if ($build->kind === 'reference') {
                        $metadata['fit_signature'] = $this->fitSignature($model);
                        $candidate = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('model_run_id', $model->id)
                            ->where('kind', 'reference')->where('id', '<>', $id)->whereNotNull('checkpoint')
                            ->where(fn ($fit) => $fit->where('status', 'prepared')->orWhere('metadata->fit_complete', true))
                            ->where('metadata->fit_signature', $metadata['fit_signature'])->orderByDesc('id')->first();
                        if ($candidate !== null) {
                            $reader->restoreCheckpointState($storage->state((int) $candidate->id,
                                json_decode($candidate->checkpoint, true, flags: JSON_THROW_ON_ERROR), includeHistoricalAllowances: false));
                            $reader->refreshDurableReference((int) $model->id, (string) ((int) $build->season_id + 10001));
                            $seed = $reader->checkpointState();
                            if ($candidate->source_signature !== $build->source_signature) {
                                $seed = $reader->fitOnlyCheckpointState();
                            }
                            $metadata['reused_fit_id'] = (int) $candidate->id;
                            $metadata['history_reference_ids'] = $candidate->source_signature === $build->source_signature
                                ? array_values(array_unique([(int) $candidate->id,
                                    ...data_get(json_decode($candidate->metadata ?? '{}', true), 'history_reference_ids', [])])) : [];
                        }
                    }
                    if ($build->reference_id !== null) {
                        $reference = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($build->reference_id);
                        if ($reference === null || $reference->status !== 'prepared' || $reference->stale) {
                            $terminal = $reference === null || $reference->stale || $reference->status === 'failed';
                            DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)
                                ->update(['status' => $terminal ? 'failed' : 'waiting', 'phase' => 'reference',
                                    'last_error' => $terminal ? 'The matching Train reference needs repair before this preparation can continue.' : null,
                                    'updated_at' => now()]);

                            return true;
                        }
                        // A previous committed population advances only newly completed games.
                        $previous = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('reference_id', $build->reference_id)
                            ->where('status', 'prepared')->where('stale', false)->where('source_cutoff_at', '<=', $build->source_cutoff_at)
                            ->where('id', '<>', $id)->orderByDesc('source_cutoff_at')->orderByDesc('id')->first() ?? $reference;
                        $seed = $storage->state((int) $previous->id, json_decode($previous->checkpoint, true, flags: JSON_THROW_ON_ERROR), includeHistoricalAllowances: false);
                    }
                    $reader->beginDurablePreparation($id, (int) $model->id,
                        $build->kind === 'reference' ? (string) ((int) $build->season_id + 10001) : $build->season_id,
                        $build->source_cutoff_at, $seed);
                    unset($seed);
                }
                $token = (string) Str::uuid();
                DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update([
                    'status' => 'running', 'claim_token' => $token, 'lease_expires_at' => now()->addMinutes(3), 'updated_at' => now()]);
                if ($build->kind === 'pregame' && $build->reference_id !== null) {
                    $current = $reader->checkpointState();
                    if (($current['forecastWork']['phase'] ?? null) === 'history') {
                        $shared = $this->sharedBoundary($build, $current);
                        if ($shared !== null) {
                            $reader->beginDurablePreparation($id, (int) $model->id, $build->season_id, $build->source_cutoff_at, $shared);
                        }
                        unset($shared);
                    }
                    unset($current);
                }
                if ($build->reference_id !== null) {
                    $reference = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($build->reference_id);
                    if ($reference === null || $reference->stale || $reference->status === 'failed') {
                        throw new DomainException('The matching Train reference needs repair before this preparation can continue.');
                    }
                    if ($reference->status !== 'prepared') {
                        DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update([
                            'status' => 'waiting', 'phase' => 'reference', 'updated_at' => now()]);

                        return true;
                    }
                }
                $seedLink = DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $id)->where('role', 'history_seed')->exists();
                if (! $seedLink) {
                    $base = $build->reference_id === null ? $reader->fitOnlyCheckpointState()
                        : ['base_build_id' => (int) $reference->id];
                    $storage->put($id, 'history_seed', 'base', $base);
                }
                $beforeReconciliation = $reader->checkpointState();
                if ($build->kind === 'reference' && ($beforeReconciliation['forecastWork']['phase'] ?? null) === 'history'
                    && app(NhlPreparedPredictionHistory::class)->freeze($id, $beforeReconciliation, $versions, $pageSource)) {
                    $metadata = json_decode(DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->value('metadata'), true, flags: JSON_THROW_ON_ERROR);
                    $versions = $this->sourceVersions($id);
                }
                $fitReady = $build->kind === 'reference' && ! isset($beforeReconciliation['forecastWork']['reconciliation_version'])
                    && (($metadata['fit_complete'] ?? false) || isset($metadata['reused_fit_id']))
                    && ($metadata['fit_signature'] ?? null) === $this->fitSignature($model);
                $reconciled = $reader->reconcileDurableSources($id, $build->kind === 'reference', $versions,
                    $fitReady, $build->source_signature === $pageSource);
                if ($reconciled) {
                    foreach (['fit_complete', 'confidence_complete', 'confidence_cursor', 'confidence_processed', 'confidence_total',
                        'goalies_complete', 'matchup_complete', 'matchup_cursor', 'prepared_team_ids', 'team_issues'] as $key) {
                        unset($metadata[$key]);
                    }
                }
                if (($metadata['source_reconciliation_pending'] ?? []) !== []) {
                    foreach (['matchup_complete', 'matchup_cursor', 'prepared_team_ids', 'team_issues'] as $key) {
                        unset($metadata[$key]);
                    }
                }
                if (! $reconciled && $paths !== null
                    && ! DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $id)->where('role', 'history_checkpoint')->exists()) {
                    $this->retainHistoryResume($build, $beforeReconciliation, $versions, $paths);
                }
                unset($beforeReconciliation);
                $step = $reader->advanceQueuedForecast();
                if ($build->kind === 'reference' && (in_array($step['phase'], ['collect', 'reduce', 'fit'], true)
                    || ! $reader->durableFitCurrent())) {
                    unset($metadata['fit_complete']);
                }
                $waitingSources = $step['waiting_source_game_ids'] ?? [];
                if ($build->kind === 'reference' && ! in_array($step['phase'], ['collect', 'reduce', 'fit'], true) && $waitingSources === [] && $reader->durableFitCurrent() && ! ($metadata['fit_complete'] ?? false)) {
                    $metadata['fit_complete'] = true;
                    $metadata['fit_signature'] = $this->fitSignature($model);
                }
                if ($step['complete'] && $build->kind === 'reference' && ! ($metadata['confidence_complete'] ?? false)) {
                    $progress = $reader->prepareConfidenceEvidence((int) ($metadata['confidence_cursor'] ?? 0));
                    $metadata['confidence_cursor'] = $progress['cursor'];
                    $metadata['confidence_processed'] = (int) ($metadata['confidence_processed'] ?? 0) + $progress['processed'];
                    $metadata['confidence_total'] ??= DB::table('players')->where('nhl_id', '>', 0)->count();
                    $metadata['confidence_complete'] = $progress['complete'];
                    $step['complete'] = false;
                    $step['phase'] = 'confidence';
                    $step['cursor'] = $metadata['confidence_processed'];
                } elseif ($step['complete'] && $build->kind === 'reference' && ! ($metadata['goalies_complete'] ?? false)) {
                    $state = $reader->checkpointState();
                    $rating = app(NhlGoalieProjectionRefresh::class)->snapshot($model, $state['filter']['keys'], true);
                    $storage->put($id, 'goalies', 'ratings', $rating);
                    $metadata['goalies_complete'] = true;
                    $step['complete'] = false;
                    $step['phase'] = 'goalies';
                } elseif ($step['complete'] && $build->kind === 'pregame' && ! ($metadata['matchup_complete'] ?? false)) {
                    $metadata = $this->prepareMatchupPage($build, $metadata);
                    $step['complete'] = false;
                    $step['phase'] = 'matchup';
                    $step['cursor'] = (int) ($metadata['matchup_cursor'] ?? 0);
                }
                $readerState = $reader->checkpointState();
                $metadata['source_quality_gaps'] = count($readerState['metadata']['source_quality_gaps'] ?? []);
                $metadata['source_examples'] = array_slice($readerState['metadata']['source_quality_gaps'] ?? [], 0, 10, true);
                $total = match ($step['phase']) {
                    'collect', 'reduce' => count($readerState['forecastWork']['training'] ?? []),
                    'history' => count($versions),
                    'fit' => isset($readerState['forecastWork']['defense']['fitKeys']) ? count($readerState['forecastWork']['defense']['fitKeys']) : null,
                    'confidence' => $metadata['confidence_total'] ?? null,
                    'matchup' => $metadata['matchup_total'] ?? null,
                    default => null,
                };
                if ($step['phase'] === 'fit') {
                    $step['cursor'] = (int) ($readerState['forecastWork']['defense']['fitCursor'] ?? 0);
                }
                $latest = $this->sourceVersions($id);
                foreach ($step['consumed_source_game_ids'] ?? [] as $gameId) {
                    if ($latest[$gameId]['pending'] ?? true) {
                        throw new NhlPreparedSourcePending((int) $gameId);
                    }
                }
                if ($step['complete']) {
                    $waitingSources = $this->pendingSources($model, $build, true);
                    if ($waitingSources !== []) {
                        $step['complete'] = false;
                    }
                }
                $metadata['waiting_source_game_ids'] = $waitingSources;
                $metadata['progress'] = $step['progress'] ?? [];
                if ($build->kind === 'pregame') {
                    $metadata = app(NhlPreparedPredictionHistory::class)->pinConsumed($id, $readerState, $latest,
                        $step['consumed_source_game_ids'] ?? [], $metadata);
                }
                unset($metadata['source_reconciliation_pending']);
                if ($generation !== null && ! $this->deliveryCurrent($id, $generation)) {
                    throw new DomainException('This preparation delivery was replaced before its checkpoint could commit.');
                }
                $checkpoint = $storage->checkpoint($id, $readerState);
                if (($step['consumed_source_game_ids'] ?? []) !== []) {
                    $this->retainHistoryResume($build, $readerState, $latest, $checkpoint);
                }
                if ($this->definition($model->fresh()) !== $build->definition_hash) {
                    throw new DomainException('Model definition changed during prepared input calculation.');
                }
                $endManifest = [];
                if ($this->sourceSignature($model, $build->season_id, $build->source_cutoff_at, $build->kind === 'pregame', $viewDate, $endManifest, $id) !== $pageSource) {
                    foreach (array_unique([...array_keys($pageManifest), ...array_keys($endManifest)]) as $sourceGame) {
                        if (($pageManifest[$sourceGame] ?? null) !== ($endManifest[$sourceGame] ?? null)) {
                            throw new NhlPreparedSourcePending((int) $sourceGame);
                        }
                    }
                    throw new DomainException('Prepared source identity could not be reconciled.');
                }
                DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->where('claim_token', $token)->update([
                    'status' => $step['complete'] ? 'prepared' : ($waitingSources !== [] ? 'waiting' : 'running'),
                    'phase' => $waitingSources !== [] ? 'sources' : $step['phase'], 'cursor' => $step['cursor'], 'total' => $total,
                    'source_signature' => $pageSource,
                    'checkpoint' => json_encode($checkpoint, JSON_THROW_ON_ERROR), 'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
                    'claim_token' => null, 'lease_expires_at' => null,
                    'last_error' => $waitingSources === [] ? null : 'Waiting for verified source data: '.implode(', ', $waitingSources).'. Collected games retained.',
                    'published_at' => $step['complete'] ? now() : null, 'updated_at' => now()]);
                if ($step['complete'] && $build->kind === 'pregame') {
                    $this->verifyManifests($id, $metadata);
                }
                if ($step['complete']) {
                    $waiting = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('reference_id', $id)
                        ->where('status', 'waiting')->where('stale', false)->pluck('id');
                    DB::table(NhlPreparedPredictionStorage::BUILDS)->whereIn('id', $waiting)
                        ->update(['status' => 'queued', 'updated_at' => now()]);
                    foreach ($waiting as $child) {
                        $this->dispatchBuild((int) $child, (bool) data_get($metadata, 'urgent'));
                    }
                }

                if ($waitingSources !== []) {
                    DB::afterCommit(fn () => app(NhlPregameDependencies::class)->requestPreparedSources($id));
                }

                return $waitingSources !== [] || ($step['complete'] && ! isset($metadata['test_admission']));
            });
        } catch (NhlPreparedSourcePending $pending) {
            return DB::transaction(function () use ($id, $pending, $generation): bool {
                $build = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->lock(NhlPreparedPredictionStorage::buildLock())->first();
                if ($generation !== null && ! $this->deliveryCurrent($id, $generation)) {
                    return true;
                }
                if ($build === null || $build->stale || ! in_array($build->status, ['queued', 'running'], true)) {
                    return true;
                }
                $model = NhlModelRun::query()->findOrFail($build->model_run_id);
                $waitingSources = $this->pendingSources($model, $build, true);
                $waiting = $waitingSources !== [];
                $metadata = json_decode($build->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                $metadata['waiting_source_game_ids'] = $waitingSources;
                DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update([
                    'status' => $waiting ? 'waiting' : 'queued', 'phase' => $waiting ? 'sources' : $build->phase,
                    'claim_token' => null, 'lease_expires_at' => null,
                    'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
                    'last_error' => $waiting ? $pending->getMessage() : null, 'updated_at' => now()]);
                if ($waiting) {
                    DB::afterCommit(fn () => app(NhlPregameDependencies::class)->requestPreparedSources($id));
                }

                // If verification won the rollback race, release this delivery instead of losing its wakeup.
                return $waiting;
            });
        }
    }

    /** Finish team summaries from committed history without decoding unrelated player accumulators. */
    private function advanceMatchupOnly(object $build, NhlModelRun $model, string $source, array $manifest, ?int $generation): bool
    {
        $metadata = $this->prepareMatchupPage($build, json_decode($build->metadata, true, flags: JSON_THROW_ON_ERROR));
        $pending = $this->pendingSources($model, $build, true);
        if ($this->definition($model->fresh()) !== $build->definition_hash) {
            throw new DomainException('Model definition changed during team summary publication.');
        }
        $date = DB::table('nhl_games')->where('nhl_game_id', $build->nhl_game_id)->value('game_date');
        $after = [];
        if ($this->sourceSignature($model, $build->season_id, $build->source_cutoff_at, true, $date, $after, (int) $build->id) !== $source) {
            foreach (array_unique([...array_keys($manifest), ...array_keys($after)]) as $gameId) {
                if (($manifest[$gameId] ?? null) !== ($after[$gameId] ?? null)) {
                    throw new NhlPreparedSourcePending((int) $gameId);
                }
            }
            throw new DomainException('Prepared source identity changed during team summary publication.');
        }
        if ($generation !== null && ! $this->deliveryCurrent((int) $build->id, $generation)) {
            throw new DomainException('This team summary delivery was replaced before publication.');
        }
        $complete = $metadata['matchup_complete'] && $pending === [];
        $metadata['waiting_source_game_ids'] = $pending;
        DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $build->id)->update([
            'status' => $complete ? 'prepared' : ($pending === [] ? 'running' : 'waiting'),
            'phase' => $complete ? 'complete' : ($pending === [] ? 'matchup' : 'sources'),
            'cursor' => $metadata['matchup_cursor'], 'total' => $metadata['matchup_total'],
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR), 'claim_token' => null, 'lease_expires_at' => null,
            'last_error' => $pending === [] ? null : 'Waiting for verified source data: '.implode(', ', $pending).'. Checkpoint retained.',
            'published_at' => $complete ? now() : null, 'updated_at' => now()]);
        if ($complete) {
            $this->verifyManifests((int) $build->id, $metadata);
            $children = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('reference_id', $build->id)
                ->where('status', 'waiting')->where('stale', false)->pluck('id');
            DB::table(NhlPreparedPredictionStorage::BUILDS)->whereIn('id', $children)->update(['status' => 'queued', 'updated_at' => now()]);
            foreach ($children as $child) {
                $this->dispatchBuild((int) $child, (bool) ($metadata['urgent'] ?? false));
            }
        } elseif ($pending !== []) {
            DB::afterCommit(fn () => app(NhlPregameDependencies::class)->requestPreparedSources((int) $build->id));
        }

        return $pending !== [] || ($complete && ! isset($metadata['test_admission']));
    }

    /** Continue a published prefix using its frozen source evidence, never later historical corrections. */
    private function inheritPreparedPrefix(object $build): void
    {
        $metadata = json_decode($build->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        if ($build->kind !== 'pregame' || $build->checkpoint !== null || $build->reference_id === null
            || isset($metadata['history_snapshot']) || ($metadata['allow_historical_refresh'] ?? false)) {
            return;
        }
        $previous = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('reference_id', $build->reference_id)
            ->where('kind', 'pregame')->where('model_run_id', $build->model_run_id)
            ->where('definition_hash', $build->definition_hash)->where('status', 'prepared')->where('stale', false)
            ->whereNotNull('checkpoint')->whereNotNull('metadata->history_snapshot')
            ->where('source_cutoff_at', '<=', $build->source_cutoff_at)->where('id', '<>', $build->id)
            ->orderByDesc('source_cutoff_at')->orderByDesc('id')->first();
        if ($previous === null) {
            return;
        }
        $snapshot = app(NhlPreparedPredictionStorage::class)->get((int) $previous->id, 'history_snapshot', 'sources');
        app(NhlPreparedPredictionStorage::class)->put((int) $build->id, 'history_snapshot', 'sources', $snapshot);
        $metadata['history_snapshot'] = json_decode($previous->metadata, true, flags: JSON_THROW_ON_ERROR)['history_snapshot'];
        $metadata['inherited_history_build_id'] = (int) $previous->id;
        $build->metadata = json_encode($metadata, JSON_THROW_ON_ERROR);
        DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $build->id)->update(['metadata' => $build->metadata]);
    }

    /** An explicit historical request survives replacement of its original admission build. */
    public function testSeasonRequested(NhlModelRun $model): bool
    {
        return (bool) data_get($model->run_config, 'prepared_prediction_inputs.prepare_test', false)
            || (app(NhlPreparedPredictionStorage::class)->available()
                && DB::table(NhlPreparedPredictionStorage::BUILDS)->where('model_run_id', $model->id)
                    ->whereNotNull('metadata->test_admission')->exists());
    }

    /** Explicit historical preparation first publishes one full reusable prefix, then admits target cutoffs. */
    public function requestTestSeason(NhlModelRun $model): void
    {
        if (! data_get($model->run_config, 'prepared_prediction_inputs.build_enabled', false) || $model->target_season_id === null) {
            return;
        }
        $game = DB::table('nhl_games')->where('season_id', $model->target_season_id)->where('game_type', 2)
            ->whereIn('game_state', ['OFF', 'FINAL'])->whereNotNull('start_time_utc')
            ->orderByDesc('start_time_utc')->orderByDesc('nhl_game_id')->first();
        $id = $game === null ? null : $this->request($model, $game);
        if ($id === null) {
            return;
        }
        DB::transaction(function () use ($id, $model): void {
            $build = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->lock(NhlPreparedPredictionStorage::buildLock())->firstOrFail();
            $metadata = json_decode($build->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $metadata['test_admission'] ??= ['cursor' => 0, 'complete' => false, 'season' => $model->target_season_id];
            DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update([
                'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            $this->dispatchBuild($id);
        });
    }

    /** Admit a bounded page only after the full prefix is visible; never replay it separately for every game. */
    private function advanceTestAdmission(object $build): bool
    {
        $metadata = json_decode($build->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $admission = $metadata['test_admission'] ?? null;
        $model = NhlModelRun::query()->find($build->model_run_id);
        if ($admission === null || $admission['complete'] || $model === null
            || ! data_get($model->run_config, 'prepared_prediction_inputs.build_enabled', false)) {
            return true;
        }
        if ($this->definition($model) !== $build->definition_hash) {
            return true;
        }
        $page = DB::table('nhl_games')->where('season_id', $admission['season'])->where('game_type', 2)
            ->whereIn('game_state', ['OFF', 'FINAL'])->whereNotNull('start_time_utc')
            ->where('nhl_game_id', '>', $admission['cursor'])->orderBy('nhl_game_id')->limit(10)->get();
        foreach ($page as $game) {
            $cutoff = DB::table('nhl_team_game_pregame_contexts')->where('model_run_id', $model->id)
                ->where('nhl_game_id', $game->nhl_game_id)->min('source_cutoff_at');
            $population = $this->request($model, $game, $cutoff);
            if ($population !== null) {
                app(NhlPregameEngineInputs::class)->admit($model, $game, $population);
            }
            $admission['cursor'] = (int) $game->nhl_game_id;
        }
        $admission['complete'] = $page->count() < 10;
        $metadata['test_admission'] = $admission;
        DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $build->id)->update([
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR), 'updated_at' => now()]);

        return $admission['complete'];
    }

    /** Persist source-bucket facts and union clocks once per vocabulary and source-game revision. */
    public function gameFacts(int $buildId, array $games, array $filter, callable $read, ?string $expression = null): array
    {
        if ($games === []) {
            return [];
        }
        $storage = app(NhlPreparedPredictionStorage::class);
        $snapshot = app(NhlPreparedPredictionHistory::class)->snapshot($buildId);
        $frozen = $mutable = [];
        foreach ($games as $game) {
            if (isset($snapshot[$game->nhl_game_id]['facts'])) {
                $frozen[$game->nhl_game_id] = $snapshot[$game->nhl_game_id]['facts'];
            } else {
                $mutable[] = $game;
            }
        }
        if ($frozen !== []) {
            return $storage->many($frozen) + ($mutable === [] ? [] : $this->gameFacts($buildId, $mutable, $filter, $read, $expression));
        }
        foreach ($games as $game) {
            $this->baselineSource((int) $game->nhl_game_id);
        }
        $revisions = DB::table(NhlPreparedPredictionStorage::SOURCES)->whereIn('nhl_game_id', array_column($games, 'nhl_game_id'))
            ->pluck('revision', 'nhl_game_id');
        $vocabulary = hash('sha256', json_encode([$filter['keys'], $expression ?? $filter['feature_config']], JSON_THROW_ON_ERROR));
        $records = [];
        $missing = [];
        $slots = [];
        foreach ($games as $game) {
            if (DB::table(NhlPreparedPredictionStorage::SOURCES)->where('nhl_game_id', $game->nhl_game_id)->whereNotNull('pending_token')->exists()) {
                throw new NhlPreparedSourcePending((int) $game->nhl_game_id);
            }
            $revision = $revisions[$game->nhl_game_id] ?? self::INITIAL_REVISION;
            $slot = $vocabulary.':'.$game->nhl_game_id.':'.($revision === self::INITIAL_REVISION ? 'initial' : $revision);
            $slots[$game->nhl_game_id] = $slot;
            $owner = DB::table(NhlPreparedPredictionStorage::LINKS.' as link')
                ->join(NhlPreparedPredictionStorage::BUILDS.' as owner', 'owner.id', '=', 'link.build_id')
                ->where('link.role', 'game_facts')->where('link.slot', hash('sha256', $slot))->where('link.part', 0)
                ->orderByDesc('link.id')->value('link.build_id');
            if ($owner === null) {
                $missing[] = $game;
            } else {
                $records[$game->nhl_game_id] = $storage->get((int) $owner, 'game_facts', $slot);
            }
        }
        if ($missing !== []) {
            foreach ($read($missing) as $gameId => $record) {
                $storage->put($buildId, 'game_facts', $slots[$gameId], $record, (int) $gameId);
                $records[$gameId] = $record;
            }
        }

        return $records;
    }

    /** Keep exact historical boundaries without copying frozen Train arrays into every player snapshot. */
    public function saveHistoryBoundary(int $buildId, NhlCustomGamePredictionInputs $reader, object $game, array $players, ?\Closure $retain = null): void
    {
        $storage = app(NhlPreparedPredictionStorage::class);
        $states = $appearances = [];
        foreach ($players as $id) {
            $states[$id] = $reader->durablePlayerState($id);
            foreach ($states[$id]['recent'] as $appearance) {
                $slot = 'appearance:'.hash('sha256', json_encode($appearance, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
                $appearances[hash('sha256', $slot)] = ['slot' => $slot, 'value' => $appearance];
                $states[$id]['recent_components'][] = hash('sha256', $slot);
            }
            $states[$id]['recent_components'] ??= [];
            unset($states[$id]['recent']);
        }
        // Share each appearance once; rolling windows retain identities rather than twenty copies of bucket maps.
        $appearanceRequests = $this->sharedParts($buildId, 'appearance', $appearances, $retain !== null);
        $records = [];
        foreach ($states as $id => $state) {
            $state['recent_components'] = array_map(fn ($hash): array => $appearanceRequests[$hash], $state['recent_components']);
            $records[] = ['slot' => 'player:'.$id.':'.$game->nhl_game_id, 'value' => $state,
                'entity' => (int) $id, 'boundary' => (string) $game->start_time_utc, 'source_game' => (int) $game->nhl_game_id];
        }
        if ($retain === null) {
            $storage->putMany($buildId, 'player_history', $records);
        } else {
            $retain('player_history', $records);
        }
        $allowance = ['slot' => 'allowance:'.$game->nhl_game_id, 'value' => $reader->durableAllowance((int) $game->nhl_game_id),
            'entity' => (int) $game->nhl_game_id, 'boundary' => (string) $game->start_time_utc];
        if ($retain === null) {
            $storage->putMany($buildId, 'game_allowance', [$allowance]);
        } else {
            $retain('game_allowance', [$allowance]);
        }
        $global = $reader->durableGlobalState();
        $leaves = [];
        foreach (['teamSeason', 'teamRecent', 'pkDefenseSeasons'] as $field) {
            foreach ($global[$field] as $key => $value) {
                if ($field === 'teamRecent') {
                    $leaves[] = ['path' => [$field, $key], 'value' => $value];
                } else {
                    foreach ($value as $team => $values) {
                        $leaves[] = ['path' => [$field, $key, $team], 'value' => $values];
                    }
                }
            }
        }
        $parts = [];
        foreach ($leaves as $leaf) {
            $slot = 'global:'.hash('sha256', json_encode($leaf['value'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
            $parts[hash('sha256', $slot)] = ['slot' => $slot, 'value' => $leaf['value']];
        }
        $requests = $this->sharedParts($buildId, 'global_part', $parts, $retain !== null);
        $manifest = ['metadata' => $global['metadata'], 'parts' => []];
        foreach ($leaves as $leaf) {
            $hash = hash('sha256', 'global:'.hash('sha256', json_encode($leaf['value'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)));
            $manifest['parts'][] = ['path' => $leaf['path'], 'request' => $requests[$hash]];
        }
        $record = ['slot' => 'global:'.$game->nhl_game_id, 'value' => $manifest, 'entity' => (int) $game->nhl_game_id,
            'boundary' => (string) $game->start_time_utc, 'source_game' => (int) $game->nhl_game_id];
        if ($retain === null) {
            $storage->putMany($buildId, 'history_global', [$record]);
        } else {
            $retain('history_global', [$record]);
        }
    }

    /** Reuse immutable, content-addressed team parts instead of copying the entire league each game. */
    private function sharedParts(int $buildId, string $role, array $parts, bool $retainedOnly = false): array
    {
        $owners = [];
        foreach (array_chunk(array_keys($parts), 200) as $page) {
            foreach (DB::table(NhlPreparedPredictionStorage::LINKS)->where('role', $role)->where('part', 0)
                ->whereIn('slot', $page)->orderBy('id')->get(['slot', 'build_id']) as $row) {
                $owners[$row->slot] ??= (int) $row->build_id;
            }
        }
        $requests = $missing = [];
        foreach ($parts as $hash => $part) {
            if (! isset($owners[$hash])) {
                if ($retainedOnly) {
                    throw new DomainException('Retained '.$role.' data is unavailable. Recovery was not applied.');
                }
                $missing[] = $part;
                $owners[$hash] = $buildId;
            }
            $requests[$hash] = ['build_id' => $owners[$hash], 'role' => $role, 'slot' => $hash];
        }

        app(NhlPreparedPredictionStorage::class)->putMany($buildId, $role, $missing);

        return $requests;
    }

    /** Restore a compact global boundary using bounded component reads. */
    private function expandGlobal(array $manifest): array
    {
        $requests = [];
        foreach ($manifest['parts'] as $part) {
            $request = $part['request'];
            $requests[$request['build_id'].':'.$request['slot']] = $request;
        }
        $values = app(NhlPreparedPredictionStorage::class)->many($requests);
        $state = ['metadata' => $manifest['metadata'], 'teamSeason' => [], 'teamRecent' => [], 'pkDefenseSeasons' => []];
        foreach ($manifest['parts'] as $part) {
            $target = &$state;
            foreach ($part['path'] as $key) {
                $target = &$target[$key];
            }
            $target = $values[$part['request']['build_id'].':'.$part['request']['slot']];
            unset($target);
        }

        return $state;
    }

    /** Reuse an already-published chronological prefix instead of replaying the same season for each target. */
    private function sharedBoundary(object $build, array $current): ?array
    {
        $cursor = $current['metadata']['prepared_history_cursor'] ?? ['0001-01-01 00:00:00', 0];
        $row = DB::table(NhlPreparedPredictionStorage::LINKS.' as link')
            ->join(NhlPreparedPredictionStorage::BUILDS.' as owner', 'owner.id', '=', 'link.build_id')
            ->where('link.role', 'history_global')->where('link.part', 0)->where('link.boundary', '<', $build->source_cutoff_at)
            ->whereIn('owner.reference_id', $this->referenceFamily((int) $build->reference_id))->where('owner.status', 'prepared')->where('owner.stale', false)
            ->where(fn ($query) => $query->where('link.boundary', '>', $cursor[0])
                ->orWhere(fn ($tie) => $tie->where('link.boundary', $cursor[0])->where('link.entity_id', '>', $cursor[1])))
            ->orderByDesc('link.boundary')->orderByDesc('link.entity_id')->orderByDesc('link.id')
            ->first(['link.build_id', 'link.entity_id', 'link.boundary']);
        if ($row === null) {
            return null;
        }
        $storage = app(NhlPreparedPredictionStorage::class);
        $reference = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($build->reference_id);
        $state = $storage->state((int) $reference->id, json_decode($reference->checkpoint, true, flags: JSON_THROW_ON_ERROR), includeHistoricalAllowances: false);
        $global = $this->expandGlobal($storage->get((int) $row->build_id, 'history_global', 'global:'.$row->entity_id));
        foreach (['teamSeason', 'teamRecent', 'pkDefenseSeasons'] as $field) {
            $state[$field] = $global[$field];
        }
        $state['metadata'] = array_replace($state['metadata'], $global['metadata']);
        $state['pastAllowances'] = $state['allowanceSources'] = [];
        $ids = DB::table(NhlPreparedPredictionStorage::LINKS.' as link')
            ->join(NhlPreparedPredictionStorage::BUILDS.' as owner', 'owner.id', '=', 'link.build_id')
            ->where('link.role', 'player_history')->where('link.part', 0)->where('owner.status', 'prepared')->where('owner.stale', false)
            ->where(fn ($query) => $query->whereIn('owner.id', $this->referenceFamily((int) $build->reference_id))
                ->orWhereIn('owner.reference_id', $this->referenceFamily((int) $build->reference_id)))
            ->where('link.boundary', '<=', $row->boundary)->distinct()->pluck('link.entity_id')->map('intval')->all();
        // Include the selected source game and its preceding same-timestamp games, but nothing after this prefix.
        $cutoff = CarbonImmutable::parse($row->boundary, 'UTC')->addMicrosecond()->format('Y-m-d H:i:s.u');
        $this->primePlayerHistories((int) $reference->id, array_fill_keys($ids, $cutoff), (int) $row->entity_id);
        foreach ($ids as $id) {
            $personal = $this->playerHistory((int) $reference->id, $id, $cutoff);
            if ($personal === null) {
                continue;
            }
            foreach ($personal['seasons'] as $season => $values) {
                $state['seasons'][$season][$id] = $values;
            }
            $state['recent'][$id] = $personal['recent'];
        }

        return $state;
    }

    /** Read only a published, compatible personal boundary strictly before the selected context cutoff. */
    public function playerHistory(int $referenceId, int $playerId, string $cutoff): ?array
    {
        $key = $referenceId.'|'.$playerId.'|'.$cutoff;
        if (array_key_exists($key, $this->personalHistory)) {
            return $this->personalHistory[$key];
        }
        $row = $this->historicalLink($referenceId, 'player_history', $playerId)
            ->where('link.boundary', '<', $cutoff)->orderByDesc('link.boundary')->orderByDesc('link.source_game_id')->orderByDesc('link.id')->first(['link.build_id', 'link.slot']);
        if ($row === null) {
            return null;
        }

        return $this->expandAppearances(['value' => $this->readHashedSlot((int) $row->build_id, 'player_history', $row->slot)])['value'];
    }

    /** Historical opponent comparisons are shared by all players who faced that game. */
    public function historicalAllowance(int $referenceId, int $gameId): ?array
    {
        if (array_key_exists($referenceId.'|'.$gameId, $this->allowanceHistory)) {
            return $this->allowanceHistory[$referenceId.'|'.$gameId];
        }
        $row = $this->historicalLink($referenceId, 'game_allowance', $gameId)->orderByDesc('link.id')->first(['link.build_id']);

        return $row === null ? null : app(NhlPreparedPredictionStorage::class)->get((int) $row->build_id, 'game_allowance', 'allowance:'.$gameId);
    }

    /** Select one committed boundary per player using one bounded window query and batched content reads. */
    public function primePlayerHistories(int $referenceId, array $cutoffs, ?int $lastSourceGame = null): void
    {
        if (count($cutoffs) > 200) {
            foreach (array_chunk($cutoffs, 200, true) as $page) {
                $this->primePlayerHistories($referenceId, $page, $lastSourceGame);
            }

            return;
        }
        if ($cutoffs === []) {
            return;
        }
        // Build the same ownership predicate for the whole selected lineup rather than a per-player query.
        $base = DB::table(NhlPreparedPredictionStorage::LINKS.' as link')
            ->join(NhlPreparedPredictionStorage::BUILDS.' as owner', 'owner.id', '=', 'link.build_id')
            ->where('link.role', 'player_history')->where('link.part', 0)->where('owner.status', 'prepared')->where('owner.stale', false)
            ->where(fn ($query) => $query->whereIn('owner.reference_id', $this->referenceFamily($referenceId))
                ->orWhereIn('owner.id', $this->referenceFamily($referenceId)))
            ->where(function ($query) use ($cutoffs): void {
                foreach ($cutoffs as $id => $at) {
                    $query->orWhere(fn ($player) => $player->where('link.entity_id', (int) $id)->where('link.boundary', '<', $at));
                }
            })
            ->when($lastSourceGame !== null, fn ($query) => $query->where(fn ($boundary) => $boundary
                ->where('link.boundary', '<', CarbonImmutable::parse(reset($cutoffs), 'UTC')->subMicrosecond()->toDateTimeString())
                ->orWhere('link.source_game_id', '<=', $lastSourceGame)))
            ->select(['link.build_id', 'link.entity_id', 'link.slot'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY link.entity_id ORDER BY link.boundary DESC, link.source_game_id DESC, link.id DESC) AS preference');
        $rows = DB::query()->fromSub($base, 'history')->where('preference', 1)->get();
        $requests = [];
        foreach ($cutoffs as $id => $at) {
            $this->personalHistory[$referenceId.'|'.$id.'|'.$at] = null;
        }
        foreach ($rows as $row) {
            $requests[$referenceId.'|'.$row->entity_id.'|'.$cutoffs[$row->entity_id]] = [
                'build_id' => (int) $row->build_id, 'role' => 'player_history', 'slot' => $row->slot];
        }
        $this->personalHistory = array_replace($this->personalHistory,
            $this->expandAppearances(app(NhlPreparedPredictionStorage::class)->many($requests)));
    }

    /** Restore shared appearance records in bounded batches across the whole selected lineup. */
    private function expandAppearances(array $states): array
    {
        $requests = [];
        foreach ($states as $state) {
            foreach ($state['recent_components'] ?? [] as $request) {
                $requests[$request['build_id'].':'.$request['slot']] = $request;
            }
        }
        $values = app(NhlPreparedPredictionStorage::class)->many($requests);
        foreach ($states as &$state) {
            if (! array_key_exists('recent_components', $state)) {
                continue;
            }
            $state['recent'] = array_map(fn ($request) => $values[$request['build_id'].':'.$request['slot']], $state['recent_components']);
            unset($state['recent_components']);
        }
        unset($state);

        return $states;
    }

    /** Fetch each historical opponent comparison once for all selected players. */
    public function primeHistoricalAllowances(int $referenceId, array $games): void
    {
        $games = array_values(array_unique(array_map('intval', $games)));
        if ($games === []) {
            return;
        }
        $base = DB::table(NhlPreparedPredictionStorage::LINKS.' as link')
            ->join(NhlPreparedPredictionStorage::BUILDS.' as owner', 'owner.id', '=', 'link.build_id')
            ->where('link.role', 'game_allowance')->where('link.part', 0)->whereIn('link.entity_id', $games)
            ->where('owner.status', 'prepared')->where('owner.stale', false)
            ->where(fn ($query) => $query->whereIn('owner.reference_id', $this->referenceFamily($referenceId))
                ->orWhereIn('owner.id', $this->referenceFamily($referenceId)))
            ->select(['link.build_id', 'link.entity_id', 'link.slot'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY link.entity_id ORDER BY link.id DESC) AS preference');
        $rows = DB::query()->fromSub($base, 'history')->where('preference', 1)->get();
        $requests = [];
        foreach ($games as $id) {
            $this->allowanceHistory[$referenceId.'|'.$id] = null;
        }
        foreach ($rows as $row) {
            $requests[$referenceId.'|'.$row->entity_id] = ['build_id' => (int) $row->build_id,
                'role' => 'game_allowance', 'slot' => $row->slot];
        }
        $this->allowanceHistory = array_replace($this->allowanceHistory, app(NhlPreparedPredictionStorage::class)->many($requests));
    }

    /** Publication, model revision and source staleness are independent of queue delivery status. */
    private function historicalLink(int $referenceId, string $role, int $entity): \Illuminate\Database\Query\Builder
    {
        return DB::table(NhlPreparedPredictionStorage::LINKS.' as link')
            ->join(NhlPreparedPredictionStorage::BUILDS.' as owner', 'owner.id', '=', 'link.build_id')
            ->where('link.role', $role)->where('link.entity_id', $entity)->where('link.part', 0)
            ->where('owner.status', 'prepared')->where('owner.stale', false)
            ->where(fn ($query) => $query->whereIn('owner.reference_id', $this->referenceFamily($referenceId))
                ->orWhereIn('owner.id', $this->referenceFamily($referenceId)));
    }

    /** Share source-only history across references whose Train fit was independently matched. */
    private function referenceFamily(int $id): array
    {
        if (! isset($this->referenceFamilies[$id])) {
            $value = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->value('metadata->history_reference_ids');
            $prior = is_array($value) ? $value : json_decode($value ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            $this->referenceFamilies[$id] = array_values(array_unique([$id, ...array_map('intval', $prior ?? [])]));
        }

        return $this->referenceFamilies[$id];
    }

    /** Resolve the selected hashed slot without exposing component keys to callers. */
    private function readHashedSlot(int $buildId, string $role, string $hash): array
    {
        return app(NhlPreparedPredictionStorage::class)->many([
            'value' => ['build_id' => $buildId, 'role' => $role, 'slot' => $hash],
        ])['value'];
    }

    /** Mark a repair pending; a notification is not proof that statistical values changed. */
    public function sourcesChanged(int $gameId): void
    {
        if (! app(NhlPreparedPredictionStorage::class)->available()) {
            return;
        }
        DB::table(NhlPreparedPredictionStorage::SOURCES)->insertOrIgnore([
            'nhl_game_id' => $gameId, 'revision' => self::INITIAL_REVISION, 'changed_at' => now(),
        ]);
        DB::table(NhlPreparedPredictionStorage::SOURCES)->where('nhl_game_id', $gameId)
            ->update(['pending_token' => (string) Str::uuid(), 'changed_at' => now()]);
    }

    /** Record a worker-side baseline once; pending repairs must first publish verified evidence. */
    private function baselineSource(int $gameId): void
    {
        $source = DB::table(NhlPreparedPredictionStorage::SOURCES)->where('nhl_game_id', $gameId)->first();
        if ($source?->content_hash !== null || $source?->pending_token !== null) {
            return;
        }
        DB::transaction(function () use ($gameId): void {
            DB::table(NhlPreparedPredictionStorage::SOURCES)->insertOrIgnore([
                'nhl_game_id' => $gameId, 'revision' => self::INITIAL_REVISION, 'changed_at' => now(),
            ]);
            $source = DB::table(NhlPreparedPredictionStorage::SOURCES)->where('nhl_game_id', $gameId)->lockForUpdate()->first();
            if ($source->content_hash === null && $source->pending_token === null) {
                DB::table(NhlPreparedPredictionStorage::SOURCES)->where('nhl_game_id', $gameId)
                    ->update([...$this->sourceContent($gameId), 'published_at' => now()]);
            }
        });
    }

    /** Hash one game's consumed facts in a worker, excluding surrogate IDs and rebuild timestamps.
     * @return array{content_hash:string,fit_hash:string}
     */
    private function sourceContent(int $gameId): array
    {
        $normalize = static function (iterable $rows): array {
            $out = [];
            foreach ($rows as $row) {
                $value = (array) $row;
                foreach (['id', 'play_by_play_id', 'previous_play_by_play_id', 'shot_attempt_fact_id', 'player_id', 'created_at', 'updated_at', 'scored_at'] as $field) {
                    unset($value[$field]);
                }
                foreach (['facts_payload', 'matched_bucket_payload'] as $json) {
                    if (isset($value[$json]) && is_string($value[$json])) {
                        $payload = json_decode($value[$json], true, 512, JSON_THROW_ON_ERROR);
                        if (is_array($payload)) {
                            unset($payload['previous_team_shot_play_by_play_id']);
                            ksort($payload);
                        }
                        $value[$json] = $payload;
                    }
                }
                ksort($value);
                $out[] = json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            }
            sort($out, SORT_STRING);

            return $out;
        };
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first([
            'nhl_game_id', 'season_id', 'game_type', 'game_state', 'game_date', 'start_time_utc', 'home_team_id', 'away_team_id',
            'home_team_score', 'away_team_score', 'home_pp_opportunities', 'away_pp_opportunities', 'home_pp_goals', 'away_pp_goals',
        ]);
        $facts = $normalize(DB::table('nhl_shot_attempts_facts')->where('nhl_game_id', $gameId)->get());
        // Fit clocks are unioned just as in the canonical reader; unit IDs and split boundaries are not data changes.
        $lanes = [];
        foreach (DB::table('nhl_unit_shifts as s')->join('nhl_units as u', 'u.id', '=', 's.unit_id')
            ->where('s.nhl_game_id', $gameId)->whereIn('u.unit_type', ['F', 'D', 'PP', 'PK'])
            ->get(['s.team_id', 'u.unit_type', 's.start_game_seconds', 's.end_game_seconds']) as $shift) {
            $lane = $shift->team_id.':'.(in_array($shift->unit_type, ['PP', 'PK'], true) ? $shift->unit_type : 'EV');
            $start = max(0, (int) $shift->start_game_seconds);
            if ((int) $shift->end_game_seconds > $start) {
                $lanes[$lane][] = [$start, (int) $shift->end_game_seconds];
            }
        }
        foreach ($lanes as &$spans) {
            sort($spans);
            $union = [];
            foreach ($spans as [$start, $end]) {
                $last = count($union) - 1;
                if ($last >= 0 && $start <= $union[$last][1]) {
                    $union[$last][1] = max($union[$last][1], $end);
                } else {
                    $union[] = [$start, $end];
                }
            }
            $spans = $union;
        }
        unset($spans);
        ksort($lanes);
        $fit = hash('sha256', json_encode([$game?->home_team_id, $game?->away_team_id, $facts, $lanes], JSON_THROW_ON_ERROR));
        $content = [$game, $facts, $lanes];
        foreach (['nhl_game_summaries', 'nhl_player_game_strength_summaries'] as $table) {
            $content[] = $normalize(DB::table($table)->where('nhl_game_id', $gameId)->get());
        }

        $content[] = $normalize(DB::table('nhl_shot_attempt_model_scores as score')
            ->join('nhl_shot_attempts_facts as fact', 'fact.id', '=', 'score.shot_attempt_fact_id')
            // All models preserve the FK-defined row population while bounding the existing model/game index.
            ->whereIn('score.expected_goals_model_id', DB::table('nhl_expected_goals_models')->select('id'))
            ->where('score.nhl_game_id', $gameId)->get(['score.*', 'fact.nhl_event_id as source_event_id',
                'fact.strength as source_strength', 'fact.strength_bucket as source_strength_bucket']));

        return ['content_hash' => hash('sha256', json_encode($content, JSON_THROW_ON_ERROR)), 'fit_hash' => $fit];
    }

    /**
     * Read published game identities for worker reconciliation, never calculate historical values.
     *
     * @return array<int,array{game:object,fit:string,history:string,pending:bool,revision:string}>
     */
    public function sourceVersions(int $buildId, ?array $ids = null): array
    {
        $build = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($buildId);
        $model = NhlModelRun::findOrFail($build->model_run_id);
        $rows = DB::table('nhl_games as game')->leftJoin(NhlPreparedPredictionStorage::SOURCES.' as source',
            'source.nhl_game_id', '=', 'game.nhl_game_id')->where('game.game_type', 2)
            ->whereIn('game.game_state', ['OFF', 'FINAL'])->where('game.season_id', '>=', min($model->train_season_ids))
            ->where('game.season_id', '<=', $build->season_id)->where('game.start_time_utc', '<', $build->source_cutoff_at)
            ->when($ids !== null, fn ($query) => $query->whereIn('game.nhl_game_id', $ids))
            ->orderBy('game.start_time_utc')->orderBy('game.nhl_game_id')
            ->get(['game.nhl_game_id', 'game.season_id', 'game.game_type', 'game.game_state', 'game.game_date',
                'game.start_time_utc', 'game.home_team_id', 'game.away_team_id', 'game.home_team_abbrev', 'game.away_team_abbrev',
                'game.home_team_score', 'game.away_team_score', 'game.home_pp_opportunities', 'game.away_pp_opportunities',
                'game.home_pp_goals', 'game.away_pp_goals', 'source.fit_hash as prepared_fit_hash', 'source.content_hash as prepared_content_hash', 'source.revision as prepared_revision', 'source.pending_token']);
        $versions = [];
        foreach ($rows as $row) {
            $fit = hash('sha256', json_encode([$row->home_team_id, $row->away_team_id, $row->prepared_fit_hash], JSON_THROW_ON_ERROR));
            $history = hash('sha256', json_encode([$row->nhl_game_id, $row->season_id, $row->start_time_utc,
                $row->game_date, $row->home_team_id, $row->away_team_id, $row->home_team_score, $row->away_team_score,
                $row->home_pp_opportunities, $row->away_pp_opportunities, $row->home_pp_goals, $row->away_pp_goals,
                $row->prepared_content_hash], JSON_THROW_ON_ERROR));
            $pending = $row->pending_token !== null;
            $revision = $row->prepared_revision ?? self::INITIAL_REVISION;
            unset($row->prepared_fit_hash, $row->prepared_content_hash, $row->prepared_revision, $row->pending_token);
            $versions[(int) $row->nhl_game_id] = ['game' => $row, 'fit' => $fit, 'history' => $history, 'pending' => $pending, 'revision' => $revision];
        }

        $versions = app(NhlPreparedPredictionHistory::class)->versions($buildId, $versions);

        return $ids === null ? $versions : array_intersect_key($versions, array_flip($ids));
    }

    /** Select only pending source games actually preceding this reference or population. */
    private function pendingSources(NhlModelRun $model, object $build, bool $publication = false): array
    {
        $collecting = ! $publication && $build->kind === 'reference' && in_array($build->phase, ['queued', 'collect'], true);

        $frozen = array_keys(app(NhlPreparedPredictionHistory::class)->snapshot((int) $build->id));

        return DB::table(NhlPreparedPredictionStorage::SOURCES.' as source')->join('nhl_games as game',
            'game.nhl_game_id', '=', 'source.nhl_game_id')->whereNotNull('source.pending_token')
            ->whereIn('game.game_state', ['OFF', 'FINAL'])->where('game.start_time_utc', '<', $build->source_cutoff_at)
            ->where('game.season_id', '<=', $build->season_id)
            ->where('game.season_id', '>=', min($model->train_season_ids))
            ->when($frozen !== [], fn ($q) => $q->whereNotIn('game.nhl_game_id', $frozen))
            ->when($build->kind !== 'pregame', fn ($q) => $q->where('game.game_type', 2))
            ->when($collecting, fn ($q) => $q->whereIn('game.nhl_game_id', DB::table('nhl_games')
                ->whereIn('season_id', $model->train_season_ids)->where('game_type', 2)->whereIn('game_state', ['OFF', 'FINAL'])
                ->where('start_time_utc', '<', $build->source_cutoff_at)->orderBy('start_time_utc')->orderBy('nhl_game_id')
                ->offset((int) $build->cursor)->limit(max(1, (int) config('nhl-custom-prediction.batch_games', 25)))
                ->select('nhl_game_id')))
            ->orderBy('game.nhl_game_id')->limit(10)->pluck('game.nhl_game_id')->map('intval')->all();
    }

    /** Read-only prerequisite status for final input publication and prediction reads. */
    public function sourcesPending(NhlModelRun $model, object $build): bool
    {
        return $this->pendingSources($model, $build, true) !== [];
    }

    /** Verified publication changes identity only when content changed and wakes affected waiting work. */
    public function sourceReady(int $gameId, string $season): void
    {
        if (! app(NhlPreparedPredictionStorage::class)->available()
            || ! DB::table('nhl_games')->where('nhl_game_id', $gameId)->exists()) {
            return;
        }
        // Hash a consistent source snapshot before taking any preparation write lock.
        $ownSnapshot = DB::transactionLevel() === 0;
        $prepared = DB::transaction(function () use ($gameId, $ownSnapshot): array {
            if ($ownSnapshot && DB::getDriverName() === 'pgsql') {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            }

            return ['source' => DB::table(NhlPreparedPredictionStorage::SOURCES)->where('nhl_game_id', $gameId)->first(),
                'content' => $this->sourceContent($gameId)];
        });
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
        $models = NhlModelRun::query()->where('model_family', 'sat')->get(['id', 'train_season_ids'])
            ->filter(fn ($model) => $model->train_season_ids && min($model->train_season_ids) <= (string) $game->season_id)->pluck('id');
        $candidates = $game->start_time_utc === null ? collect() : DB::table(NhlPreparedPredictionStorage::BUILDS)
            ->where('source_cutoff_at', '>', $game->start_time_utc)->where('season_id', '>=', $game->season_id)->where('stale', false)
            ->where(fn ($query) => $query->where('kind', 'pregame')->orWhere(fn ($reference) => $reference
                ->whereRaw('? = 2', [(int) $game->game_type])->whereIn('model_run_id', $models)))
            ->orderBy('id')->get();
        $mutable = $frozen = $mutableModels = $deferredModels = [];
        $history = app(NhlPreparedPredictionHistory::class);
        foreach ($candidates as $candidate) {
            if ($history->covers($candidate, $game)) {
                $frozen[] = (int) $candidate->id;
                $deferredModels[(int) $candidate->model_run_id] = true;
            } else {
                $mutable[] = (int) $candidate->id;
                $mutableModels[(int) $candidate->model_run_id] = true;
            }
        }
        $wake = DB::transaction(function () use ($gameId, $game, $prepared, $mutable, $frozen, $history): bool {
            // Frozen readers never participate in this lock set. Legacy invalidation stays atomic.
            $affected = DB::table(NhlPreparedPredictionStorage::BUILDS)->whereIn('id', $mutable)->where('stale', false)
                ->orderBy('id')->lock(NhlPreparedPredictionStorage::buildLock())->get();
            DB::table(NhlPreparedPredictionStorage::SOURCES)->insertOrIgnore([
                'nhl_game_id' => $gameId, 'revision' => self::INITIAL_REVISION, 'changed_at' => now(),
            ]);
            $source = DB::table(NhlPreparedPredictionStorage::SOURCES)->where('nhl_game_id', $gameId)->lockForUpdate()->first();
            $expected = $prepared['source'];
            if (($expected !== null && ($source->revision !== $expected->revision || $source->pending_token !== $expected->pending_token))
                || ($expected === null && ($source->pending_token !== null || $source->content_hash !== null))) {
                // Another repair/publication won the race; never clear its pending verification.
                return false;
            }
            $content = $prepared['content'];
            $changed = $source->content_hash !== $content['content_hash'];
            DB::table(NhlPreparedPredictionStorage::SOURCES)->where('nhl_game_id', $gameId)->update([
                ...$content, 'pending_token' => null, 'published_at' => now(),
                'revision' => $changed ? (string) Str::uuid() : $source->revision,
            ]);
            if ($changed) {
                foreach ($affected as $candidate) {
                    // A page may have sealed its snapshot since the initial unlocked inspection.
                    if ($history->covers($candidate, $game)) {
                        $frozen[] = (int) $candidate->id;
                        continue;
                    }
                    if (in_array($candidate->kind, ['reference', 'pregame'], true)
                        && in_array($candidate->status, ['queued', 'running', 'waiting', 'paused'], true)) {
                        $metadata = json_decode($candidate->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                        if ($candidate->kind === 'reference' && $source->fit_hash !== $content['fit_hash']) {
                            unset($metadata['fit_complete']);
                        }
                        $metadata['source_reconciliation_pending'] = array_values(array_unique([
                            ...($metadata['source_reconciliation_pending'] ?? []), $gameId]));
                        DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $candidate->id)->update([
                            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
                    } else {
                        DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $candidate->id)->update([
                            'stale' => true, 'status' => 'superseded', 'claim_token' => null, 'lease_expires_at' => null,
                            'last_error' => 'Source game '.$gameId.' changed; replacement preparation requested.', 'updated_at' => now()]);
                    }
                }
                foreach (array_unique($frozen) as $buildId) {
                    \App\Jobs\RecordNhlPreparedSourceChangeJob::dispatch($buildId, $gameId)->afterCommit();
                }
            }

            return $changed || $source->pending_token !== null;
        }, 3);
        if (! $wake) {
            return;
        }
        NhlModelRun::query()->where('model_family', 'sat')->where('status', 'complete')
            ->chunkById(25, function ($models) use ($season, $deferredModels, $mutableModels): void {
                foreach ($models as $model) {
                    if (isset($deferredModels[$model->id]) && ! isset($mutableModels[$model->id])) {
                        continue;
                    }
                    if (($this->buildEnabled($model) || DB::table(NhlPreparedPredictionStorage::BUILDS)->where('model_run_id', $model->id)
                        ->where('stale', false)->where('metadata->urgent', true)->whereIn('status', ['queued', 'waiting', 'running'])->exists()) && $model->pregameUpdateSeasonId() !== null && $model->pregameUpdateSeasonId() >= $season) {
                        $waiting = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('model_run_id', $model->id)
                            ->where('stale', false)->where('status', 'waiting')->where('phase', 'sources')->get();
                        foreach ($waiting as $build) {
                            $dependency = $build->kind === 'engine'
                                ? DB::table(NhlPreparedPredictionStorage::BUILDS)->find($build->reference_id) : $build;
                            if ($dependency !== null && (in_array($build->kind, ['reference', 'pregame'], true)
                                || $this->pendingSources($model, $dependency, $build->kind === 'engine') === [])) {
                                DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $build->id)->where('status', 'waiting')
                                    ->where('stale', false)->update(['status' => 'queued', 'last_error' => null, 'updated_at' => now()]);
                                $this->dispatchBuild((int) $build->id, (bool) data_get(json_decode($build->metadata ?? '{}', true), 'urgent'));
                            }
                        }
                        \App\Jobs\QueueNhlPreparedPredictionInputsJob::dispatch((int) $model->id, null, null,
                            $this->testSeasonRequested($model))->afterCommit();
                    }
                }
            });
    }

    /** One team's descriptive Matchup evidence per page, outside prediction execution. */
    private function prepareMatchupPage(object $build, array $metadata): array
    {
        $game = \App\Models\NhlGame::query()->find($build->nhl_game_id);
        if ($game === null) {
            throw new DomainException('Pregame preparation requires its scheduled target.');
        }
        $teams = DB::table('nhl_games')->where('season_id', $build->season_id)->where('game_type', 2)->whereNotNull('home_team_id')
            ->select('home_team_id as id')->union(DB::table('nhl_games')->where('season_id', $build->season_id)
            ->where('game_type', 2)->whereNotNull('away_team_id')->select('away_team_id as id'))->orderBy('id')->get();
        $metadata['matchup_total'] = $teams->count();
        $cursor = (int) ($metadata['matchup_cursor'] ?? 0);
        $team = $teams[$cursor] ?? null;
        if ($team !== null) {
            $forms = app(NhlPublicGamePage::class)->prepareTeamForms($game, (int) $team->id, $build->source_cutoff_at);
            $issues = [];
            foreach (['xgf_gp', 'xga_gp'] as $key) {
                foreach (['season' => $forms['home'][$key] ?? null,
                    'last_5' => $forms['home']['scoring_trend'][$key]['value'] ?? null] as $window => $value) {
                    if (! is_numeric($value) || ! is_finite((float) $value)) {
                        $issues[] = $window.' '.$key.' is unavailable';
                    }
                }
            }
            $metadata['team_issues'][(int) $team->id] = $issues;
            $metadata['prepared_team_ids'][] = (int) $team->id;
            app(NhlPreparedPredictionStorage::class)->put((int) $build->id, 'team_form', 'team:'.$team->id, $forms, (int) $team->id);
            $metadata['matchup_cursor'] = ++$cursor;
        }
        $metadata['matchup_complete'] = $cursor >= $teams->count();

        return $metadata;
    }

    /** Fingerprint published evidence without rehashing historical summaries on an operational request. */
    public function evidence(NhlModelRun $model, object $game, ?CarbonImmutable $cutoff = null): array
    {
        $definition = $this->definition($model);
        if (! app(NhlPreparedPredictionStorage::class)->available()) {
            return ['version' => 'prepared_publications_v1', 'definition' => $definition, 'reference' => null, 'population' => null];
        }
        $at = ($cutoff ?? CarbonImmutable::now('UTC'))->min(CarbonImmutable::now('UTC'));
        if ($game->start_time_utc !== null) {
            $at = $at->min(CarbonImmutable::parse($game->start_time_utc, 'UTC'));
        }
        $reference = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('model_run_id', $model->id)
            ->where('kind', 'reference')->where('definition_hash', $definition)->where('status', 'prepared')->where('stale', false)
            ->orderByDesc('id')->first(['id', 'source_signature']);
        $population = $reference === null ? null : DB::table(NhlPreparedPredictionStorage::BUILDS)->where('reference_id', $reference->id)
            ->where('status', 'prepared')->where('stale', false)->where('season_id', '<=', $game->season_id)
            ->where('source_cutoff_at', '<=', $at->toDateTimeString())->orderByDesc('source_cutoff_at')->orderByDesc('id')
            ->first(['id', 'source_signature']);

        return ['version' => 'prepared_publications_v1', 'definition' => $definition,
            'reference' => $reference, 'population' => $population];
    }

    /** Select durable inputs without reading raw shot, shift or multi-season summary tables. */
    public function forecast(NhlModelRun $model, object $game, bool $storedBoxscore = false, array $overrides = [], bool $seasonOracle = false): array
    {
        $forecast = $this->assemble($model, $game, $storedBoxscore, $overrides, $seasonOracle);
        $forecast['prediction'] = app(NhlCustomGamePredictionEngine::class)->predict($forecast['input']);

        return $forecast;
    }

    /** Pregame workers alone aggregate histories into the finished engine input, using the existing math. */
    public function assemble(NhlModelRun $model, object $game, bool $storedBoxscore = false, array $overrides = [], bool $seasonOracle = false,
        ?array $participants = null, bool $allowEmptyTeams = false, ?int $populationId = null): array
    {
        $this->personalHistory = $this->allowanceHistory = [];
        $storage = app(NhlPreparedPredictionStorage::class);
        if (! $storage->available()) {
            throw new DomainException('Prepared prediction storage is not installed.');
        }
        $definition = $this->definition($model);
        $requested = $populationId === null ? null : DB::table(NhlPreparedPredictionStorage::BUILDS)->find($populationId);
        $reference = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('model_run_id', $model->id)
            ->where('kind', 'reference')->where('definition_hash', $definition)->where('status', 'prepared')->where('stale', false)
            ->when($requested !== null, fn ($q) => $q->where('id', $requested->reference_id))
            ->orderByDesc('id')->first();
        if ($reference !== null && $this->pendingSources($model, $reference) !== []) {
            throw new DomainException('Prepared Train facts are awaiting source verification.');
        }
        if ($reference === null) {
            throw new DomainException('This model has no compatible prepared Train reference. Prepare and verify it before enabling the reader.');
        }
        $at = CarbonImmutable::now('UTC');
        if ($game->start_time_utc !== null) {
            $at = $at->min(CarbonImmutable::parse($game->start_time_utc, 'UTC'));
        }
        $reader = app(NhlCustomGamePredictionInputs::class);
        $record = $participants ?? $reader->anticipatedParticipants($game, $storedBoxscore || in_array($game->game_state, ['OFF', 'FINAL'], true), $overrides);
        $boundary = $reader->preparedContextBoundary((int) $model->id, $game, $record, $at);
        $historicalCutoff = $seasonOracle
            ? CarbonImmutable::parse(substr((string) $game->game_date, 0, 10), 'America/Toronto')->startOfDay()->utc()->toDateTimeString()
            : null;
        $population = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('reference_id', $reference->id)
            ->where('kind', 'pregame')->where('status', 'prepared')->where('stale', false)->where('season_id', '<=', $game->season_id)
            ->when($populationId !== null, fn ($q) => $q->where('id', $populationId))
            ->where('source_cutoff_at', '<=', $boundary)->orderByDesc('source_cutoff_at')->orderByDesc('id')->first() ?? $reference;
        if ($populationId !== null && (int) $population->id !== $populationId) {
            throw new DomainException('Saved historical population is newer than the usable context. Prepare its matching cutoff.');
        }
        $players = array_values(array_unique(array_merge(array_map('intval', array_keys($record['players'])),
            array_map('intval', array_filter($record['starters'] ?? [])))));
        $source = $seasonOracle ? $reference : $population;
        $state = $storage->state((int) $source->id, json_decode($source->checkpoint, true, flags: JSON_THROW_ON_ERROR), $players,
            [(int) $game->away_team_id, (int) $game->home_team_id]);
        if ($historicalCutoff !== null) {
            $global = $this->globalBefore((int) $reference->id, $historicalCutoff);
            if ($global !== null) {
                foreach (['teamSeason', 'teamRecent', 'pkDefenseSeasons'] as $field) {
                    $state[$field] = $global[$field];
                }
                $state['metadata'] = array_replace($state['metadata'] ?? [], $global['metadata']);
            }
        }
        $state['metadata']['prediction_season'] = (string) $game->season_id;
        $reader->restoreCheckpointState($state);
        if ($this->pendingSources($model, $population) !== []) {
            throw new DomainException('Prepared history is awaiting source verification.');
        }
        if ($this->pendingSources($model, $population, true) !== []) {
            throw new DomainException('Prepared history is awaiting source verification.');
        }
        $input = $reader->preparedPredictionInput($game, $record, $seasonOracle ? $at->toDateTimeString() : $population->source_cutoff_at,
            (int) $reference->id, $this,
            $historicalCutoff ?? $population->source_cutoff_at, $allowEmptyTeams);
        $input['prepared_reference_id'] = (int) $reference->id;
        $input['prepared_population_id'] = (int) $population->id;
        $fingerprint = hash('sha256', json_encode([$definition, $reference->id, $population->id, $input], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

        return ['game' => $game, 'model' => $model, 'input' => $input, 'metadata' => $reader->metadata(),
            'source_fingerprint' => $fingerprint,
            'reference_id' => (int) $reference->id, 'population_id' => (int) $population->id];
    }

    /** Match the season oracle's prior-date boundary without consuming another game's same-day result. */
    private function globalBefore(int $referenceId, string $cutoff): ?array
    {
        $row = DB::table(NhlPreparedPredictionStorage::LINKS.' as link')
            ->join(NhlPreparedPredictionStorage::BUILDS.' as owner', 'owner.id', '=', 'link.build_id')
            ->where('link.role', 'history_global')->where('link.part', 0)->where('link.boundary', '<', $cutoff)
            ->where('owner.status', 'prepared')->where('owner.stale', false)
            ->where(fn ($query) => $query->whereIn('owner.id', $this->referenceFamily($referenceId))
                ->orWhereIn('owner.reference_id', $this->referenceFamily($referenceId)))
            ->orderByDesc('link.boundary')->orderByDesc('link.source_game_id')->orderByDesc('link.id')
            ->first(['link.build_id', 'link.entity_id']);

        return $row === null ? null : $this->expandGlobal(app(NhlPreparedPredictionStorage::class)
            ->get((int) $row->build_id, 'history_global', 'global:'.$row->entity_id));
    }

    /** Return saved goalie diagnostics without rebuilding a model-wide rating inside a prediction. */
    public function goalieRatings(NhlModelRun $model): ?array
    {
        $reference = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('model_run_id', $model->id)
            ->where('kind', 'reference')->where('definition_hash', $this->definition($model))
            ->where('status', 'prepared')->where('stale', false)->orderByDesc('id')->first();

        return $reference === null ? null : app(NhlPreparedPredictionStorage::class)->get((int) $reference->id, 'goalies', 'ratings');
    }

    /** Assemble target labels and H2H from saved team facts, without another historical calculation. */
    public function matchup(int $populationId, object $game): array
    {
        $build = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $populationId)
            ->where('kind', 'pregame')->where('status', 'prepared')->where('stale', false)->first();
        if ($build === null) {
            throw new DomainException('Prepared Matchup facts are unavailable for the selected population.');
        }
        $result = ['through_date' => CarbonImmutable::parse($build->source_cutoff_at, 'UTC')
            ->setTimezone('America/Toronto')->subDay()->toDateString(), 'head_to_head_limit' => 10, 'expected_pending' => false];
        foreach (['away' => 'home', 'home' => 'away'] as $venue => $other) {
            $team = (int) $game->{$venue.'_team_id'};
            $forms = app(NhlPreparedPredictionStorage::class)->get($populationId, 'team_form', 'team:'.$team);
            $form = $forms[$venue];
            foreach (['xgf_gp', 'xga_gp'] as $key) {
                if (! is_numeric($form[$key] ?? null) || ! is_numeric($form['scoring_trend'][$key]['value'] ?? null)) {
                    throw new DomainException('Prepared Matchup '.$key.' is unavailable for '.$game->{$venue.'_team_abbrev'}.'. Inspect its historical shot scoring.');
                }
            }
            $meetings = collect($forms['meetings'][$game->{$other.'_team_id'}] ?? []);
            $form['h2h_gp'] = $meetings->count();
            $form['h2h_wins'] = $meetings->where('win', true)->count();
            $form['h2h_otl'] = $meetings->where('otl', true)->count();
            $form['h2h_losses'] = $meetings->count() - $form['h2h_wins'] - $form['h2h_otl'];
            $result[$venue] = ['team_id' => $team, 'team_abbrev' => $game->{$venue.'_team_abbrev'}, 'form' => $form];
        }

        return $result;
    }

    /** Read compact preparation counts and checkpoints; never calculate or dispatch from a health GET. */
    public function summary(NhlModelRun $model): array
    {
        $available = app(NhlPreparedPredictionStorage::class)->available();
        $out = ['model_id' => (int) $model->id, 'model_name' => $model->name, 'available' => $available,
            'test_season' => $model->target_season_id,
            'build_enabled' => $this->buildEnabled($model),
            'mode' => data_get($model->run_config, 'prepared_prediction_inputs.mode', 'legacy'), 'builds' => [],
            'control_url' => route('admin.nhl-sat-models.prepared-inputs', $model), 'complete_games' => null,
            'requested_games' => null, 'eligible_games' => null, 'engine_complete_games' => null, 'parity' => null];
        if (! $available) {
            return $out;
        }
        $definition = $this->definition($model);
        $out['builds'] = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('model_run_id', $model->id)
            ->orderByDesc('id')->limit(12)->get(['id', 'reference_id', 'kind', 'status', 'stale', 'phase', 'cursor', 'total', 'definition_hash',
                'nhl_game_id', 'source_cutoff_at', 'last_error', 'published_at', 'updated_at', 'metadata'])->map(function ($row) use ($definition, $model): object {
                    $metadata = json_decode($row->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                    $row->progress = array_intersect_key($metadata['progress'] ?? [], array_flip([
                        'collected_games', 'history_games', 'pending_games', 'changed_games', 'fit_rebuilds', 'history_replays']));
                    if (($metadata['source_reconciliation_pending'] ?? []) !== []) {
                        $row->progress['changed_games'] = max($row->progress['changed_games'] ?? 0, count($metadata['source_reconciliation_pending']));
                    }
                    $row->history_snapshot = $metadata['history_snapshot'] ?? null;
                    $row->delivery = array_intersect_key($metadata['delivery'] ?? [], array_flip([
                        'generation', 'state', 'phase', 'started_at', 'deadline_at', 'finished_at',
                        'recoveries', 'recovered_at', 'recovery_reason', 'error']));
                    $row->deferred_source_game_ids = $metadata['deferred_source_game_ids'] ?? [];
                    if ($row->deferred_source_game_ids !== []) {
                        $row->progress['changed_games'] = max($row->progress['changed_games'] ?? 0, count($row->deferred_source_game_ids));
                    }
                    unset($row->metadata);
                    $row->stale = $row->stale || $row->definition_hash !== $definition;
                    if ($row->stale) {
                        $row->status = 'superseded';
                        $replacement = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('model_run_id', $model->id)
                            ->where('kind', $row->kind)->where('nhl_game_id', $row->nhl_game_id)->where('definition_hash', $definition)
                            ->where('source_cutoff_at', $row->source_cutoff_at)->where('stale', false)->where('id', '>', $row->id)
                            ->orderByDesc('id')->value('id');
                        $row->last_error = ($row->last_error ?: 'Saved source evidence changed.').($replacement ? ' Replaced by build #'.$replacement.'.' : ' Awaiting replacement admission.');
                    }
                    unset($row->definition_hash);

                    return $row;
                })->all();
        $scope = DB::table(NhlPreparedPredictionStorage::LINKS.' as link')
            ->join(NhlPreparedPredictionStorage::BUILDS.' as owner', 'owner.id', '=', 'link.build_id')
            ->where('owner.model_run_id', $model->id)->where('link.role', 'game_manifest')->where('link.part', 0);
        $out['requested_games'] = (clone $scope)->distinct()->count('link.entity_id');
        $season = $model->pregameUpdateSeasonId();
        $out['complete_games'] = $season === null ? 0 : (clone $scope)->where('owner.definition_hash', $definition)
            ->where('owner.status', 'prepared')->where('owner.stale', false)->where('link.verified', true)
            ->whereExists(fn ($game) => $game->selectRaw('1')->from('nhl_games')
                ->whereColumn('nhl_games.nhl_game_id', 'link.entity_id')->where('season_id', $season)->where('game_type', 2)
                ->where(fn ($state) => $state->whereIn('game_state', ['OFF', 'FINAL'])->orWhereDate('game_date', now('America/Toronto')->toDateString())))
            ->distinct()->count('link.entity_id');
        $out['eligible_games'] = $season === null ? 0 : DB::table('nhl_games')->where('season_id', $season)->where('game_type', 2)
            ->where(fn ($query) => $query->whereIn('game_state', ['OFF', 'FINAL'])
                ->orWhereDate('game_date', now('America/Toronto')->toDateString()))->count();
        $out['engine_complete_games'] = $season === null ? 0 : DB::table(NhlPreparedPredictionStorage::BUILDS.' as engine')
            ->join(NhlPreparedPredictionStorage::BUILDS.' as population', 'population.id', '=', 'engine.reference_id')
            ->join(NhlPreparedPredictionStorage::BUILDS.' as train', 'train.id', '=', 'population.reference_id')
            ->join('nhl_games as game', 'game.nhl_game_id', '=', 'engine.nhl_game_id')
            ->where('engine.model_run_id', $model->id)->where('engine.kind', 'engine')->where('engine.definition_hash', $definition)
            ->where('engine.metadata->engine_input_version', NhlPregameEngineInputs::VERSION)
            ->where('game.season_id', $season)->where('game.game_type', 2)
            ->where(fn ($q) => $q->whereIn('game.game_state', ['OFF', 'FINAL'])->orWhereDate('game.game_date', now('America/Toronto')->toDateString()))
            ->where('engine.status', 'prepared')->where('engine.stale', false)
            ->where('population.status', 'prepared')->where('population.stale', false)
            ->where('train.status', 'prepared')->where('train.stale', false)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from(NhlPreparedPredictionStorage::BUILDS.' as newer')
                ->whereColumn('newer.model_run_id', 'engine.model_run_id')->whereColumn('newer.nhl_game_id', 'engine.nhl_game_id')
                ->where('newer.kind', 'engine')->where('newer.stale', false)->whereColumn('newer.id', '>', 'engine.id'))
            ->distinct()->count('engine.nhl_game_id');
        $reference = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('model_run_id', $model->id)->where('kind', 'reference')
            ->where('definition_hash', $definition)->where('status', 'prepared')->where('stale', false)->orderByDesc('id')->first(['metadata', 'definition_hash']);
        $out['parity'] = $reference === null ? null : data_get(json_decode($reference->metadata ?? '{}', true), 'parity');
        if ($out['parity'] !== null) {
            $out['parity']['games'] = $this->validParityGames($reference);
        }
        $latest = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('model_run_id', $model->id)->where('kind', 'pregame')
            ->where('definition_hash', $definition)->where('stale', false)->orderByDesc('id')->first(['metadata']);
        $metadata = $latest === null ? [] : json_decode($latest->metadata ?? '{}', true);
        $out['team_issues'] = array_filter($metadata['team_issues'] ?? []);
        $out['source_quality_gaps'] = $metadata['source_quality_gaps'] ?? null;
        $examples = $metadata['source_examples'] ?? [];
        $games = $examples === [] ? collect() : DB::table('nhl_games')->whereIn('nhl_game_id', array_keys($examples))
            ->get(['nhl_game_id', 'game_date', 'home_team_abbrev', 'away_team_abbrev'])->keyBy('nhl_game_id');
        $out['findings'] = [];
        foreach ($examples as $id => $detail) {
            $game = $games->get($id);
            $out['findings'][] = ['game_id' => (int) $id, 'date' => $game->game_date ?? null,
                'matchup' => $game === null ? null : $game->away_team_abbrev.' @ '.$game->home_team_abbrev, ...$detail];
        }
        $out['changed_at'] = data_get($model->run_config, 'prepared_prediction_inputs.changed_at', '');
        $admission = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('model_run_id', $model->id)
            ->where('definition_hash', $definition)->where('stale', false)->whereNotNull('metadata->test_admission')
            ->orderByDesc('id')->first(['id', 'status', 'metadata']);
        $out['test_admission'] = $admission === null ? null : [
            ...data_get(json_decode($admission->metadata, true, flags: JSON_THROW_ON_ERROR), 'test_admission'),
            'build_id' => (int) $admission->id, 'status' => $admission->status,
        ];

        return $out;
    }

    /** A ready population does not certify games whose required descriptive fields are missing. */
    private function verifyManifests(int $buildId, array $metadata): void
    {
        $blocked = array_keys(array_filter($metadata['team_issues'] ?? []));
        $query = DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $buildId)->where('role', 'game_manifest');
        $query->whereExists(fn ($game) => $game->selectRaw('1')->from('nhl_games')
            ->whereColumn('nhl_games.nhl_game_id', NhlPreparedPredictionStorage::LINKS.'.entity_id')
            ->whereIn('home_team_id', $metadata['prepared_team_ids'] ?? [])->whereIn('away_team_id', $metadata['prepared_team_ids'] ?? []));
        if ($blocked !== []) {
            $query->whereNotExists(fn ($game) => $game->selectRaw('1')->from('nhl_games')
                ->whereColumn('nhl_games.nhl_game_id', NhlPreparedPredictionStorage::LINKS.'.entity_id')
                ->where(fn ($teams) => $teams->whereIn('home_team_id', $blocked)->orWhereIn('away_team_id', $blocked)));
        }
        $query->update(['verified' => true]);
    }

    /** Explicit admin controls never enable a production reader without matching measured parity evidence. */
    public function configure(NhlModelRun $model, bool $enabled, string $mode, bool $retry = false, bool $prepareTest = false): void
    {
        if (! app(NhlPreparedPredictionStorage::class)->available()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['prepared_inputs' => 'Install the prepared-input migration first.']);
        }
        if (! in_array($mode, ['legacy', 'shadow', 'prepared'], true)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['mode' => 'Unknown prepared input mode.']);
        }
        if ($prepareTest && (! $enabled || $model->target_season_id === null)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['prepare_test' => 'Enable preparation on a model with a Test season first.']);
        }
        if ($mode === 'prepared') {
            $reference = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('model_run_id', $model->id)
                ->where('kind', 'reference')->where('definition_hash', $this->definition($model))->where('status', 'prepared')->where('stale', false)
                ->orderByDesc('id')->first(['metadata', 'definition_hash']);
            $parity = $reference === null ? [] : data_get(json_decode($reference->metadata ?? '{}', true), 'parity', []);
            $verified = $reference === null ? [] : $this->validParityGames($reference);
            if ($model->target_season_id !== null) {
                $required = DB::table('nhl_games')->where('season_id', $model->target_season_id)->where('game_type', 2)
                    ->whereIn('game_state', ['OFF', 'FINAL'])->pluck('nhl_game_id')->map('intval')->all();
                $enough = $required !== [] && array_diff($required, $verified) === [];
            } else {
                $enough = count($verified) >= 20;
            }
            if (! $enough || ($parity['failures'] ?? 0) > 0) {
                throw \Illuminate\Validation\ValidationException::withMessages(['mode' => 'Matching input and outcome parity must pass before switching this model.']);
            }
            if (! NhlSatPregameWorkspace::isPilot($model)) {
                $pilot = app(NhlSatPregameWorkspace::class)->pilot();
                $proof = $pilot === null ? null : DB::table(NhlPreparedPredictionStorage::BUILDS)->where('model_run_id', $pilot->id)
                    ->where('kind', 'reference')->where('definition_hash', $this->definition($pilot))->where('status', 'prepared')->where('stale', false)
                    ->orderByDesc('id')->first(['metadata', 'definition_hash']);
                $pilotGames = $proof === null ? [] : $this->validParityGames($proof);
                $required = $pilot?->target_season_id === null ? [] : DB::table('nhl_games')->where('season_id', $pilot->target_season_id)
                    ->where('game_type', 2)->whereIn('game_state', ['OFF', 'FINAL'])->pluck('nhl_game_id')->map('intval')->all();
                if ($required === [] || array_diff($required, $pilotGames) !== []
                    || data_get(json_decode($proof?->metadata ?? '{}', true), 'parity.failures', 0) > 0) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['mode' => 'Verify the complete Sep2026 Test season before enabling another model.']);
                }
            }
        }
        DB::transaction(function () use ($model, $enabled, $mode, $retry, $prepareTest): void {
            $locked = NhlModelRun::query()->whereKey($model->id)->lockForUpdate()->firstOrFail();
            $config = $locked->run_config ?? [];
            $config['prepared_prediction_inputs'] = ['build_enabled' => $enabled, 'mode' => $mode,
                'prepare_test' => $prepareTest || $this->testSeasonRequested($locked),
                'changed_at' => now()->utc()->format('Y-m-d\TH:i:s.u\Z')];
            $locked->timestamps = false;
            $locked->update(['run_config' => $config]);
            if (! $enabled) {
                DB::table(NhlPreparedPredictionStorage::BUILDS)->where('model_run_id', $model->id)->whereIn('status', ['queued', 'running', 'waiting'])
                    ->update(['status' => 'paused', 'updated_at' => now()]);
            } else {
                DB::table(NhlPreparedPredictionStorage::BUILDS)->where('model_run_id', $model->id)->where('stale', false)
                    ->whereIn('status', $retry ? ['paused', 'failed'] : ['paused'])
                    ->update(['status' => 'queued', 'last_error' => null, 'updated_at' => now()]);
                $ids = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('model_run_id', $model->id)
                    ->where('stale', false)->where(fn ($query) => $query->whereIn('status', ['queued', 'running'])
                    ->orWhere(fn ($admission) => $admission->where('status', 'prepared')->where('metadata->test_admission->complete', false)))
                    ->pluck('id');
                foreach ($ids as $id) {
                    $this->dispatchBuild((int) $id);
                }
                if (data_get($config, 'prepared_prediction_inputs.prepare_test', false)) {
                    \App\Jobs\CoordinateNhlPregameWorkstreamsJob::dispatch((int) $model->id)->afterCommit();
                    \App\Jobs\QueueNhlPreparedPredictionInputsJob::dispatch((int) $model->id, null, null, true)->afterCommit();
                }
                $season = $locked->pregameUpdateSeasonId();
                $game = DB::table('nhl_games')->where('season_id', $season)->where('game_type', 2)
                    ->whereDate('game_date', '<=', now('America/Toronto')->toDateString())
                    ->orderByDesc('game_date')->orderByDesc('nhl_game_id')->first(['nhl_game_id']);
                if ($game !== null) {
                    \App\Jobs\QueueNhlPreparedPredictionInputsJob::dispatch((int) $model->id, (int) $game->nhl_game_id)->afterCommit();
                }
            }
        });
    }

    /** Shadow comparisons record evidence while returning the original prediction unchanged. */
    public function compare(NhlModelRun $model, object $game, array $baseline, bool $storedBoxscore = false, array $overrides = [], bool $seasonOracle = false): void
    {
        try {
            $candidate = $this->forecast($model, $game, $storedBoxscore, $overrides, $seasonOracle);
            $contract = new NhlPreparedPredictionContract;
            $input = $contract->compare($contract->values($baseline['input']), $contract->values($candidate['input']));
            $outcome = $contract->compare($contract->outcomes($baseline['prediction']), $contract->outcomes($candidate['prediction']));
            $referenceId = $candidate['input']['prepared_reference_id'];
            $populationId = $candidate['input']['prepared_population_id'];
            DB::transaction(function () use ($referenceId, $populationId, $game, $input, $outcome): void {
                $reference = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $referenceId)->lock(NhlPreparedPredictionStorage::buildLock())->first();
                $metadata = json_decode($reference->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                $parity = $metadata['parity'] ?? ['games' => [], 'failures' => 0, 'failed_games' => [], 'examples' => []];
                if ($input['matches'] && $outcome['matches']) {
                    $parity['games'] = array_values(array_unique([...$parity['games'], (int) $game->nhl_game_id]));
                    unset($parity['failed_games'][$game->nhl_game_id]);
                    $parity['last_error'] = null;
                    $population = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($populationId);
                    $parity['evidence'][$game->nhl_game_id] = ['population_id' => $populationId,
                        'source_signature' => $population->source_signature];
                } else {
                    $parity['games'] = array_values(array_diff($parity['games'], [(int) $game->nhl_game_id]));
                    $parity['failed_games'][$game->nhl_game_id] = true;
                    $parity['examples'] = array_slice([...$parity['examples'], ['game_id' => $game->nhl_game_id,
                        'input' => $input, 'outcome' => $outcome]], -10);
                }
                $parity['failures'] = count($parity['failed_games']);
                $parity['contract_version'] = NhlPreparedPredictionContract::VERSION;
                $metadata['parity'] = $parity;
                DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $referenceId)
                    ->update(['metadata' => json_encode($metadata, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            });
        } catch (\Throwable $error) {
            // A validation candidate cannot interrupt the existing, authoritative calculation.
            try {
                if (app(NhlPreparedPredictionStorage::class)->available()) {
                    DB::transaction(function () use ($model, $game, $error): void {
                        $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('model_run_id', $model->id)
                            ->where('kind', 'reference')->where('definition_hash', $this->definition($model))
                            ->where('status', 'prepared')->where('stale', false)->orderByDesc('id')->lock(NhlPreparedPredictionStorage::buildLock())->first();
                        if ($row === null) {
                            return;
                        }
                        $metadata = json_decode($row->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                        $parity = $metadata['parity'] ?? ['games' => [], 'failed_games' => [], 'examples' => []];
                        $parity['games'] = array_values(array_diff($parity['games'], [(int) $game->nhl_game_id]));
                        $parity['failed_games'][$game->nhl_game_id] = true;
                        $parity['failures'] = count($parity['failed_games']);
                        $parity['last_error'] = 'Game '.$game->nhl_game_id.': '.mb_substr($error->getMessage(), 0, 1000);
                        $metadata['parity'] = $parity;
                        DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $row->id)
                            ->update(['metadata' => json_encode($metadata, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
                    });
                }
            } catch (\Throwable $recordingError) {
                report($recordingError);
            }
        }
    }

    /** A source correction invalidates comparison proof without erasing its historical audit evidence. */
    private function validParityGames(object $reference): array
    {
        $parity = data_get(json_decode($reference->metadata ?? '{}', true), 'parity', []);
        if (($parity['contract_version'] ?? null) !== NhlPreparedPredictionContract::VERSION) {
            return [];
        }
        $evidence = $parity['evidence'] ?? [];
        $ids = array_values(array_unique(array_column($evidence, 'population_id')));
        $populations = $ids === [] ? collect() : DB::table(NhlPreparedPredictionStorage::BUILDS)->whereIn('id', $ids)
            ->where('status', 'prepared')->where('stale', false)->where('definition_hash', $reference->definition_hash)
            ->get(['id', 'source_signature'])->keyBy('id');

        return array_values(array_filter(array_map('intval', $parity['games'] ?? []), function (int $id) use ($evidence, $populations): bool {
            $proof = $evidence[$id] ?? null;

            return $proof !== null && $populations->get($proof['population_id'])?->source_signature === $proof['source_signature'];
        }));
    }
}
