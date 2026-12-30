<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\NhlGamePredictionPreparing;
use App\Jobs\PrepareNhlGamePredictionJob;
use App\Models\NhlModelRun;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Shared default game calculation and compatibility view of the EV/PP/PK engine. */
class NhlCustomGameForecast
{
    private int $nextPreparationDelay = 15;

    private const CHECKPOINT_FORMAT = 1;

    private const CHECKPOINT_PART_BYTES = 524288;

    private const CHECKPOINT_VALUE_BYTES = 32768;

    private const CHECKPOINT_DATE_CLASSES = [
        \DateTime::class,
        \DateTimeImmutable::class,
        \Carbon\Carbon::class,
        \Carbon\CarbonImmutable::class,
        \Illuminate\Support\Carbon::class,
    ];

    /** Resolve the selected complete model, defaulting explicitly to SAT_V2. */
    public function model(?int $id = null, ?string $season = null): NhlModelRun
    {
        $query = NhlModelRun::query()->where('model_family', 'sat')->where('status', 'complete');
        $model = $id === null
            ? $query->whereRaw('LOWER(name) = ?', [mb_strtolower((string) config('nhl-custom-prediction.default_model_name', 'sat_v2'))])->orderByDesc('id')->first()
            : $query->find($id);
        $eligible = static fn (NhlModelRun $candidate): bool => $candidate->train_season_ids !== []
            && $candidate->train_season_ids !== null && ($season === null || max($candidate->train_season_ids) < $season);
        if ($id === null && ($model === null || ! $eligible($model))) {
            $model = NhlModelRun::query()->where('model_family', 'sat')->where('status', 'complete')
                ->orderByDesc('id')->get()->first($eligible);
        }
        if ($model === null || ! $eligible($model)) {
            throw ValidationException::withMessages(['sat_model_run_id' => 'Build the selected SAT model before predicting games.']);
        }

        return $model;
    }

    /** Read ready inputs or queue their game-owned preparation work without replaying history in HTTP. */
    public function predict(int $gameId, ?int $modelId = null, bool $storedBoxscore = false, array $rosterOverrides = []): array
    {
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
        abort_if($game === null, 404);
        $model = $this->model($modelId, (string) $game->season_id);
        $forecast = app(NhlPregameEngineInputs::class)->read($model, $game, $storedBoxscore, $rosterOverrides);
        $forecast['prediction'] = app(NhlCustomGamePredictionEngine::class)->predict($forecast['input']);
        if (! $storedBoxscore && $rosterOverrides === []) {
            $lineups = [];
            foreach ($forecast['input']['teams'] as $team) {
                $lineups[(int) $team['id']] = $team['lineup'];
            }
            app(NhlAnticipatedLineupImporter::class)->publishGeneratedLineups($game, ['lineups' => $lineups]);
        }

        return $forecast;
    }

    /** Explicit legacy research oracle; never selected by operational predictions or a cache miss. */
    public function legacyPredict(int $gameId, ?int $modelId = null, bool $storedBoxscore = false, array $rosterOverrides = []): array
    {
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
        abort_if($game === null, 404);
        $model = $this->model($modelId, (string) $game->season_id);
        if (app(NhlPreparedPredictionInputs::class)->enabled($model)) {
            $forecast = app(NhlPreparedPredictionInputs::class)->forecast($model, $game, $storedBoxscore, $rosterOverrides);
            if (! $storedBoxscore && $rosterOverrides === []) {
                $lineups = [];
                foreach ($forecast['input']['teams'] as $team) {
                    $lineups[(int) $team['id']] = $team['lineup'];
                }
                app(NhlAnticipatedLineupImporter::class)->publishGeneratedLineups($game, ['lineups' => $lineups]);
            }

            return $forecast;
        }
        [$key, $fingerprint] = $this->preparationIdentity($game, $model, $storedBoxscore, $rosterOverrides);
        $cached = Cache::get($key);
        $storedInput = Cache::get($key.':input:'.$gameId);
        $hasError = is_array($cached) && isset($cached['errors'][$gameId]);
        if (! is_array($cached) || ($cached['fingerprint'] ?? null) !== $fingerprint
            || (! $hasError && (! is_array($storedInput) || ($storedInput['fingerprint'] ?? null) !== $fingerprint))) {
            if (is_array($cached) && ($cached['fingerprint'] ?? null) !== $fingerprint) {
                Cache::forget($key);
            }
            $error = Cache::get($key.':error');
            if (is_array($error) && ($error['fingerprint'] ?? null) === $fingerprint) {
                throw new DomainException($error['message']);
            }
            if (is_array($cached) && ($cached['fingerprint'] ?? null) === $fingerprint && ! $hasError) {
                Cache::forget($key);
            }
            $tracked = DB::table('nhl_game_prediction_run_games')->where('nhl_game_id', $gameId)
                ->whereIn('status', ['queued', 'running'])->exists();
            if (! $tracked && Cache::add($key.':queued', true, $this->preparationLifetime())) {
                try {
                    PrepareNhlGamePredictionJob::dispatch($gameId, (int) $model->id, $storedBoxscore, $rosterOverrides);
                } catch (\Throwable $error) {
                    Cache::forget($key.':queued');
                    throw $error;
                }
            }
            throw new NhlGamePredictionPreparing($gameId, 'preparing', 0);
        }
        if ($hasError) {
            throw new DomainException($cached['errors'][$gameId]);
        }
        $input = $storedInput['input'] ?? null;
        if ($input === null) {
            throw new DomainException($cached['errors'][$gameId] ?? 'The scheduled game has no prepared inputs.');
        }

        if (! $storedBoxscore && $rosterOverrides === []) {
            $lineups = [];
            foreach ($input['teams'] ?? [] as $team) {
                if (isset($team['id'], $team['lineup'])) {
                    $lineups[(int) $team['id']] = $team['lineup'];
                }
            }
            app(NhlAnticipatedLineupImporter::class)->publishGeneratedLineups($game, ['lineups' => $lineups]);
        }

        $forecast = ['game' => $game, 'model' => $model, 'input' => $input,
            'metadata' => $cached['metadata'], 'source_fingerprint' => $fingerprint,
            'prediction' => app(NhlCustomGamePredictionEngine::class)->predict($input)];
        if (data_get($model->run_config, 'prepared_prediction_inputs.mode') === 'shadow') {
            app(NhlPreparedPredictionInputs::class)->compare($model, $game, $forecast, $storedBoxscore, $rosterOverrides);
        }

        return $forecast;
    }

