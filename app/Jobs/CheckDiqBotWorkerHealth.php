<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\DiqBot;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Explicit probe observes a real worker's loaded configuration, not just the web app's settings. */
class CheckDiqBotWorkerHealth implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 10;

    /** Use the same existing queue as recruiting actions. */
    public function __construct()
    {
        $this->onQueue('default');
    }

    /** Store only presence flags and worker identity; never credential values. */
    public function handle(): void
    {
        DiqBot::where('key', 'diq')->update(['worker_checked_at' => now(), 'worker_health' => json_encode([
            'host' => gethostname(), 'bot_token_present' => filled(config('apiurls.discord-bot.key')),
            'bot_api_secret_present' => filled(config('services.discord.bot_api_secret')),
        ], JSON_THROW_ON_ERROR)]);
    }
}
