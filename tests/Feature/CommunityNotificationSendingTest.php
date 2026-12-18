<?php

declare(strict_types=1);

use App\Jobs\SendCommunityNotificationJob;
use App\Models\CommunityNotificationConfig;
use App\Models\CommunityNotificationDelivery;
use App\Models\CommunityWebhookDestination;
use App\Models\DiscordServer;
use App\Models\NhlGame;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Services\CommunityNotificationReport;
use App\Services\CommunityNotificationSender;
use App\Services\CommunityNotificationTransport;
use App\Services\PredictionWebhookDelivery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Minimal durable delivery fixture; URLs and snapshots are never API response fields. */
function manualDelivery(CommunityNotificationConfig $config, array $extra = []): CommunityNotificationDelivery
{
    return CommunityNotificationDelivery::create(array_replace([
        'organization_id' => $config->organization_id, 'notification_id' => $config->id,
        'request_id' => 'd79ad8f2-6010-470b-9acc-000000000001', 'status' => 'queued',
        'configuration' => $config->attributesToArray(), 'destination' => 'https://example.test/private-token',
        'expires_at' => now()->addHour(),
    ], $extra));
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 15:00:00 UTC'));
    fake()->seed(815);
    Bus::fake(); Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['id' => 'confirmed-message'], 200)]);
    $this->user = User::factory()->create();
    $this->organization = Organization::create(['name' => 'Reports', 'slug' => 'manual-reports', 'settings' => [], 'owner_user_id' => $this->user->id]);
    $this->user->organizations()->attach($this->organization->id);
    $role = Role::firstOrCreate(['slug' => 'manual-report-manager'], ['name' => 'Manager', 'level' => 10]);
    $this->user->roles()->attach($role->id, ['organization_id' => $this->organization->id]);
    $this->webhook = CommunityWebhookDestination::create(['organization_id' => $this->organization->id, 'name' => 'Reports', 'receiving_url' => 'https://example.test/private-token']);
    $this->config = CommunityNotificationConfig::create([
        'organization_id' => $this->organization->id, 'name' => 'Top Goals', 'report_key' => 'leaders.goals',
        'time_window' => 'last_night', 'aggregation' => 'totals', 'entity' => 'player', 'position' => 'skater',
        'rookie_status' => 'all', 'frequency' => 'daily', 'weekdays' => [], 'delivery_time' => '05:00', 'timezone' => 'America/Toronto',
        'delivery_method' => 'webhook', 'webhook_destination_id' => $this->webhook->id,
    ]);
    $this->sendUrl = route('communities.notifications.send', [$this->organization, $this->config]);
    $this->requestId = 'd79ad8f2-6010-470b-9acc-000000000001';
    $this->report = ['title' => 'Top Goals', 'report' => 'Top Goals · Totals', 'period' => '2026-12-17',
        'timezone' => 'America/Toronto', 'generated_at' => now()->toIso8601String(), 'note' => 'Stored DIQ facts',
        'rows' => [['name' => 'Player One', 'detail' => '2', 'value' => 2]]];
    $this->game = function (int $id, string $date = '2026-12-17', string $state = 'OFF'): void {
        NhlGame::create(['nhl_game_id' => $id, 'season_id' => '20262027', 'game_type' => 2, 'game_date' => $date,
            'game_dow' => 'Thursday', 'game_month' => 'December', 'game_state' => $state, 'period_type' => 'REG',
            'home_team_id' => 10, 'away_team_id' => 6, 'home_team_abbrev' => 'TOR', 'away_team_abbrev' => 'BOS']);
    };
    $this->box = fn (int $game, int $player, int $goals = 2, array $extra = []) => DB::table('nhl_boxscores')->insert(array_replace([
        'nhl_game_id' => $game, 'nhl_player_id' => $player, 'nhl_team_id' => 10, 'player_name' => 'Player '.$player,
        'position' => 'C', 'toi_seconds' => 1200, 'goals' => $goals, 'assists' => 1, 'points' => $goals + 1,
    ], $extra));
});

