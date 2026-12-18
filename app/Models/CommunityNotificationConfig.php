<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Saved report intent only; this model has no delivery observers or scheduled work. */
class CommunityNotificationConfig extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['weekdays' => 'array', 'rolling_days' => 'integer'];

    /** Owning community is the authorization boundary. */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** Read the current connected server name without copying credentials. */
    public function discordServer(): BelongsTo
    {
        return $this->belongsTo(DiscordServer::class);
    }

    /** Optional community-owned webhook, separate from global partner subscriptions. */
    public function webhookDestination(): BelongsTo
    {
        return $this->belongsTo(CommunityWebhookDestination::class);
    }
}
