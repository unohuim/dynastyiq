<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\CheckDiqBotWorkerHealth;
use App\Models\DiqBotConnection;
use App\Models\DiqBotControl;
use App\Models\DiqBotExchange;
use App\Models\DiscordCommand;
use App\Models\DiscordServer;
use App\Services\CommunityRecruitingDiscord;
use App\Services\DiqBotManagement;
use App\Services\DiqBotProcessManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/** Global DIQ admin interface. Community managers keep their existing Communities controls. */
class DiqBotController extends Controller
{
    /** Enforce domain authorization on every action, not just the navigation link. */
    private function authorizeAdmin(DiqBotManagement $management): void
    {
        Gate::authorize('manage-diq-bot');
        abort_unless($management->available(), 503, 'Run the DIQ bot management migration before opening this panel.');
    }

    /** Initial page reads stored observations only; it never invokes PM2 or Discord. */
    public function index(DiqBotManagement $management): Response
    {
        $this->authorizeAdmin($management);

        return Inertia::render('Admin/Automations', ['initial' => $this->overview($management), 'endpoints' => self::panelEndpoints()]);
    }

    /** Share route configuration between the admin tab and the retained standalone entry point. */
    public static function panelEndpoints(): array
    {
        return [
            'overview' => route('admin.automations.overview'), 'servers' => route('admin.automations.servers'),
            'exchanges' => route('admin.automations.exchanges'), 'commands' => route('admin.automations.commands'),
            'process' => route('admin.automations.process'), 'probe' => route('admin.automations.probe'),
            'workspace' => route('admin.automation-tasks.index'),
        ];
    }

    /** Quiet polling reads snapshots; runtime readiness and stale evidence are separate. */
    public function status(DiqBotManagement $management): JsonResponse
    {
        $this->authorizeAdmin($management);

        return response()->json($this->overview($management));
    }

    /** Current bot observations and bounded summaries, never credentials or raw PM2 output. */
    private function overview(DiqBotManagement $management): array
    {
        $bot = $management->bot();
        $fresh = $bot->heartbeat_at && $bot->heartbeat_at->gt(now()->subSeconds(config('diq_bot.heartbeat_stale_seconds')));
        $events = DiqBotExchange::where('bot_id', $bot->id)->where('created_at', '>=', now()->startOfDay());
        $latest = DiqBotControl::where('bot_id', $bot->id)->whereNull('connection_id')->latest('id')->first();

        return ['name' => $bot->name, 'status' => $fresh ? (data_get($bot->runtime, 'ready') ? 'online' : 'connecting') : 'unknown',
            'heartbeat_at' => $bot->heartbeat_at?->toIso8601String(), 'runtime' => $bot->runtime,
            'worker_checked_at' => $bot->worker_checked_at?->toIso8601String(), 'worker_health' => $bot->worker_health,
            'app_health' => ['bot_token_present' => filled(config('apiurls.discord-bot.key')), 'bot_api_secret_present' => filled(config('services.discord.bot_api_secret'))],
            'control_available' => app(DiqBotProcessManager::class)->available(),
            'connections' => DiqBotConnection::where('bot_id', $bot->id)->count(),
            'interactions_today' => (clone $events)->where('direction', 'in')->count(),
            'messages_today' => (clone $events)->where('direction', 'out')->where('status', 'sent')->count(),
            'failures_today' => (clone $events)->where('status', 'failed')->count(),
            'latest_process_control' => $latest?->toArray(),
            'recent_controls' => DiqBotControl::where('bot_id', $bot->id)->latest('id')->limit(10)->get(['id', 'action', 'status', 'connection_id', 'error', 'updated_at'])->map->toArray(),
            'activity' => DiqBotExchange::where('bot_id', $bot->id)->latest('id')->limit(8)->get(['id', 'kind', 'status', 'actor_name', 'command', 'created_at'])];
    }

