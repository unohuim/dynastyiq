<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Explicitly published community recruiting invitation. */
final class CommunityWaitlistLink extends Model
{
    protected $guarded = [];
    protected $casts = ['encrypted_token' => 'encrypted', 'enabled' => 'boolean'];
}
