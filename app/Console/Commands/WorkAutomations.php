<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Queue\Events\Looping;

/** Explicitly provisioned host-local consumer; never started by a browser or Discord request. */
class WorkAutomations extends Command
{
    protected $signature = 'automation:work {runner : app or horizon} {--once : Consume at most one delivery}';

    protected $description = 'Consume only this explicitly configured host’s automation queue';

    /** Report live presence between bounded deliveries and enforce exact host binding. */
    public function handle(): int
    {
        $key = (string) $this->argument('runner');
        $runner = config('automations.runners.'.$key);
        if (! $runner || ! $runner['enabled'] || $runner['host'] === '' || ! hash_equals($runner['host'], (string) gethostname())) {
            $this->error('This runner must be explicitly enabled and bound to this host.');

            return self::FAILURE;
        }
        $heartbeat = function () use ($key): void {
            DB::table('automation_runners')->updateOrInsert(['key' => $key], ['host' => gethostname(), 'heartbeat_at' => now(), 'updated_at' => now()]);
        };
        $heartbeat();
        Event::listen(Looping::class, $heartbeat);

        // Retain Laravel's scope reset, memory recycling and graceful signal handling.
        return $this->call('queue:work', ['connection' => 'automation', '--queue' => 'automation-'.$key,
            '--once' => (bool) $this->option('once'), '--sleep' => 2, '--timeout' => 1860, '--tries' => 1,
            '--max-jobs' => 100, '--max-time' => 3600]);
    }
}