    /** List connected and observed guilds without creating or importing communities. */
    public function servers(Request $request, DiqBotManagement $management): JsonResponse
    {
        $this->authorizeAdmin($management);
        $page = DiqBotConnection::where('bot_id', $management->bot()->id)->orderBy('name')->paginate(25);
        $guilds = DiscordServer::with('organization:id,name')->whereIn('discord_guild_id', $page->pluck('guild_id'))->get()->groupBy('discord_guild_id');
        $page->setCollection($page->getCollection()->map(function ($connection) use ($guilds): array {
            $server = $guilds->get($connection->guild_id, collect())->first();

            return [...$connection->only(['id', 'guild_id', 'name', 'state', 'installed', 'checked_at', 'permissions', 'features']),
                'communities' => $guilds->get($connection->guild_id, collect())->pluck('organization.name')->filter()->values(),
                'role_configured' => filled(data_get($server?->meta, 'waitlist_role_id')),
                'install_url' => $server ? route('organizations.discord-servers.bot.install', [$server->organization_id, $server]) : null,
                'action_url' => route('admin.automations.connection', $connection)];
        }));

        return response()->json($page);
    }

    /** Search safe identity/window metadata; message content is decrypted only for the chosen admin page. */
    public function exchanges(Request $request, DiqBotManagement $management): JsonResponse
    {
        $this->authorizeAdmin($management);
        $data = $request->validate(['q' => ['nullable', 'string', 'max:120'], 'guild_id' => ['nullable', 'regex:/^\d{6,25}$/'],
            'view' => ['nullable', Rule::in(['conversations', 'activity'])],
            'channel_id' => ['nullable', 'regex:/^\d{6,25}$/'], 'conversation_key' => ['nullable', 'regex:/^[a-f0-9]{64}$/'],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'status' => ['nullable', Rule::in(['received', 'sent', 'succeeded', 'failed', 'paused', 'unknown'])],
            'kind' => ['nullable', Rule::in(['command', 'message', 'reply', 'role', 'report', 'control'])]]);
        $query = DiqBotExchange::where('bot_id', $management->bot()->id);
        foreach (['guild_id', 'channel_id', 'conversation_key', 'status', 'kind'] as $key) {
            if (! empty($data[$key])) {
                $query->where($key, $data[$key]);
            }
        }
        if (! empty($data['q'])) {
            $query->where(fn ($q) => $q->where('actor_name', 'like', '%'.$data['q'].'%')->orWhere('actor_id', $data['q'])->orWhere('command', 'like', '%'.$data['q'].'%'));
        }
        if (! empty($data['from'])) {
            $query->whereDate('created_at', '>=', $data['from']);
        }
        if (! empty($data['to'])) {
            $query->whereDate('created_at', '<=', $data['to']);
        }
        if (empty($data['conversation_key']) && ($data['view'] ?? 'conversations') === 'conversations') {
            $query->whereIn('id', (clone $query)->selectRaw('max(id)')->groupBy('conversation_key'));
        }
        $page = $query->orderBy('id', empty($data['conversation_key']) ? 'desc' : 'asc')->paginate(50);

        return response()->json($page)->header('Cache-Control', 'private, no-store');
    }

    /** Existing definitions and actual observed commands remain distinct; editing belongs to PR22. */
    public function commands(DiqBotManagement $management): JsonResponse
    {
        $this->authorizeAdmin($management);
        $bot = $management->bot();
        $usage = DiqBotExchange::where('bot_id', $bot->id)->whereNotNull('command')->where('direction', 'in')
            ->selectRaw('command, count(*) as uses, max(created_at) as last_used')->groupBy('command')->get();

        return response()->json(['definitions' => DiscordCommand::orderBy('command_slug')->get(['command_slug', 'name', 'description', 'enabled']),
            'registered' => data_get($bot->runtime, 'commands', []), 'usage' => $usage]);
    }

    /** Authoritative explicit worker probe; opening/polling the page never queues work. */
    public function probe(DiqBotManagement $management): JsonResponse
    {
        $this->authorizeAdmin($management);
        CheckDiqBotWorkerHealth::dispatch();

        return response()->json(['queued' => true], 202);
    }

    /** Fixed process actions execute only on the explicitly bound app host, not Horizon. */
    public function process(Request $request, DiqBotManagement $management, DiqBotProcessManager $process): JsonResponse
    {
        $this->authorizeAdmin($management);
        $data = $request->validate(['action' => ['required', Rule::in(['status', 'start', 'stop', 'restart'])],
            'request_id' => ['required', 'uuid'], 'confirmation' => ['required_unless:action,status', Rule::in(['CONFIRM'])]]);

        return $this->control($request, $management, $data, null, fn () => $data['action'] === 'status' ? $process->status() : $process->control($data['action']));
    }

