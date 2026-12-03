<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Durable, model-independent monitoring settings and progress for one source scope. */
class NhlTierOneSourceMonitor extends Model
{
    protected $guarded = [];

    protected $casts = [
        'is_enabled' => 'boolean', 'pending_games' => 'array',
        'cursor' => 'integer', 'scan_through_id' => 'integer', 'processed' => 'integer', 'total' => 'integer',
        'lease_expires_at' => 'datetime', 'heartbeat_at' => 'datetime', 'next_check_at' => 'datetime',
        'last_checked_at' => 'datetime', 'last_full_checked_at' => 'datetime', 'current_game_date' => 'date',
    ];
}
