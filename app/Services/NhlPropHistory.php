<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Evaluate stored regular-season SOG appearances against exact requested lines. */
class NhlPropHistory
{
    private const HISTORY_LIMIT = 10000;

    /**
     * Read source facts once for all requested subjects; never dispatch preparation.
     *
     * @param array<string,mixed> $input Validated partner request.
     * @return array<string,mixed>
     */
    public function build(array $input): array
    {
        $game = DB::table('nhl_games')->where('nhl_game_id', $input['nhl_game_id'])->first();
        abort_if($game === null, 404, 'NHL game not found.');
        abort_unless((int) $game->game_type === 2, 422, 'SOG history currently supports regular-season target games only.');

        $asOf = isset($input['as_of']) ? CarbonImmutable::parse($input['as_of'])->utc() : CarbonImmutable::now('UTC');
        if ($game->start_time_utc !== null) {
            $asOf = $asOf->min(CarbonImmutable::parse($game->start_time_utc, 'UTC'));
        }
        // Historical rows do not prove when their final result first became available.
        // Exclude the cutoff's entire NHL calendar day instead of leaking same-day results.
        $cutoffDate = min((string) $game->game_date, $asOf->setTimezone('America/New_York')->toDateString());
        $ids = array_values(array_unique(array_map('intval', array_column($input['selections'], 'nhl_player_id'))));
        $players = DB::table('players')->whereIn('nhl_id', $ids)->get(['nhl_id', 'full_name', 'is_goalie'])->keyBy('nhl_id');
        $rows = $this->appearances($ids, $cutoffDate);
        $truncated = $rows->count() > self::HISTORY_LIMIT;
        $rows = $rows->take(self::HISTORY_LIMIT);
        $sources = $this->sourceChecks($rows);
        $windows = array_values(array_map('intval', $input['windows'] ?? [5, 10, 20]));
        sort($windows);
        $results = [];
        foreach ($input['selections'] as $selection) {
            $id = (int) $selection['nhl_player_id'];
            $player = $players->get($id);
            $reason = $player === null ? 'player_not_found' : ((bool) $player->is_goalie ? 'goalie_not_supported' : null);
            $history = [];
            $nonAppearances = 0;
            if ($reason === null) {
                foreach ($rows->where('nhl_player_id', $id) as $row) {
                    $entry = $this->entry($row, $selection, $sources[(int) $row->nhl_game_id] ?? null);
                    if ($entry['grade'] === 'did_not_play') {
                        $nonAppearances++;
                    } else {
                        $history[] = $entry;
                    }
                }
            }
            $selection['nhl_player_id'] = $id;
            $selection['line'] = (float) $selection['line'];
            $selection['includes_overtime'] = true;
            $selection['includes_shootout'] = false;
            $results[] = [
                'selection' => $selection,
                'player_name' => $player?->full_name,
                'status' => $reason !== null || $history === [] ? 'unavailable'
                    : (in_array('unavailable', array_column(array_slice($history, 0, max($windows)), 'grade'), true) ? 'partial' : 'available'),
                'reason' => $reason ?? ($history === [] ? ($truncated ? 'history_scan_limit' : 'no_eligible_history') : null),
                'history_basis' => 'requested_line',
                'windows' => array_map(fn (int $window): array => $this->window($history, $window), $windows),
                'streak' => $this->streak($history, $truncated),
                'non_appearances_skipped' => $nonAppearances,
                'history_truncated' => $truncated,
            ];
        }

        return [
            'contract_version' => 'nhl-prop-history.v1',
            'nhl_game_id' => (int) $game->nhl_game_id,
            'generated_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            'as_of' => $asOf->toIso8601String(),
            'history_cutoff_date_exclusive' => $cutoffDate,
            'history_timezone' => 'America/New_York',
            'history_scope' => 'cross_season_regular_season',
            'source_policy' => 'current_stored_facts_with_saved_quality_checks',
            'latest_included_game_date' => $rows->max('game_date'),
            'results' => $results,
        ];
    }

    /**
     * Include known appearances with missing official rows so gaps cannot extend a streak.
     *
     * @param list<int> $ids
     * @return Collection<int,object>
     */
    private function appearances(array $ids, string $cutoffDate): Collection
    {
        $identities = DB::table('nhl_boxscores')->whereIn('nhl_player_id', $ids)->select('nhl_game_id', 'nhl_player_id')
            ->union(DB::table('nhl_game_summaries')->whereIn('nhl_player_id', $ids)->select('nhl_game_id', 'nhl_player_id'));

        return DB::query()->fromSub($identities, 'participant')
            ->join('nhl_games as game', 'game.nhl_game_id', '=', 'participant.nhl_game_id')
            ->leftJoin('nhl_boxscores as box', function ($join): void {
                $join->on('box.nhl_game_id', '=', 'participant.nhl_game_id')->on('box.nhl_player_id', '=', 'participant.nhl_player_id');
            })
            ->leftJoin('nhl_game_summaries as summary', function ($join): void {
                $join->on('summary.nhl_game_id', '=', 'participant.nhl_game_id')->on('summary.nhl_player_id', '=', 'participant.nhl_player_id');
            })
            ->where('game.game_type', 2)->whereIn('game.game_state', ['FINAL', 'OFF'])
            ->where('game.game_date', '<', $cutoffDate)
            ->orderByDesc('game.game_date')->orderByDesc('game.nhl_game_id')->orderBy('participant.nhl_player_id')
            ->limit(self::HISTORY_LIMIT + 1)
            ->get(['participant.nhl_game_id', 'participant.nhl_player_id', 'game.game_date', 'game.season_id',
                'game.home_team_id', 'game.away_team_id', 'box.id as box_id', 'box.nhl_team_id', 'box.sog',
                'box.toi_seconds', 'box.toi', 'box.position', 'box.updated_at as source_updated_at',
                'summary.toi as summary_toi', 'summary.nhl_team_id as summary_team_id']);
    }

