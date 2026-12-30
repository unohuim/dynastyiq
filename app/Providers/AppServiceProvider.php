<?php

namespace App\Providers;

use App\Events\DraftPickMade;
use App\Events\PlayerExternalIdentityLinked;
use App\Listeners\AnnounceFantraxDraftPick;
use App\Listeners\QueueCapWagesContractRefresh;
use App\Listeners\QueueNhlIdentityResolution;
use App\Listeners\SyncFantraxRosterMembershipsForLinkedIdentity;
use App\Listeners\UpdateRosterMembershipForDraftPick;
use App\Models\Player;
use App\Observers\PlayerNhlIdentityObserver;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use App\Models\User;


class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(\App\Services\NhlHistoricalPredictionService::class);
        $this->app->scoped(\App\Services\NhlSatModelPredictionService::class);
        $this->app->scoped(\App\Services\NhlPredictionInputContext::class);
        $this->app->scoped(\App\Services\NhlPreparedPredictionStorage::class);
        $this->app->scoped(\App\Services\NhlPreparedPredictionInputs::class);
        $this->app->scoped(\App\Services\NhlPregameWorkerActivity::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Blade::anonymousComponentPath(
            resource_path('views/vendor/jetstream/components'),
            'jetstream'
        );

        Blade::component('card-section', \App\View\Components\CardSection::class);


        //Gates
        Gate::define('view-nav-communities', function (User $user) {
            return $user->organizations()
                ->whereNull('organizations.deleted_at')
                ->exists();
        });

        Gate::define('refresh-leagues', function (User $user) {
            return $user->hasGlobalRole('super-admin')
                || $user->roles()->where('slug', 'super-admin')->exists()
                || $user->roles()->where('level', '>=', 99)->exists();
        });

        Gate::define('manage-diq-bot', fn (User $user): bool => $user->hasGlobalRole('super-admin'));
        foreach (['view', 'edit', 'run', 'approve', 'cancel', 'output'] as $action) {
            Gate::define('automation-commands-'.$action, fn (User $user): bool => $user->hasGlobalRole('super-admin'));
        }

        \Illuminate\Support\Facades\Http::globalRequestMiddleware(
            fn (\Psr\Http\Message\RequestInterface $request) => app(\App\Services\DiqBotHttpPolicy::class)->check($request)
        );


        // Socialite: extend with Discord provider
        Event::listen(function (\SocialiteProviders\Manager\SocialiteWasCalled $event) {
            $event->extendSocialite('discord', \SocialiteProviders\Discord\Provider::class);
        });

        Event::listen(PlayerExternalIdentityLinked::class, QueueCapWagesContractRefresh::class);
        Event::listen(PlayerExternalIdentityLinked::class, QueueNhlIdentityResolution::class);
        Event::listen(PlayerExternalIdentityLinked::class, SyncFantraxRosterMembershipsForLinkedIdentity::class);
        Event::listen(DraftPickMade::class, UpdateRosterMembershipForDraftPick::class);
        Event::listen(DraftPickMade::class, AnnounceFantraxDraftPick::class);
        Event::listen(\App\Events\NhlLiveGameUpdated::class, [\App\Listeners\QueueNhlScheduleSnapshots::class, 'completed']);
        Event::listen(\App\Events\NhlSeasonStatsSynced::class, [\App\Listeners\QueueNhlScheduleSnapshots::class, 'synced']);
        Event::listen(\App\Events\NhlPregameContextDayCompleted::class, \App\Listeners\QueueNhlGamePredictions::class);
        Event::listen(\App\Events\GamesDiscovered::class, \App\Listeners\StartDiscoveredGameProcessing::class);
        Event::listen(\App\Events\NhlGameImportStatusUpdated::class, \App\Listeners\RefreshNhlImportProgressSummary::class);
        Event::listen(\App\Events\NhlGameImportStatusUpdated::class, function ($event): void {
            if ($event->reason === 'stage-completed' && $event->gameId !== null
                && in_array($event->stage, ['pbp', 'boxscore', 'shifts'], true)) {
                app(\App\Services\NhlTierOneMonitoring::class)->gameChanged($event->gameId);
            }
        });
        Event::listen(\App\Events\SatImported::class, function ($event): void {
            app(\App\Services\NhlTierOneMonitoring::class)->gameChanged($event->nhlGameId);
            app(\App\Services\NhlTierTwoFactHealth::class)->gameChanged($event->nhlGameId);
        });
        Event::listen(\App\Events\NhlGameImportStatusUpdated::class, function ($event): void {
            if ($event->reason === 'stage-completed' && $event->gameId !== null) {
                app(\App\Services\NhlTierTwoFactHealth::class)->gameChanged($event->gameId);
            }
        });
        foreach (['saved', 'deleted'] as $action) {
            Event::listen('eloquent.'.$action.': '.\App\Models\NhlGameValidation::class, function ($validation): void {
                app(\App\Listeners\RefreshNhlImportProgressSummary::class)->validationChanged($validation);
            });
        }
        Event::listen(\App\Events\SatImported::class, \App\Listeners\QueuePredictionSeasonSatScoring::class);
        Event::listen(\App\Events\NhlSeasonStatsSynced::class, \App\Listeners\QueueNhlGoalieProjectionRefresh::class);
        Event::listen(\App\Events\NhlSeasonStatsSynced::class, \App\Listeners\QueueNhlStatsDashboardRefresh::class);
        foreach ([\App\Events\NhlStatsSourceUpdated::class, \App\Events\NhlSeasonStatsSynced::class] as $sourceEvent) {
            Event::listen($sourceEvent, function ($event): void {
                app(\App\Services\NhlPregameWorkstreams::class)->sourcesChanged($event->seasonId);
            });
        }
        Event::listen(\App\Events\SatImported::class, function (\App\Events\SatImported $event): void {
            $start = \Illuminate\Support\Facades\DB::table('nhl_games')->where('nhl_game_id', $event->nhlGameId)->value('start_time_utc');
            app(\App\Services\NhlPregameWorkstreams::class)->sourcesChanged($event->seasonId, $start);
        });
        Event::listen(\App\Events\SatImported::class, function (\App\Events\SatImported $event): void {
            app(\App\Services\NhlPublicGamePage::class)->refreshAfterCommit($event->nhlGameId);
        });
        foreach ([\App\Models\NhlCurrentLineup::class, \App\Models\NhlStartingGoalieObservation::class] as $model) {
            Event::listen('eloquent.saved: '.$model, function ($row): void {
                app(\App\Services\NhlPublicGamePage::class)->refreshAfterCommit((int) $row->nhl_game_id);
            });
        }
        Event::listen(\Illuminate\Queue\Events\JobProcessing::class, [\App\Services\NhlPregameWorkerActivity::class, 'started']);
        Event::listen(\Illuminate\Queue\Events\Looping::class, [\App\Services\NhlPregameWorkerActivity::class, 'looping']);
        Event::listen(\Illuminate\Queue\Events\WorkerStopping::class, [\App\Services\NhlPregameWorkerActivity::class, 'stopping']);
        foreach ([\Illuminate\Queue\Events\JobProcessed::class, \Illuminate\Queue\Events\JobExceptionOccurred::class,
            \Illuminate\Queue\Events\JobFailed::class] as $event) {
            Event::listen($event, [\App\Services\NhlPregameWorkerActivity::class, 'finished']);
        }
        Player::observe(PlayerNhlIdentityObserver::class);
        Event::listen('eloquent.updated: '.\App\Models\NhlModelRun::class, function ($model): void {
            if (! data_get($model->run_config, 'prepared_prediction_inputs.build_enabled', false) || $model->status !== 'complete') {
                return;
            }
            $before = $model->getOriginal('metrics') ?? [];
            $after = $model->metrics ?? [];
            $keys = ['profiles_completed_at', 'rate_projections_completed_at', 'toi_projections_completed_at', 'profile_freshness'];
            if ($model->wasChanged(['train_season_ids', 'model_version', 'status'])
                || array_intersect_key($before, array_flip($keys)) !== array_intersect_key($after, array_flip($keys))) {
                \App\Jobs\QueueNhlPreparedPredictionInputsJob::dispatch((int) $model->id)->afterCommit();
            }
        });



        Blade::directive('float', function ($expression) {
            // $expression will be whatever you pass into @float(...)
            return "<?php echo number_format($expression, 2, '.', ''); ?>";
        });

        Blade::directive('percent', function ($expression) {
            // Multiply by 100, format one decimal, append “%”
            return '<?php echo number_format(('
                 . $expression
                 . ') * 100, 1, \'.\', \'\') . \'%\'; ?>';
        });
    }
}