    /** Manage only the bot connection; never call the existing destructive community-disconnect route. */
    public function connection(Request $request, DiqBotConnection $connection, DiqBotManagement $management, CommunityRecruitingDiscord $discord): JsonResponse
    {
        $this->authorizeAdmin($management);
        abort_unless((int) $connection->bot_id === (int) $management->bot()->id, 404);
        $data = $request->validate(['action' => ['required', Rule::in(['pause', 'resume', 'remove', 'refresh', 'features'])],
            'request_id' => ['required', 'uuid'], 'confirmation' => ['required_if:action,remove', Rule::in(['REMOVE'])],
            'features' => ['required_if:action,features', 'array:commands,welcome,roles,recruiting,reports,drafts'], 'features.*' => ['boolean']]);

        return $this->control($request, $management, $data, $connection, function () use ($data, $connection, $discord): array {
            $url = '/users/@me/guilds/'.$discord->id($connection->guild_id);
            if ($data['action'] === 'remove') {
                $discord->request('DELETE', $url, allowMissing: true);
                $connection->update(['state' => 'removed', 'installed' => false, 'checked_at' => now()]);
            } elseif (in_array($data['action'], ['refresh', 'resume'], true)) {
                $guild = $discord->request('GET', '/guilds/'.$discord->id($connection->guild_id), allowMissing: true);
                $connection->update(['installed' => $guild !== null, 'checked_at' => now()]);
                if ($data['action'] === 'resume') {
                    abort_unless($guild !== null, 409, 'Reinstall DIQ through Discord before resuming this connection.');
                    $connection->update(['state' => 'active']);
                }
            } elseif ($data['action'] === 'pause') {
                $connection->update(['state' => 'paused']);
            } else {
                $connection->update(['features' => $data['features']]);
            }

            return $connection->fresh()->only(['state', 'installed', 'features', 'checked_at']);
        });
    }

    /** Deduplicate explicit controls, serialize only this bot/connection and keep uncertain outcomes visible. */
    private function control(Request $request, DiqBotManagement $management, array $data, ?DiqBotConnection $connection, callable $operation): JsonResponse
    {
        $bot = $management->bot();
        $parameters = $data['features'] ?? [];
        ksort($parameters);
        $parametersHash = hash('sha256', json_encode($parameters, JSON_THROW_ON_ERROR));
        $existing = DiqBotControl::where('request_id', $data['request_id'])->first();
        if ($existing) {
            abort_unless((int) $existing->bot_id === (int) $bot->id && $existing->connection_id === $connection?->id
                && $existing->action === $data['action'] && (int) $existing->actor_id === (int) $request->user()->id
                && $existing->parameters_hash === $parametersHash, 409);

            return response()->json($existing);
        }
        $lock = Cache::store('database')->lock('diq-control:'.$bot->id.':'.($connection?->id ?? 'process'), 30);
        abort_unless($lock->get(), 409, 'Another control is in progress. Wait for its result.');
        try {
            $row = DiqBotControl::firstOrCreate(['request_id' => $data['request_id']], [
                'bot_id' => $bot->id, 'connection_id' => $connection?->id, 'actor_id' => $request->user()->id, 'action' => $data['action'], 'parameters_hash' => $parametersHash, 'status' => 'running',
            ]);
            if (! $row->wasRecentlyCreated) {
                abort_unless((int) $row->bot_id === (int) $bot->id && $row->connection_id === $connection?->id
                    && $row->action === $data['action'] && (int) $row->actor_id === (int) $request->user()->id
                    && $row->parameters_hash === $parametersHash, 409);
                return response()->json($row);
            }
            try {
                $result = $operation();
                $row->update(['status' => 'succeeded', 'result' => $result]);
            } catch (Throwable) {
                $row->update(['status' => 'unknown', 'error' => 'Operation was not confirmed. Refresh observed status before retrying.']);
            }
            $management->record(['event_id' => 'control:'.$row->id, 'guild_id' => $connection?->guild_id,
                'kind' => 'control', 'direction' => 'system', 'status' => $row->status, 'actor_name' => $request->user()->name,
                'content' => $data['action'].': '.($row->error ?? 'confirmed'), 'source' => 'admin']);

            return response()->json($row);
        } finally {
            $lock->release();
        }
    }
}
