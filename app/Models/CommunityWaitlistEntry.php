<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Community recruiting membership, distinct from Discord and league access. */
final class CommunityWaitlistEntry extends Model
{
    protected $guarded = [];
    protected $casts = ['joined_at' => 'datetime', 'left_at' => 'datetime'];
}
