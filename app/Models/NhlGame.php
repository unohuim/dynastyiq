<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Class NhlGame
 *
 * Represents a single NHL game with detailed metadata and relationships.
 *
 * @package App\Models
 */
class NhlGame extends Model
{
    /** Lock the shared game admission row before any lineup or starter mutation. */
    public static function lockForLineupChange(int $gameId): self
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Lineup changes require a transaction.');
        }
        $game = static::query()->whereKey($gameId)->lockForUpdate()->firstOrFail();
        $active = DB::table('nhl_game_prediction_run_games')->where('nhl_game_id', $gameId)
            ->whereIn('status', ['queued', 'running'])->exists();
        $leases = Cache::get('nhl:prediction-input-writers:'.$gameId, []);
        $active = $active || collect($leases)->contains(fn ($expires): bool => $expires > now()->timestamp);
        abort_if($active, 409, 'Predictions are in progress for this game. Try again after they finish.');

        return $game;
    }

    /** Track overlapping API builds/refreshes under the same row lock as lineup writers. */
    public static function predictionActivity(int $gameId, string $owner, bool $active, int $seconds = 86400): void
    {
        DB::transaction(function () use ($gameId, $owner, $active, $seconds): void {
            static::query()->whereKey($gameId)->lockForUpdate()->firstOrFail();
            $key = 'nhl:prediction-input-writers:'.$gameId;
            $leases = array_filter(Cache::get($key, []), fn ($expires): bool => $expires > now()->timestamp);
            if ($active) {
                $leases[$owner] = now()->addSeconds(max(1, min(86400, $seconds)))->timestamp;
            } else {
                unset($leases[$owner]);
            }
            if ($leases === []) {
                Cache::forget($key);
            } elseif (! Cache::put($key, $leases, 86400)) {
                throw new \RuntimeException('Unable to protect active prediction inputs.');
            }
        });
    }

    protected $guarded = [];

    /** Public sections are served explicitly, never embedded in generic schedule serialization. */
    protected $hidden = ['public_pregame_snapshot'];

    protected $primaryKey = 'nhl_game_id';


    protected $casts = [
        'public_pregame_snapshot' => 'array',
        'home_pp_goals' => 'integer',
        'home_pp_opportunities' => 'integer',
        'away_pp_goals' => 'integer',
        'away_pp_opportunities' => 'integer',
        'limited_scoring'        => 'boolean',
        'shootout_in_use'        => 'boolean',
        'ot_in_use'              => 'boolean',
        'clock_running'          => 'boolean',
        'clock_in_intermission'  => 'boolean',
        'tv_broadcasts'          => 'array',
        'game_outcome'           => 'array',
        'game_date'              => 'date',
        'start_time_utc'         => 'datetime',
    ];

    /**
     * Get the home team of the game.
     */
    public function homeTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'home_team_id');
    }

    /**
     * Get the away team of the game.
     */
    public function awayTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'away_team_id');
    }

    /**
     * Get all shifts for this game.
     */
    public function shifts(): HasMany
    {
        return $this->hasMany(NhlShift::class, 'nhl_game_id', 'nhl_game_id');
    }

    /**
     * Get all play-by-play events for this game.
     */
    public function playByPlays(): HasMany
    {
        return $this->hasMany(PlayByPlay::class, 'nhl_game_id', 'nhl_game_id');
    }

    /**
     * Get all units associated with this game (optional).
     */
    public function units(): HasMany
    {
        return $this->hasMany(NhlUnit::class, 'nhl_game_id', 'nhl_game_id');
    }

    /**
     * Get all unit game summaries for this game.
     */
    public function unitGameSummaries(): HasMany
    {
        return $this->hasMany(NhlUnitGameSummary::class, 'nhl_game_id', 'nhl_game_id');
    }

    /**
     * Get all player game summaries for this game.
     */
    public function playerGameSummaries(): HasMany
    {
        return $this->hasMany(NhlGameSummary::class, 'nhl_game_id', 'nhl_game_id');
    }

    /**
     * Get the officials assigned to this game.
     */
    public function officialAssignments(): HasMany
    {
        return $this->hasMany(NhlGameOfficial::class, 'nhl_game_id', 'nhl_game_id');
    }

    /**
     * Get the team staff assigned to this game.
     */
    public function teamStaffAssignments(): HasMany
    {
        return $this->hasMany(NhlGameTeamStaff::class, 'nhl_game_id', 'nhl_game_id');
    }

    public function getTeamIdByAbbrev(string $abbr): ?int
    {
        if (strcasecmp($abbr, $this->home_team_abbrev) === 0) {
            return $this->home_team_id;
        }
        if (strcasecmp($abbr, $this->away_team_abbrev) === 0) {
            return $this->away_team_id;
        }
        return null;
    }
}
