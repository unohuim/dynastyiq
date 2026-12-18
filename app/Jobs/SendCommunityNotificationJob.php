<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\CommunityNotificationSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Explicit manual report send; never admitted by saved configuration schedules. */
class SendCommunityNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 240;

    /** Queue IDs only; encrypted destinations and immutable snapshots stay in the database. */
    public function __construct(public int $deliveryId)
    {
        $this->onQueue('projections');
        $this->afterCommit = true;
    }

    /** Generate and send only the requested community report. */
    public function handle(CommunityNotificationSender $sender): void
    {
        $sender->deliver($this->deliveryId);
    }

    /** Keep timeouts and worker failures visible without retaining exception secrets. */
    public function failed(?Throwable $error): void
    {
        app(CommunityNotificationSender::class)->fail($this->deliveryId, 'The notification worker stopped before confirming delivery. Check the destination before sending again.');
    }
}
