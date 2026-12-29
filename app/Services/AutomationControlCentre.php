<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\RunAutomationExecution;
use App\Models\AutomationBinding;
use App\Models\AutomationCommand;
use App\Models\AutomationCommandVersion;
use App\Models\AutomationExecution;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Shared, versioned command admission for the admin UI and authenticated Discord bridge. */
class AutomationControlCentre
{
    public const ACTIVE = ['pending_approval', 'queued', 'running', 'unknown'];

    /** Missing migrations remain a local feature error rather than breaking the DIQ overview. */
    public function available(): bool
    {
        return Schema::hasTable('automation_executions');
    }

    /** Return observed runners without probing servers or dispatching work. */
    public function runners(): array
    {
        $observed = DB::table('automation_runners')->get()->keyBy('key');

        return collect(config('automations.runners'))->map(function (array $config, string $key) use ($observed): array {
            $row = $observed->get($key);
            $fresh = $row && $row->heartbeat_at && now()->parse($row->heartbeat_at)->gt(now()->subSeconds(config('automations.heartbeat_seconds')));

            return ['key' => $key, 'name' => $config['name'], 'configured' => $config['host'] !== '' && $config['enabled'],
                'online' => $fresh && hash_equals($config['host'], (string) $row->host), 'heartbeat_at' => $row?->heartbeat_at];
        })->values()->all();
    }

