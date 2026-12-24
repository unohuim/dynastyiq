<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\DiscordServer;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Fixed-host Discord operations scoped by Laravel-owned server records. */
class CommunityRecruitingDiscord
{
    /** Perform a bounded bot request; never expose the token or raw provider error. */
    public function request(string $method, string $path, array $body = [], bool $allowMissing = false): ?array
    {
        $token = (string) config('apiurls.discord-bot.key');
        if ($token === '') {
            throw new RuntimeException('The DIQ bot token is not configured.');
        }
        $response = Http::withToken($token, 'Bot')->withOptions(['allow_redirects' => false, 'proxy' => ''])
            ->connectTimeout(3)->timeout(8)->send($method, 'https://discord.com/api/v10'.$path, $body === [] ? [] : ['json' => $body]);
        if ($allowMissing && $response->status() === 404) {
            return null;
        }
        if (! $response->successful()) {
            throw new RuntimeException('Discord rejected this action (HTTP '.$response->status().'). Check bot permissions and the user’s DM settings.');
        }

        return $response->status() === 204 ? [] : $response->json();
    }

    /** Validate identifiers before constructing fixed-host API paths. */
    public function id(string $id): string
    {
        if (! preg_match('/^\d{6,25}$/', $id)) {
            throw new RuntimeException('A valid Discord identifier is required.');
        }

        return $id;
    }

    /** Return present membership only; absence is distinct from a failed permission check. */
    public function member(DiscordServer $server, string $discordId): ?array
    {
        return $this->request('GET', '/guilds/'.$this->id($server->discord_guild_id).'/members/'.$this->id($discordId), allowMissing: true);
    }

    /** Only the dedicated Waitlist role can be changed, never a GM or arbitrary role. */
    public function role(DiscordServer $server): string
    {
        $roles = $this->request('GET', '/guilds/'.$this->id($server->discord_guild_id).'/roles');
        $configured = (string) data_get($server->meta, 'waitlist_role_id', '');
        $matches = collect($roles)->filter(fn ($role) => is_array($role) && ! ($role['managed'] ?? false)
            && strcasecmp((string) ($role['name'] ?? ''), 'Waitlist') === 0
            && ($configured === '' || (string) $role['id'] === $configured));
        if ($matches->count() !== 1) {
            throw new RuntimeException('Choose or create one Waitlist role for this server in DIQ’s Waitlist settings.');
        }

        return $this->id((string) $matches->first()['id']);
    }

    /** Apply idempotent membership intent to the dedicated role. */
    public function syncRole(DiscordServer $server, string $discordId, bool $joined): string
    {
        $member = $this->member($server, $discordId);
        if ($member === null) {
            return 'not_in_server';
        }
        $role = $this->role($server);
        if (in_array($role, $member['roles'] ?? [], true) === $joined) {
            return 'already_synced';
        }
        $this->request($joined ? 'PUT' : 'DELETE', '/guilds/'.$this->id($server->discord_guild_id).'/members/'.$this->id($discordId).'/roles/'.$role);

        return 'synced';
    }

    /** Explicitly send one message page; remote message ID is required before reporting success. */
    public function message(DiscordServer $server, string $discordId, string $content, string $nonce): string
    {
        if ($this->member($server, $discordId) === null) {
            throw new RuntimeException('This person is not currently in the selected Discord server.');
        }
        $dm = $this->request('POST', '/users/@me/channels', ['recipient_id' => $this->id($discordId)]);
        $message = $this->request('POST', '/channels/'.$this->id((string) ($dm['id'] ?? '')).'/messages', [
            'content' => $content, 'allowed_mentions' => ['parse' => []], 'nonce' => $nonce, 'enforce_nonce' => true,
        ]);
        if (empty($message['id'])) {
            throw new RuntimeException('Discord did not confirm message delivery. Check before sending again.');
        }

        return (string) $message['id'];
    }
}
