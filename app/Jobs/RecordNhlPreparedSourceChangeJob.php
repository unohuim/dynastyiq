<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\NhlPreparedPredictionHistory;
use App\Services\NhlPreparedPredictionStorage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/** Record deferred source work independently of publication and active calculation pages. */
final class RecordNhlPreparedSourceChangeJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 0;
    public int $maxExceptions = 3;
    public int $timeout = 30;
    public int $uniqueFor = 300;

    /** Existing games-processing capacity records metadata; this job never rebuilds history. */
    public function __construct(public readonly int $buildId, public readonly int $gameId)
    {
        $this->onQueue('games-processing');
        $this->afterCommit = true;
    }

    /** Coalesce repeated notices for one source and one frozen build. */
    public function uniqueId(): string
    {
        return $this->buildId.':'.$this->gameId;
    }

    /** Skip a busy build instead of occupying a worker waiting for its calculation to finish. */
    public function handle(NhlPreparedPredictionHistory $history): void
    {
        $busy = DB::transaction(function () use ($history): bool {
            $build = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $this->buildId)
                ->lock(DB::getDriverName() === 'pgsql' ? 'for no key update skip locked' : true)->first();
            if ($build === null) {
                return DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $this->buildId)->exists();
            }
            $game = DB::table('nhl_games')->where('nhl_game_id', $this->gameId)->first();
            if ($game !== null && ! $build->stale) {
                $history->defer($build, $game);
            }

            return false;
        });
        if ($busy) {
            $this->release(5);
        }
    }
}
