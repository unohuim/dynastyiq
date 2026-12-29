<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\AutomationCommand;
use App\Models\AutomationCommandVersion;
use App\Models\AutomationExecution;
use App\Models\User;
use App\Services\AutomationControlCentre;
use App\Services\AutomationDiscordAccess;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Process;
use Throwable;

/** One bounded process on one explicitly bound server; uncertain deliveries never auto-replay. */
class RunAutomationExecution implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1860;

    /** Destination is serialized at admission, never inferred by the receiving worker. */
    public function __construct(public int $executionId, public string $runner)
    {
        $this->onConnection('automation')->onQueue('automation-'.$runner);
    }

    /** Atomically claim once, recheck authority, then run trusted code with isolated input variables. */
    public function handle(AutomationControlCentre $centre): void
    {
        $row = DB::transaction(function (): ?AutomationExecution {
            $row = AutomationExecution::whereKey($this->executionId)->lockForUpdate()->first();
            if (! $row || $row->status !== 'queued') {
                return null;
            }
            $row->update(['status' => 'running', 'started_at' => now(), 'heartbeat_at' => now()]);

            return $row;
        });
        if (! $row) {
            return;
        }
        $started = false;
        try {
            $config = config('automations.runners.'.$this->runner);
            if (! $config || ! $config['enabled'] || $config['host'] === '' || ! hash_equals($config['host'], (string) gethostname()) || $row->runner !== $this->runner) {
                throw new \RuntimeException('The delivery reached an unconfigured or incorrect host.');
            }
            if (! AutomationCommand::findOrFail($row->command_id)->enabled) {
                throw new \RuntimeException('This command was disabled before execution.');
            }
            $definition = AutomationCommandVersion::findOrFail($row->version_id)->definition;
            $actor = User::findOrFail($row->actor_id);
            Gate::forUser($actor)->authorize('automation-commands-run');
            if ($definition['requires_approval']) {
                Gate::forUser(User::findOrFail($row->approved_by))->authorize('automation-commands-approve');
                if (! $row->approved_at) {
                    throw new \RuntimeException('The exact execution has not been approved.');
                }
            }
            if ($definition['target'] !== app()->environment()) {
                throw new \RuntimeException('The selected target does not match this runner application environment.');
            }
            if ($row->entrypoint === 'discord') {
                app(AutomationDiscordAccess::class)->execution($row);
            }
            $environment = ['DIQ_EXECUTION_ID' => (string) $row->id, 'DIQ_EXECUTION_TARGET' => $row->target];
            foreach ($row->inputs as $key => $value) {
                $environment['DIQ_INPUT_'.strtoupper($key)] = is_bool($value) ? ($value ? '1' : '0') : (string) ($value ?? '');
            }
            $output = '';
            $outputBytes = 0;
            // A start exception can occur after the OS accepted the child; treat it as ambiguous.
            $started = true;
            $process = Process::path(base_path())->env($environment)->timeout($definition['timeout_seconds'])
                ->start(['/bin/bash', '-c', $definition['terminal']], function (string $type, string $chunk) use (&$output, &$outputBytes): void {
                    // A bounded rolling buffer is redacted before every database write and response.
                    $output = substr($output.$chunk, -(int) config('automations.output_limit'));
                    $outputBytes += strlen($chunk);
                });
            $last = 0.0;
            while ($process->running()) {
                $process->ensureNotTimedOut();
                if ($outputBytes > (int) config('automations.process_output_limit')) {
                    $process->stop(3);
                    $row->update(['status' => 'unknown', 'finished_at' => now(), 'output' => $centre->redact($output),
                        'error' => 'Process output exceeded the configured safety limit; termination was requested. Inspect external effects before retrying.']);

                    return;
                }
                if (microtime(true) - $last >= 2) {
                    $row->refresh();
                    $row->update(['heartbeat_at' => now(), 'output' => $centre->redact($output)]);
                    DB::table('automation_runners')->where('key', $this->runner)->update(['heartbeat_at' => now(), 'updated_at' => now()]);
                    if ($row->cancel_requested || $row->status !== 'running') {
                        $process->stop(3);
                        if (in_array($row->status, ['running', 'unknown'], true)) {
                            $row->update(['status' => 'unknown', 'finished_at' => now(),
                                'error' => 'Process termination requested. Inspect child processes and external effects before starting replacement work.']);
                        }

                        return;
                    }
                    $last = microtime(true);
                }
                usleep(100000);
            }
            $result = $process->wait();
            $row->refresh();
            if ($row->status !== 'running') {
                return;
            }
            $row->update(['status' => $result->successful() ? 'succeeded' : 'failed', 'exit_code' => $result->exitCode(),
                'output' => $centre->redact($output), 'heartbeat_at' => now(), 'finished_at' => now(),
                'error' => $result->successful() ? null : 'The process returned a nonzero exit code. Inspect its output.']);
        } catch (Throwable $error) {
            if (isset($process)) {
                try {
                    $process->stop(3);
                } catch (Throwable) {
                    // Unknown external effects must retain their resource claim.
                }
            }
            $row->refresh();
            if ($row->status === 'running') {
                $row->update(['status' => $started ? 'unknown' : 'failed', 'finished_at' => now(),
                    'error' => $started ? 'Process outcome is unconfirmed. Inspect this host before repeating work.'
                        : $centre->redact($error->getMessage())]);
            }
        }
    }

    /** Worker loss never turns a possibly running command back into a queued command. */
    public function failed(?Throwable $error): void
    {
        AutomationExecution::whereKey($this->executionId)->where('status', 'running')->update([
            'status' => 'unknown', 'error' => 'The worker stopped before confirming the outcome. Inspect the runner.', 'updated_at' => now(),
        ]);
    }
}
