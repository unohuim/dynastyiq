<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Explicit guild/channel/role allowlists for optional Discord entry points. */
class AutomationBinding extends Model
{
    protected $guarded = [];

    protected $casts = ['command_id' => 'integer', 'enabled' => 'boolean', 'guild_ids' => 'array', 'channel_ids' => 'array', 'role_ids' => 'array'];
}