    /** Check saved Pregame readiness; a missing input requests its worker and never advances history here. */
    public function advancePreparation(int $gameId, int $modelId, bool $storedBoxscore = false, array $rosterOverrides = []): bool
    {
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
        if ($game === null) {
            throw new DomainException('The prediction game no longer exists.');
        }
        $model = $this->model($modelId, (string) $game->season_id);
        try {
            app(NhlPregameEngineInputs::class)->read($model, $game, $storedBoxscore, $rosterOverrides);

            return true;
        } catch (NhlGamePredictionPreparing) {
            return false;
        }
    }

    /** Explicit legacy oracle preparation retained only for historical validation. */
    public function advanceLegacyPreparation(int $gameId, int $modelId, bool $storedBoxscore = false, array $rosterOverrides = []): bool
    {
        $this->nextPreparationDelay = 15;
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
        if ($game === null) {
            throw new DomainException('The prediction game no longer exists.');
        }
        $model = $this->model($modelId, (string) $game->season_id);
        if (app(NhlPreparedPredictionInputs::class)->enabled($model)) {
            // Durable inputs are read during calculation; no historical preparation job is admitted.
            return true;
        }
        $key = $this->preparationKey($game, $model, $storedBoxscore, $rosterOverrides);
        $lock = Cache::lock($key.':lock', 180);
        if (! $lock->get()) {
            return false;
        }
        try {
            $ready = Cache::get($key);
            if (is_array($ready) && isset($ready['fingerprint'])) {
                Cache::forget($key.':queued');

                return true;
            }
            $work = $this->readPreparationCheckpoint($key);
            if (! is_array($work)) {
                // Commit admission before resolving a roster, context, or historical input.
                $work = ['fingerprint' => '', 'phase' => 'evidence', 'lineups' => [], 'errors' => []];
                $this->writePreparationCheckpoint($key, $work);
                $this->nextPreparationDelay = 0;

                return false;
            }
            $fingerprint = $work['fingerprint'];
            // Convert a matching legacy object before doing more work: do not hold old/new pages together.
            if (($work['_checkpoint_legacy'] ?? false) === true) {
                $this->writePreparationCheckpoint($key, $work);
                Cache::put($key.':queued', true, $this->preparationLifetime());
                $this->nextPreparationDelay = 0;

                return false;
            }
            if ($work['phase'] === 'evidence') {
                [, $work['fingerprint'], $work['identity']] = $this->preparationIdentity($game, $model, $storedBoxscore, $rosterOverrides);
                $work['phase'] = 'lineups';
                $historyKey = $this->historicalPreparationKey($gameId, (int) $model->id, $storedBoxscore);
                $historyManifest = Cache::get($historyKey.':work');
                if (is_array($historyManifest)
                    && ($historyManifest['historical_fingerprint'] ?? null) === $work['identity']['history']) {
                    $history = $this->readPreparationCheckpoint($historyKey);
                    if (isset($history['reader'])) {
                        $work['reader'] = $history['reader'];
                        $work['phase'] = 'refresh_lineups';
                    }
                }
                $this->nextPreparationDelay = 0;
            } elseif (in_array($work['phase'], ['lineups', 'refresh_lineups'], true)) {
                $refresh = $work['phase'] === 'refresh_lineups';
                $finished = in_array($game->game_state, ['OFF', 'FINAL'], true);
                unset($work['errors'][$gameId]);
                try {
                    $record = app(NhlCustomGamePredictionInputs::class)->anticipatedParticipants($game,
                        $storedBoxscore || $finished, $finished ? [] : $rosterOverrides);
                    if (! $storedBoxscore && ! $finished && $rosterOverrides === []) {
                        app(NhlAnticipatedLineupImporter::class)->publishGeneratedLineups($game, $record);
                    }
                    $work['lineups'][$gameId] = $record;
                } catch (DomainException $error) {
                    $work['errors'][$gameId] = $error->getMessage();
                }
                $work['phase'] = $refresh ? 'refresh_targets' : 'context';
                $this->nextPreparationDelay = 0;
            } elseif ($work['phase'] === 'context') {
                // Read usable committed data first. Owning runs are not prediction dependencies.
                $reader = app(NhlCustomGamePredictionInputs::class);
                $reader->beginQueuedForecast((int) $model->id, (string) $game->game_date, $work['lineups'], $gameId);
                $reader->setHistoricalReferenceIdentity($work['identity']['history'] ?? $work['fingerprint']);
                $work['reader'] = $reader;
                $work['phase'] = 'inputs';
                $this->nextPreparationDelay = 0;
            } elseif ($work['phase'] === 'refresh_targets') {
                if (! isset($work['errors'][$gameId])) {
                    $work['reader']->refreshQueuedForecastTargets($work['lineups']);
                }
                $work['phase'] = 'inputs';
                $this->nextPreparationDelay = 0;
            } else {
                $step = $work['reader']->advanceQueuedForecast();
                $this->nextPreparationDelay = 0;
                $work['checkpoint'] = ['phase' => $step['phase'], 'cursor' => $step['cursor']];
                if ($step['complete']) {
                    [, $currentFingerprint, $currentIdentity] = $this->preparationIdentity($game, $model, $storedBoxscore, $rosterOverrides);
                    if ($currentFingerprint !== $fingerprint) {
                        $previousIdentity = $work['identity'] ?? null;
                        if (is_array($previousIdentity) && $previousIdentity['history'] === $currentIdentity['history']) {
                            $work['identity_changes'] = array_keys(array_diff_assoc($currentIdentity, $previousIdentity));
                            $work['fingerprint'] = $currentFingerprint;
                            $work['identity'] = $currentIdentity;
                            $work['phase'] = 'refresh_lineups';
                            $work['reader']->retainPreparedHistory();
                            $this->writePreparationCheckpoint($key, $work);
                            $this->nextPreparationDelay = 0;
                        } else {
                            // Legacy work has no separated source proof; retain its conservative validation.
                            $this->forgetPreparationCheckpoint($key);
                        }

                        return false;
                    }
                    $step['errors'] = array_replace($step['errors'], $work['errors']);
                    foreach ($step['inputs'] as $id => $input) {
                        if (! Cache::put($key.':input:'.$id, ['fingerprint' => $fingerprint, 'input' => $input], $this->preparationLifetime())) {
                            throw new \RuntimeException('Unable to publish prepared game inputs.');
                        }
                    }
                    $manifest = ['fingerprint' => $fingerprint, 'metadata' => $step['metadata'], 'errors' => $step['errors'],
                        'identity' => $currentIdentity];
                    // Keep the completed reader independently of ready inputs for later roster revisions.
                    $work['identity'] = $currentIdentity;
                    $work['phase'] = 'prepared';
                    $work['reader']->retainPreparedHistory();
                    $this->writePreparationCheckpoint($key, $work);
                    $history = $work;
                    unset($history['_checkpoint_manifest'], $history['_checkpoint_legacy']);
                    $this->writePreparationCheckpoint($this->historicalPreparationKey($gameId, (int) $model->id, $storedBoxscore),
                        $history, retainPreviousParts: true);
                    if (! Cache::put($key, $manifest, $this->preparationLifetime())) {
                        throw new \RuntimeException('Unable to publish prepared prediction inputs.');
                    }
                    Cache::forget($key.':queued');
                    Cache::forget($key.':error');

                    return true;
                }
            }
            $this->writePreparationCheckpoint($key, $work);
            Cache::put($key.':queued', true, $this->preparationLifetime());

            return false;
        } finally {
            $lock->release();
        }
    }

