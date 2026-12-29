<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Mutable catalogue identity; execution definitions are immutable version rows. */
class AutomationCommand extends Model
{
    protected $guarded = [];

    protected $casts = ['owner_id' => 'integer', 'enabled' => 'boolean', 'version' => 'integer'];
}
