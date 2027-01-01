<?php

namespace App\Services;

use App\Models\NhlBoxscore;
use App\Models\NhlGame;
use App\Models\NhlGameSummary;
use App\Traits\HasAPITrait;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ImportNhlBoxscore
{
    use HasAPITrait;

    /**
     * Import boxscore data for a given NHL game.
     *
     * @param int|string $nhlGameId
     * @return int
     */
    public function import($nhlGameId): int
    {
        return $this->storeBoxscore($nhlGameId, $this->getAPIData('nhl', 'boxscore', ['gameId' => $nhlGameId]));
    }

    /** Reject partial or foreign responses before applying corrected player statistics. */
    public function refreshCompletedGame(int $gameId): bool
    {
        $response = $this->getAPIData('nhl', 'boxscore', ['gameId' => $gameId]);
        $game = NhlGame::findOrFail($gameId);
        if ((int) ($response['id'] ?? 0) !== $gameId || ! in_array($response['gameState'] ?? null, ['OFF', 'FINAL'], true)) {
            throw new \RuntimeException('Expected the requested final boxscore.');
        }
        foreach (['awayTeam' => $game->away_team_id, 'homeTeam' => $game->home_team_id] as $side => $teamId) {
            $stats = $response['playerByGameStats'][$side] ?? [];
            if ((int) ($response[$side]['id'] ?? 0) !== (int) $teamId
                || empty($stats['forwards']) || empty($stats['defense']) || empty($stats['goalies'])) {
                throw new \RuntimeException('Incomplete final player boxscore.');
            }
        }
        $players = [];
        foreach (['awayTeam', 'homeTeam'] as $side) {
            foreach (['forwards', 'defense', 'goalies'] as $group) {
                foreach ($response['playerByGameStats'][$side][$group] as $player) {
                    $playerId = (int) ($player['playerId'] ?? 0);
                    if ($playerId <= 0 || isset($players[$playerId])) {
                        throw new \RuntimeException('Invalid or duplicated final boxscore player.');
                    }
                    $players[$playerId] = (int) $response[$side]['id'];
                }
            }
        }
        $before = $this->finalTotals($gameId);
        foreach ($before as $row) {
            if (($players[$row['nhl_player_id']] ?? null) !== (int) $row['nhl_team_id']) {
                throw new \RuntimeException('Final boxscore omitted a saved participant. Review before replacing the roster.');
            }
        }
        $this->storeBoxscore($gameId, $response);

        return $before !== $this->finalTotals($gameId);
    }

    /** Compare normalized persisted totals without timestamps or database row identities. */
    private function finalTotals(int $gameId): array
    {
        return DB::table('nhl_boxscores')->where('nhl_game_id', $gameId)
            ->orderBy('nhl_team_id')->orderBy('nhl_player_id')->get()
            ->map(fn ($row) => array_diff_key((array) $row, array_flip(['id', 'created_at', 'updated_at'])))->all();
    }

    /** Use the same normalizations and natural-key comparisons for initial and corrected data. */
    private function storeBoxscore(int|string $nhlGameId, mixed $response): int
    {
        if (is_array($response)) {
            $response = $this->reconcileGoalieShotTotals((int) $nhlGameId, $response);
            app(NhlStartingGoalieSelector::class)->lockBoxscoreStarters((int) $nhlGameId, $response);
            if ($response !== []) {
                $this->persistTeamPowerPlay((int) $nhlGameId);
            }
        }

        if (empty($response['playerByGameStats'])) {
            return 0;
        }


        $stats = $response['playerByGameStats'];


        $playerCount = 0;

        foreach (['awayTeam', 'homeTeam'] as $teamSide) {
            if (empty($stats[$teamSide])) {
                continue;
            }

            $teamId = $response[$teamSide]['id'] ?? null;


            $this->processShutout($nhlGameId, $stats[$teamSide]['goalies'] ?? []);
            $this->processGoalieFantasyStats(
                $nhlGameId,
                (int) $teamId,
                $stats[$teamSide]['goalies'] ?? [],
                $response
            );


            foreach (['forwards', 'defense', 'goalies'] as $posGroup) {
                if (empty($stats[$teamSide][$posGroup])) {
                    continue;
                }

                foreach ($stats[$teamSide][$posGroup] as $playerData) {
                    // Extract player info & stats
                    $playerId = $playerData['playerId'] ?? null;
                    if (!$playerId) {
                        continue;
                    }

                    // Parse saves/shots strings for goalies only
                    $evSaves = $evShotsAgainst = $ppSaves = $ppShotsAgainst = $pkSaves = $pkShotsAgainst = 0;
                    if ($posGroup === 'goalies') {
                        [$evSaves, $evShotsAgainst] = $this->parseSaveShots($playerData['evenStrengthShotsAgainst'] ?? '0/0');
                        [$ppSaves, $ppShotsAgainst] = $this->parseSaveShots($playerData['powerPlayShotsAgainst'] ?? '0/0');
                        [$pkSaves, $pkShotsAgainst] = $this->parseSaveShots($playerData['shorthandedShotsAgainst'] ?? '0/0');
                    }

                    // Calculate toi_seconds (assumption: parseElapsedSeconds helper exists and accepts toi string)
                    $toiSeconds = null;
                    if (!empty($playerData['toi'])) {
                        [$min, $sec] = explode(':', $playerData['toi']);
                        $toiSeconds = ((int)$min * 60) + (int)$sec;
                    }

                    NhlBoxscore::updateOrCreate(
                        [
                            'nhl_game_id' => $nhlGameId,
                            'nhl_player_id' => $playerId,
                            'nhl_team_id' => $teamId,
                        ],
                        [
                            'sweater_number' => $playerData['sweaterNumber'] ?? 0,
                            'goals' => $playerData['goals'] ?? 0,
                            'assists' => $playerData['assists'] ?? 0,
                            'points' => $playerData['points'] ?? 0,
                            'plus_minus' => $playerData['plusMinus'] ?? 0,
                            'penalty_minutes' => $playerData['pim'] ?? 0,
                            'toi' => $playerData['toi'] ?? null,
                            'toi_seconds' => $toiSeconds,
                            'shifts' => $playerData['shifts'] ?? 0,
                            'sog' => $playerData['sog'] ?? 0,
                            'hits' => $playerData['hits'] ?? 0,
                            'blocks' => $playerData['blockedShots'] ?? 0,
                            'faceoffs_won' => $playerData['faceoffWins'] ?? $playerData['faceoffsWon'] ?? 0,
                            'faceoffs_lost' => $playerData['faceoffLosses'] ?? $playerData['faceoffsLost'] ?? 0,
                            // 'faceoff_win_percentage' => (isset($playerData['faceoffWinningPctg']) ? $playerData['faceoffWinningPctg'] / 100 : 0),
                            'faceoff_win_percentage' => $playerData['faceoffWinningPctg'] ??  0,
                            'power_play_goals' => $playerData['powerPlayGoals'] ?? 0,
                            'power_play_assists' => $playerData['powerPlayAssists'] ?? 0,
                            'short_handed_goals' => $playerData['shortHandedGoals'] ?? 0,
                            'short_handed_assists' => $playerData['shortHandedAssists'] ?? 0,
                            'giveaways' => $playerData['giveaways'] ?? 0,
                            'takeaways' => $playerData['takeaways'] ?? 0,
                            'goals_against' => $playerData['goalsAgainst'] ?? 0,
                            'saves' => $playerData['saves'] ?? 0,
                            'shots_against' => $playerData['shotsAgainst'] ?? 0,
                            'ev_saves' => $evSaves,
                            'ev_shots_against' => $evShotsAgainst,
                            'ev_goals_against' => $playerData['evenStrengthGoalsAgainst'] ?? 0,
                            'pp_saves' => $ppSaves,
                            'pp_shots_against' => $ppShotsAgainst,
                            'pp_goals_against' => $playerData['powerPlayGoalsAgainst'] ?? 0,
                            'pk_saves' => $pkSaves,
                            'pk_shots_against' => $pkShotsAgainst,
                            'pk_goals_against' => $playerData['shorthandedGoalsAgainst'] ?? 0,
                            'position' => $playerData['position'] ?? null,
                            'player_name' => $playerData['name']['default'] ?? null,
                        ]
                    );
                }
            }

            $playerCount++;
        }

        app(NhlPublicGamePage::class)->refreshAfterCommit((int) $nhlGameId);

        return $playerCount;
    }

    /**
     * Correct only independently proven stale goalie SA aliases during canonical import.
     * Retain provider counters in source evidence; saves, GA, decisions and TOI never change.
     *
     * @param array<string,mixed> $response
     * @return array<string,mixed>
     */
    private function reconcileGoalieShotTotals(int $gameId, array $response): array
    {
        if (($response['id'] ?? null) !== $gameId || ($response['gameType'] ?? null) !== 2
            || ! in_array($response['gameState'] ?? null, ['OFF', 'FINAL'], true)
            || data_get($response, 'periodDescriptor.periodType') === 'SO') {
            return $response;
        }
        $candidates = [];
        foreach (['homeTeam', 'awayTeam'] as $side) {
            $goalies = data_get($response, 'playerByGameStats.'.$side.'.goalies', []);
            $active = array_filter($goalies, fn ($g) => $this->toiToSeconds($g['toi'] ?? '00:00') > 0);
            if (count($active) !== 1) {
                continue;
            }
            $key = array_key_first($active);
            $g = $active[$key];
            if (! is_int($g['shotsAgainst'] ?? null) || ! is_int($g['saves'] ?? null)
                || ! is_int($g['goalsAgainst'] ?? null) || $g['saves'] < 0 || $g['goalsAgainst'] < 0
                || $g['shotsAgainst'] >= $g['saves'] + $g['goalsAgainst']) {
                continue;
            }
            foreach ($goalies as $otherKey => $other) {
                if ($otherKey !== $key && ((int) ($other['saves'] ?? 0) !== 0
                    || (int) ($other['goalsAgainst'] ?? 0) !== 0 || (int) ($other['shotsAgainst'] ?? 0) !== 0)) {
                    continue 2;
                }
            }
            if (($g['saveShotsAgainst'] ?? null) !== $g['saves'].'/'.$g['shotsAgainst']) {
                continue;
            }
            $opponent = $side === 'homeTeam' ? 'awayTeam' : 'homeTeam';
            if (data_get($response, $opponent.'.sog') !== $g['saves'] + $g['goalsAgainst']
                || data_get($response, $opponent.'.score') !== $g['goalsAgainst']) {
                continue;
            }
            $candidates[$side] = $key;
        }
        if ($candidates === []) {
            return $response;
        }
        $game = NhlGame::find($gameId);
        $state = DB::table('nhl_pbp_processing_states')->where('nhl_game_id', $gameId)->first();
        $snapshot = json_decode($state->pending_payload ?? '{}', true);
        if (! $game || (int) $game->game_type !== 2 || ! in_array($game->game_state, ['OFF', 'FINAL'], true)
            || $state === null || (int) $state->pending_version <= 0
            || (int) $state->pending_version !== (int) $state->processed_version
            || $state->removal_candidate !== null || $state->last_error !== null
            || ($snapshot['id'] ?? null) !== $gameId
            || ! in_array($snapshot['gameState'] ?? null, ['OFF', 'FINAL'], true)
            || data_get($snapshot, 'periodDescriptor.periodType') === 'SO') {
            return $response;
        }
        foreach (['homeTeam', 'awayTeam'] as $side) {
            if ((int) data_get($response, $side.'.id') !== (int) ($side === 'homeTeam' ? $game->home_team_id : $game->away_team_id)
                || data_get($response, $side.'.id') !== data_get($snapshot, $side.'.id')
                || data_get($response, $side.'.sog') !== data_get($snapshot, $side.'.sog')
                || data_get($response, $side.'.score') !== data_get($snapshot, $side.'.score')) {
                return $response;
            }
        }
        $plays = \App\Models\PlayByPlay::where('nhl_game_id', $gameId)->orderBy('sort_order')->get();
        $accepted = collect($snapshot['plays'] ?? []);
        $ids = $accepted->pluck('eventId')->map('strval');
        if ($ids->isEmpty() || $ids->duplicates()->isNotEmpty() || $ids->contains('')
            || $ids->sort()->values()->all() !== $plays->pluck('nhl_event_id')->map('strval')->sort()->values()->all()) {
            return $response;
        }
        $accepted = $accepted->keyBy('eventId');
        foreach ($plays as $play) {
            $event = $accepted->get($play->nhl_event_id);
            if (! is_array($event) || ($play->metadata['event'] ?? null) != $event
                || $play->type_desc_key !== ($event['typeDescKey'] ?? null)
                || (int) $play->period !== (int) data_get($event, 'periodDescriptor.number')
                || $play->period_type !== data_get($event, 'periodDescriptor.periodType')
                || $play->time_in_period !== ($event['timeInPeriod'] ?? null)) {
                return $response;
            }
            foreach (['event_owner_team_id' => 'eventOwnerTeamId', 'shooting_player_id' => 'shootingPlayerId',
                'scoring_player_id' => 'scoringPlayerId', 'goalie_in_net_player_id' => 'goalieInNetId'] as $stored => $raw) {
                if ((int) $play->{$stored} !== (int) data_get($event, 'details.'.$raw, 0)) {
                    return $response;
                }
            }
        }
        $end = $plays->where('type_desc_key', 'game-end')->values();
        if ($end->count() !== 1 || (int) $end[0]->seconds_in_game < 3600
            || (int) $plays->max('seconds_in_game') !== (int) $end[0]->seconds_in_game) {
            return $response;
        }
        $duration = (int) $end[0]->seconds_in_game;
        $normalizer = app(NhlPbpEventNormalizer::class);
        $timeline = new NhlPenaltyTimeline($plays, (int) $game->home_team_id, (int) $game->away_team_id);
        $proofs = [];
        foreach ($candidates as $side => $key) {
            $g = $response['playerByGameStats'][$side]['goalies'][$key];
            $goalieId = (int) ($g['playerId'] ?? 0);
            $team = (int) $response[$side]['id'];
            $opponent = (int) $response[$side === 'homeTeam' ? 'awayTeam' : 'homeTeam']['id'];
            if ($goalieId <= 0 || $this->toiToSeconds($g['toi'] ?? '00:00') !== $duration) {
                continue;
            }
            $raw = DB::table('nhl_shifts')->where('nhl_game_id', $gameId)->where('nhl_player_id', $goalieId)
                ->orderBy('shift_start_seconds')->get();
            $cursor = 0;
            foreach ($raw as $r) {
                if ((int) $r->shift_start_seconds !== $cursor || (int) $r->shift_end_seconds <= $cursor
                    || (int) $r->shift_duration_seconds !== (int) $r->shift_end_seconds - $cursor
                    || $r->team_abbrev !== $response[$side]['abbrev']) {
                    continue 2;
                }
                $cursor = (int) $r->shift_end_seconds;
            }
            if ($cursor !== $duration) {
                continue;
            }
            $counts = ['EV' => [0, 0], 'PP' => [0, 0], 'PK' => [0, 0]];
            foreach ($plays as $play) {
                if (! $normalizer->isShotOnGoal($play) || (int) $play->event_owner_team_id !== $opponent) {
                    continue;
                }
                $stateAtShot = $timeline->forEvent((int) $play->id);
                $strength = $stateAtShot['teams'][$opponent] ?? null;
                if ($normalizer->isPenaltyShotAttempt($play) || (int) $play->goalie_in_net_player_id !== $goalieId
                    || ($stateAtShot['quality'] ?? null) !== 'pass' || ! isset($counts[$strength ?? ''])) {
                    continue 2;
                }
                $counts[$strength][0]++;
                $counts[$strength][1] += $play->type_desc_key === 'goal' ? 1 : 0;
            }
            $shots = array_sum(array_column($counts, 0));
            $goals = array_sum(array_column($counts, 1));
            if ($shots !== $g['saves'] + $g['goalsAgainst'] || $goals !== $g['goalsAgainst']) {
                continue;
            }
            $normalized = $g;
            foreach (['EV' => 'evenStrength', 'PP' => 'powerPlay', 'PK' => 'shorthanded'] as $strength => $prefix) {
                $pair = $g[$prefix.'ShotsAgainst'] ?? null;
                if (! is_string($pair) || ! preg_match('/^(\d+)\/(\d+)$/', $pair, $match)
                    || ! is_int($g[$prefix.'GoalsAgainst'] ?? null)
                    || $g[$prefix.'GoalsAgainst'] !== $counts[$strength][1]
                    || (int) $match[1] !== $counts[$strength][0] - $counts[$strength][1]
                    || (int) $match[2] > $counts[$strength][0]) {
                    continue 2;
                }
                $normalized[$prefix.'ShotsAgainst'] = $match[1].'/'.$counts[$strength][0];
            }
            $normalized['shotsAgainst'] = $shots;
            $normalized['saveShotsAgainst'] = $g['saves'].'/'.$shots;
            $normalized['savePctg'] = $shots > 0 ? $g['saves'] / $shots : 0.0;
            $response['playerByGameStats'][$side]['goalies'][$key] = $normalized;
            $fields = ['shotsAgainst', 'saves', 'goalsAgainst', 'saveShotsAgainst', 'savePctg', 'toi',
                'evenStrengthShotsAgainst', 'powerPlayShotsAgainst', 'shorthandedShotsAgainst'];
            $proofs[] = ['nhl_player_id' => $goalieId, 'provider' => array_intersect_key($g, array_flip($fields)),
                'normalized' => array_intersect_key($normalized, array_flip($fields))];
        }
        if ($proofs !== []) {
            DB::transaction(function () use ($gameId, $state, $proofs): void {
                $source = \App\Models\NhlGameSourceStatus::firstOrNew(['nhl_game_id' => $gameId, 'source' => 'boxscore']);
                $details = $source->details ?? [];
                $details['goalie_shot_totals'] = ['version' => 'accepted_solo_goalie_sa_v1',
                    'processed_version' => (int) $state->processed_version, 'fingerprint' => $state->fingerprint,
                    'goalies' => $proofs];
                $source->details = $details;
                if (! $source->exists) {
                    $source->url = $this->getApiUrl('nhl', 'boxscore', ['gameId' => $gameId]);
                    $source->status = 'available';
                    $source->checked_at = now();
                }
                $source->save();
            });
        }

        return $response;
    }

    /** Supplement Boxscores with actual team goals/opportunities; unavailable fetches retain prior totals. */
    private function persistTeamPowerPlay(int $gameId): void
    {
        $game = NhlGame::query()->find($gameId);
        if ($game === null) {
            return;
        }
        $payload = app(NhlRightRailService::class)->payload($gameId);
        if ($payload === null) {
            return;
        }
        $this->persistTeamPowerPlayPayload($game, $payload);
    }

    /**
     * Fill completed-game PP inputs before Teams cache publication without rerunning game imports.
     * Stored values are reused, including games completed by another builder while waiting for the lock.
     */
    public function refreshMissingTeamPowerPlayTotals(string $season): void
    {
        Cache::lock('nhl:stats:team-pp:'.$season, 240)->block(180, function () use ($season): void {
            $games = NhlGame::query()->where('season_id', $season)->whereIn('game_type', [1, 2, 3])
                ->whereIn('game_state', ['OFF', 'FINAL'])->whereNotNull('home_team_score')->whereNotNull('away_team_score')
                ->where(function ($query): void {
                    $query->whereNull('home_pp_goals')->orWhereNull('home_pp_opportunities')
                        ->orWhereNull('away_pp_goals')->orWhereNull('away_pp_opportunities');
                })->orderBy('nhl_game_id')->get(['nhl_game_id'])->keyBy('nhl_game_id');
            if ($games->isEmpty()) {
                return;
            }
            foreach (app(NhlRightRailService::class)->payloads($games->keys()->map(static fn ($id): int => (int) $id)->all()) as $gameId => $payload) {
                if (is_array($payload) && $games->has($gameId)) {
                    $this->persistTeamPowerPlayPayload($games->get($gameId), $payload, true);
                }
            }
        });
    }

    /** Persist one provider pair, optionally filling NULL fields atomically without replacing stored totals. */
    private function persistTeamPowerPlayPayload(NhlGame $game, array $payload, bool $missingOnly = false): void
    {
        $powerPlay = collect(is_array($payload['teamGameStats'] ?? null) ? $payload['teamGameStats'] : [])
            ->firstWhere('category', 'powerPlay');
        $values = [];
        foreach (['home', 'away'] as $side) {
            $raw = $powerPlay[$side.'Value'] ?? null;
            $matched = is_string($raw) && preg_match('/^\s*(\d+)\s*\/\s*(\d+)\s*$/', $raw, $parts) === 1;
            $values[$side.'_pp_goals'] = $matched ? (int) $parts[1] : null;
            $values[$side.'_pp_opportunities'] = $matched ? (int) $parts[2] : null;
        }
        if ($missingOnly) {
            $updates = [];
            foreach ($values as $field => $value) {
                if ($value !== null) {
                    $updates[$field] = DB::raw('COALESCE('.$field.', '.(int) $value.')');
                }
            }
            if ($updates !== []) {
                NhlGame::query()->whereKey($game->getKey())->update($updates);
            }
            return;
        }
        $game->fill($values)->save();
    }

    /**
     * Refresh only official goalie decisions from the NHL boxscore feed.
     *
     * @param int|string $nhlGameId
     * @return int Number of game-summary goalie rows updated.
     */
    public function refreshGoalieDecisions(int|string $nhlGameId): int
    {
        $response = $this->getAPIData('nhl', 'boxscore', ['gameId' => $nhlGameId]);

        if (empty($response['playerByGameStats'])) {
            return 0;
        }

        $updated = 0;
        $stats = $response['playerByGameStats'];

        foreach (['awayTeam', 'homeTeam'] as $teamSide) {
            if (empty($stats[$teamSide]['goalies'])) {
                continue;
            }

            $teamId = (int) ($response[$teamSide]['id'] ?? 0);
            $updated += $this->refreshGoalieDecisionsForTeam(
                $nhlGameId,
                $teamId,
                $stats[$teamSide]['goalies'],
                $response
            );
        }

        return $updated;
    }



    private function processShutout(int|string $gameId, array $goalies): void
    {
        if (empty($goalies)) {
            return;
        }

        $hasStarterFlag = array_reduce($goalies, static function ($carry, $g) {
            return $carry || array_key_exists('starter', $g);
        }, false);

        // If no starter flag present: detect a solo goalie with TOI > 0 and GA = 0
        $soloGoalieId = null;
        if (!$hasStarterFlag) {
            $activeWithToi = array_values(array_filter($goalies, function ($g) {
                $toi = $g['toi'] ?? '00:00';
                return $this->toiToSeconds($toi) > 0;
            }));

            if (count($activeWithToi) === 1 && (int)($activeWithToi[0]['goalsAgainst'] ?? 0) === 0) {
                $soloGoalieId = $activeWithToi[0]['playerId'] ?? null;
            }
        }

        foreach ($goalies as $g) {
            $so = 0;
            $gkId = $g['playerId'] ?? null;

            if ($gkId === null) {
                continue;
            }

            $ga = (int)($g['goalsAgainst'] ?? 0);
            $isStarterTrue = (bool)($g['starter'] ?? false);

            if ($hasStarterFlag) {
                if ($ga === 0 && $isStarterTrue && $this->isShutout($goalies)) {
                    $so = 1;
                }
            } else {
                // No starter flag: only award SO if this is the lone goalie with TOI > 0 and GA = 0
                if ($soloGoalieId !== null && $gkId === $soloGoalieId && $this->isShutout($goalies)) {
                    $so = 1;
                }
            }

            NhlGameSummary::where('nhl_game_id', (int)$gameId)
                ->where('nhl_player_id', $gkId)
                ->where(fn ($query) => $query->whereNull('so')->orWhere('so', '<>', $so))
                ->update(['so' => $so]);
        }
    }

    /**
     * Persist native fantasy goalie fields that can be derived from official boxscore context.
     *
     * @param array<int,array<string,mixed>> $goalies
     * @param array<string,mixed> $response
     */
    private function processGoalieFantasyStats(int|string $gameId, int $teamId, array $goalies, array $response): void
    {
        if ($teamId === 0 || $goalies === []) {
            return;
        }

        $activeGoalies = collect($goalies)
            ->filter(fn (array $goalie): bool => !empty($goalie['playerId']) && $this->toiToSeconds($goalie['toi'] ?? '00:00') > 0)
            ->values();

        if ($activeGoalies->isEmpty()) {
            return;
        }

        $hasStarterFlag = $activeGoalies->contains(fn (array $goalie): bool => array_key_exists('starter', $goalie));
        $primaryGoalieId = $activeGoalies
            ->sortByDesc(fn (array $goalie): int => $this->toiToSeconds($goalie['toi'] ?? '00:00'))
            ->first()['playerId'] ?? null;

        foreach ($activeGoalies as $goalie) {
            $goalieId = $goalie['playerId'] ?? null;

            if ($goalieId === null) {
                continue;
            }

            if (! $this->ensureGoaliePlayerExistsForBoxscore((int) $gameId, (int) $goalieId)) {
                continue;
            }

            $toi = $this->toiToSeconds($goalie['toi'] ?? '00:00');
            $shotsAgainst = (int) ($goalie['shotsAgainst'] ?? 0);
            $saves = (int) ($goalie['saves'] ?? 0);
            $goalsAgainst = (int) ($goalie['goalsAgainst'] ?? 0);
            [$evSaves, $evShotsAgainst] = $this->parseSaveShots($goalie['evenStrengthShotsAgainst'] ?? '0/0');
            [$ppSaves, $ppShotsAgainst] = $this->parseSaveShots($goalie['powerPlayShotsAgainst'] ?? '0/0');
            [$pkSaves, $pkShotsAgainst] = $this->parseSaveShots($goalie['shorthandedShotsAgainst'] ?? '0/0');
            $evGoalsAgainst = (int) ($goalie['evenStrengthGoalsAgainst'] ?? 0);
            $ppGoalsAgainst = (int) ($goalie['powerPlayGoalsAgainst'] ?? 0);
            $pkGoalsAgainst = (int) ($goalie['shorthandedGoalsAgainst'] ?? 0);
            $savePercentage = $shotsAgainst > 0 ? round($saves / $shotsAgainst, 3) : 0.0;
            $goalsAgainstAverage = $toi > 0 ? round(($goalsAgainst * 3600) / $toi, 3) : 0.0;
            $started = $hasStarterFlag
                ? (bool) ($goalie['starter'] ?? false)
                : (string) $goalieId === (string) $primaryGoalieId;

            $decision = $this->officialGoalieDecision($goalie)
                ?? ((string) $goalieId === (string) $primaryGoalieId
                    ? $this->goalieDecision($teamId, $response)
                    : 'ND');

            NhlGameSummary::updateOrCreate(
                [
                    'nhl_game_id' => (int) $gameId,
                    'nhl_player_id' => $goalieId,
                ],
                [
                    'nhl_team_id' => $teamId,
                    'goalie_started' => $started,
                    'goalie_decision' => $decision,
                    'quality_start' => $this->isQualityStart($started, $shotsAgainst, $savePercentage),
                    'really_bad_start' => $started && $savePercentage < 0.850,
                    'sv_pct' => $savePercentage,
                    'gaa' => $goalsAgainstAverage,
                    'toi' => $toi,
                    'sa' => $shotsAgainst,
                    'sv' => $saves,
                    'ga' => $goalsAgainst,
                    'evsa' => $evShotsAgainst,
                    'evsv' => $evSaves,
                    'evga' => $evGoalsAgainst,
                    'ppsa' => $ppShotsAgainst,
                    'ppsv' => $ppSaves,
                    'ppga' => $ppGoalsAgainst,
                    'pksa' => $pkShotsAgainst,
                    'pksv' => $pkSaves,
                    'pkga' => $pkGoalsAgainst,
                ]
            );
        }
    }

    /**
     * Ensure goalie summary rows only reference player records that can be resolved.
     */
    private function ensureGoaliePlayerExistsForBoxscore(int $nhlGameId, int $playerId): bool
    {
        if (ImportNHLPlayer::playerExists((string) $playerId)) {
            return true;
        }

        try {
            app(ImportNHLPlayer::class)->import((string) $playerId);
        } catch (RequestException $exception) {
            if ($exception->response?->status() !== 404) {
                throw $exception;
            }

            Log::info('Skipping NHL boxscore goalie summary row for player with unavailable landing payload.', [
                'nhl_game_id' => $nhlGameId,
                'nhl_player_id' => $playerId,
                'status' => 404,
            ]);

            return ImportNHLPlayer::playerExists((string) $playerId);
        }

        return ImportNHLPlayer::playerExists((string) $playerId);
    }

    private function isQualityStart(bool $started, int $shotsAgainst, float $savePercentage): bool
    {
        if (! $started || $shotsAgainst < 1) {
            return false;
        }

        return $savePercentage >= 0.917 || ($shotsAgainst <= 20 && $savePercentage >= 0.885);
    }

    /**
     * @param int|string $gameId
     * @param array<int,array<string,mixed>> $goalies
     * @param array<string,mixed> $response
     */
    private function refreshGoalieDecisionsForTeam(
        int|string $gameId,
        int $teamId,
        array $goalies,
        array $response
    ): int {
        if ($teamId === 0 || $goalies === []) {
            return 0;
        }

        $activeGoalies = collect($goalies)
            ->filter(fn (array $goalie): bool => !empty($goalie['playerId']) && $this->toiToSeconds($goalie['toi'] ?? '00:00') > 0)
            ->values();

        if ($activeGoalies->isEmpty()) {
            return 0;
        }

        $hasStarterFlag = $activeGoalies->contains(fn (array $goalie): bool => array_key_exists('starter', $goalie));
        $primaryGoalieId = $activeGoalies
            ->sortByDesc(fn (array $goalie): int => $this->toiToSeconds($goalie['toi'] ?? '00:00'))
            ->first()['playerId'] ?? null;
        $updated = 0;

        foreach ($activeGoalies as $goalie) {
            $goalieId = $goalie['playerId'] ?? null;

            if ($goalieId === null) {
                continue;
            }

            $started = $hasStarterFlag
                ? (bool) ($goalie['starter'] ?? false)
                : (string) $goalieId === (string) $primaryGoalieId;
            $decision = $this->officialGoalieDecision($goalie)
                ?? ((string) $goalieId === (string) $primaryGoalieId
                    ? $this->goalieDecision($teamId, $response)
                    : 'ND');

            $summary = NhlGameSummary::query()
                ->where('nhl_game_id', (int) $gameId)
                ->where('nhl_player_id', (string) $goalieId)->first();
            if ($summary !== null) {
                $summary->fill([
                    'nhl_team_id' => $teamId,
                    'goalie_started' => $started,
                    'goalie_decision' => $decision,
                ]);
                if ($summary->isDirty()) {
                    $summary->save();
                    $updated++;
                }
            }
        }

        return $updated;
    }

    /**
     * @param array<string,mixed> $goalie
     */
    private function officialGoalieDecision(array $goalie): ?string
    {
        $decision = strtoupper(trim((string) ($goalie['decision'] ?? '')));

        return in_array($decision, ['W', 'L', 'OTW', 'OTL', 'SOW', 'SOL', 'ND'], true)
            ? $decision
            : null;
    }

    /**
     * Return a native goalie fantasy decision for the primary goalie on the given team.
     *
     * @param array<string,mixed> $response
     */
    private function goalieDecision(int $teamId, array $response): string
    {
        $homeTeamId = (int) ($response['homeTeam']['id'] ?? 0);
        $awayTeamId = (int) ($response['awayTeam']['id'] ?? 0);
        $homeScore = (int) ($response['homeTeam']['score'] ?? 0);
        $awayScore = (int) ($response['awayTeam']['score'] ?? 0);

        if ($homeTeamId === 0 || $awayTeamId === 0 || $homeScore === $awayScore) {
            return 'ND';
        }

        $winningTeamId = $homeScore > $awayScore ? $homeTeamId : $awayTeamId;

        $finalPeriodType = $this->finalPeriodType($response);

        if ($teamId === $winningTeamId) {
            return match ($finalPeriodType) {
                'OT' => 'OTW',
                'SO' => 'SOW',
                default => 'W',
            };
        }

        return match ($finalPeriodType) {
            'OT' => 'OTL',
            'SO' => 'SOL',
            default => 'L',
        };
    }

    /**
     * @param array<string,mixed> $response
     */
    private function finalPeriodType(array $response): string
    {
        $periodType = strtoupper((string) ($response['periodDescriptor']['periodType'] ?? ''));
        $outcome = is_array($response['gameOutcome'] ?? null) ? $response['gameOutcome'] : [];
        $outcomePeriodType = strtoupper((string) ($outcome['lastPeriodType'] ?? $outcome['periodType'] ?? ''));

        if (in_array($outcomePeriodType, ['OT', 'SO'], true)) {
            return $outcomePeriodType;
        }

        if (in_array($periodType, ['OT', 'SO'], true)) {
            return $periodType;
        }

        return 'REG';
    }

    private function isShutout(array $goalies): bool
    {
        // Team-level check:
        // 1) No goalie who actually played (TOI > 0) allowed any goals.
        // 2) If no 'starter' flags exist, ensure only ONE goalie has TOI > 0 (no split shutout credit).

        $hasStarterFlag = array_reduce($goalies, static function ($carry, $g) {
            return $carry || array_key_exists('starter', $g);
        }, false);

        $activeGoalies = 0;

        foreach ($goalies as $g) {
            $toi = $g['toi'] ?? '00:00';
            $played = $this->toiToSeconds($toi) > 0;
            $ga = (int)($g['goalsAgainst'] ?? 0);

            if ($played) {
                $activeGoalies++;
                if ($ga > 0) {
                    return false;
                }
            }

            if ($hasStarterFlag) {
                // If starter exists and he allowed a goal, no shutout.
                if ((bool)($g['starter'] ?? false) && $ga > 0) {
                    return false;
                }
                // If a non-starter logged TOI, that's fine as long as GA == 0 (e.g., relief with no goals).
            }
        }

        if (!$hasStarterFlag) {
            // Without starter flags, require exactly one goalie to have TOI > 0 (no split shutout credit).
            if ($activeGoalies !== 1) {
                return false;
            }
        }

        return true;
    }

    private function toiToSeconds(?string $toi): int
    {
        if (empty($toi) || strpos($toi, ':') === false) {
            return 0;
        }

        [$m, $s] = array_map('intval', explode(':', $toi, 2));
        return ($m * 60) + $s;
    }




    /**
     * Parse "saves/shots" string format to int array.
     *
     * @param string $stat
     * @return array<int,int>
     */
    private function parseSaveShots(string $stat): array
    {
        $parts = explode('/', $stat);
        return [
            isset($parts[0]) ? (int)$parts[0] : 0,
            isset($parts[1]) ? (int)$parts[1] : 0,
        ];
    }
}
