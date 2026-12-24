<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Persist explicit recruiting actions and remote outcomes without automatic message retries. */
final class CommunityRecruitingAction extends Model
{
    protected $guarded = [];
    protected $casts = ['payload' => 'array', 'result' => 'array'];
}
