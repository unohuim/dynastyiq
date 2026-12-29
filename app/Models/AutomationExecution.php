<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Durable admission and process outcome, distinct from queue delivery state. */
class AutomationExecution extends Model
{
    protected $guarded = [];

    protected $casts = [
        'command_id' => 'integer', 'version_id' => 'integer', 'actor_id' => 'integer', 'approved_by' => 'integer',
        'identity' => 'array', 'inputs' => 'array', 'controls' => 'array', 'cancel_requested' => 'boolean',
        'approved_at' => 'datetime', 'started_at' => 'datetime', 'heartbeat_at' => 'datetime', 'finished_at' => 'datetime',
    ];
}
