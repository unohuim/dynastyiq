<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Publish and reconcile global game/detector facts without running their detectors. */
class NhlResearchFacts
{
    /** Prevent a rolling deployment from treating absent storage as evaluated empty data. */
    public function available(): bool
    {
        return Schema::hasTable('nhl_research_fact_scopes') && Schema::hasTable('nhl_research_facts')
            && Schema::hasTable('nhl_research_fact_revisions');
    }

    /**
     * Commit one bounded detector assessment using a generation read before computation.
     *
     * @param array<string,mixed> $assessment Public facts and source/rule provenance, not raw provider payloads.
     * @return array<string,mixed>
     */
    public function publish(int $gameId, string $producer, int $expectedGeneration, array $assessment): array
    {
        abort_unless($this->available(), 503, 'Research fact storage is unavailable.');
        $input = Validator::make([...$assessment, 'nhl_game_id' => $gameId, 'producer' => $producer,
            'expected_generation' => $expectedGeneration], [
            'nhl_game_id' => ['required', 'integer', 'min:1', 'exists:nhl_games,nhl_game_id'],
            'producer' => ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_.-]*$/'],
            'expected_generation' => ['required', 'integer', 'min:0'],
            'status' => ['required', Rule::in(['complete', 'partial', 'failed'])],
            'source_version' => ['required', 'string', 'max:128', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'rule_version' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'data_cutoff_at' => ['required', 'date', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/', 'before_or_equal:now'],
            'error_code' => ['nullable', 'string', 'max:80', 'regex:/^[a-z][a-z0-9_]*$/'],
            'is_correction' => ['sometimes', 'boolean'],
            'facts' => ['present', 'array', 'max:500'],
            'facts.*' => ['array:fact_key,kind,subject_type,nhl_subject_id,state,data,reason'],
            'facts.*.fact_key' => ['required', 'string', 'max:160', 'distinct', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'facts.*.kind' => ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_]*$/'],
            'facts.*.subject_type' => ['required', Rule::in(['game', 'team', 'player'])],
            'facts.*.nhl_subject_id' => ['required', 'integer', 'min:1'],
            'facts.*.state' => ['required', Rule::in(['projected', 'confirmed', 'withdrawn'])],
            'facts.*.data' => ['present', 'array'],
            'facts.*.reason' => ['nullable', 'string', 'max:80', 'regex:/^[a-z][a-z0-9_]*$/'],
        ])->validate();
        if (($input['status'] === 'failed' && ($input['facts'] !== [] || empty($input['error_code'])))
            || ($input['status'] === 'complete' && ! empty($input['error_code']))) {
            throw ValidationException::withMessages(['status' => 'Failed assessments require an error and no facts; complete assessments cannot have an error.']);
        }
        $input['error_code'] = empty($input['error_code']) ? null : $input['error_code'];
        $input['is_correction'] = (bool) ($input['is_correction'] ?? false);
        $input['data_cutoff_at'] = CarbonImmutable::parse($input['data_cutoff_at'])->utc()->toIso8601String();
        $input['facts'] = array_values($input['facts']);
        usort($input['facts'], fn ($a, $b): int => strcmp($a['fact_key'], $b['fact_key']));
        foreach ($input['facts'] as &$fact) {
            if ($fact['subject_type'] === 'game' && (int) $fact['nhl_subject_id'] !== $gameId) {
                throw ValidationException::withMessages(['facts' => 'Game facts must identify their publication game.']);
            }
            if ($fact['state'] === 'withdrawn' && ($input['status'] !== 'complete' || empty($fact['reason']))) {
                throw ValidationException::withMessages(['facts' => 'A withdrawal requires a complete assessment and a reason.']);
            }
            $fact['nhl_subject_id'] = (int) $fact['nhl_subject_id'];
            $fact['reason'] = empty($fact['reason']) ? null : $fact['reason'];
            $fact['data'] = $this->canonical($fact['data']);
            try {
                $encoded = json_encode($fact['data'], JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw ValidationException::withMessages(['facts' => 'Fact evidence must be valid JSON.']);
            }
            if (strlen($encoded) > 16384) {
                throw ValidationException::withMessages(['facts' => 'One fact exceeds the public evidence size limit.']);
            }
        }
        unset($fact);
        if (strlen(json_encode($input['facts'], JSON_THROW_ON_ERROR)) > 1048576) {
            throw ValidationException::withMessages(['facts' => 'The publication exceeds the total evidence size limit.']);
        }
        foreach (['player' => ['players', 'nhl_id'], 'team' => ['nhl_teams', 'nhl_id']] as $type => [$table, $column]) {
            $ids = array_values(array_unique(array_column(array_filter($input['facts'], fn ($fact): bool => $fact['subject_type'] === $type), 'nhl_subject_id')));
            if ($ids !== [] && DB::table($table)->whereIn($column, $ids)->count() !== count($ids)) {
                throw ValidationException::withMessages(['facts' => 'Facts require known canonical NHL subject identities.']);
            }
        }
        $hash = $this->hash(array_diff_key($input, ['expected_generation' => true]));

        return DB::transaction(function () use ($gameId, $producer, $expectedGeneration, $input, $hash): array {
            $now = CarbonImmutable::now('UTC');
            DB::table('nhl_research_fact_scopes')->insertOrIgnore(['nhl_game_id' => $gameId, 'producer' => $producer,
                'created_at' => $now, 'updated_at' => $now]);
            $scope = DB::table('nhl_research_fact_scopes')->where('nhl_game_id', $gameId)
                ->where('producer', $producer)->lockForUpdate()->first();
            abort_if($expectedGeneration > (int) $scope->generation, 409, 'Invalid future publication generation.');
            if ($scope->assessment_hash === $hash) {
                return ['generation' => (int) $scope->generation, 'changed' => 0, 'replayed' => true];
            }
            abort_unless((int) $scope->generation === $expectedGeneration, 409, 'Research assessment changed. Re-read evidence and recompute from a fresh generation.');
            if ($scope->data_cutoff_at !== null
                && CarbonImmutable::parse($input['data_cutoff_at'])->lt(CarbonImmutable::parse($scope->data_cutoff_at, 'UTC'))) {
                throw ValidationException::withMessages(['data_cutoff_at' => 'Research evidence cannot move its cutoff backwards.']);
            }
            $existing = $this->currentQuery((int) $scope->id)->limit(501)->get()->keyBy('fact_key');
            $newKeys = array_diff(array_column($input['facts'], 'fact_key'), $existing->keys()->all());
            if ($existing->count() + count($newKeys) > 500) {
                throw ValidationException::withMessages(['facts' => 'One game/producer scope supports at most 500 stable fact identities.']);
            }
            $sequence = (int) $scope->change_sequence;
            $incoming = [];
            foreach ($input['facts'] as $fact) {
                $incoming[$fact['fact_key']] = true;
                $old = $existing->get($fact['fact_key']);
                if ($old !== null && ($old->kind !== $fact['kind'] || $old->subject_type !== $fact['subject_type']
                    || (int) $old->nhl_subject_id !== $fact['nhl_subject_id'])) {
                    throw ValidationException::withMessages(['facts' => 'A fact key cannot change its subject or kind.']);
                }
                $sequence = $this->writeRevision($scope, $old, $fact, $input, $sequence, $now);
            }
            if ($input['status'] === 'complete') {
                foreach ($existing as $key => $old) {
                    if (! isset($incoming[$key]) && $old->state !== 'withdrawn') {
                        $sequence = $this->writeRevision($scope, $old, [
                            'fact_key' => $key, 'kind' => $old->kind, 'subject_type' => $old->subject_type,
                            'nhl_subject_id' => (int) $old->nhl_subject_id, 'state' => 'withdrawn',
                            'data' => json_decode($old->data, true, 512, JSON_THROW_ON_ERROR),
                            'reason' => 'not_returned_by_complete_assessment',
                        ], $input, $sequence, $now);
                    }
                }
            }
            $updates = ['generation' => (int) $scope->generation + 1, 'change_sequence' => $sequence,
                'assessment_status' => $input['status'], 'assessment_hash' => $hash, 'last_assessed_at' => $now,
                'error_code' => $input['error_code'] ?? null, 'updated_at' => $now];
            if ($input['status'] !== 'failed') {
                $updates += ['data_cutoff_at' => CarbonImmutable::parse($input['data_cutoff_at']),
                    'source_version' => $input['source_version'], 'rule_version' => $input['rule_version']];
            }
            if ($input['status'] === 'complete') {
                $updates['last_complete_at'] = $now;
            }
            DB::table('nhl_research_fact_scopes')->where('id', $scope->id)->update($updates);

            return ['generation' => $updates['generation'], 'changed' => $sequence - (int) $scope->change_sequence, 'replayed' => false];
        }, 3);
    }

    /**
     * Return current-at-watermark facts or ordered immutable changes without any writes.
     *
     * @param array<string,mixed> $input Validated read request.
     * @return array<string,mixed>
     */
    public function read(array $input, bool $changes): array
    {
        abort_unless($this->available(), 503, 'Research fact storage is unavailable.');
        $gameId = (int) $input['nhl_game_id'];
        $producer = $input['producer'];
        abort_unless(DB::table('nhl_games')->where('nhl_game_id', $gameId)->exists(), 404, 'NHL game not found.');
        $scope = DB::table('nhl_research_fact_scopes')->where('nhl_game_id', $gameId)->where('producer', $producer)->first();
        $mode = $changes ? 'changes' : 'snapshot';
        $cursor = isset($input['cursor']) ? $this->decode($input['cursor'], $gameId, $producer, $mode) : null;
        $current = (int) ($scope->change_sequence ?? 0);
        $through = $cursor['through'] ?? $current;
        $after = $cursor['after'] ?? 0;
        abort_if($through > $current || ($changes && $after > $through), 422, 'Invalid research cursor.');
        $query = DB::table('nhl_research_fact_revisions as r')
            ->join('nhl_research_facts as f', 'f.id', '=', 'r.fact_record_id')
            ->where('r.scope_id', $scope->id ?? 0)->where('f.scope_id', $scope->id ?? 0)->where('r.change_sequence', '<=', $through);
        if ($changes) {
            $query->where('r.change_sequence', '>', $after)->orderBy('r.change_sequence');
        } else {
            $latest = DB::table('nhl_research_fact_revisions')->where('scope_id', $scope->id ?? 0)
                ->where('change_sequence', '<=', $through)->groupBy('fact_record_id')
                ->selectRaw('fact_record_id, MAX(revision) AS latest_revision');
            $query->joinSub($latest, 'latest', function ($join): void {
                $join->on('latest.fact_record_id', '=', 'r.fact_record_id')->on('latest.latest_revision', '=', 'r.revision');
            })->where('r.state', '<>', 'withdrawn')->where('f.id', '>', $after)->orderBy('f.id');
        }
        $limit = (int) ($input['limit'] ?? 100);
        $rows = $query->limit($limit + 1)->get(['f.id as fact_record_id', 'f.fact_id', 'f.kind', 'f.subject_type', 'f.nhl_subject_id',
            'r.revision', 'r.change_sequence', 'r.state', 'r.change_type', 'r.reason', 'r.data',
            'r.data_cutoff_at', 'r.source_version', 'r.rule_version', 'r.recorded_at']);
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $position = $rows->isEmpty() ? $after : (int) ($changes ? $rows->last()->change_sequence : $rows->last()->fact_record_id);
        $next = $this->encode($gameId, $producer, $mode, $more ? $through : ($changes ? null : $through), $more ? $position : ($changes ? $through : $position));

        return ['contract_version' => 'nhl-research-facts.v1', 'nhl_game_id' => $gameId, 'producer' => $producer,
            'generated_at' => CarbonImmutable::now('UTC')->toIso8601String(), 'through_sequence' => $through,
            'assessment' => ['status' => $scope->assessment_status ?? 'unassessed', 'generation' => (int) ($scope->generation ?? 0),
                'last_assessed_at' => $this->iso($scope->last_assessed_at ?? null),
                'last_complete_at' => $this->iso($scope->last_complete_at ?? null), 'error_code' => $scope->error_code ?? null,
                'data_cutoff_at' => $this->iso($scope->data_cutoff_at ?? null),
                'source_version' => $scope->source_version ?? null, 'rule_version' => $scope->rule_version ?? null],
            'items' => $rows->map(fn ($row): array => $this->item($row))->values()->all(),
            'has_more' => $more, 'next_cursor' => $changes || $more ? $next : null,
            'changes_cursor' => ! $changes && ! $more ? $this->encode($gameId, $producer, 'changes', null, $through) : null];
    }

    /** Read one game's saved current pointers for bounded first-party presentation, including tombstones. */
    public function presentationRows(int $gameId, array $producers): array
    {
        $scopes = DB::table('nhl_research_fact_scopes')->where('nhl_game_id', $gameId)
            ->whereIn('producer', $producers)->orderBy('id')->get();
        $facts = collect();
        foreach ($scopes as $scope) {
            foreach ($this->currentQuery((int) $scope->id)->limit(501)->addSelect('r.data_cutoff_at', 'r.rule_version')->get() as $fact) {
                $fact->producer = $scope->producer;
                $fact->scope_cutoff_at = $scope->data_cutoff_at;
                $facts->push($fact);
            }
        }

        return ['generations' => $scopes->mapWithKeys(fn ($s): array => [$s->producer => (int) $s->generation])->all(), 'facts' => $facts];
    }

    /** Resolve latest committed rows without borrowing another detector's state. */
    private function currentQuery(int $scopeId): Builder
    {
        return DB::table('nhl_research_facts as f')->join('nhl_research_fact_revisions as r', function ($join): void {
            $join->on('r.fact_record_id', '=', 'f.id')->on('r.revision', '=', 'f.revision');
        })->where('f.scope_id', $scopeId)->select('f.*', 'r.state', 'r.content_hash', 'r.data');
    }

    /** Append one immutable transition and move only its fact pointer under the scope lock. */
    private function writeRevision(
        object $scope,
        ?object $old,
        array $fact,
        array $input,
        int $sequence,
        CarbonImmutable $now
    ): int {
        $content = $this->hash([$fact, $input['source_version'], $input['rule_version'], $input['data_cutoff_at']]);
        if ($old !== null && $old->content_hash === $content) {
            return $sequence;
        }
        $factId = $old?->id;
        if ($factId === null) {
            if ($fact['state'] === 'withdrawn') {
                throw ValidationException::withMessages(['facts' => 'An unpublished fact cannot be withdrawn.']);
            }
            $factId = DB::table('nhl_research_facts')->insertGetId([
                'fact_id' => 'rf_'.$this->hash([(int) $scope->nhl_game_id, $scope->producer, $fact['fact_key']]),
                'scope_id' => $scope->id, 'fact_key' => $fact['fact_key'], 'kind' => $fact['kind'],
                'subject_type' => $fact['subject_type'], 'nhl_subject_id' => $fact['nhl_subject_id'],
                'revision' => 0, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $version = (int) ($old->revision ?? 0) + 1;
        $type = $old === null ? 'created' : ($fact['state'] === 'withdrawn' ? 'withdrawn'
            : ($old->state === 'withdrawn' ? 'restored' : (! empty($input['is_correction']) ? 'corrected' : 'updated')));
        DB::table('nhl_research_fact_revisions')->insert([
            'scope_id' => $scope->id, 'fact_record_id' => $factId, 'revision' => $version, 'change_sequence' => ++$sequence,
            'state' => $fact['state'], 'change_type' => $type, 'reason' => $fact['reason'],
            'data' => json_encode($fact['data'], JSON_THROW_ON_ERROR), 'content_hash' => $content,
            'data_cutoff_at' => CarbonImmutable::parse($input['data_cutoff_at']), 'source_version' => $input['source_version'],
            'rule_version' => $input['rule_version'], 'recorded_at' => $now,
        ]);
        DB::table('nhl_research_facts')->where('id', $factId)->update(['revision' => $version, 'updated_at' => $now]);

        return $sequence;
    }

    /** Keep internal keys out of the consumer contract. */
    private function item(object $row): array
    {
        return ['fact_id' => $row->fact_id, 'revision' => (int) $row->revision, 'change_sequence' => (int) $row->change_sequence,
            'kind' => $row->kind, 'subject_type' => $row->subject_type, 'nhl_subject_id' => (int) $row->nhl_subject_id,
            'state' => $row->state, 'change_type' => $row->change_type, 'reason' => $row->reason,
            'data' => json_decode($row->data, true, 512, JSON_THROW_ON_ERROR), 'data_cutoff_at' => $this->iso($row->data_cutoff_at),
            'source_version' => $row->source_version, 'rule_version' => $row->rule_version, 'recorded_at' => $this->iso($row->recorded_at)];
    }

    /** Cursor positions are public pagination state, not authorization or signed evidence. */
    private function encode(int $gameId, string $producer, string $mode, ?int $through, int $after): string
    {
        return 'rf1.'.rtrim(strtr(base64_encode(json_encode([$gameId, $producer, $mode, $through, $after], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /** Scope and mode binding prevent accidental reuse; invalid/future positions are rejected. */
    private function decode(string $token, int $gameId, string $producer, string $mode): array
    {
        $decoded = null;
        if (preg_match('/^rf1\.([A-Za-z0-9_-]+)$/', $token, $match)) {
            $raw = base64_decode(strtr($match[1], '-_', '+/'), true);
            if ($raw !== false) {
                try {
                    $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    $decoded = null;
                }
            }
        }
        abort_unless(is_array($decoded) && array_is_list($decoded) && count($decoded) === 5
            && $decoded[0] === $gameId && $decoded[1] === $producer && $decoded[2] === $mode
            && (is_int($decoded[3]) && $decoded[3] >= 0 || $decoded[3] === null && $mode === 'changes')
            && is_int($decoded[4]) && $decoded[4] >= 0, 422, 'Invalid research cursor.');

        return ['through' => $decoded[3], 'after' => $decoded[4]];
    }

    /** Canonical public JSON prevents key order from creating duplicate revisions. */
    private function canonical(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 12 || is_object($value) || is_resource($value) || is_float($value) && ! is_finite($value)) {
            throw ValidationException::withMessages(['facts' => 'Fact evidence must be bounded finite JSON.']);
        }
        if (is_array($value)) {
            if (! array_is_list($value)) {
                ksort($value);
            }
            foreach ($value as &$entry) {
                $entry = $this->canonical($entry, $depth + 1);
            }
            unset($entry);
        }

        return $value;
    }

    /** Stable identities and replay checks use canonical JSON, never mutable response timestamps. */
    private function hash(array $value): string
    {
        return hash('sha256', json_encode($this->canonical($value), JSON_THROW_ON_ERROR));
    }

    /** Expose UTC timestamps consistently without converting missing values to now. */
    private function iso(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value, 'UTC')->utc()->toIso8601String();
    }
}