    /** Reuse the bounded serializer for an isolated, run-owned historical replay checkpoint.
     * @return array<string,mixed>|null
     */
    public function readSeasonCheckpoint(int $runId): ?array
    {
        return $this->readPreparationCheckpoint('nhl:season-evaluation:'.$runId);
    }

    /** Persist replay progress separately from operational prediction preparation.
     * @param  array<string,mixed>  $work
     */
    public function writeSeasonCheckpoint(int $runId, array $work): void
    {
        $this->writePreparationCheckpoint('nhl:season-evaluation:'.$runId, $work);
    }

    /** Restore bounded parts, deferring all other targets' saved context until their target phase.
     * @return array<string,mixed>|null
     */
    private function readPreparationCheckpoint(string $key, ?string $fingerprint = null): ?array
    {
        $manifest = Cache::get($key.':work');
        if (! is_array($manifest)) {
            return null;
        }
        if ($fingerprint !== null && ($manifest['fingerprint'] ?? null) !== $fingerprint) {
            return null;
        }
        if (! isset($manifest['checkpoint_format'])) {
            return [...$manifest, '_checkpoint_legacy' => true];
        }
        if ($manifest['checkpoint_format'] !== self::CHECKPOINT_FORMAT) {
            throw new DomainException('Unsupported prediction preparation checkpoint format.');
        }
        $state = $this->readCheckpointParts($manifest['groups']['core'] ?? []);
        $contexts = $manifest['groups']['contexts'] ?? [];
        $target = $manifest['target_game_id'] ?? null;
        if ($target !== null && isset($contexts[$target])) {
            $state['reader']['forecastWork']['contexts'][$target] = $this->readCheckpointParts($contexts[$target]);
        }
        $work = $state['work'];
        if (isset($state['reader'])) {
            $reader = app(NhlCustomGamePredictionInputs::class);
            $reader->restoreCheckpointState($state['reader']);
            $work['reader'] = $reader;
        }
        $work['_checkpoint_manifest'] = $manifest;

        return $work;
    }

    /** Commit new parts first and the small progress manifest last; failed writes retain prior progress.
     * @param  array<string,mixed>  $work
     */
    private function writePreparationCheckpoint(string $key, array $work, bool $retainPreviousParts = false): void
    {
        $started = hrtime(true);
        $previous = $work['_checkpoint_manifest'] ?? null;
        unset($work['_checkpoint_manifest'], $work['_checkpoint_legacy']);
        $reader = isset($work['reader']) ? $work['reader']->checkpointState() : null;
        unset($work['reader']);
        $contexts = $reader['forecastWork']['contexts'] ?? [];
        unset($reader['forecastWork']['contexts']);
        $generation = $key.':parts:'.\Illuminate\Support\Str::uuid();
        $groups = ['core' => $this->writeCheckpointParts($generation.':core', ['work' => $work, 'reader' => $reader]),
            'contexts' => $previous['groups']['contexts'] ?? []];
        foreach ($contexts as $id => $context) {
            $groups['contexts'][$id] = $this->writeCheckpointParts($generation.':context:'.$id, $context);
        }
        // Deferred contexts are immutable. Renew their parts without decoding them into the reader.
        foreach ($groups['contexts'] as $id => $parts) {
            if (array_key_exists($id, $contexts)) {
                continue;
            }
            foreach ($parts as $part) {
                $stored = Cache::get($part['key']);
                if ($stored === null || ! Cache::put($part['key'], $stored, $this->preparationLifetime())) {
                    throw new \RuntimeException('Unable to retain deferred prediction context checkpoint.');
                }
            }
        }
        $phase = $reader['forecastWork']['phase'] ?? $work['phase'];
        $cursor = $phase === 'fit' ? ($reader['forecastWork']['defense']['fitCursor'] ?? 0) : ($reader['forecastWork']['cursor'] ?? 0);
        $target = $phase === 'targets' ? ($reader['forecastWork']['targets'][$cursor]->nhl_game_id ?? null) : null;
        if (in_array($work['phase'], ['prepared', 'refresh_lineups', 'refresh_targets'], true)
            || ($work['phase'] === 'inputs' && $phase === 'complete')) {
            $target = $reader['forecastWork']['targets'][0]->nhl_game_id ?? $target;
        }
        $parts = array_merge($groups['core'], ...array_values($groups['contexts']));
        $diagnostics = ['phase' => $phase, 'cursor' => $cursor, 'target_identity_changes' => $work['identity_changes'] ?? [],
            'part_count' => count($parts), 'max_part_bytes' => max(array_column($parts, 'bytes')),
            'total_part_bytes' => array_sum(array_column($parts, 'bytes')),
            'peak_memory_bytes' => memory_get_peak_usage(true),
            'checkpoint_write_ms' => round((hrtime(true) - $started) / 1000000, 2),
            'saved_at' => now()->toIso8601String()];
        $stageProgress = $work['phase'] === 'season' && is_array($reader)
            ? $this->seasonCheckpointProgress($reader, $phase, $cursor) : [];
        $manifest = ['checkpoint_format' => self::CHECKPOINT_FORMAT, 'fingerprint' => $work['fingerprint'],
            'historical_fingerprint' => $work['identity']['history'] ?? null,
            'phase' => $work['phase'], 'checkpoint' => ['phase' => $phase, 'cursor' => $cursor, 'total' => match ($phase) {
                'collect' => count($reader['forecastWork']['training'] ?? []),
                'fit' => isset($reader['forecastWork']['defense']['fitKeys']) ? count($reader['forecastWork']['defense']['fitKeys']) : null,
                'history' => count($reader['forecastWork']['history'] ?? []),
                'targets' => count($reader['forecastWork']['targets'] ?? []),
                'player_history' => count($reader['forecastWork']['added_player_games'] ?? []),
                'player_references' => count($reader['forecastWork']['added_reference_games'] ?? []),
                default => null,
            }, ...$stageProgress],
            'target_game_id' => $target, 'groups' => $groups, 'diagnostics' => $diagnostics];
        if (! Cache::put($key.':work', $manifest, $this->preparationLifetime())) {
            throw new \RuntimeException('Unable to commit prediction preparation checkpoint.');
        }
        \Illuminate\Support\Facades\Log::info('Prediction preparation checkpoint saved', [
            'checkpoint_key' => $key, ...$diagnostics]);
        // No reader can hold this checkpoint lock concurrently; obsolete parts can now be removed.
        if (is_array($previous) && ! $retainPreviousParts) {
            $retained = array_fill_keys(array_column($parts, 'key'), true);
            foreach (array_merge($previous['groups']['core'], ...array_values($previous['groups']['contexts'])) as $part) {
                if (! isset($retained[$part['key']])) {
                    Cache::forget($part['key']);
                }
            }
        }
    }

