<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\SendCommunityNotificationJob;
use App\Models\CommunityNotificationConfig;
use App\Models\CommunityNotificationDelivery;
use App\Models\CommunityWebhookDestination;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** Own explicit manual attempts; configuration CRUD and saved schedules never call this service. */
class CommunityNotificationSender
{
    /** Reuse report sources and one bounded transport request. */
    public function __construct(private readonly CommunityNotificationReport $reports, private readonly CommunityNotificationTransport $transport)
    {
    }

    /** Admit one attempt per configuration at a time and deduplicate repeated request IDs. */
    public function enqueue(CommunityNotificationConfig $notification, string $requestId): CommunityNotificationDelivery
    {
        return DB::transaction(function () use ($notification, $requestId): CommunityNotificationDelivery {
            $config = CommunityNotificationConfig::whereKey($notification->id)->lockForUpdate()->firstOrFail();
            $existing = CommunityNotificationDelivery::where('request_id', $requestId)->first();
            if ($existing) {
                abort_unless((int) $existing->notification_id === (int) $config->id && (int) $existing->organization_id === (int) $config->organization_id, 409, 'This send request belongs to another notification.');
                return $existing;
            }
            $active = CommunityNotificationDelivery::where('notification_id', $config->id)->whereIn('status', ['queued', 'building', 'sending'])->lockForUpdate()->first();
            if ($active) {
                $this->expire($active);
                if (in_array($active->status, ['queued', 'building', 'sending'], true)) {
                    return $active;
                }
            }
            $destination = '';
            if ($config->delivery_method === 'webhook') {
                $destination = CommunityWebhookDestination::where('organization_id', $config->organization_id)->findOrFail($config->webhook_destination_id)->receiving_url;
            }
            $row = CommunityNotificationDelivery::create([
                'organization_id' => $config->organization_id, 'notification_id' => $config->id,
                'request_id' => $requestId, 'status' => 'queued', 'configuration' => $config->attributesToArray(),
                'destination' => $destination, 'expires_at' => now()->addHour(),
            ]);
            DB::afterCommit(function () use ($row): void {
                try {
                    SendCommunityNotificationJob::dispatch($row->id);
                } catch (Throwable) {
                    $this->fail($row->id, 'The notification worker could not be queued. Try Send now again.');
                }
            });

            return $row;
        });
    }

    /** One claim, one report and at most one delivery POST; failures never change predictions or facts. */
    public function deliver(int $id): void
    {
        $row = CommunityNotificationDelivery::find($id);
        if (! $row) {
            return;
        }
        $this->expire($row);
        if (! CommunityNotificationDelivery::whereKey($id)->where('status', 'queued')
            ->update(['status' => 'building', 'expires_at' => now()->addMinutes(5), 'updated_at' => now()])) {
            return;
        }
        $row->refresh();
        try {
            if (! CommunityNotificationConfig::whereKey($row->notification_id)->where('organization_id', $row->organization_id)->exists()) {
                throw new RuntimeException('This notification was deleted before sending.');
            }
            $report = $this->reports->build($row->configuration, CarbonImmutable::parse($row->created_at));
            if (! CommunityNotificationDelivery::whereKey($id)->where('status', 'building')->where('expires_at', '>', now())
                ->update(['status' => 'sending', 'report' => json_encode($report, JSON_THROW_ON_ERROR), 'updated_at' => now()])) {
                $this->fail($id, 'Report preparation stopped before delivery. Try Send now again.');
                return;
            }
            // Deletion while a report was being built cancels this attempt before network I/O.
            if (! CommunityNotificationConfig::whereKey($row->notification_id)->where('organization_id', $row->organization_id)->exists()) {
                throw new RuntimeException('This notification was deleted before sending.');
            }
            $response = $this->transport->send($row, $report);
            CommunityNotificationDelivery::whereKey($id)->where('status', 'sending')->update([
                'status' => 'sent', 'http_status' => $response['status'], 'remote_message_id' => $response['message_id'], 'sent_at' => now(), 'updated_at' => now(),
            ]);
        } catch (Throwable $error) {
            $safe = $error instanceof RuntimeException && (str_starts_with($error->getMessage(), 'The stored facts needed')
                || str_starts_with($error->getMessage(), 'The DIQ bot') || str_starts_with($error->getMessage(), 'Notification destination rejected')
                || in_array($error->getMessage(), ['This notification was deleted before sending.', 'Destination is not a public HTTPS endpoint.',
                    'This report type is no longer available. Edit the notification first.', 'No stored NHL regular-season games are available for this report.',
                    'Discord did not confirm a message ID. Check the channel before sending again.'], true));
            $this->fail($id, $safe ? $error->getMessage() : 'Unable to generate or deliver this report. Check source facts and destination access, then try again.');
        }
    }

    /** Record bounded safe failure text, never provider exceptions containing private URLs. */
    public function fail(int $id, string $message): void
    {
        CommunityNotificationDelivery::whereKey($id)->whereIn('status', ['queued', 'building', 'sending'])
            ->update(['status' => 'failed', 'last_error' => $message, 'updated_at' => now()]);
    }

    /** Reconcile an expired attempt, leaving successful sends and saved configurations untouched. */
    public function expire(CommunityNotificationDelivery $row): void
    {
        if (in_array($row->status, ['queued', 'building', 'sending'], true) && $row->expires_at->isPast()) {
            $this->fail($row->id, 'The send attempt stopped reporting progress. Check the destination before sending again.');
            $row->refresh();
        }
    }
}
