<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Community destination configuration; URLs may contain private Discord webhook tokens. */
class CommunityWebhookDestination extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['receiving_url'];

    protected $casts = ['receiving_url' => 'encrypted'];

    /** Owning community, independently of global partner API clients. */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
