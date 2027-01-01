<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\NhlModelRun;
use App\Services\NhlPreparedPredictionInputs;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/** Move source identity collection out of the scalar context commit and HTTP request. */
final class QueueNhlPreparedPredictionInputsJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    public int $uniqueFor = 300;

    /** Freeze the context boundary while leaving population admission source-aware and idempotent. */
    public function __construct(
        public readonly int $modelId,
        public readonly ?int $gameId = null,
        public readonly ?string $cutoff = null,
        public readonly bool $prepareTest = false,
        public readonly bool $urgent = false,
        public readonly bool $storedBoxscore = false,
        public readonly array $rosterOverrides = [],
    ) {
        $this->onQueue($urgent ? \App\Services\NhlPregameEngineInputs::URGENT_QUEUE : 'projections');
        $this->afterCommit = true;
    }

    /** Coalesce one context's duplicate completion notifications. */
    public function uniqueId(): string
    {
        return $this->modelId.':'.$this->gameId.':'.$this->cutoff.':'.(int) $this->prepareTest.':'.(int) $this->urgent.':'.hash('sha256', json_encode([$this->storedBoxscore, $this->rosterOverrides], JSON_THROW_ON_ERROR));
    }

    /** Only explicitly enabled models may create replacement inputs. */
    public function handle(NhlPreparedPredictionInputs $inputs): void
    {
        $model = NhlModelRun::query()->find($this->modelId);
        if ($model !== null && ($this->prepareTest
            || ($this->gameId === null && $inputs->testSeasonRequested($model)))) {
            $inputs->requestTestSeason($model);

            return;
        }
        $game = $this->gameId === null
            ? DB::table('nhl_games')->where('season_id', $model?->pregameUpdateSeasonId())->where('game_type', 2)
                ->whereDate('game_date', '<=', now('America/Toronto')->toDateString())->orderByDesc('game_date')->orderByDesc('nhl_game_id')->first()
            : DB::table('nhl_games')->where('nhl_game_id', $this->gameId)->first();
        if ($model !== null && $game !== null) {
            $cutoff = $this->cutoff ?? DB::table('nhl_team_game_pregame_contexts')->where('model_run_id', $model->id)
                ->where('nhl_game_id', $game->nhl_game_id)->min('source_cutoff_at');
            $cutoff ??= DB::table('nhl_team_game_pregame_contexts')->where('model_run_id', $model->id)
                ->where('source_cutoff_at', '<=', now('UTC'))->max('source_cutoff_at');
            $cutoff ??= now('UTC')->startOfDay()->toDateTimeString();
            if ($game->game_date >= now('America/Toronto')->toDateString()
                && ($game->start_time_utc === null || \Carbon\CarbonImmutable::parse($game->start_time_utc, 'UTC')->isFuture())) {
                app(\App\Services\NhlPlayerPregameTrends::class)->notify((int) $game->nhl_game_id, (string) $cutoff);
            }
            $record = app(\App\Services\NhlCustomGamePredictionInputs::class)->anticipatedParticipants($game,
                $this->storedBoxscore || in_array($game->game_state, ['OFF', 'FINAL'], true), $this->rosterOverrides);
            app(\App\Services\NhlPregameEngineInputs::class)->requestScalar($model, $game, $record, $this->urgent);
            $id = $inputs->request($model, $game, $cutoff, $this->urgent);
            if ($id !== null) {
                app(\App\Services\NhlPregameEngineInputs::class)->admit($model, $game, $id, $this->urgent,
                    $this->storedBoxscore, $this->rosterOverrides);
            }
        }
    }
}