    /** Encode a stream of small framed values; never serialize the full accumulated reader.
     * @return list<array{key:string,bytes:int,hash:string,compressed:bool}>
     */
    private function writeCheckpointParts(string $key, mixed $value): array
    {
        $parts = [];
        $buffer = '';
        foreach ($this->checkpointValues($value) as $record) {
            $encoded = serialize($record);
            $frame = pack('N', strlen($encoded)).$encoded;
            if (strlen($buffer) + strlen($frame) > self::CHECKPOINT_PART_BYTES && $buffer !== '') {
                $parts[] = $this->storeCheckpointPart($key.':'.count($parts), $buffer);
                $buffer = '';
            }
            $buffer .= $frame;
        }
        if ($buffer !== '') {
            $parts[] = $this->storeCheckpointPart($key.':'.count($parts), $buffer);
        }

        return $parts;
    }

    /** Partition arrays/objects recursively, keeping large strings out of any single serialization.
     * @param  list<int|string>  $path
     * @return \Generator<int,array{0:array,1:string,2:mixed}>
     */
    private function checkpointValues(mixed $value, array $path = []): \Generator
    {
        if ($value instanceof \DateTimeInterface && in_array($value::class, self::CHECKPOINT_DATE_CLASSES, true)) {
            yield [$path, 'datetime', ['class' => $value::class, 'time' => $value->format('Y-m-d H:i:s.uP'),
                'timezone' => $value->getTimezone()->getName()]];

            return;
        }
        $budget = 256;
        $bytes = self::CHECKPOINT_VALUE_BYTES;
        if ($this->smallCheckpointValue($value, $budget, $bytes)) {
            yield [$path, 'value', $value];
        } elseif (is_array($value) || $value instanceof \stdClass) {
            yield [$path, is_array($value) ? 'array' : 'object', null];
            foreach ($value as $index => $child) {
                yield from $this->checkpointValues($child, [...$path, $index]);
            }
        } elseif (is_string($value)) {
            for ($offset = 0, $length = strlen($value); $offset < $length; $offset += self::CHECKPOINT_VALUE_BYTES) {
                yield [$path, $offset === 0 ? 'value' : 'append', substr($value, $offset, self::CHECKPOINT_VALUE_BYTES)];
            }
        } else {
            throw new DomainException('Unsupported value in prediction preparation checkpoint at '
                .implode('.', $path).' ('.get_debug_type($value).').');
        }
    }

    /** Bound inspection before serializing a subtree, rather than first allocating an oversized string. */
    private function smallCheckpointValue(mixed $value, int &$budget, int &$bytes): bool
    {
        if (--$budget < 0) {
            return false;
        }
        if (is_array($value) || $value instanceof \stdClass) {
            foreach ($value as $child) {
                if (! $this->smallCheckpointValue($child, $budget, $bytes)) {
                    return false;
                }
            }
        } elseif (is_string($value)) {
            $bytes -= strlen($value);
        } elseif (is_object($value) || is_resource($value)) {
            return false;
        }

        return $bytes >= 0;
    }

    /** Store one bounded value with a checksum; compression is optional and changes no numeric data.
     * @return array{key:string,bytes:int,hash:string,compressed:bool}
     */
    private function storeCheckpointPart(string $key, string $body): array
    {
        if (strlen($body) > self::CHECKPOINT_PART_BYTES) {
            throw new DomainException('Prediction preparation checkpoint part exceeds its size limit.');
        }
        $compressed = function_exists('gzdeflate');
        $stored = $compressed ? gzdeflate($body, 1) : $body;
        if (! is_string($stored) || ! Cache::put($key, $stored, $this->preparationLifetime())) {
            throw new \RuntimeException('Unable to save prediction preparation checkpoint part.');
        }

        return ['key' => $key, 'bytes' => strlen($body), 'hash' => hash('sha256', $body), 'compressed' => $compressed];
    }

    /** Read one part at a time and reject missing/corrupt data before using any accumulated counts.
     * @param  list<array{key:string,bytes:int,hash:string,compressed:bool}>  $parts
     */
    private function readCheckpointParts(array $parts): mixed
    {
        if ($parts === []) {
            throw new DomainException('Prediction preparation checkpoint parts are missing.');
        }
        $state = null;
        foreach ($parts as $part) {
            $stored = Cache::get($part['key']);
            $body = is_string($stored) ? ($part['compressed'] ? @gzinflate($stored, self::CHECKPOINT_PART_BYTES) : $stored) : false;
            if (! is_string($body) || strlen($body) !== $part['bytes'] || ! hash_equals($part['hash'], hash('sha256', $body))) {
                throw new DomainException('Prediction preparation checkpoint part is missing or corrupt.');
            }
            for ($offset = 0, $length = strlen($body); $offset < $length;) {
                if ($length - $offset < 4) {
                    throw new DomainException('Invalid prediction preparation checkpoint frame.');
                }
                $size = unpack('N', substr($body, $offset, 4))[1];
                $offset += 4;
                if ($size > $length - $offset) {
                    throw new DomainException('Incomplete prediction preparation checkpoint frame.');
                }
                [$path, $kind, $value] = unserialize(substr($body, $offset, $size), ['allowed_classes' => [\stdClass::class]]);
                $offset += $size;
                $cursor = &$state;
                foreach ($path as $index) {
                    if ($cursor instanceof \stdClass) {
                        $cursor = &$cursor->{$index};
                    } else {
                        $cursor = &$cursor[$index];
                    }
                }
                if ($kind === 'append') {
                    $cursor .= $value;
                } else {
                    $cursor = match ($kind) {
                        'array' => [], 'object' => new \stdClass, 'value' => $value,
                        'datetime' => $this->restoreCheckpointDate($value),
                        default => throw new DomainException('Invalid prediction preparation checkpoint value.'),
                    };
                }
                unset($cursor);
            }
        }

        return $state;
    }

