<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\PlayerStatsController;
use App\Http\Controllers\Api\DiscordWebhookController;
use App\Http\Controllers\Api\NhlGamePredictionsController;
use App\Http\Controllers\Api\NhlGameLiveController;
use App\Http\Controllers\Api\NhlInjuriesController;
use App\Http\Controllers\Api\NhlStartingGoaliesController;
use App\Http\Controllers\Api\NhlAnticipatedLineupsController;
use App\Http\Controllers\Api\NhlReferenceController;
use App\Http\Controllers\Api\NhlSeasonStatsController;
use App\Http\Controllers\Api\NhlPropHistoryController;
use App\Http\Controllers\Api\NhlResearchFactsController;
use App\Http\Controllers\StatsController;
use App\Http\Controllers\PatreonWebhookController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
| These are automatically prefixed with /api by Laravel.
|
*/



// Protected user route
Route::middleware('auth:sanctum')
    ->get('/user', fn(Request $r) => $r->user())
    ->name('api.user');

// Public Player‑Stats JSON endpoint
Route::get('/player-stats', [PlayerStatsController::class, 'payload'])
    ->name('api.player-stats');



// Discord
Route::post('/discord/member-joined', [DiscordWebhookController::class, 'memberJoined'])
    ->name('discord.webhooks.memberJoined');

Route::get('/discord/users/{discord_id}', [DiscordWebhookController::class, 'getUserTeams']);

Route::post('/diq/is-fantrax', [DiscordWebhookController::class, 'isFantrax']);

Route::post('/discord/fantrax/connect', [DiscordWebhookController::class, 'connectFantrax'])
    ->name('discord.fantrax.connect');

// Patreon Webhooks
Route::post('/patreon/webhook', [PatreonWebhookController::class, 'handle'])
    ->name('patreon.webhook');

Route::middleware('api.client:nhl-reference:read')->group(function (): void {
    Route::get('/nhl-teams', [NhlReferenceController::class, 'teams'])
        ->name('api.nhl-reference.teams');
    Route::get('/nhl-players', [NhlReferenceController::class, 'players'])
        ->name('api.nhl-reference.players');
});

Route::middleware('api.client:nhl-stats:read')->group(function (): void {
    Route::get('/nhl-game-live', NhlGameLiveController::class)
        ->name('api.nhl-game-live.show');
    Route::get('/nhl-season-stats', NhlSeasonStatsController::class)
        ->name('api.nhl-season-stats.index');
    Route::get('/nhl-prop-history', NhlPropHistoryController::class)
        ->name('api.nhl-prop-history.index');
    Route::get('/nhl-research-facts', [NhlResearchFactsController::class, 'index'])
        ->name('api.nhl-research-facts.index');
    Route::get('/nhl-research-facts/changes', [NhlResearchFactsController::class, 'changes'])
        ->name('api.nhl-research-facts.changes');
    Route::get('/nhl-game-predictions', NhlGamePredictionsController::class)
        ->name('api.nhl-game-predictions.show');
    Route::get('/nhl-starting-goalies', NhlStartingGoaliesController::class)
        ->name('api.nhl-starting-goalies.index');
    Route::get('/nhl-injuries', NhlInjuriesController::class)
        ->name('api.nhl-injuries.index');
    Route::get('/nhl-anticipated-lineups', NhlAnticipatedLineupsController::class)
        ->name('api.nhl-anticipated-lineups.index');
    Route::get('/nhl/lineups', \App\Http\Controllers\Api\NhlLineupsController::class)
        ->name('api.nhl.lineups.index');
    Route::get('/nhl/lineups/{nhlGameId}', [\App\Http\Controllers\Api\NhlLineupsController::class, 'show'])
        ->whereNumber('nhlGameId')->name('api.nhl.lineups.show');
});

Route::post('/nhl-lineups', \App\Http\Controllers\Api\NhlLineupSubmissionsController::class)
    ->middleware('api.client:nhl-lineups:write')->name('api.nhl-lineups.store');





// Stats
Route::get('/stats', [StatsController::class, 'payload'])->name('api.stats');

Route::post('/discord/recruiting', [\App\Http\Controllers\Api\CommunityRecruitingBotController::class, 'command'])
    ->middleware('throttle:60,1')->name('discord.recruiting.command');
Route::get('/discord/recruiting/{action}', [\App\Http\Controllers\Api\CommunityRecruitingBotController::class, 'status'])
    ->middleware('throttle:180,1')->name('discord.recruiting.status');

Route::prefix('discord/bot')->name('discord.bot.')->controller(\App\Http\Controllers\Api\DiqBotTelemetryController::class)->group(function () {
    Route::post('/heartbeat', 'heartbeat')->middleware('throttle:120,1')->name('heartbeat');
    Route::get('/policy', 'policy')->middleware('throttle:1800,1')->name('policy');
    Route::post('/exchanges', 'exchange')->middleware('throttle:1800,1')->name('exchange');
});

Route::prefix('discord/automations')->name('discord.automations.')->controller(\App\Http\Controllers\Api\AutomationBotController::class)->middleware('throttle:120,1')->group(function () {
    Route::get('/', 'manifest')->name('manifest');
    Route::post('/run', 'run')->name('run');
    Route::post('/bindings/{binding}/registration', 'registered')->name('registered');
});
