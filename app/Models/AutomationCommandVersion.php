<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Encrypted, immutable command snapshot; never serialize terminal text into listings. */
class AutomationCommandVersion extends Model
{
    protected $guarded = [];

    protected $hidden = ['definition'];

    protected $casts = ['command_id' => 'integer', 'actor_id' => 'integer', 'version' => 'integer', 'definition' => 'encrypted:array'];
}
