<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Global bot identity and latest observations; not a tenant access model. */
class DiqBot extends Model
{
    protected $guarded = [];

    protected $casts = ['runtime' => 'array', 'worker_health' => 'array', 'heartbeat_at' => 'datetime', 'worker_checked_at' => 'datetime'];
}