    /** Validate admin-owned terminal text separately from untrusted invocation inputs. */
    public function definition(array $input, ?int $commandId = null): array
    {
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:100'], 'description' => ['nullable', 'string', 'max:500'],
            'terminal' => ['required', 'string', 'max:8000'], 'runner' => ['required', Rule::in(['app', 'horizon'])],
            'target' => ['required', Rule::in(['local', 'testing', 'staging', 'production'])],
            'enabled' => ['required', 'boolean'], 'requires_approval' => ['required', 'boolean'],
            'safe_retry' => ['required', 'boolean'], 'cancellable' => ['required', 'boolean'],
            'timeout_seconds' => ['required', 'integer', 'between:1,1800'], 'concurrency' => ['required', 'integer', 'between:1,10'],
            'scope_input' => ['nullable', 'string', 'max:32'], 'parameters' => ['present', 'array', 'max:8'],
            'parameters.*' => ['array:name,type,required,default'],
            'parameters.*.name' => ['required', 'regex:/^[a-z][a-z0-9_]{0,31}$/', 'distinct'],
            'parameters.*.type' => ['required', Rule::in(['string', 'integer', 'boolean'])],
            'parameters.*.required' => ['required', 'boolean'], 'parameters.*.default' => ['nullable'],
            'binding' => ['nullable', 'array:slash_name,enabled,guild_ids,channel_ids,role_ids'],
            'binding.slash_name' => ['required_with:binding', 'regex:/^[a-z][a-z0-9-]{0,31}$/', Rule::notIn(['diq', 'connect', 'waitlist', 'vacancy']), Rule::unique('automation_bindings', 'slash_name')->ignore($commandId, 'command_id')],
            'binding.enabled' => ['required_with:binding', 'boolean'],
            'binding.guild_ids' => ['required_with:binding', 'array', 'min:1', 'max:100'],
            'binding.channel_ids' => ['sometimes', 'array', 'max:100'],
            'binding.role_ids' => ['sometimes', 'array', 'max:100'],
            'binding.guild_ids.*' => ['regex:/^\d{6,25}$/'], 'binding.channel_ids.*' => ['regex:/^\d{6,25}$/'],
            'binding.role_ids.*' => ['regex:/^\d{6,25}$/'],
        ])->validate();
        $data['description'] ??= '';
        if (! empty($data['binding'])) {
            $data['binding'] += ['channel_ids' => [], 'role_ids' => []];
        }
        if (str_contains($data['terminal'], "\0") || preg_match('/\{\{|\$\{\{|%[a-z][a-z0-9_]*%/i', $data['terminal'])) {
            throw ValidationException::withMessages(['terminal' => 'Use DIQ_INPUT_NAME environment variables; shell templates are not supported.']);
        }
        if ($this->redact($data['terminal']) !== $data['terminal']) {
            throw ValidationException::withMessages(['terminal' => 'Reference credentials from server configuration instead of entering secret values.']);
        }
        $names = array_column($data['parameters'], 'name');
        if (! empty($data['scope_input']) && ! in_array($data['scope_input'], $names, true)) {
            throw ValidationException::withMessages(['scope_input' => 'Choose a defined input for resource isolation.']);
        }
        foreach ($data['parameters'] as $parameter) {
            if (($parameter['default'] ?? null) !== null) {
                $this->inputs(['parameters' => [$parameter]], [$parameter['name'] => $parameter['default']]);
            }
        }
        // A production command always requires a recorded approval of its exact execution.
        $data['requires_approval'] = $data['target'] === 'production' || $data['requires_approval'];

        return $data;
    }

    /** Append a version atomically; updates never rewrite the code attached to an execution. */
    public function save(array $data, User $actor, ?AutomationCommand $command = null): AutomationCommand
    {
        Gate::forUser($actor)->authorize('automation-commands-edit');
        $expectedVersion = $command?->version;

        return DB::transaction(function () use ($data, $actor, $command, $expectedVersion): AutomationCommand {
            if ($command) {
                $command = AutomationCommand::whereKey($command->id)->lockForUpdate()->firstOrFail();
                abort_unless($command->version === $expectedVersion, 409, 'This command changed. Reload it before saving.');
                $command->update(['name' => $data['name'], 'enabled' => $data['enabled'], 'version' => $command->version + 1]);
            } else {
                abort_if(AutomationCommand::count() >= 100, 409, 'The command catalogue supports at most 100 definitions.');
                $command = AutomationCommand::create(['owner_id' => $actor->id, 'name' => $data['name'], 'enabled' => $data['enabled'], 'version' => 1]);
            }
            AutomationCommandVersion::create(['command_id' => $command->id, 'version' => $command->version,
                'definition' => $data, 'actor_id' => $actor->id]);
            $active = AutomationBinding::where('command_id', $command->id)->whereNull('retired_at')->first();
            if ($active && ($data['binding']['slash_name'] ?? null) !== $active->slash_name) {
                $active->update(['retired_at' => now(), 'enabled' => false]);
                $active = null;
            }
            if (! empty($data['binding'])) {
                // Reusing a formerly owned name preserves its remote registration identity.
                $active ??= AutomationBinding::where('slash_name', $data['binding']['slash_name'])->first();
                if ($active) {
                    $active->update([...$data['binding'], 'retired_at' => null]);
                } else {
                    AutomationBinding::create(['command_id' => $command->id, ...$data['binding']]);
                }
            }

            return $command;
        });
    }

    /** Latest definition is explicit; older execution versions never follow this mutable pointer. */
    public function version(AutomationCommand $command): AutomationCommandVersion
    {
        return AutomationCommandVersion::where('command_id', $command->id)->where('version', $command->version)->firstOrFail();
    }

    /** Strict allowlisted values become environment entries, never interpolated shell fragments. */
    public function inputs(array $definition, array $values): array
    {
        $rules = [];
        foreach ($definition['parameters'] as $parameter) {
            $key = $parameter['name'];
            if (! array_key_exists($key, $values) && ($parameter['default'] ?? null) !== null) {
                $values[$key] = $parameter['default'];
            }
            $rules[$key] = [$parameter['required'] ? 'required' : 'nullable', $parameter['type']];
            if ($parameter['type'] === 'string') {
                $rules[$key][] = 'max:500';
                $rules[$key][] = 'not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F]/';
            }
        }
        if (array_diff(array_keys($values), array_keys($rules))) {
            throw ValidationException::withMessages(['inputs' => 'Unknown command input.']);
        }

        $validated = Validator::make($values, $rules)->validate();
        foreach ($definition['parameters'] as $parameter) {
            $key = $parameter['name'];
            if (isset($validated[$key])) {
                if (is_string($validated[$key]) && $this->redact($validated[$key]) !== $validated[$key]) {
                    throw ValidationException::withMessages(['inputs.'.$key => 'Reference secrets from server configuration; do not submit credential values.']);
                }
                $validated[$key] = match ($parameter['type']) {
                    'integer' => (int) $validated[$key], 'boolean' => (bool) $validated[$key], default => $validated[$key],
                };
            }
        }
        ksort($validated);

        return $validated;
    }

    /** Freeze actor, exact definition and input set before any queue admission. */
    public function admit(AutomationCommand $command, User $actor, array $values, string $requestId, string $entrypoint = 'admin', ?array $identity = null): AutomationExecution
    {
        Gate::forUser($actor)->authorize('automation-commands-run');

        return DB::transaction(function () use ($command, $actor, $values, $requestId, $entrypoint, $identity): AutomationExecution {
            $command = AutomationCommand::whereKey($command->id)->lockForUpdate()->firstOrFail();
            $existing = AutomationExecution::where('request_id', $requestId)->first();
            if ($existing) {
                $snapshot = AutomationCommandVersion::findOrFail($existing->version_id)->definition;
                $normalized = $this->inputs($snapshot, $values);
                abort_unless($existing->command_id === $command->id && $existing->actor_id === $actor->id
                    && $existing->inputs == $normalized && $existing->entrypoint === $entrypoint && $existing->identity == $identity, 409, 'This request ID belongs to another invocation.');

                return $existing;
            }
            abort_unless($command->enabled, 409, 'This command is disabled.');
            $version = $this->version($command);
            $definition = $version->definition;
            $values = $this->inputs($definition, $values);
            $this->assertRunner($definition['runner']);
            $scope = hash('sha256', json_encode(empty($definition['scope_input']) ? 'command' : ($values[$definition['scope_input']] ?? null), JSON_THROW_ON_ERROR));
            $active = AutomationExecution::where('command_id', $command->id)->whereIn('status', self::ACTIVE);
            abort_if((clone $active)->where('scope_key', $scope)->exists(), 409, 'This resource already has an active or unconfirmed execution.');
            abort_if($active->count() >= $definition['concurrency'], 409, 'This command has reached its concurrency limit.');
            $row = AutomationExecution::create(['request_id' => $requestId, 'command_id' => $command->id,
                'version_id' => $version->id, 'actor_id' => $actor->id, 'runner' => $definition['runner'], 'target' => $definition['target'],
                'entrypoint' => $entrypoint, 'identity' => $identity, 'inputs' => $values, 'scope_key' => $scope,
                'status' => $definition['requires_approval'] ? 'pending_approval' : 'queued']);
            if ($row->status === 'queued') {
                RunAutomationExecution::dispatch($row->id, $row->runner)->afterCommit();
            }

            return $row;
        });
    }

    /** Admission requires fresh evidence from a runner explicitly configured for this destination. */
    public function assertRunner(string $key): void
    {
        $runner = collect($this->runners())->firstWhere('key', $key);
        abort_unless($runner && $runner['configured'] && $runner['online'], 409, 'The selected runner is not configured or has no fresh heartbeat.');
    }

    /** Explicit control never re-executes unknown outcomes or assumes cancellation undoes effects. */
    public function control(AutomationExecution $execution, string $action, User $actor, ?string $requestId = null, array $resolution = []): AutomationExecution
    {
        $ability = match ($action) {
            'retry' => 'run', 'cancel' => 'cancel', default => 'approve'
        };
        Gate::forUser($actor)->authorize('automation-commands-'.$ability);
        abort_unless(in_array($action, ['approve', 'cancel', 'retry', 'reconcile', 'resolve'], true), 422);
        if ($action === 'retry') {
            $definition = AutomationCommandVersion::findOrFail($execution->version_id)->definition;
            abort_unless(in_array($execution->status, ['failed', 'cancelled'], true) && $definition['safe_retry'], 409, 'Only confirmed failed/cancelled safe-to-repeat commands can be retried.');
            $command = AutomationCommand::findOrFail($execution->command_id);
            abort_unless($this->version($command)->id === $execution->version_id, 409, 'This command changed. Preview and submit a new invocation.');

            return $this->admit($command, $actor, $execution->inputs, (string) $requestId);
        }

        return DB::transaction(function () use ($execution, $action, $actor, $resolution): AutomationExecution {
            $row = AutomationExecution::whereKey($execution->id)->lockForUpdate()->firstOrFail();
            if ($action === 'approve') {
                abort_unless($row->status === 'pending_approval', 409, 'This execution is not awaiting approval.');
                abort_unless(AutomationCommand::findOrFail($row->command_id)->enabled, 409, 'This command is disabled.');
                $this->assertRunner($row->runner);
                $row->update(['approved_by' => $actor->id, 'approved_at' => now(), 'status' => 'queued']);
                RunAutomationExecution::dispatch($row->id, $row->runner)->afterCommit();
            } elseif ($action === 'cancel') {
                $definition = AutomationCommandVersion::findOrFail($row->version_id)->definition;
                abort_unless(in_array($row->status, ['queued', 'pending_approval', 'running'], true), 409, 'This execution cannot be cancelled.');
                abort_if($row->status === 'running' && ! $definition['cancellable'], 409, 'This running command does not support cancellation.');
                $row->update($row->status === 'running' ? ['cancel_requested' => true] : ['cancel_requested' => true, 'status' => 'cancelled', 'finished_at' => now()]);
            } elseif ($action === 'reconcile') {
                abort_unless($row->status === 'running' && $row->heartbeat_at?->lt(now()->subSeconds(120)), 409, 'Only a stale running execution can be marked unconfirmed.');
                $row->update(['status' => 'unknown', 'error' => 'Runner heartbeat was lost. Inspect this host before starting any replacement; it may still be working.']);
            } elseif ($action === 'resolve') {
                abort_unless($row->status === 'unknown', 409, 'Only an unconfirmed execution can be resolved after host inspection.');
                $row->update(['status' => $resolution['status'], 'finished_at' => now(),
                    'error' => 'Manually resolved after host inspection: '.$this->redact($resolution['note'])]);
            }
            $row->update(['controls' => [...($row->controls ?? []), ['action' => $action, 'actor_id' => $actor->id,
                'at' => now()->toIso8601String(), ...($action === 'resolve' ? ['status' => $resolution['status'], 'note' => $this->redact($resolution['note'])] : [])]]]);

            return $row;
        });
    }

    /** Expose bounded redacted output only to explicitly authorized inspectors. */
    public function executionPayload(AutomationExecution $row, bool $output = false): array
    {
        $data = $row->only(['id', 'command_id', 'version_id', 'actor_id', 'approved_by', 'runner', 'target', 'entrypoint', 'inputs',
            'status', 'cancel_requested', 'exit_code', 'approved_at', 'started_at', 'heartbeat_at', 'finished_at', 'created_at']);
        $data['stale'] = $row->status === 'running' && $row->heartbeat_at?->lt(now()->subSeconds(120));
        if ($output) {
            $data['output'] = $row->output;
            $data['error'] = $row->error;
            $data['definition'] = collect(AutomationCommandVersion::findOrFail($row->version_id)->definition)->except(['terminal', 'binding'])->all();
            $data['controls'] = $row->controls ?? [];
        }

        return $data;
    }

    /** Redact configured/environment credential values without reading environment files or exposing them. */
    public function redact(string $text): string
    {
        $values = Arr::dot(config()->all());
        foreach ((getenv() ?: []) as $key => $value) {
            $values['environment.'.$key] = $value;
        }
        foreach ($values as $key => $value) {
            if (is_string($value) && strlen($value) >= 4 && preg_match('/(?:secret|token|password|api[_-]?key|private[_-]?key|\.key$)/i', (string) $key)) {
                $text = str_replace($value, '[redacted]', $text);
            }
        }

        return app(DiqBotManagement::class)->redact($text);
    }
}
