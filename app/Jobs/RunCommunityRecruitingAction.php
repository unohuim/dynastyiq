<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\CommunityRecruitingAction;
use App\Models\CommunityWaitlistEntry;
use App\Models\DiscordServer;
use App\Models\Organization;
use App\Services\CommunityRecruitingDiscord;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** One bounded remote step per delivery; confirmed progress survives continuation. */
final class RunCommunityRecruitingAction implements ShouldQueue
{
    use Queueable;

    public int $timeout = 45;
    public int $tries = 0;
    public bool $failOnTimeout = true;
    public string $deadline;

    /** Serialize IDs only and bound overlapping-request waits. */
    public function __construct(public int $actionId)
    {
        $this->onQueue('default');
        $this->deadline = now()->addMinutes(15)->toIso8601String();
    }

    /** Waiting for this person's role/action lock cannot continue forever. */
    public function retryUntil(): \DateTimeInterface
    {
        return new \DateTimeImmutable($this->deadline);
    }

    /** Advance one server or message page, never retrying ambiguous sends automatically. */
    public function handle(CommunityRecruitingDiscord $discord): void
    {
        $action = CommunityRecruitingAction::find($this->actionId);
        if (! $action || $action->status !== 'queued') {
            return;
        }
        if (! Organization::whereKey($action->organization_id)->exists()) {
            $action->update(['status' => 'failed', 'error' => 'This community is no longer available.']);
            return;
        }
        $lock = Cache::store('database')->lock('recruiting:'.$action->organization_id.':'.$action->discord_user_id, 60);
        if (! $lock->get()) {
            $this->release(2);
            return;
        }
        try {
            if (! CommunityRecruitingAction::whereKey($action->id)->where('status', 'queued')->update(['status' => 'running', 'updated_at' => now()])) {
                return;
            }
            $action->refresh();
            $payload = $action->payload;
            $result = $action->result ?? ['cursor' => 0, 'steps' => []];
            $cursor = (int) ($result['cursor'] ?? 0);
            if ($action->kind === 'role') {
                $entry = CommunityWaitlistEntry::find($action->entry_id);
                if (! $entry || ($entry->left_at === null) !== $payload['joined']) {
                    $action->update(['status' => 'succeeded', 'result' => ['superseded' => true]]);
                    return;
                }
                $ids = $payload['server_ids'];
                if (isset($ids[$cursor])) {
                    $server = DiscordServer::where('organization_id', $action->organization_id)->find($ids[$cursor]);
                    if ($server) {
                        app(\App\Services\DiqBotManagement::class)->assertAllowed($server->discord_guild_id, 'recruiting');
                    }
                    $result['steps'][] = $server ? $discord->syncRole($server, $action->discord_user_id, $payload['joined']) : 'server_disconnected';
                }
                $more = isset($ids[$cursor + 1]);
            } else {
                $server = DiscordServer::where('organization_id', $action->organization_id)->findOrFail($payload['server_id']);
                app(\App\Services\DiqBotManagement::class)->assertAllowed($server->discord_guild_id, 'recruiting');
                if ($action->kind === 'kick') {
                    $discord->request('DELETE', '/guilds/'.$discord->id($server->discord_guild_id).'/members/'.$discord->id($action->discord_user_id), allowMissing: true);
                    $result['steps'][] = 'removed_from_selected_server';
                    $more = false;
                } else {
                    if ($action->entry_id && ! CommunityWaitlistEntry::whereKey($action->entry_id)->whereNull('left_at')->exists()) {
                        throw new \RuntimeException('This candidate has left the waitlist.');
                    }
                    $messages = $payload['messages'];
                    $result['steps'][] = $discord->message($server, $action->discord_user_id, $messages[$cursor], substr(hash('sha256', $action->id.':'.$cursor), 0, 24));
                    $more = isset($messages[$cursor + 1]);
                }
            }
            $result['cursor'] = $cursor + 1;
            $action->update(['result' => $result, 'status' => $more ? 'queued' : 'succeeded', 'error' => null]);
            if ($more) {
                self::dispatch($action->id)->delay(now()->addSecond());
            }
        } catch (Throwable $error) {
            $safe = get_class($error) === \RuntimeException::class ? mb_substr($error->getMessage(), 0, 240) : 'The Discord action could not be confirmed.';
            $action->update(['status' => in_array($action->kind, ['message', 'vacancies'], true) ? 'unknown' : 'failed', 'error' => $safe]);
        } finally {
            $action->refresh();
            app(\App\Services\DiqBotManagement::class)->observe([
                'event_id' => 'recruiting:'.$action->id.':'.($action->result['cursor'] ?? 0).':'.$action->status,
                'guild_id' => isset($server) ? $server->discord_guild_id : null, 'actor_id' => $action->discord_user_id,
                'kind' => $action->kind === 'role' ? 'role' : 'message', 'direction' => 'system',
                'status' => in_array($action->status, ['failed', 'unknown'], true) ? $action->status : 'succeeded',
                'content' => $action->kind.': '.($action->error ?? 'Confirmed step '.($action->result['cursor'] ?? 0)),
                'source' => 'recruiting',
            ]);
            $lock->release();
        }
    }

    /** Queue termination must leave an explicit outcome, not a permanent running label. */
    public function failed(?Throwable $exception): void
    {
        CommunityRecruitingAction::whereKey($this->actionId)->whereIn('status', ['queued', 'running'])
            ->update(['status' => 'unknown', 'error' => 'The worker stopped before confirmation. Check Discord before sending again.']);
    }
}
