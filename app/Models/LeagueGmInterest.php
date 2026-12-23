<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A Discord user's expression of interest, never a team assignment. */
final class LeagueGmInterest extends Model
{
    public const STATUSES = ['requested', 'contacted', 'waitlisted', 'closed'];

    protected $guarded = [];

    protected $casts = ['requested_at' => 'datetime', 'withdrawn_at' => 'datetime'];

    /** The applicant whose interest is recorded. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The team in which the applicant expressed interest. */
    public function team(): BelongsTo
    {
        return $this->belongsTo(PlatformTeam::class, 'platform_team_id');
    }
}
