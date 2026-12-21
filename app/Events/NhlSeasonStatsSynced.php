<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A season's summary writes have committed, independently of the sync entrypoint. */
class NhlSeasonStatsSynced implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * Carry the rollup's completed-game boundary without serializing player rows.
     *
     * @param array<int,int>|null $completedGameIds Null retains compatibility with older event producers.
     */
    public function __construct(
        public string $seasonId,
        public int $rowsUpserted,
        public ?int $runId = null,
        public ?array $completedGameIds = null,
    ) {
    }
}
