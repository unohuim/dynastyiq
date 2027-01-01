<?php

use Illuminate\Support\Facades\Schedule;

Schedule::call(fn () => app(\App\Services\NhlGameVerificationSchedules::class)->dispatchCorrections())
    ->name('nhl-game-day-seven-corrections')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(2);

Schedule::call(fn () => app(\App\Services\NhlPlayerPregameTrends::class)->recover())
    ->name('nhl-optional-player-trend-recovery')->everyMinute()->onOneServer()->withoutOverlapping(2);

Schedule::call(fn () => app(\App\Services\NhlPregameSourceRepairs::class)->dispatchGameRechecks())
    ->name('nhl-pregame-game-rechecks')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(2);

Schedule::call(fn () => app(\App\Services\NhlTierTwoFactHealth::class)->dispatchDue())
    ->name('nhl-tier-two-fact-monitors')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(2);

Schedule::call(fn () => app(\App\Services\NhlTierOneMonitoring::class)->dispatchDue())
    ->name('nhl-tier-one-source-monitors')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(2);

Schedule::call(fn () => app(\App\Services\NhlSatPregameWorkspace::class)->queueHealthRefresh())
    ->name('nhl-sat-pregame-health')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(2);

Schedule::call(fn () => app(\App\Services\NhlPregameContextOrchestrator::class)->recoverActiveRuns())
    ->name('nhl-pregame-recover-active-runs')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(2);

Schedule::call(fn () => app(\App\Services\NhlPreparedPredictionInputs::class)->recoverAbandonedBuilds())
    ->name('nhl-pregame-recover-prepared-deliveries')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(2);

Schedule::call(fn () => app(\App\Services\NhlPregameWorkstreams::class)->tick())
    ->name('nhl-pregame-workstream-goals')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(2);

Schedule::command('nhl:import --players')
    ->dailyAt('03:30')
    ->timezone('America/Toronto')
    ->unlessBetween('08:00', '12:00');
Schedule::command('nhl:resolve --players')
    ->dailyAt('03:30')
    ->timezone('America/Toronto')
    ->unlessBetween('08:00', '12:00');
Schedule::command('cap:import --per-page=100 --all=true')
    ->dailyAt('03:30')
    ->timezone('America/Toronto')
    ->unlessBetween('08:00', '12:00');

Schedule::command('processes:dispatch-due')
    ->everyMinute()
    ->withoutOverlapping(1)
    ->timezone('America/Toronto');
Schedule::command('patreon:sync-nightly')
    ->dailyAt('03:15')
    ->timezone('America/Toronto')
    ->unlessBetween('08:00', '12:00');
Schedule::command('leagues:refresh-connected')
    ->everyThreeHours()
    ->timezone('America/Toronto')
    ->unlessBetween('08:00', '12:00');
Schedule::command('fantrax:drafts:poll')
    ->everyTwoMinutes()
    ->timezone('America/Toronto');
Schedule::command('admin:dispatch-scheduled-imports')
    ->everySecond()
    ->withoutOverlapping(1)
    ->timezone('America/Toronto');


Schedule::call(fn () => app(\App\Services\NhlLiveGameFeed::class)->dispatchDue())
    ->name('nhl-live-dispatch')
    ->everyFiveSeconds()
    ->onOneServer()
    ->withoutOverlapping(1);

// Revisit tracked recent finals for provider corrections after the live window.
Schedule::call(function (): void {
    \App\Models\NhlGame::query()->whereIn('game_state', ['OFF', 'FINAL'])
        ->whereBetween('game_date', [now('America/Toronto')->subDays(3)->toDateString(), now('America/Toronto')->toDateString()])
        ->whereIn('nhl_game_id', \Illuminate\Support\Facades\DB::table('nhl_pbp_processing_states')->select('nhl_game_id'))
        ->pluck('nhl_game_id')->each(function ($id): void {
            \App\Jobs\PollNhlLiveGameJob::dispatch((int) $id, now()->timestamp, true);
        });
})->name('nhl-live-final-reconciliation')->dailyAt('04:00')->timezone('America/Toronto')->onOneServer();

Schedule::call(fn () => app(\App\Services\NhlGamePredictionHistory::class)->recoverActiveGames())
    ->name('nhl-prediction-recover-active-games')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(2);

Schedule::call(fn () => app(\App\Services\NhlSatModelEntityProfileBuilder::class)->recoverAbandonedJobs())
    ->name('nhl-profile-recover-abandoned-jobs')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(2);

Schedule::call(fn () => app(\App\Services\PredictionWebhookDelivery::class)->dispatchDue())
    ->name('prediction-webhooks-dispatch-due')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(2);