    /** Restore only known date classes, preserving the instant, microseconds, timezone and mutability.
     * @param  array{class:string,time:string,timezone:string}  $value
     */
    private function restoreCheckpointDate(array $value): \DateTimeInterface
    {
        $class = $value['class'] ?? null;
        if (! in_array($class, self::CHECKPOINT_DATE_CLASSES, true)) {
            throw new DomainException('Unsupported date class in prediction preparation checkpoint.');
        }

        return (new $class($value['time']))->setTimezone(new \DateTimeZone($value['timezone']));
    }

    /** Clear only this preparation's published parts; incomplete generations expire naturally. */
    private function forgetPreparationCheckpoint(string $key): void
    {
        $manifest = Cache::get($key.':work');
        if (is_array($manifest) && ($manifest['checkpoint_format'] ?? null) === self::CHECKPOINT_FORMAT) {
            foreach (array_merge($manifest['groups']['core'], ...array_values($manifest['groups']['contexts'])) as $part) {
                Cache::forget($part['key']);
            }
        }
        Cache::forget($key.':work');
    }

    /** Yield immediately after progress; poll pending context or another owner less frequently. */
    public function preparationDelay(): int
    {
        return $this->nextPreparationDelay;
    }

    /** Record a terminal preparation failure with a bounded lifetime and visible cause. */
    public function preparationFailed(int $gameId, int $modelId, bool $storedBoxscore, array $rosterOverrides, string $message): void
    {
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
        if ($game === null) {
            return;
        }
        if (DB::table('nhl_game_prediction_run_games')->where('nhl_game_id', $gameId)->whereIn('status', ['queued', 'running'])->exists()) {
            return;
        }
        $key = $this->preparationKey($game, $this->model($modelId, (string) $game->season_id), $storedBoxscore, $rosterOverrides);
        $fingerprint = data_get(Cache::get($key.':work'), 'fingerprint', '');
        Cache::put($key.':error', ['fingerprint' => $fingerprint, 'message' => mb_substr($message, 0, 1500)], 300);
        Cache::forget($key.':queued');
    }