    /** Read each existing prepared season assessment once; never start a checker. */
    private function sourceChecks(Collection $rows): array
    {
        $health = app(NhlTierOneHealth::class);
        $checks = [];
        foreach ($rows->groupBy('season_id') as $season => $games) {
            $saved = $health->cache()->get($health->key((string) $season, 2), []);
            foreach ($games as $game) {
                $checks[(int) $game->nhl_game_id] = $saved['rows'][$game->nhl_game_id]['sources']['boxscore'] ?? null;
            }
        }

        return $checks;
    }

    /** Grade one appearance only when matching official evidence is confirmed and current. */
    private function entry(object $row, array $selection, ?array $check): array
    {
        $team = $row->nhl_team_id ?? $row->summary_team_id;
        $validTeam = in_array((int) $team, [(int) $row->home_team_id, (int) $row->away_team_id], true);
        $seconds = $row->toi_seconds;
        if ($seconds === null && is_string($row->toi) && preg_match('/^(\d+):([0-5]\d)$/', $row->toi, $match)) {
            $seconds = (int) $match[1] * 60 + (int) $match[2];
        }
        $grade = 'unavailable';
        $reason = null;
        if ($row->box_id === null) {
            $reason = 'missing_boxscore';
        } elseif ($seconds === null || (int) $seconds < 0 || ((int) $seconds === 0 && (int) $row->summary_toi > 0)) {
            $reason = 'participation_unknown';
        } elseif (! $validTeam
            || strtoupper((string) $row->position) === 'G' || $row->sog === null || (int) $row->sog < 0) {
            $reason = 'invalid_source';
        } elseif (($check['coverage'] ?? null) !== 'complete' || ($check['quality'] ?? null) !== 'pass') {
            $reason = 'source_unconfirmed';
        } elseif (empty($check['checked_at']) || $row->source_updated_at === null
            || CarbonImmutable::parse($check['checked_at'])->lt(CarbonImmutable::parse($row->source_updated_at, 'UTC'))) {
            $reason = 'source_check_stale';
        } elseif ((int) $seconds === 0) {
            $grade = 'did_not_play';
        } else {
            $value = (int) $row->sog;
            $line = (float) $selection['line'];
            $grade = (float) $value === $line ? 'push' : (($selection['selection_key'] === 'over' ? $value > $line : $value < $line) ? 'hit' : 'miss');
        }

        return [
            'nhl_game_id' => (int) $row->nhl_game_id,
            'game_date' => $row->game_date,
            'season_id' => (string) $row->season_id,
            'nhl_team_id' => $team === null ? null : (int) $team,
            'opponent_nhl_team_id' => ! $validTeam ? null : ((int) $team === (int) $row->home_team_id ? (int) $row->away_team_id : (int) $row->home_team_id),
            'venue' => ! $validTeam ? null : ((int) $team === (int) $row->home_team_id ? 'home' : 'away'),
            'value' => in_array($grade, ['hit', 'miss', 'push'], true) ? (int) $row->sog : null,
            'unit' => 'shots_on_goal',
            'grade' => $grade,
            'reason' => $reason,
            'source_updated_at' => $row->source_updated_at === null ? null : CarbonImmutable::parse($row->source_updated_at, 'UTC')->toIso8601String(),
            'source_checked_at' => empty($check['checked_at']) ? null : CarbonImmutable::parse($check['checked_at'])->utc()->toIso8601String(),
        ];
    }

    /** Exclude pushes and unavailable appearances from the graded denominator, retaining their slots. */
    private function window(array $history, int $size): array
    {
        $games = array_slice($history, 0, $size);
        $counts = array_count_values(array_column($games, 'grade'));
        $hits = $counts['hit'] ?? 0;
        $misses = $counts['miss'] ?? 0;

        return ['window' => $size, 'eligible_games' => count($games), 'window_shortfall' => max(0, $size - count($games)),
            'games' => array_reverse($games), 'hits' => $hits, 'misses' => $misses, 'pushes' => $counts['push'] ?? 0,
            'unavailable' => $counts['unavailable'] ?? 0, 'voids' => 0, 'graded' => $hits + $misses,
            'hit_rate' => $hits + $misses === 0 ? null : $hits / ($hits + $misses)];
    }

    /** Scan beyond visible windows; explicitly mark an unresolved storage boundary. */
    private function streak(array $history, bool $truncated): array
    {
        $grade = $history[0]['grade'] ?? null;
        if (! in_array($grade, ['hit', 'miss'], true)) {
            return ['grade' => null, 'length' => 0, 'complete' => $grade !== null || ! $truncated,
                'end_reason' => $grade ?? ($truncated ? 'scan_limit' : 'no_eligible_history')];
        }
        $length = 0;
        foreach ($history as $entry) {
            if ($entry['grade'] !== $grade) {
                return ['grade' => $grade, 'length' => $length, 'complete' => true, 'end_reason' => $entry['grade']];
            }
            $length++;
        }

        return ['grade' => $grade, 'length' => $length, 'complete' => false,
            'end_reason' => $truncated ? 'scan_limit' : 'stored_history_boundary'];
    }
}
