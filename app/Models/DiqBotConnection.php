<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Operational bot-to-guild connection, independent from community service ownership. */
class DiqBotConnection extends Model
{
    protected $guarded = [];

    protected $casts = ['installed' => 'boolean', 'features' => 'array', 'permissions' => 'array', 'checked_at' => 'datetime'];
}
