<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\DiqBot;
use App\Models\DiqBotConnection;
use App\Models\DiqBotExchange;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Shared connection policy and redacted observation storage, independent of future command runners. */
class DiqBotManagement
{
    /** Existing bot pathways retain their behavior until the new migration has been deployed. */
    public function available(): bool
    {
        return Schema::hasTable('diq_bots');
    }

    /** Read the single initial identity without creating records on a GET. */
    public function bot(): DiqBot
    {
        return DiqBot::where('key', 'diq')->firstOrFail();
    }

    /** Pauses are authoritative per guild and optional feature; observations are allowed while paused. */
    public function allowed(?string $guildId, string $feature = 'commands'): bool
    {
        if (! $guildId || ! $this->available()) {
            return true;
        }
        $connection = DiqBotConnection::where('bot_id', $this->bot()->id)->where('guild_id', $guildId)->first();

        return ! $connection || ($connection->state === 'active' && ($connection->features[$feature] ?? true));
    }

    /** Suppressed work is terminal, not held for silent replay on resume. */
    public function assertAllowed(?string $guildId, string $feature): void
    {
        if (! $this->allowed($guildId, $feature)) {
            throw new RuntimeException('DIQ is paused or this feature is disabled for this server. Submit a new request after resuming.');
        }
    }

    /** Scrub known credentials and common credential-bearing text before encryption and display. */
    public function redact(string $text): string
    {
        foreach ([config('apiurls.discord-bot.key'), config('services.discord.bot_api_secret'), config('services.discord.client_secret'), config('app.key')] as $secret) {
            if (is_string($secret) && $secret !== '') {
                $text = str_replace($secret, '[redacted]', $text);
            }
        }
        $text = preg_replace('~https://(?:discord(?:app)?\.com)/api/webhooks/\S+~i', '[redacted webhook]', $text);
        $text = preg_replace('/\b(?:Bearer|Bot)\s+[^\s]+/i', '[redacted authorization]', $text);
        $text = preg_replace('/\b(api[_-]?key|secret(?:[_-]?id)?|token|password)\s*[=:]\s*[^\s&,]+/i', '$1=[redacted]', $text);

        return mb_substr($text, 0, 12000);
    }

    /** Persist once by source event ID; duplicate Discord deliveries do not inflate counts. */
    public function record(array $data): ?DiqBotExchange
    {
        if (! $this->available()) {
            return null;
        }
        $data['bot_id'] = $this->bot()->id;
        $data['content'] = $this->redact((string) ($data['content'] ?? ''));
        $data['actor_name'] = mb_substr($this->redact((string) ($data['actor_name'] ?? '')), 0, 128);
        $data['conversation_key'] = hash('sha256', ($data['guild_id'] ?? 'dm').':'.($data['channel_id'] ?? $data['event_id']));

        return DiqBotExchange::firstOrCreate(['event_id' => $data['event_id']], $data);
    }

    /** Observing a confirmed external action must never cause that action to be sent a second time. */
    public function observe(array $data): void
    {
        try {
            $this->record($data);
        } catch (\Throwable) {
            // The domain delivery record remains authoritative if operational telemetry is unavailable.
        }
    }
}
