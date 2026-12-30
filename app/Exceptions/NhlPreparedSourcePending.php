<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;

/** Roll back an interrupted source page while retaining its last committed checkpoint. */
final class NhlPreparedSourcePending extends DomainException
{
    /** Identify the actual source game, rather than treating verification as a worker failure. */
    public function __construct(public readonly int $gameId)
    {
        parent::__construct('Waiting for verified source data: '.$gameId.'. Checkpoint retained.');
    }
}
