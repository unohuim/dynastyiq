<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Expose requested-line SOG history and separately scoped saved player estimates. */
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
        $projectionCutoff = $game->start_time_utc === null
            ? $asOf->min(CarbonImmutable::parse((string) $game->game_date, 'America/New_York')->startOfDay()->utc())
            : $asOf;
        $saved = $this->savedPrediction((int) $game->nhl_game_id, $projectionCutoff);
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
                'projection' => $this->projection($saved, $id, $reason),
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
     * Select one published revision for the batch without restoring or preparing context.
     *
     * @return array{revision:object|null,payload:array|null}
     */
    private function savedPrediction(int $gameId, CarbonImmutable $asOf): array
    {
        // Match the prediction API's latest-successful ordering, limited to this cutoff.
        $revision = DB::table('nhl_game_prediction_revisions')->where('nhl_game_id', $gameId)
            ->where('prediction_available', true)->where('predicted_at', '<=', $asOf->format('Y-m-d H:i:s'))
            ->orderByDesc('id')->first(['id', 'nhl_game_id', 'predicted_at', 'payload']);
        $payload = null;
        if ($revision !== null) {
            try {
                $decoded = json_decode($revision->payload, true, 512, JSON_THROW_ON_ERROR);
                $payload = is_array($decoded) ? $decoded : null;
            } catch (\JsonException) {
                // Corrupt optional forecast evidence must not hide valid history.
            }
        }

        return ['revision' => $revision, 'payload' => $payload];
    }

    /**
     * Expose only public, frozen SOG evidence; never blend revisions or infer probabilities.
     *
     * @param array{revision:object|null,payload:array|null} $saved
     * @return array<string,mixed>
     */
    private function projection(array $saved, int $playerId, ?string $subjectReason): array
    {
        $revision = $saved['revision'];
        $payload = $saved['payload'];
        $algorithm = data_get($payload, 'inputs.algorithm_version');
        $algorithm = is_string($algorithm) ? $algorithm : null;
        $modelId = data_get($payload, 'inputs.sat_model_run_id');
        $output = [
            'available' => false, 'reason' => $subjectReason,
            'prediction_revision_id' => $revision === null ? null : (int) $revision->id,
            'predicted_at' => $revision === null ? null : CarbonImmutable::parse($revision->predicted_at, 'UTC')->toIso8601String(),
            'model' => $payload === null ? null : [
                'sat_model_run_id' => is_numeric($modelId) && (int) $modelId > 0 ? (int) $modelId : null,
                'algorithm_version' => $algorithm,
            ],
            'expected_count' => null, 'unit' => 'shots_on_goal',
            'period_key' => null, 'includes_overtime' => null, 'includes_shootout' => null,
            'matches_requested_scope' => false, 'scope_reason' => null,
            'probability' => null, 'probability_reason' => 'not_modeled',
            'lineup_context' => null,
            'context' => [
                'prediction_cutoff_at' => null, 'context_cutoff_at' => null,
                'context_version' => null, 'context_source_date' => null,
            ],
        ];
        if ($subjectReason !== null) {
            return $output;
        }
        if ($revision === null) {
            return [...$output, 'reason' => 'saved_prediction_not_found'];
        }
        if ($payload === null || ($payload['prediction_available'] ?? null) !== true
            || (int) data_get($payload, 'game.nhl_game_id', $revision->nhl_game_id) !== (int) $revision->nhl_game_id) {
            return [...$output, 'reason' => 'saved_prediction_invalid'];
        }
        // Older/future algorithms require an explicit scope audit, not today's config label.
        if ($algorithm !== 'custom_ev_pp_pk_v6') {
            return [...$output, 'reason' => 'projection_scope_unknown'];
        }
        $matches = [];
        foreach (['away', 'home'] as $side) {
            $roster = data_get($payload, 'teams.'.$side.'.roster', []);
            if (! is_array($roster)) {
                continue;
            }
            foreach ($roster as $row) {
                if (is_array($row) && (int) ($row['nhl_player_id'] ?? 0) === $playerId) {
                    $matches[] = [$side, $row];
                }
            }
        }
        if (count($matches) !== 1) {
            return [...$output, 'reason' => $matches === [] ? 'player_projection_missing' : 'saved_prediction_invalid'];
        }
        [$side, $row] = $matches[0];
        $value = $row['projected_sog'] ?? null;
        if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value < 0) {
            return [...$output, 'reason' => 'player_projection_missing'];
        }
        $lineup = data_get($payload, 'anticipated_lineups.'.$side.'.players');
        $lineupPlayer = null;
        $lineupIds = [];
        if (is_array($lineup)) {
            $lineupGame = data_get($payload, 'anticipated_lineups.'.$side.'.nhl_game_id');
            if ($lineupGame !== null && (int) $lineupGame !== (int) $revision->nhl_game_id) {
                return [...$output, 'reason' => 'saved_prediction_invalid'];
            }
            foreach ($lineup as $member) {
                if (is_array($member) && (int) ($member['nhl_player_id'] ?? 0) > 0) {
                    $lineupIds[] = (int) $member['nhl_player_id'];
                    if ((int) $member['nhl_player_id'] === $playerId) {
                        $lineupPlayer = $member;
                    }
                }
            }
            if ($lineupPlayer === null) {
                return [...$output, 'reason' => 'player_not_in_saved_lineup'];
            }
            if (count(array_keys($lineupIds, $playerId, true)) !== 1) {
                return [...$output, 'reason' => 'saved_prediction_invalid'];
            }
        } else {
            // A legacy projection roster proves its projected identities, not a missing line assignment.
            $lineupIds = array_values(array_filter(array_map(
                fn ($member): int => is_array($member) ? (int) ($member['nhl_player_id'] ?? 0) : 0,
                data_get($payload, 'teams.'.$side.'.roster', [])
            )));
        }
        $pregame = $payload['player_pregame'] ?? [];
        if (! is_array($pregame)
            || (int) ($pregame['nhl_game_id'] ?? $revision->nhl_game_id) !== (int) $revision->nhl_game_id
            || (int) ($pregame['prediction_revision_id'] ?? $revision->id) !== (int) $revision->id) {
            $pregame = [];
        }

        return [...$output, 'available' => true, 'reason' => null, 'expected_count' => (float) $value,
            'period_key' => 'regulation', 'includes_overtime' => false, 'includes_shootout' => false,
            'scope_reason' => 'regulation_projection_for_full_game_request',
            'lineup_context' => [
                'side' => $side, 'team_abbrev' => data_get($payload, 'teams.'.$side.'.team_abbrev'),
                'source' => is_array($lineup) ? 'saved_lineup' : 'saved_projection_roster',
                'lineup_source' => data_get($payload, 'inputs.'.$side.'_lineup_source'),
                'nhl_player_ids' => array_values(array_unique($lineupIds)),
                'line_key' => $lineupPlayer['line_key'] ?? null,
                'pp_unit' => $lineupPlayer['pp_unit'] ?? null, 'pk_unit' => $lineupPlayer['pk_unit'] ?? null,
            ],
            'context' => [
                'prediction_cutoff_at' => $pregame['prediction_cutoff_at'] ?? null,
                'context_cutoff_at' => $pregame['context_cutoff_at'] ?? null,
                'context_version' => data_get($payload, 'inputs.context.context_version'),
                'context_source_date' => data_get($payload, 'inputs.context.source_date'),
            ],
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