it('denies guest manual sends', function (): void {
    $this->postJson($this->sendUrl, ['request_id' => $this->requestId])->assertUnauthorized();
});
it('denies manual sends by ordinary community members', function (): void {
    $this->user->roles()->detach();
    $this->actingAs($this->user)->postJson($this->sendUrl, ['request_id' => $this->requestId])->assertForbidden();
});
it('denies sends from outside the community', function (): void {
    $this->actingAs(User::factory()->create())->postJson($this->sendUrl, ['request_id' => $this->requestId])->assertForbidden();
});
it('requires a UUID to deduplicate the send action', function (): void {
    $this->actingAs($this->user)->postJson($this->sendUrl, ['request_id' => 'not-a-uuid'])->assertUnprocessable()->assertJsonValidationErrors('request_id');
});
it('admits a manager request without contacting its receiving URL on the web request', function (): void {
    $this->actingAs($this->user)->postJson($this->sendUrl, ['request_id' => $this->requestId])->assertAccepted()->assertJsonPath('delivery.status', 'queued');
    expect(CommunityNotificationDelivery::count())->toBe(1);
    Http::assertNothingSent();
});
it('returns the same attempt for a repeated request ID', function (): void {
    $sender = app(CommunityNotificationSender::class);
    $first = $sender->enqueue($this->config, $this->requestId);
    $second = $sender->enqueue($this->config, $this->requestId);
    expect($second->id)->toBe($first->id);
    expect(CommunityNotificationDelivery::count())->toBe(1);
});
it('reuses an active attempt even when a second browser supplies another request ID', function (): void {
    $sender = app(CommunityNotificationSender::class);
    $first = $sender->enqueue($this->config, $this->requestId);
    $second = $sender->enqueue($this->config, 'd79ad8f2-6010-470b-9acc-000000000002');
    expect($second->id)->toBe($first->id);
});
it('encrypts the destination snapshot and hides it from delivery responses', function (): void {
    $row = manualDelivery($this->config);
    expect(DB::table('community_notification_deliveries')->where('id', $row->id)->value('destination'))->not->toContain('private-token');
    $this->actingAs($this->user)->getJson(route('communities.notifications.delivery', [$this->organization, $row]))
        ->assertOk()->assertJsonMissingPath('delivery.destination')->assertJsonMissingPath('delivery.configuration')->assertDontSee('private-token');
});
it('denies guest delivery status reads', function (): void {
    $row = manualDelivery($this->config);
    $this->getJson(route('communities.notifications.delivery', [$this->organization, $row]))->assertUnauthorized();
});
it('denies status reads by ordinary members', function (): void {
    $row = manualDelivery($this->config); $this->user->roles()->detach();
    $this->actingAs($this->user)->getJson(route('communities.notifications.delivery', [$this->organization, $row]))->assertForbidden();
});
it('denies delivery status reads outside the community', function (): void {
    $row = manualDelivery($this->config);
    $this->actingAs(User::factory()->create())->getJson(route('communities.notifications.delivery', [$this->organization, $row]))->assertForbidden();
});
it('exposes the latest attempt after refreshing the inventory', function (): void {
    $row = manualDelivery($this->config, ['status' => 'sent', 'sent_at' => now()]);
    $this->actingAs($this->user)->getJson(route('communities.notifications.index', $this->organization))
        ->assertOk()->assertJsonPath('notifications.0.latest_delivery.id', $row->id)->assertJsonPath('notifications.0.latest_delivery.status', 'sent');
});
it('records worker failure without exposing exception text', function (): void {
    $row = manualDelivery($this->config);
    (new SendCommunityNotificationJob($row->id))->failed(new RuntimeException('https://example.test/private-token'));
    expect($row->fresh()->status)->toBe('failed');
    expect($row->fresh()->last_error)->not->toContain('private-token');
});
it('uses projections workers for bounded manual report generation', function (): void {
    $job = new SendCommunityNotificationJob(1);
    expect($job->queue)->toBe('projections')->and($job->tries)->toBe(1);
});
it('does not send a completed attempt twice', function (): void {
    $row = manualDelivery($this->config, ['status' => 'sent', 'sent_at' => now()]);
    app(CommunityNotificationSender::class)->deliver($row->id);
    Http::assertNothingSent();
});
it('does not send a deleted notification', function (): void {
    $row = manualDelivery($this->config); $this->config->delete();
    app(CommunityNotificationSender::class)->deliver($row->id);
    expect($row->fresh()->status)->toBe('failed'); Http::assertNothingSent();
});
it('expires abandoned attempts and makes their failure visible', function (): void {
    $row = manualDelivery($this->config, ['status' => 'building', 'expires_at' => now()->subSecond()]);
    app(CommunityNotificationSender::class)->expire($row);
    expect($row->fresh()->status)->toBe('failed');
});
it('retains the explicit send configuration when the editor changes later', function (): void {
    $row = manualDelivery($this->config); $this->config->update(['report_key' => 'leaders.assists']);
    expect($row->fresh()->configuration['report_key'])->toBe('leaders.goals');
});
it('uses an exact last night calendar window rather than an older completed night', function (): void {
    $window = app(CommunityNotificationReport::class)->window($this->config->attributesToArray(), CarbonImmutable::parse('2026-12-18', 'America/Toronto'), '20262027');
    expect($window['from'])->toBe('2026-12-17')->and($window['to'])->toBe('2026-12-17');
});
it('starts this week on Monday', function (): void {
    $config = $this->config->attributesToArray(); $config['time_window'] = 'week';
    $window = app(CommunityNotificationReport::class)->window($config, CarbonImmutable::parse('2026-12-18', 'America/Toronto'), '20262027');
    expect($window['from'])->toBe('2026-12-14');
});
it('uses an inclusive seven day rolling window', function (): void {
    $config = $this->config->attributesToArray(); $config['time_window'] = 'rolling_7_days';
    $window = app(CommunityNotificationReport::class)->window($config, CarbonImmutable::parse('2026-12-18', 'America/Toronto'), '20262027');
    expect($window['from'])->toBe('2026-12-12')->and($window['to'])->toBe('2026-12-18');
});
it('ranks real stored goals and excludes unfinished games', function (): void {
    ($this->game)(2026020001); ($this->box)(2026020001, 8470001, 2);
    ($this->game)(2026020002, '2026-12-17', 'LIVE'); ($this->box)(2026020002, 8470002, 9);
    $report = app(CommunityNotificationReport::class)->build($this->config->attributesToArray(), CarbonImmutable::now());
    expect($report['rows'])->toHaveCount(1)->and($report['rows'][0]['value'])->toBe(2.0);
});
it('calculates averages from games played rather than calendar days', function (): void {
    ($this->game)(2026020001); ($this->box)(2026020001, 8470001, 2);
    $config = $this->config->attributesToArray(); $config['aggregation'] = 'averages';
    $report = app(CommunityNotificationReport::class)->build($config, CarbonImmutable::now());
    expect($report['rows'][0]['detail'])->toBe('2.00/GP');
});
it('calculates per sixty from actual ice time', function (): void {
    ($this->game)(2026020001); ($this->box)(2026020001, 8470001, 2);
    $config = $this->config->attributesToArray(); $config['aggregation'] = 'per_60';
    $report = app(CommunityNotificationReport::class)->build($config, CarbonImmutable::now());
    expect($report['rows'][0]['detail'])->toBe('6.00/60');
});
it('filters the selected position before ranking', function (): void {
    ($this->game)(2026020001); ($this->box)(2026020001, 8470001, 2); ($this->box)(2026020001, 8470002, 3, ['position' => 'D']);
    $config = $this->config->attributesToArray(); $config['position'] = 'D';
    $report = app(CommunityNotificationReport::class)->build($config, CarbonImmutable::now());
    expect($report['rows'])->toHaveCount(1)->and($report['rows'][0]['id'])->toBe('8470002');
});
it('treats a team game once when aggregating its skaters', function (): void {
    ($this->game)(2026020001); ($this->box)(2026020001, 8470001, 2); ($this->box)(2026020001, 8470002, 3);
    $config = $this->config->attributesToArray(); $config['entity'] = 'team'; $config['position'] = 'all'; $config['aggregation'] = 'averages';
    $report = app(CommunityNotificationReport::class)->build($config, CarbonImmutable::now());
    expect($report['rows'][0]['games'])->toBe(1)->and($report['rows'][0]['value'])->toBe(5.0);
});
it('uses the last five actual appearances for each player', function (): void {
    foreach (range(1, 6) as $index) { ($this->game)(2026020000 + $index, '2026-12-'.str_pad((string) (10 + $index), 2, '0', STR_PAD_LEFT)); ($this->box)(2026020000 + $index, 8470001, $index === 1 ? 20 : 1); }
    $config = $this->config->attributesToArray(); $config['time_window'] = 'last_5_games';
    $report = app(CommunityNotificationReport::class)->build($config, CarbonImmutable::now());
    expect($report['rows'][0]['games'])->toBe(5)->and($report['rows'][0]['value'])->toBe(5.0);
});
it('does not substitute zeros for unavailable SAT facts', function (): void {
    ($this->game)(2026020001); ($this->box)(2026020001, 8470001);
    $config = $this->config->attributesToArray(); $config['report_key'] = 'leaders.sat';
    expect(fn () => app(CommunityNotificationReport::class)->build($config, CarbonImmutable::now()))->toThrow(RuntimeException::class, 'stored facts');
});
it('calculates goalie save percentage from pooled saves and shots', function (): void {
    ($this->game)(2026020001); ($this->box)(2026020001, 8470001, 0, ['position' => 'G', 'shots_against' => 20, 'saves' => 19]);
    $config = $this->config->attributesToArray(); $config['report_key'] = 'goalies.sv_pct'; $config['position'] = 'G'; $config['aggregation'] = 'averages';
    $report = app(CommunityNotificationReport::class)->build($config, CarbonImmutable::now());
    expect($report['rows'][0]['detail'])->toBe('95.00%');
});
it('disables mentions in Discord reports', function (): void {
    $body = app(CommunityNotificationTransport::class)->discordBody($this->report);
    expect($body['allowed_mentions']['parse'])->toBe([])->and($body['embeds'][0]['description'])->toContain('Player One');
});
it('confirms a generic webhook only after a successful HTTP response', function (): void {
    $endpoints = $this->mock(PredictionWebhookDelivery::class);
    $endpoints->shouldReceive('isDiscordDestination')->andReturn(false);
    $endpoints->shouldReceive('publicDestination')->with('https://example.test/private-token')->andReturn(['example.test', '93.184.216.34']);
    $result = app(CommunityNotificationTransport::class)->send(manualDelivery($this->config), $this->report);
    expect($result['status'])->toBe(200);
    Http::assertSent(fn ($request): bool => $request->method() === 'POST' && $request['event'] === 'community.report');
});
it('surfaces destination rejection rather than marking a failed HTTP response sent', function (): void {
    Http::fake(['*' => Http::response([], 429)]);
    $endpoints = $this->mock(PredictionWebhookDelivery::class);
    $endpoints->shouldReceive('isDiscordDestination')->andReturn(false);
    $endpoints->shouldReceive('publicDestination')->andReturn(['example.test', '93.184.216.34']);
    expect(fn () => app(CommunityNotificationTransport::class)->send(manualDelivery($this->config), $this->report))->toThrow(RuntimeException::class, 'HTTP 429');
});
it('rejects private webhook destinations before any HTTP request', function (): void {
    $endpoints = $this->mock(PredictionWebhookDelivery::class);
    $endpoints->shouldReceive('isDiscordDestination')->andReturn(false);
    $endpoints->shouldReceive('publicDestination')->andThrow(new RuntimeException('Destination is not a public HTTPS endpoint.'));
    expect(fn () => app(CommunityNotificationTransport::class)->send(manualDelivery($this->config), $this->report))->toThrow(RuntimeException::class, 'public HTTPS');
    Http::assertNothingSent();
});
it('requires bot channel ownership in the configured Discord server', function (): void {
    $server = DiscordServer::create(['organization_id' => $this->organization->id, 'discord_guild_id' => '123456789012345678', 'discord_guild_name' => 'Guild']);
    $config = $this->config->attributesToArray(); $config['delivery_method'] = 'bot'; $config['discord_server_id'] = $server->id; $config['channel_id'] = '234567890123456789';
    config(['apiurls.discord-bot.key' => 'test-token']);
    Http::fake(['*' => Http::response(['guild_id' => 'wrong-guild'])]);
    expect(fn () => app(CommunityNotificationTransport::class)->send(manualDelivery($this->config, ['configuration' => $config]), $this->report))->toThrow(RuntimeException::class, 'configured server');
    Http::assertSentCount(1);
});
it('does not queue delivery when merely reading a saved configuration', function (): void {
    $this->actingAs($this->user)->getJson(route('communities.notifications.index', $this->organization))->assertOk();
    expect(CommunityNotificationDelivery::count())->toBe(0); Bus::assertNothingDispatched(); Http::assertNothingSent();
});
it('builds and delivers a real stored report before marking the attempt sent', function (): void {
    ($this->game)(2026020001); ($this->box)(2026020001, 8470001, 2);
    $endpoints = $this->mock(PredictionWebhookDelivery::class);
    $endpoints->shouldReceive('isDiscordDestination')->andReturn(false);
    $endpoints->shouldReceive('publicDestination')->andReturn(['example.test', '93.184.216.34']);
    $row = manualDelivery($this->config);
    app(CommunityNotificationSender::class)->deliver($row->id);
    expect($row->fresh()->status)->toBe('sent')->and($row->fresh()->report['rows'][0]['value'])->toBe(2.0);
    Http::assertSentCount(1);
    $this->actingAs($this->user)->getJson(route('communities.notifications.delivery', [$this->organization, $row]))
        ->assertOk()->assertJsonPath('delivery.status', 'sent')->assertJsonMissingPath('delivery.report');
});
it('uses complete per game expected evidence for goalie GSAx', function (): void {
    ($this->game)(2026020001);
    ($this->box)(2026020001, 8470001, 0, ['position' => 'G', 'shots_against' => 20, 'goals_against' => 1, 'saves' => 19]);
    $this->mock(\App\Services\NhlStatsDashboardPayload::class)->shouldReceive('reportExpectations')->once()
        ->andReturn(collect(['8470001:2026020001' => (object) ['xga' => 2.5, 'shots_on_goal' => 20, 'goals_against' => 1]]));
    $config = $this->config->attributesToArray(); $config['report_key'] = 'goalies.gsax'; $config['position'] = 'G';
    $report = app(CommunityNotificationReport::class)->build($config, CarbonImmutable::now());
    expect($report['rows'][0]['value'])->toBe(1.5);
});
it('withholds goalie GSAx when shot evidence disagrees with the boxscore', function (): void {
    ($this->game)(2026020001);
    ($this->box)(2026020001, 8470001, 0, ['position' => 'G', 'shots_against' => 20, 'goals_against' => 1, 'saves' => 19]);
    $this->mock(\App\Services\NhlStatsDashboardPayload::class)->shouldReceive('reportExpectations')
        ->andReturn(collect(['8470001:2026020001' => (object) ['xga' => 2.5, 'shots_on_goal' => 19, 'goals_against' => 1]]));
    $config = $this->config->attributesToArray(); $config['report_key'] = 'goalies.gsax'; $config['position'] = 'G';
    expect(fn () => app(CommunityNotificationReport::class)->build($config, CarbonImmutable::now()))->toThrow(RuntimeException::class, 'stored facts');
});
it('uses the existing homepage performer selector for last night', function (): void {
    ($this->game)(2026020001); ($this->box)(2026020001, 8470001, 2);
    $this->mock(\App\Services\NhlDashboardPayload::class)->shouldReceive('rankReportPerformers')->once()
        ->andReturn([['nhl_player_id' => 8470001, 'name' => 'Shared selection', 'goalie' => false, 'goals' => 2, 'assists' => 1, 'points' => 3]]);
    $config = $this->config->attributesToArray(); $config['report_key'] = 'top_performers';
    $report = app(CommunityNotificationReport::class)->build($config, CarbonImmutable::now());
    expect($report['rows'][0]['name'])->toBe('Shared selection')->and($report['rows'][0]['detail'])->toBe('2 G · 1 A · 3 PTS');
});
it('rejects a foreign notification ID even through a managed community route', function (): void {
    $other = Organization::create(['name' => 'Other', 'slug' => 'manual-other', 'settings' => []]);
    $destination = CommunityWebhookDestination::create(['organization_id' => $other->id, 'name' => 'Other', 'receiving_url' => 'https://example.test/other']);
    $config = $this->config->replicate(); $config->organization_id = $other->id; $config->webhook_destination_id = $destination->id; $config->save();
    $this->actingAs($this->user)->postJson(route('communities.notifications.send', [$this->organization, $config]), ['request_id' => $this->requestId])->assertNotFound();
    expect(CommunityNotificationDelivery::count())->toBe(0);
});
it('rejects a foreign delivery ID even through a managed community route', function (): void {
    $other = Organization::create(['name' => 'Other', 'slug' => 'manual-other', 'settings' => []]);
    $destination = CommunityWebhookDestination::create(['organization_id' => $other->id, 'name' => 'Other', 'receiving_url' => 'https://example.test/other']);
    $config = $this->config->replicate(); $config->organization_id = $other->id; $config->webhook_destination_id = $destination->id; $config->save();
    $row = manualDelivery($config);
    $this->actingAs($this->user)->getJson(route('communities.notifications.delivery', [$this->organization, $row]))->assertNotFound();
});
it('allows different notifications to have independent active workers', function (): void {
    $copy = $this->config->replicate(); $copy->name = 'Another report'; $copy->save();
    $sender = app(CommunityNotificationSender::class);
    $first = $sender->enqueue($this->config, $this->requestId);
    $second = $sender->enqueue($copy, 'd79ad8f2-6010-470b-9acc-000000000002');
    expect($first->notification_id)->not->toBe($second->notification_id);
    expect(CommunityNotificationDelivery::where('status', 'queued')->count())->toBe(2);
});
