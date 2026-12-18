<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One explicit Send now request; destination tokens never appear in public serialization. */
class CommunityNotificationDelivery extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['destination', 'configuration', 'report'];

    protected $casts = [
        'destination' => 'encrypted', 'configuration' => 'array', 'report' => 'array',
        'expires_at' => 'datetime', 'sent_at' => 'datetime',
    ];
}
