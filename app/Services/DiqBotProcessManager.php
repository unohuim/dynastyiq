<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Process;
use RuntimeException;

/** Fixed local PM2 adapter. No browser-supplied paths, arguments, environment or shell text. */
class DiqBotProcessManager
{
    /** Control is deliberately unavailable until its production host is explicitly configured. */
    public function available(): bool
    {
        return config('diq_bot.control_enabled') && config('diq_bot.control_host') !== ''
            && hash_equals((string) config('diq_bot.control_host'), (string) gethostname());
    }

    /** Observe only the known process; raw PM2 JSON contains secrets and must never escape here. */
    public function status(): array
    {
        $rows = $this->run(['jlist']);
        foreach (json_decode($rows, true, 512, JSON_THROW_ON_ERROR) as $row) {
            if (($row['name'] ?? '') === 'diq-bot') {
                return ['status' => data_get($row, 'pm2_env.status', 'unknown'), 'pid' => $row['pid'] ?? null,
                    'started_at_ms' => data_get($row, 'pm2_env.pm_uptime'), 'restarts' => data_get($row, 'pm2_env.restart_time')];
            }
        }

        return ['status' => 'not_registered'];
    }

    /** Start means resume the existing registered PM2 process; it never installs another process. */
    public function control(string $action): array
    {
        if (! in_array($action, ['start', 'stop', 'restart'], true)) {
            throw new RuntimeException('Unsupported bot control.');
        }
        $this->run([$action === 'start' ? 'restart' : $action, 'diq-bot']);

        return $this->status();
    }

    /** Keep control outside the bot and outside shared Horizon workers; commands have bounded runtime. */
    private function run(array $arguments): string
    {
        if (! $this->available()) {
            throw new RuntimeException('Bot process control is not configured on this app host.');
        }
        try {
            $result = Process::path(base_path('diq-bot'))->timeout(8)
                ->env(['PM2_HOME' => (string) config('diq_bot.pm2_home')])
                ->run([(string) config('diq_bot.pm2_binary'), ...$arguments]);
            if (! $result->successful()) {
                throw new RuntimeException('PM2 could not confirm this operation.');
            }

            return $result->output();
        } catch (\Throwable) {
            throw new RuntimeException('Bot process control could not be confirmed. Check its observed status before retrying.');
        }
    }
}
