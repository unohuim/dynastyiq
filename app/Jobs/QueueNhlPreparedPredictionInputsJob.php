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
final class QueueNhlPreparedPredictionInputsJob implements ShouldQueue, ShouldBeUnique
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
        public readonly bool $prepareTest = false
    ) {
        $this->onQueue('projections');
        $this->afterCommit = true;
    }

    /** Coalesce one context's duplicate completion notifications. */
    public function uniqueId(): string
    {
        return $this->modelId.':'.$this->gameId.':'.$this->cutoff.':'.(int) $this->prepareTest;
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
            $inputs->request($model, $game, $this->cutoff);
        }
    }
}
