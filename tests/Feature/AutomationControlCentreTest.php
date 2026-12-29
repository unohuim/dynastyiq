<?php

declare(strict_types=1);

use App\Jobs\RunAutomationExecution;
use App\Models\AutomationBinding;
use App\Models\AutomationCommand;
use App\Models\AutomationCommandVersion;
use App\Models\AutomationExecution;
use App\Models\DiqBot;
use App\Models\DiqBotConnection;
use App\Models\Role;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\AutomationControlCentre;
use App\Services\PlatformState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-28 12:00:00 UTC'));
    fake()->seed(22);
    $this->withoutVite();
    Http::preventStrayRequests();
    Process::preventStrayProcesses();
    Queue::fake();
    $this->mock(PlatformState::class)->shouldReceive('seeded')->andReturn(true);
    $this->admin = User::factory()->create();
    $role = Role::create(['slug' => 'super-admin', 'name' => 'Administrator', 'scope' => 'global', 'level' => 100]);
    $this->admin->roles()->attach($role->id, ['organization_id' => null]);
    $this->member = User::factory()->create();
    $this->centre = app(AutomationControlCentre::class);
    config(['automations.runners.app' => ['name' => 'DynastyIQ', 'host' => gethostname(), 'enabled' => true],
        'automations.runners.horizon' => ['name' => 'Horizon', 'host' => 'fixture-horizon', 'enabled' => true],
        'services.discord.bot_api_secret' => 'fixture-bridge-secret', 'apiurls.discord-bot.key' => 'fixture-bot-token']);
    foreach (['app' => gethostname(), 'horizon' => 'fixture-horizon'] as $key => $host) {
        DB::table('automation_runners')->insert(['key' => $key, 'host' => $host, 'heartbeat_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }
    $this->definition = fn (array $extra = []): array => array_replace([
        'name' => 'Fixture task', 'description' => 'Read one fixture game', 'terminal' => 'printf "%s" "$DIQ_INPUT_GAME_ID"',
        'runner' => 'app', 'target' => 'testing', 'enabled' => true, 'requires_approval' => false,
        'safe_retry' => true, 'cancellable' => true, 'timeout_seconds' => 30, 'concurrency' => 2,
        'scope_input' => 'game_id', 'parameters' => [['name' => 'game_id', 'type' => 'integer', 'required' => true, 'default' => null]], 'binding' => null,
    ], $extra);
    $this->uuid = fn (int $i = 1): string => '11111111-1111-4111-8111-'.str_pad((string) $i, 12, '0', STR_PAD_LEFT);
    $this->saveCommand = fn (array $extra = []): AutomationCommand => $this->centre->save($this->centre->definition(($this->definition)($extra)), $this->admin);
    $this->invoke = fn (AutomationCommand $c, int $game = 101, int $id = 1) => $this->actingAs($this->admin)->postJson(
        '/admin/automations/tasks/'.$c->id.'/run',
        ['inputs' => ['game_id' => $game], 'version' => $c->version, 'request_id' => ($this->uuid)($id), 'confirmation' => 'RUN']
    );
    $this->binding = fn (): array => ['slash_name' => 'fixture-task', 'enabled' => true, 'guild_ids' => ['123456789012345678'], 'channel_ids' => ['234567890123456789'], 'role_ids' => ['345678901234567890']];
    $this->botBody = fn (): array => ['name' => 'fixture-task', 'guild_id' => '123456789012345678', 'channel_id' => '234567890123456789',
        'discord_user_id' => '456789012345678901', 'inputs' => ['game_id' => 101], 'request_id' => ($this->uuid)()];
});

it('denies guests every browser endpoint', function (string $method, string $path): void {
    $this->json($method, '/admin/automations/tasks'.$path)->assertUnauthorized();
})->with([['GET', ''], ['POST', ''], ['GET', '/1'], ['PUT', '/1'], ['POST', '/1/run'], ['GET', '/executions/1'], ['POST', '/executions/1/control']]);

it('denies ordinary members every browser endpoint', function (string $method, string $path): void {
    $command = ($this->saveCommand)();
    $this->centre->admit($command, $this->admin, ['game_id' => 101], ($this->uuid)());
    $this->actingAs($this->member)->json($method, '/admin/automations/tasks'.$path)->assertForbidden();
})->with([['GET', ''], ['POST', ''], ['GET', '/1'], ['PUT', '/1'], ['POST', '/1/run'], ['GET', '/executions/1'], ['POST', '/executions/1/control']]);

it('creates encrypted command versions and reads safe inventory through HTTP', function (): void {
    $id = $this->actingAs($this->admin)->postJson('/admin/automations/tasks', ($this->definition)())->assertCreated()->json('id');
    $this->assertDatabaseHas('automation_commands', ['id' => $id, 'version' => 1, 'enabled' => true]);
    expect(DB::table('automation_command_versions')->value('definition'))->not->toContain('printf');
    $this->getJson('/admin/automations/tasks')->assertOk()->assertJsonPath('commands.0.name', 'Fixture task')->assertJsonMissingPath('commands.0.terminal');
    $this->getJson('/admin/automations/tasks/'.$id)->assertOk()->assertJsonPath('definition.terminal', 'printf "%s" "$DIQ_INPUT_GAME_ID"');
    Queue::assertNothingPushed();
    Http::assertNothingSent();
    Process::assertNothingRan();
});

it('appends versions and retains the code and inputs attached to an earlier execution', function (): void {
    $c = ($this->saveCommand)();
    $row = ($this->invoke)($c)->assertAccepted()->json();
    $this->putJson('/admin/automations/tasks/'.$c->id, [...($this->definition)(['terminal' => 'printf changed']), 'version' => 1])->assertOk()->assertJsonPath('version', 2);
    expect(AutomationCommandVersion::count())->toBe(2);
    $this->getJson('/admin/automations/tasks/executions/'.$row['id'])->assertOk()->assertJsonPath('terminal_preview', 'printf "%s" "$DIQ_INPUT_GAME_ID"');
});

it('rejects stale edits rather than overwriting another version', function (): void {
    $c = ($this->saveCommand)();
    $body = [...($this->definition)(), 'version' => 1];
    $this->actingAs($this->admin)->putJson('/admin/automations/tasks/'.$c->id, $body)->assertOk();
    $this->putJson('/admin/automations/tasks/'.$c->id, $body)->assertConflict();
});

it('forces exact execution approval for production even when the editor asks otherwise', function (): void {
    $c = ($this->saveCommand)(['target' => 'production']);
    ($this->invoke)($c)->assertAccepted()->assertJsonPath('status', 'pending_approval');
    Queue::assertNothingPushed();
});

it('queues ordinary invocations on the selected dedicated server connection', function (): void {
    $c = ($this->saveCommand)(['runner' => 'horizon']);
    ($this->invoke)($c)->assertAccepted()->assertJsonPath('runner', 'horizon')->assertJsonPath('status', 'queued');
    $job = new RunAutomationExecution(1, 'horizon');
    expect($job->queue)->toBe('automation-horizon')->and($job->connection)->toBe('automation')->and($job->tries)->toBe(1);
    Queue::assertPushed(RunAutomationExecution::class, fn ($queued): bool => $queued->runner === 'horizon' && $queued->queue === 'automation-horizon');
});

it('deduplicates the same request without creating another execution', function (): void {
    $c = ($this->saveCommand)();
    $one = ($this->invoke)($c)->assertAccepted()->json('id');
    ($this->invoke)($c)->assertAccepted()->assertJsonPath('id', $one);
    $this->assertDatabaseCount('automation_executions', 1);
});

it('rejects a reused request ID with different inputs', function (): void {
    $c = ($this->saveCommand)();
    ($this->invoke)($c)->assertAccepted();
    ($this->invoke)($c, 102)->assertConflict();
});

it('permits unrelated resources while rejecting overlap for the same command resource', function (): void {
    $c = ($this->saveCommand)();
    ($this->invoke)($c, 101, 1)->assertAccepted();
    ($this->invoke)($c, 102, 2)->assertAccepted();
    ($this->invoke)($c, 101, 3)->assertConflict();
});

it('enforces command concurrency even for different resources', function (): void {
    $c = ($this->saveCommand)(['concurrency' => 1]);
    ($this->invoke)($c)->assertAccepted();
    ($this->invoke)($c, 102, 2)->assertConflict();
});

it('rejects disabled commands before queue admission', function (): void {
    ($this->invoke)(($this->saveCommand)(['enabled' => false]))->assertConflict();
    $this->assertDatabaseCount('automation_executions', 0);
});

it('refuses a runner with stale heartbeat', function (): void {
    DB::table('automation_runners')->update(['heartbeat_at' => now()->subMinutes(5)]);
    ($this->invoke)(($this->saveCommand)())->assertConflict();
});

it('refuses a runner reporting the wrong host', function (): void {
    DB::table('automation_runners')->where('key', 'app')->update(['host' => 'wrong-host']);
    ($this->invoke)(($this->saveCommand)())->assertConflict();
});

it('validates all definition boundaries without writing invalid versions', function (array $override, string $field): void {
    $this->actingAs($this->admin)->postJson('/admin/automations/tasks', ($this->definition)($override))->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->assertDatabaseCount('automation_commands', 0);
})->with([
    [['runner' => 'windows'], 'runner'], [['timeout_seconds' => 1801], 'timeout_seconds'], [['concurrency' => 0], 'concurrency'],
    [['scope_input' => 'not_defined'], 'scope_input'], [['terminal' => 'echo {{game_id}}'], 'terminal'],
    [['terminal' => 'echo fixture-bot-token'], 'terminal'], [['name' => ''], 'name'],
]);

it('rejects unknown invocation fields and incorrectly typed values', function (): void {
    $c = ($this->saveCommand)();
    $body = ['inputs' => ['game_id' => 'not-an-integer'], 'version' => 1, 'request_id' => ($this->uuid)(), 'confirmation' => 'RUN'];
    $this->actingAs($this->admin)->postJson('/admin/automations/tasks/'.$c->id.'/run', $body)->assertUnprocessable();
    $this->postJson('/admin/automations/tasks/'.$c->id.'/run', [...$body, 'inputs' => ['game_id' => 101, 'terminal' => 'bad']])->assertUnprocessable();
});

it('defaults configured values before freezing and reading execution inputs', function (): void {
    $c = ($this->saveCommand)(['parameters' => [['name' => 'game_id', 'type' => 'integer', 'required' => true, 'default' => 55]]]);
    $row = $this->actingAs($this->admin)->postJson('/admin/automations/tasks/'.$c->id.'/run', ['inputs' => [], 'version' => 1, 'request_id' => ($this->uuid)(), 'confirmation' => 'RUN'])->assertAccepted()->json();
    $this->getJson('/admin/automations/tasks/executions/'.$row['id'])->assertOk()->assertJsonPath('inputs.game_id', 55);
});

it('records explicit approver and queues only the frozen approved execution', function (): void {
    $c = ($this->saveCommand)(['requires_approval' => true]);
    $id = ($this->invoke)($c)->assertAccepted()->json('id');
    $this->postJson('/admin/automations/tasks/executions/'.$id.'/control', ['action' => 'approve', 'confirmation' => 'CONFIRM'])->assertOk()->assertJsonPath('status', 'queued');
    $this->assertDatabaseHas('automation_executions', ['id' => $id, 'approved_by' => $this->admin->id]);
    $this->postJson('/admin/automations/tasks/executions/'.$id.'/control', ['action' => 'approve', 'confirmation' => 'CONFIRM'])->assertConflict();
});

it('separates approval from run permission', function (): void {
    $c = ($this->saveCommand)(['requires_approval' => true]);
    $id = ($this->invoke)($c)->json('id');
    Gate::define('automation-commands-approve', fn (): bool => false);
    $this->postJson('/admin/automations/tasks/executions/'.$id.'/control', ['action' => 'approve', 'confirmation' => 'CONFIRM'])->assertForbidden();
});

it('cancels queued work without starting a process', function (): void {
    $id = ($this->invoke)(($this->saveCommand)())->json('id');
    $this->postJson('/admin/automations/tasks/executions/'.$id.'/control', ['action' => 'cancel', 'confirmation' => 'CONFIRM'])->assertOk()->assertJsonPath('status', 'cancelled');
    (new RunAutomationExecution($id, 'app'))->handle($this->centre);
    Process::assertNothingRan();
});

it('requests running cancellation without claiming it already stopped', function (): void {
    $id = ($this->invoke)(($this->saveCommand)())->json('id');
    AutomationExecution::find($id)->update(['status' => 'running']);
    $this->postJson('/admin/automations/tasks/executions/'.$id.'/control', ['action' => 'cancel', 'confirmation' => 'CONFIRM'])->assertOk()->assertJsonPath('status', 'running')->assertJsonPath('cancel_requested', true);
});

it('refuses cancellation when the running command does not support it', function (): void {
    $id = ($this->invoke)(($this->saveCommand)(['cancellable' => false]))->json('id');
    AutomationExecution::find($id)->update(['status' => 'running']);
    $this->postJson('/admin/automations/tasks/executions/'.$id.'/control', ['action' => 'cancel', 'confirmation' => 'CONFIRM'])->assertConflict();
});

it('allows explicit retry only for confirmed safe failures', function (): void {
    $id = ($this->invoke)(($this->saveCommand)())->json('id');
    AutomationExecution::find($id)->update(['status' => 'failed']);
    $this->postJson('/admin/automations/tasks/executions/'.$id.'/control', ['action' => 'retry', 'confirmation' => 'CONFIRM', 'request_id' => ($this->uuid)(2)])->assertAccepted()->assertJsonPath('status', 'queued');
    $this->assertDatabaseCount('automation_executions', 2);
});

it('never retries unknown outcomes or releases their resource claims', function (): void {
    $c = ($this->saveCommand)();
    $id = ($this->invoke)($c)->json('id');
    AutomationExecution::find($id)->update(['status' => 'unknown']);
    $this->postJson('/admin/automations/tasks/executions/'.$id.'/control', ['action' => 'retry', 'confirmation' => 'CONFIRM', 'request_id' => ($this->uuid)(2)])->assertConflict();
    ($this->invoke)($c, 101, 3)->assertConflict();
});

it('marks stale running work unconfirmed only through an explicit action', function (): void {
    $id = ($this->invoke)(($this->saveCommand)())->json('id');
    AutomationExecution::find($id)->update(['status' => 'running', 'heartbeat_at' => now()->subMinutes(5)]);
    $this->getJson('/admin/automations/tasks')->assertOk()->assertJsonPath('executions.data.0.stale', true);
    expect(AutomationExecution::find($id)->status)->toBe('running');
    $this->postJson('/admin/automations/tasks/executions/'.$id.'/control', ['action' => 'reconcile', 'confirmation' => 'CONFIRM'])->assertOk()->assertJsonPath('status', 'unknown');
});

it('runs a matching host process with environment inputs and persists a successful outcome', function (): void {
    $id = ($this->invoke)(($this->saveCommand)())->json('id');
    Process::fake([Process::result(output: 'done', exitCode: 0)]);
    (new RunAutomationExecution($id, 'app'))->handle($this->centre);
    expect(AutomationExecution::find($id)->status)->toBe('succeeded');
    Process::assertRan(fn ($process): bool => $process->command === ['/bin/bash', '-c', 'printf "%s" "$DIQ_INPUT_GAME_ID"'] && $process->environment['DIQ_INPUT_GAME_ID'] === '101');
    $this->getJson('/admin/automations/tasks/executions/'.$id)->assertOk()->assertJsonPath('exit_code', 0);
});

it('does not run a duplicate delivery after its result is committed', function (): void {
    $id = ($this->invoke)(($this->saveCommand)())->json('id');
    Process::fake([Process::result(output: 'done')]);
    $job = new RunAutomationExecution($id, 'app');
    $job->handle($this->centre);
    $job->handle($this->centre);
    Process::assertRanTimes(fn (): bool => true, 1);
});

it('refuses to execute a delivery on the wrong host', function (): void {
    $id = ($this->invoke)(($this->saveCommand)(['runner' => 'horizon']))->json('id');
    (new RunAutomationExecution($id, 'horizon'))->handle($this->centre);
    Process::assertNothingRan();
    expect(AutomationExecution::find($id)->status)->toBe('failed');
});

it('rechecks a disabled command immediately before process execution', function (): void {
    $c = ($this->saveCommand)();
    $id = ($this->invoke)($c)->json('id');
    $c->update(['enabled' => false]);
    (new RunAutomationExecution($id, 'app'))->handle($this->centre);
    Process::assertNothingRan();
});

it('refuses a runtime whose environment differs from the selected target', function (): void {
    $id = ($this->invoke)(($this->saveCommand)(['target' => 'staging']))->json('id');
    (new RunAutomationExecution($id, 'app'))->handle($this->centre);
    Process::assertNothingRan();
});

it('redacts configured secrets and credential-bearing output', function (): void {
    config(['services.fantrax.api_key' => 'fixture-fantrax-secret']);
    expect($this->centre->redact('fixture-fantrax-secret password=bad-value Bearer private-value'))->not->toContain('fixture-fantrax-secret', 'bad-value', 'private-value');
});

it('records worker loss as unknown without replay', function (): void {
    $id = ($this->invoke)(($this->saveCommand)())->json('id');
    AutomationExecution::find($id)->update(['status' => 'running']);
    (new RunAutomationExecution($id, 'app'))->failed(new RuntimeException('private exception'));
    expect(AutomationExecution::find($id)->status)->toBe('unknown')->and(AutomationExecution::find($id)->error)->not->toContain('private exception');
});

it('requires bridge credentials for every automation bot endpoint', function (string $method, string $path): void {
    ($this->saveCommand)(['binding' => ($this->binding)()]);
    $this->json($method, '/api/discord/automations'.$path)->assertUnauthorized();
})->with([['GET', ''], ['POST', '/run'], ['POST', '/bindings/1/registration']]);

it('creates a Discord binding without network writes and serves a terminal-free manifest', function (): void {
    ($this->saveCommand)(['binding' => ($this->binding)()]);
    $this->withHeader('X-DIQ-Bot-Secret', 'fixture-bridge-secret')->getJson('/api/discord/automations')->assertOk()->assertJsonPath('commands.0.name', 'fixture-task')->assertJsonMissingPath('commands.0.terminal');
    Http::assertNothingSent();
});

it('retains retired remote identities without deleting unrelated Discord definitions', function (): void {
    $c = ($this->saveCommand)(['binding' => ($this->binding)()]);
    $binding = AutomationBinding::first();
    $binding->update(['registered_id' => '567890123456789012']);
    $this->actingAs($this->admin)->putJson('/admin/automations/tasks/'.$c->id, [...($this->definition)(), 'version' => 1])->assertOk();
    $this->withHeader('X-DIQ-Bot-Secret', 'fixture-bridge-secret')->getJson('/api/discord/automations')->assertOk()->assertJsonPath('commands.0.active', false)->assertJsonPath('commands.0.registered_id', '567890123456789012');
});

it('does not let a bridge credential alone admit a terminal task', function (): void {
    ($this->saveCommand)(['binding' => ($this->binding)()]);
    Http::fake(['*' => Http::response(['user' => ['bot' => false], 'roles' => ['345678901234567890']])]);
    $this->withHeader('X-DIQ-Bot-Secret', 'fixture-bridge-secret')->postJson('/api/discord/automations/run', ($this->botBody)())->assertForbidden();
});

it('checks linked administrator identity and live roles before Discord admission', function (): void {
    ($this->saveCommand)(['binding' => ($this->binding)()]);
    SocialAccount::create(['provider' => 'discord', 'provider_user_id' => '456789012345678901', 'user_id' => $this->admin->id]);
    Http::fake(['*' => Http::response(['user' => ['bot' => false], 'roles' => ['345678901234567890']])]);
    $this->withHeader('X-DIQ-Bot-Secret', 'fixture-bridge-secret')->postJson('/api/discord/automations/run', ($this->botBody)())->assertAccepted()->assertJsonPath('status', 'queued');
    $this->assertDatabaseHas('automation_executions', ['entrypoint' => 'discord', 'actor_id' => $this->admin->id]);
});

it('refuses a Discord actor in a disallowed guild or channel', function (array $override): void {
    ($this->saveCommand)(['binding' => ($this->binding)()]);
    $this->withHeader('X-DIQ-Bot-Secret', 'fixture-bridge-secret')->postJson('/api/discord/automations/run', [...($this->botBody)(), ...$override])->assertForbidden();
    Http::assertNothingSent();
})->with([[['guild_id' => '999999999999999999']], [['channel_id' => '999999999999999999']]]);

it('refuses live members without the permitted role', function (): void {
    ($this->saveCommand)(['binding' => ($this->binding)()]);
    Http::fake(['*' => Http::response(['user' => ['bot' => false], 'roles' => []])]);
    $this->withHeader('X-DIQ-Bot-Secret', 'fixture-bridge-secret')->postJson('/api/discord/automations/run', ($this->botBody)())->assertForbidden();
});

it('refuses paused guild execution even for a linked administrator', function (): void {
    ($this->saveCommand)(['binding' => ($this->binding)()]);
    DiqBotConnection::create(['bot_id' => DiqBot::where('key', 'diq')->value('id'), 'guild_id' => '123456789012345678', 'name' => 'Fixture', 'state' => 'paused']);
    $this->withHeader('X-DIQ-Bot-Secret', 'fixture-bridge-secret')->postJson('/api/discord/automations/run', ($this->botBody)())->assertForbidden();
    Http::assertNothingSent();
});

it('persists registration ownership without exposing a mutation to terminal code', function (): void {
    ($this->saveCommand)(['binding' => ($this->binding)()]);
    $id = AutomationBinding::first()->id;
    $this->withHeader('X-DIQ-Bot-Secret', 'fixture-bridge-secret')->postJson('/api/discord/automations/bindings/'.$id.'/registration', ['registered_id' => '567890123456789012'])->assertOk();
    $this->getJson('/api/discord/automations')->assertOk()->assertJsonPath('commands.0.registered_id', '567890123456789012');
});

it('filters command execution history and keeps output off the index', function (): void {
    $a = ($this->saveCommand)();
    ($this->invoke)($a);
    $b = ($this->saveCommand)(['name' => 'Other']);
    ($this->invoke)($b, 102, 2);
    $this->getJson('/admin/automations/tasks?command_id='.$a->id)->assertOk()->assertJsonCount(1, 'executions.data')->assertJsonPath('executions.data.0.command_id', $a->id)->assertJsonMissingPath('executions.data.0.output');
});

it('normalizes numeric input representations into the same resource identity', function (): void {
    $c = ($this->saveCommand)();
    ($this->invoke)($c)->assertAccepted();
    $this->postJson('/admin/automations/tasks/'.$c->id.'/run', ['inputs' => ['game_id' => '101'], 'version' => 1, 'request_id' => ($this->uuid)(2), 'confirmation' => 'RUN'])->assertConflict();
});

it('requires explicit confirmation and a current version before admission', function (): void {
    $c = ($this->saveCommand)();
    $url = '/admin/automations/tasks/'.$c->id.'/run';
    $this->actingAs($this->admin)->postJson($url, ['inputs' => ['game_id' => 101], 'version' => 1, 'request_id' => ($this->uuid)()])->assertUnprocessable();
    $this->postJson($url, ['inputs' => ['game_id' => 101], 'version' => 0, 'request_id' => ($this->uuid)(), 'confirmation' => 'RUN'])->assertConflict();
});

it('records nonzero process exit without claiming success', function (): void {
    $id = ($this->invoke)(($this->saveCommand)())->json('id');
    Process::fake([Process::result(errorOutput: 'fixture failed', exitCode: 2)]);
    (new RunAutomationExecution($id, 'app'))->handle($this->centre);
    expect(AutomationExecution::find($id)->status)->toBe('failed')->and(AutomationExecution::find($id)->exit_code)->toBe(2);
});

it('redacts actual captured process output before persistence and HTTP inspection', function (): void {
    $id = ($this->invoke)(($this->saveCommand)())->json('id');
    config(['services.fantrax.api_key' => 'fixture-private-key']);
    Process::fake([Process::result(output: 'done fixture-private-key', exitCode: 0)]);
    (new RunAutomationExecution($id, 'app'))->handle($this->centre);
    expect(AutomationExecution::find($id)->output)->not->toContain('fixture-private-key');
    $this->getJson('/admin/automations/tasks/executions/'.$id)->assertOk()->assertJsonPath('output', fn (string $output): bool => trim($output) === 'done [redacted]');
});

it('rechecks run permission after admission and before any process launch', function (): void {
    $id = ($this->invoke)(($this->saveCommand)())->json('id');
    Gate::define('automation-commands-run', fn (): bool => false);
    (new RunAutomationExecution($id, 'app'))->handle($this->centre);
    Process::assertNothingRan();
});

it('keeps termination of a running process unconfirmed until host inspection', function (): void {
    $id = ($this->invoke)(($this->saveCommand)())->json('id');
    $pending = Mockery::mock();
    $running = Mockery::mock();
    Process::shouldReceive('path')->with(base_path())->once()->andReturn($pending);
    $pending->shouldReceive('env')->once()->andReturnSelf();
    $pending->shouldReceive('timeout')->with(30)->once()->andReturnSelf();
    $pending->shouldReceive('start')->once()->andReturnUsing(function () use ($id, $running) {
        AutomationExecution::find($id)->update(['cancel_requested' => true]);
        return $running;
    });
    $running->shouldReceive('running')->once()->andReturn(true);
    $running->shouldReceive('ensureNotTimedOut')->once();
    $running->shouldReceive('stop')->with(3)->once();
    (new RunAutomationExecution($id, 'app'))->handle($this->centre);
    expect(AutomationExecution::find($id)->status)->toBe('unknown');
});

it('turns a process-start exception into an unconfirmed outcome without replay', function (): void {
    $id = ($this->invoke)(($this->saveCommand)())->json('id');
    $pending = Mockery::mock();
    Process::shouldReceive('path')->once()->andReturn($pending);
    $pending->shouldReceive('env')->once()->andReturnSelf();
    $pending->shouldReceive('timeout')->once()->andReturnSelf();
    $pending->shouldReceive('start')->once()->andThrow(new RuntimeException('private environment details'));
    (new RunAutomationExecution($id, 'app'))->handle($this->centre);
    expect(AutomationExecution::find($id)->status)->toBe('unknown')->and(AutomationExecution::find($id)->error)->not->toContain('private environment details');
});

it('requires inspection evidence before releasing an unconfirmed resource claim', function (): void {
    $c = ($this->saveCommand)();
    $id = ($this->invoke)($c)->json('id');
    AutomationExecution::find($id)->update(['status' => 'unknown']);
    $this->postJson('/admin/automations/tasks/executions/'.$id.'/control', ['action' => 'resolve', 'confirmation' => 'CONFIRM', 'resolved_status' => 'failed'])->assertUnprocessable();
    $this->postJson('/admin/automations/tasks/executions/'.$id.'/control', ['action' => 'resolve', 'confirmation' => 'CONFIRM', 'resolved_status' => 'failed', 'inspection_note' => 'Inspected host; no remaining process or external mutation.'])->assertOk()->assertJsonPath('status', 'failed');
    $this->getJson('/admin/automations/tasks/executions/'.$id)->assertOk()->assertJsonPath('controls.0.action', 'resolve')->assertJsonPath('controls.0.actor_id', $this->admin->id);
    ($this->invoke)($c, 101, 2)->assertAccepted();
});

it('does not allow a Discord role to grant a linked ordinary user DIQ run permissions', function (): void {
    ($this->saveCommand)(['binding' => ($this->binding)()]);
    SocialAccount::create(['provider' => 'discord', 'provider_user_id' => '456789012345678901', 'user_id' => $this->member->id]);
    Http::fake(['*' => Http::response(['user' => ['bot' => false], 'roles' => ['345678901234567890']])]);
    $this->withHeader('X-DIQ-Bot-Secret', 'fixture-bridge-secret')->postJson('/api/discord/automations/run', ($this->botBody)())->assertForbidden();
});

it('rechecks disabled Discord bindings immediately before queued execution', function (): void {
    $c = ($this->saveCommand)(['binding' => ($this->binding)()]);
    SocialAccount::create(['provider' => 'discord', 'provider_user_id' => '456789012345678901', 'user_id' => $this->admin->id]);
    Http::fake(['*' => Http::response(['user' => ['bot' => false], 'roles' => ['345678901234567890']])]);
    $id = $this->withHeader('X-DIQ-Bot-Secret', 'fixture-bridge-secret')->postJson('/api/discord/automations/run', ($this->botBody)())->assertAccepted()->json('id');
    AutomationBinding::where('command_id', $c->id)->update(['enabled' => false]);
    Http::fake();
    (new RunAutomationExecution($id, 'app'))->handle($this->centre);
    Process::assertNothingRan();
    Http::assertNothingSent();
});

it('exposes separate terminal and output permissions instead of leaking code through the index', function (): void {
    $c = ($this->saveCommand)();
    $id = ($this->invoke)($c)->json('id');
    Gate::define('automation-commands-edit', fn (): bool => false);
    Gate::define('automation-commands-approve', fn (): bool => false);
    $this->getJson('/admin/automations/tasks/'.$c->id)->assertForbidden();
    $this->getJson('/admin/automations/tasks/executions/'.$id)->assertOk()->assertJsonMissingPath('terminal_preview');
    Gate::define('automation-commands-output', fn (): bool => false);
    $this->getJson('/admin/automations/tasks/executions/'.$id)->assertForbidden();
});

it('registers the explicit host worker without starting it on application boot', function (): void {
    expect(\Illuminate\Support\Facades\Artisan::all())->toHaveKey('automation:work');
    Process::assertNothingRan();
    Queue::assertNothingPushed();
});

it('refuses credential values in typed invocation inputs before persistence', function (): void {
    $c = ($this->saveCommand)(['scope_input' => 'label', 'parameters' => [['name' => 'label', 'type' => 'string', 'required' => true, 'default' => null]]]);
    $this->actingAs($this->admin)->postJson('/admin/automations/tasks/'.$c->id.'/run', ['inputs' => ['label' => 'fixture-bot-token'], 'version' => 1, 'request_id' => ($this->uuid)(), 'confirmation' => 'RUN'])->assertUnprocessable();
    $this->assertDatabaseCount('automation_executions', 0);
});

it('executes the Horizon route only when its own configured hostname matches', function (): void {
    config(['automations.runners.horizon.host' => gethostname()]);
    DB::table('automation_runners')->where('key', 'horizon')->update(['host' => gethostname()]);
    $id = ($this->invoke)(($this->saveCommand)(['runner' => 'horizon']))->assertAccepted()->json('id');
    Process::fake([Process::result(output: 'horizon finished')]);
    (new RunAutomationExecution($id, 'horizon'))->handle($this->centre);
    expect(AutomationExecution::find($id)->status)->toBe('succeeded');
});

it('stops a running process that exceeds its bounded output budget', function (): void {
    $id = ($this->invoke)(($this->saveCommand)())->json('id');
    config(['automations.process_output_limit' => 100]);
    $pending = Mockery::mock();
    $running = Mockery::mock();
    Process::shouldReceive('path')->once()->andReturn($pending);
    $pending->shouldReceive('env')->once()->andReturnSelf();
    $pending->shouldReceive('timeout')->once()->andReturnSelf();
    $pending->shouldReceive('start')->once()->andReturnUsing(function ($command, $callback) use ($running) {
        $callback('out', str_repeat('x', 101));
        return $running;
    });
    $running->shouldReceive('running')->once()->andReturn(true);
    $running->shouldReceive('ensureNotTimedOut')->once();
    $running->shouldReceive('stop')->with(3)->once();
    (new RunAutomationExecution($id, 'app'))->handle($this->centre);
    expect(AutomationExecution::find($id)->status)->toBe('unknown')->and(AutomationExecution::find($id)->error)->toContain('output exceeded');
});

it('refuses to start a host consumer unless explicitly configured for that server', function (): void {
    config(['automations.runners.app.enabled' => false]);
    $this->artisan('automation:work', ['runner' => 'app', '--once' => true])->expectsOutput('This runner must be explicitly enabled and bound to this host.')->assertExitCode(1);
    Process::assertNothingRan();
    Queue::assertNothingPushed();
});

it('allows the editor to leave the optional description blank', function (): void {
    $id = $this->actingAs($this->admin)->postJson('/admin/automations/tasks', ($this->definition)(['description' => '']))->assertCreated()->json('id');
    $this->getJson('/admin/automations/tasks/'.$id)->assertOk()->assertJsonPath('definition.description', '');
});