    /** Freeze only prior result evidence, model identity, schedule and the selected lineup. */
    public function contextEvidence(NhlModelRun $model, object $game, ?array $record = null, ?CarbonImmutable $asOf = null): array
    {
        $record ??= app(NhlCustomGamePredictionInputs::class)->anticipatedParticipants(
            $game, in_array($game->game_state, ['OFF', 'FINAL'], true)
        );
        $asOf ??= CarbonImmutable::now('UTC');
        $cutoff = $game->start_time_utc ? CarbonImmutable::parse($game->start_time_utc, 'UTC')->min($asOf) : $asOf;
        $results = $this->resultEvidence($model, $game, $cutoff);
        $identity = ['model' => [$model->id, $model->updated_at, $model->train_season_ids],
            'version' => NhlPregameContextBuilder::VERSION, 'results' => $results,
            'game' => [$game->nhl_game_id, $game->game_date, $game->start_time_utc, $game->away_team_id, $game->home_team_id],
            'participants' => $record];

        $historyIdentity = $identity;
        unset($historyIdentity['participants']);
        $evidence = ['fingerprint' => hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR)),
            'history_fingerprint' => hash('sha256', json_encode($historyIdentity, JSON_THROW_ON_ERROR)),
            'history_identity' => $historyIdentity,
            'cutoff_at' => $cutoff->format('Y-m-d H:i:s'),
            'team_ids' => [(int) $game->away_team_id, (int) $game->home_team_id],
            'players' => $record['players'], 'starters' => $record['starters'] ?? [], 'participants' => $record];
        $reusable = $this->reusableContextTeams((int) $model->id, (int) $game->nhl_game_id, $evidence);
        if ($reusable->count() === 2) {
            // Unchanged prior results permit the original cutoff for added participants too.
            $evidence['cutoff_at'] = (string) $reusable->first()->source_cutoff_at;
        }

        return $evidence;
    }

    /** A ready context includes both teams, each selected player and committed comparisons. */
    public function contextReady(int $modelId, int $gameId, array $evidence): bool
    {
        return $this->contextCoverage($modelId, $gameId, $evidence)['ready'];
    }

    /**
     * Identify missing same-cutoff participants without invalidating valid teammates.
     *
     * @return array{ready:bool,teams_ready:bool,missing_players:array}
     */
    public function contextCoverage(int $modelId, int $gameId, array $evidence): array
    {
        $teams = $this->reusableContextTeams($modelId, $gameId, $evidence);
        if ($teams->count() !== 2) {
            return ['ready' => false, 'teams_ready' => false, 'missing_players' => []];
        }
        $players = DB::table('nhl_player_game_pregame_contexts')->where('model_run_id', $modelId)
            ->where('nhl_game_id', $gameId)->where('context_version', NhlPregameContextBuilder::VERSION)
            ->whereIn('team_context_id', $teams->pluck('id'))
            ->where('source_cutoff_at', $teams->first()->source_cutoff_at)
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('nhl_pregame_context_run_games as work')
                ->whereColumn('work.run_id', 'nhl_player_game_pregame_contexts.run_id')
                ->where('work.nhl_game_id', $gameId)->where('work.state', 'complete')->whereNotNull('work.comparisons_completed_at'))
            ->get(['nhl_player_id', 'nhl_team_id']);
        $keys = $players->mapWithKeys(fn (object $player): array => [$player->nhl_player_id.':'.$player->nhl_team_id => true]);
        $missing = [];
        foreach ($evidence['players'] as $id => $player) {
            if (! $keys->has($id.':'.$player['team'])) {
                $missing[$id.':'.$player['team']] = ['nhl_player_id' => (int) $id, 'nhl_team_id' => (int) $player['team']];
            }
        }

        foreach ($evidence['starters'] ?? [] as $team => $id) {
            if ($id !== null && ! $keys->has($id.':'.$team)) {
                $missing[$id.':'.$team] = ['nhl_player_id' => (int) $id, 'nhl_team_id' => (int) $team];
            }
        }

        return ['ready' => $missing === [], 'teams_ready' => true, 'missing_players' => array_values($missing)];
    }

    /** Reuse committed team history independently of player selection, deployment and starters. */
    public function reusableContextTeams(int $modelId, int $gameId, array $evidence): \Illuminate\Support\Collection
    {
        $teams = DB::table('nhl_team_game_pregame_contexts')->where('model_run_id', $modelId)
            ->where('nhl_game_id', $gameId)->where('context_version', NhlPregameContextBuilder::VERSION)
            ->whereIn('nhl_team_id', $evidence['team_ids'])->get();
        if ($teams->count() !== 2 || $teams->pluck('source_cutoff_at')->unique()->count() !== 1) {
            return collect();
        }
        foreach ($teams as $team) {
            $saved = data_get(json_decode($team->schedule_metrics, true), 'prediction_evidence', []);
            $matches = isset($saved['history_fingerprint'], $evidence['history_fingerprint'])
                && $saved['history_fingerprint'] === $evidence['history_fingerprint'];
            if (! $matches && ! isset($saved['history_fingerprint'])) {
                $matches = ($saved['fingerprint'] ?? null) === ($evidence['fingerprint'] ?? null);
                // Older snapshots stored a full participant hash. Verify it with their frozen roster
                // and today's source identity rather than trusting old data or forcing a rebuild.
                if (! $matches && isset($evidence['history_identity'])) {
                    $options = DB::table('nhl_pregame_context_runs')->where('id', $team->run_id)->value('options');
                    $record = data_get(json_decode($options ?? '{}', true), 'prediction_evidence.'.$gameId.'.participants');
                    if (is_array($record)) {
                        $oldIdentity = $evidence['history_identity'];
                        $oldIdentity['participants'] = $record;
                        $matches = ($saved['fingerprint'] ?? null) === hash('sha256', json_encode($oldIdentity, JSON_THROW_ON_ERROR));
                    }
                }
            }
            if (! $matches || ! DB::table('nhl_pregame_context_run_games')->where('run_id', $team->run_id)
                ->where('nhl_game_id', $gameId)->where('state', 'complete')->whereNotNull('comparisons_completed_at')->exists()) {
                return collect();
            }
        }

        return $teams;
    }

    /** Fingerprint actual result values; polling timestamps are not statistical evidence.
     * @return array<string,mixed>
     */
    public function resultEvidence(NhlModelRun $model, object $game, ?CarbonImmutable $cutoff = null, bool $bounded = false): array
    {
        if (app(NhlPreparedPredictionInputs::class)->enabled($model)) {
            return app(NhlPreparedPredictionInputs::class)->evidence($model, $game, $cutoff);
        }
        if ((string) $game->game_date > now('America/Toronto')->toDateString()) {
            $cutoff ??= CarbonImmutable::now('UTC');
        }
        $games = DB::table('nhl_games')->where('game_type', 2)->whereIn('game_state', ['OFF', 'FINAL'])
            ->where('season_id', '>=', min($model->train_season_ids))->where('season_id', '<=', $game->season_id)
            ->whereDate('game_date', '<=', $game->game_date)
            ->when($cutoff !== null, fn ($query) => $query->where('start_time_utc', '<', $cutoff)
                ->where('nhl_game_id', '<>', $game->nhl_game_id))
            ->orderBy('nhl_game_id')->get([
                'nhl_game_id', 'season_id', 'game_type', 'game_date', 'start_time_utc', 'home_team_id', 'away_team_id',
                'home_team_score', 'away_team_score', 'home_team_sog', 'away_team_sog',
                'home_pp_goals', 'away_pp_goals', 'home_pp_opportunities', 'away_pp_opportunities',
            ]);
        $ids = $games->pluck('nhl_game_id')->all();
        $summaries = $this->summaryValueEvidence($ids, (int) $game->nhl_game_id, $bounded);
        // A completed import publishes derived shot/strength facts beyond the summary columns.
        $imports = DB::table('nhl_import_progress')->whereIn('game_id', array_map('strval', $ids))
            ->where('status', 'completed')->selectRaw('COUNT(*) AS stages, MAX(updated_at) AS published_at')->first();

        $processed = DB::table('nhl_pbp_processing_states')->whereIn('nhl_game_id', $ids)
            ->where('processed_version', '>', 0)->orderBy('nhl_game_id')->get(['nhl_game_id', 'processed_version']);

        return ['version' => 'result_values_v1',
            'games' => hash('sha256', json_encode($games, JSON_THROW_ON_ERROR)),
            'summaries' => $summaries, 'imports' => $imports,
            'processed_pbp' => hash('sha256', json_encode($processed, JSON_THROW_ON_ERROR)),
            'future_context' => NhlCustomGamePredictionInputs::futureContextIdentity((int) $model->id)];
    }

    /** Rehash only touched games, retaining a content digest rather than their touch timestamps.
     * @param  array<int,int>  $gameIds
     */
    private function summaryValueEvidence(array $gameIds, int $gameId, bool $bounded = false): string
    {
        $query = DB::table('nhl_game_summaries')->whereIn('nhl_game_id', $gameIds)
            ->groupBy('nhl_game_id')->orderBy('nhl_game_id')
            ->selectRaw('nhl_game_id, COUNT(*) AS rows, MAX(updated_at) AS touched_at');
        if (DB::getDriverName() === 'pgsql') {
            // Transaction identity also detects corrections within the same timestamp precision.
            $query->selectRaw('SUM(CAST(CAST(xmin AS TEXT) AS BIGINT)) AS row_revision');
        }
        $metadata = $query->get();
        $keys = $metadata->map(fn (object $row): string => 'nhl:pregame:summary-values:v1:'.$row->nhl_game_id)->all();
        $cached = $keys === [] ? [] : Cache::many($keys);
        $missing = $tokens = $digests = [];
        foreach ($metadata as $row) {
            $id = (int) $row->nhl_game_id;
            $tokens[$id] = hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
            $entry = $cached['nhl:pregame:summary-values:v1:'.$id] ?? null;
            if (is_array($entry) && ($entry['token'] ?? null) === $tokens[$id] && is_string($entry['digest'] ?? null)) {
                $digests[$id] = $entry['digest'];
            } else {
                $missing[] = $id;
            }
        }
        $pageSize = max(1, min(100, (int) config('nhl-custom-prediction.batch_games', 25)));
        foreach (array_chunk(array_slice($missing, 0, $bounded ? $pageSize : count($missing)), $pageSize) as $page) {
            $hashes = [];
            foreach ($page as $id) {
                $hashes[$id] = hash_init('sha256');
            }
            $rows = DB::table('nhl_game_summaries')->whereIn('nhl_game_id', $page)
                ->orderBy('nhl_game_id')->orderBy('nhl_player_id')->orderBy('id')->get();
            foreach ($rows as $row) {
                $values = (array) $row;
                unset($values['id'], $values['created_at'], $values['updated_at']);
                ksort($values);
                hash_update($hashes[(int) $row->nhl_game_id], json_encode($values, JSON_THROW_ON_ERROR)."\n");
            }
            $entries = [];
            foreach ($page as $id) {
                $digests[$id] = hash_final($hashes[$id]);
                $entries['nhl:pregame:summary-values:v1:'.$id] = ['token' => $tokens[$id], 'digest' => $digests[$id]];
            }
            if (! Cache::putMany($entries, $this->preparationLifetime())) {
                throw new \RuntimeException('Unable to save source-evidence progress.');
            }
        }
        if ($bounded && count($missing) > $pageSize) {
            throw new NhlGamePredictionPreparing($gameId, 'evidence', 0, count($digests), $metadata->count());
        }
        ksort($digests, SORT_NUMERIC);

        return hash('sha256', json_encode($digests, JSON_THROW_ON_ERROR));
    }

    /** Stable date keys prevent abandoned input variants from accumulating without expiry. */
    private function preparationIdentity(object $game, NhlModelRun $model, bool $storedBoxscore, array $rosterOverrides): array
    {
        $date = (string) $game->game_date;
        $results = $this->resultEvidence($model, $game, bounded: true);
        $results['future_context'] = NhlCustomGamePredictionInputs::futureContextIdentity((int) $model->id,
            [(int) $game->away_team_id, (int) $game->home_team_id]);
        $schedule = DB::table('nhl_games')->where('nhl_game_id', $game->nhl_game_id)
            ->get(['nhl_game_id', 'game_date', 'game_state', 'start_time_utc', 'home_team_id', 'away_team_id', 'away_team_abbrev', 'home_team_abbrev', 'away_starter_lock', 'home_starter_lock']);
        $lineups = DB::table('nhl_current_lineups')->whereIn('nhl_game_id', $schedule->pluck('nhl_game_id'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('nhl_lineup_observations as generated')
                ->whereColumn('generated.id', 'nhl_current_lineups.nhl_lineup_observation_id')
                ->where('generated.raw_evidence->system_generated', true))
            ->orderBy('nhl_game_id')->orderBy('team_id')->get(['nhl_game_id', 'team_id', 'structure_hash']);
        $memberships = $storedBoxscore ? [] : DB::table('players')
            ->whereIn('team_abbrev', $schedule->flatMap(fn ($row): array => [$row->away_team_abbrev, $row->home_team_abbrev])->unique())
            ->where('nhl_id', '>', 0)->orderBy('nhl_id')
            ->get(['nhl_id', 'team_abbrev', 'position', 'pos_type', 'is_goalie']);
        $goalies = DB::table('nhl_starting_goalie_observations')->whereIn('nhl_game_id', $schedule->pluck('nhl_game_id'))
            ->orderByRaw("CASE status WHEN 'confirmed' THEN 0 WHEN 'expected' THEN 1 ELSE 2 END")
            ->orderByDesc('fetched_at')->orderByDesc('id')
            ->get(['nhl_game_id', 'team_abbrev', 'nhl_player_id', 'provider', 'status'])
            ->unique(fn (object $row): string => implode('|', [(string) $row->nhl_game_id, $row->team_abbrev,
                (string) $row->nhl_player_id, $row->provider, $row->status]))->values();
        $identity = ['model' => [$model->id, $model->updated_at, $model->train_season_ids], 'definition' => config('nhl-custom-prediction'),
            'conversion_profiles' => NhlCustomGamePredictionInputs::conversionProfileIdentity($model),
            'date' => $date, 'calculation_date' => now('America/Toronto')->toDateString(),
            'schedule' => $schedule, 'results' => $results,
            'availability' => app(NhlLineupAvailability::class)->evidenceForGames($schedule),
            'lineups' => $lineups, 'memberships' => $memberships, 'goalies' => $goalies, 'stored_boxscore' => $storedBoxscore,
            'roster_overrides' => $rosterOverrides, 'override_game' => $rosterOverrides === [] ? null : $game->nhl_game_id];
        $key = $this->preparationKey($game, $model, $storedBoxscore, $rosterOverrides);

        $historicalResults = $results;
        unset($historicalResults['future_context']);
        $components = ['history' => hash('sha256', json_encode([
            'model' => $identity['model'], 'definition' => $identity['definition'],
            'conversion_profiles' => $identity['conversion_profiles'], 'results' => $historicalResults,
        ], JSON_THROW_ON_ERROR))];
        foreach (['date', 'calculation_date', 'schedule', 'availability', 'lineups', 'memberships', 'goalies',
            'stored_boxscore', 'roster_overrides', 'override_game'] as $component) {
            $components[$component] = hash('sha256', json_encode($identity[$component], JSON_THROW_ON_ERROR));
        }
        $components['context'] = hash('sha256', json_encode($results['future_context'], JSON_THROW_ON_ERROR));

        return [$key, hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR)), $components];
    }

    /** One game owns its cache, lock and checkpoint, including private roster variants. */
    private function preparationKey(object $game, NhlModelRun $model, bool $storedBoxscore, array $rosterOverrides): string
    {
        return 'nhl:custom-inputs:game-v6:'.$model->id.':'.$game->nhl_game_id.':'.(int) $storedBoxscore.':'
            .hash('sha256', json_encode([$rosterOverrides, config('nhl-custom-prediction.input_pipeline_version')], JSON_THROW_ON_ERROR));
    }

    /** Reuse this game's completed history across verified roster variants without sharing request state. */
    private function historicalPreparationKey(int $gameId, int $modelId, bool $storedBoxscore): string
    {
        return 'nhl:custom-input-history:v1:'.$modelId.':'.$gameId.':'.(int) $storedBoxscore;
    }

    /**
     * Describe committed season work without reading facts or changing the replay cursor.
     *
     * @param  array<string, mixed>  $reader
     * @return array{stage:string, processed:int, total:?int, unit:string}
     */
    private function seasonCheckpointProgress(array $reader, string $phase, int $cursor): array
    {
        $state = $reader['forecastWork'] ?? [];
        if ($phase === 'collect') {
            return ['stage' => 'collect', 'processed' => $cursor,
                'total' => count($state['training'] ?? []), 'unit' => 'games'];
        }
        if ($phase === 'fit') {
            $keys = $state['defense']['fitKeys'] ?? null;

            return ['stage' => 'fit', 'processed' => $cursor,
                'total' => is_array($keys) ? count($keys) : null, 'unit' => 'buckets'];
        }
        $historyTotal = $historyProcessed = $testTotal = $testProcessed = 0;
        foreach ($state['replay_games'] ?? [] as $index => $game) {
            if (isset($state['test_ids'][$game->nhl_game_id])) {
                $testTotal++;
                $testProcessed += (int) ($index < $cursor);
            } else {
                $historyTotal++;
                $historyProcessed += (int) ($index < $cursor);
            }
        }
        $history = $phase !== 'complete' && $historyProcessed < $historyTotal;

        return ['stage' => $phase === 'complete' ? 'complete' : ($history ? 'history' : 'predictions'),
            'processed' => $history ? $historyProcessed : $testProcessed,
            'total' => $history ? $historyTotal : $testTotal, 'unit' => 'games'];
    }

    /** Read compact progress without reopening the historical checkpoint parts or hashing source facts. */
    public function preparationProgress(int $gameId, ?int $modelId = null, bool $storedBoxscore = false): array
    {
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
        if ($game === null) {
            return ['phase' => 'unavailable', 'cursor' => 0];
        }
        $model = $this->model($modelId, (string) $game->season_id);
        $build = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('model_run_id', $model->id)
            ->where('nhl_game_id', $gameId)->where('kind', 'engine')->where('stale', false)->orderByDesc('id')->first();

        return ['phase' => $build?->phase ?? 'pregame', 'cursor' => (int) ($build?->cursor ?? 0),
            'total' => $build?->total, 'build_id' => $build?->id, 'error' => $build?->last_error,
            'ready' => app(NhlPregameEngineInputs::class)->ready($model, $game)];
    }

    /** Keep pending checkpoint state alive while each successful bounded page advances it. */
    private function preparationLifetime(): int
    {
        return max(300, (int) config('nhl-custom-prediction.preparation_seconds', 21600));
    }

    /** Preserve existing team-summary and roster field names using only the new calculation. */
    public function matchup(array $forecast): array
    {
        $prediction = $forecast['prediction'];
        $sides = [];
        foreach (['away' => 'home', 'home' => 'away'] as $venue => $opponent) {
            $team = $prediction['teams'][$venue];
            $roster = [];
            $baseline = ['sat' => 0.0, 'sog' => 0.0, 'goals' => 0.0];
            foreach ($team['players'] as $id => $player) {
                $ev = $player['strengths']['EV'];
                $pp = $player['strengths']['PP'];
                $pk = $player['strengths']['PK'];
                $goals = $ev['goals'] + $pp['goals'] + $pk['goals'];
                $raw = ['sat' => 0.0, 'sog' => 0.0, 'goals' => 0.0];
                foreach (['EV', 'PP', 'PK'] as $lane) {
                    foreach ($forecast['input']['teams'][$venue]['players'][$id]['buckets'][$lane] ?? [] as $bucket) {
                        $attempts = $bucket['sat_per_60'] * $player['strengths'][$lane]['seconds'] / 3600;
                        $shots = $attempts * $bucket['sog_probability'];
                        $raw['sat'] += $attempts;
                        $raw['sog'] += $shots;
                        $raw['goals'] += $shots * $bucket['goal_probability'];
                    }
                }
                foreach ($raw as $metric => $value) {
                    $baseline[$metric] += $value;
                }
                $roster[] = ['player_id' => (int) $id, 'nhl_player_id' => (int) $id, 'player_name' => $player['name'],
                    'position' => $player['role'], 'line_key' => $player['line_key'] ?? null, 'projection_source' => 'custom_pregame',
                    'model_run_id' => $forecast['model']->id, 'bucket_model_run_id' => $forecast['model']->id,
                    'bucket_projection_source' => 'custom_pregame',
                    'toi_seconds' => $ev['seconds'] + $pp['seconds'] + $pk['seconds'], 'confidence_score' => $player['confidence_score'] ?? null,
                    'projected_sat' => $ev['sat'] + $pp['sat'] + $pk['sat'], 'projected_sog' => $ev['sog'] + $pp['sog'] + $pk['sog'],
                    'projected_goals' => $goals, 'team_xgf_share' => $team['goals'] > 0 ? $goals / $team['goals'] : 0.0,
                    'baseline_xsat_per_game' => $raw['sat'], 'adjusted_xsat_per_game' => $ev['sat'] + $pp['sat'] + $pk['sat'],
                    'baseline_xsog_per_game' => $raw['sog'], 'adjusted_xsog_per_game' => $ev['sog'] + $pp['sog'] + $pk['sog'],
                    'baseline_xgf_per_game' => $raw['goals'], 'adjusted_xgf_per_game' => $goals,
                    'strengths' => $player['strengths']];
            }
            $summary = ['baseline_xsat_per_game' => $baseline['sat'], 'adjusted_xsat_per_game' => $team['sat'],
                'baseline_xsog_per_game' => $baseline['sog'], 'adjusted_xsog_per_game' => $team['sog'],
                'baseline_xgf_per_game' => $baseline['goals'], 'adjusted_xgf_per_game' => $team['goals'],
                'ev_xgf_per_game' => $team['strengths']['EV']['goals'], 'pp_xgf_per_game' => $team['strengths']['PP']['goals'],
                'pk_xgf_per_game' => $team['strengths']['PK']['goals'], 'ev_goalie_adjusted_xgf_per_game' => $team['strengths']['EV']['goals'],
                'pp_goalie_adjusted_xgf_per_game' => $team['strengths']['PP']['goals'],
                'pk_goalie_adjusted_xgf_per_game' => $team['strengths']['PK']['goals'], 'total_goalie_adjusted_xgf_per_game' => $team['goals'],
                'goalie_adjusted_xgf_per_game' => $team['goals'], 'goalie_adjustment_per_game' => 0.0,
                'pk_goalie_adjustment_per_game' => 0.0, 'total_goalie_adjustment_per_game' => 0.0,
                'xsat_delta_per_game' => $team['sat'] - $baseline['sat'], 'xsog_delta_per_game' => $team['sog'] - $baseline['sog'],
                'pp_opportunities' => $team['pp_opportunities'],
                'ev_toi_seconds' => $team['time']['EV'], 'pp_toi_seconds' => $team['time']['PP'], 'pk_toi_seconds' => $team['time']['PK']];
            $sides[] = ['offense_team' => $team['abbrev'], 'defense_team' => $prediction['teams'][$opponent]['abbrev'],
                'summary' => $summary, 'roster' => $roster, 'defense_roster' => [], 'defense_summary' => [],
                'offense_profile' => [], 'defense_profile' => [], 'goalie_environment_profile' => [],
                'goalie_reasons' => [], 'goalie_reason_summary' => [], 'goalie_bucket_coverage' => [],
                'goalie_input_confidence' => isset($prediction['teams'][$opponent]['goalie_input_confidence_score'])
                    ? $prediction['teams'][$opponent]['goalie_input_confidence_score'] / 100 : null,
                'input_confidence_score' => $team['input_confidence_score'] ?? null];
        }

        return ['is_available' => true, 'inputs' => ['algorithm_version' => config('nhl-custom-prediction.algorithm_version'),
            'sat_model_run_id' => $forecast['model']->id, 'goal_weights' => ['offense' => 100, 'defense' => 0]],
            'sides' => $sides, 'custom_prediction' => $prediction];
    }
}
