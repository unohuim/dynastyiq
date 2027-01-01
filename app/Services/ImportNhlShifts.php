<?php

namespace App\Services;

use App\Models\NhlShift;
use App\Traits\HasAPITrait;
use App\Models\NhlGameSummary;
use App\Models\Player;
use App\Classes\ImportNHLPlayer;
use App\Models\NhlGame;
use App\Models\NhlGameSourceStatus;
use App\Models\NhlBoxscore;
use App\Models\PlayByPlay;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

class ImportNhlShifts
{
    use HasAPITrait;

    private const SHIFT_TYPE_CODE = 517;
    private const SHORT_ARTIFACT_BASE_SECONDS = 30;
    private const SHORT_ARTIFACT_MAX_SECONDS = 45;

    /**
     * Import raw shift data from NHL API and store into nhl_shifts table,
     * including calculated fields for shift start/end seconds and duration seconds.
     *
     * @param string $nhlGameId
     * @return int
     */
    public function import(string $nhlGameId): int
    {
        return $this->importShifts($nhlGameId, false);
    }

    /** Keep existing verified intervals intact if the late provider response is unavailable. */
    public function refreshCompletedGame(int $gameId): bool
    {
        $changed = false;
        if ($this->importShifts((string) $gameId, true, $changed) < 1) {
            throw new \RuntimeException('No usable final shifts were returned.');
        }

        return $changed;
    }

    /** A late comparison requires the primary feed and reuses every ordinary normalization. */
    private function importShifts(string $nhlGameId, bool $followUp, bool &$changed = false): int
    {
        $nhlGame = NhlGame::find($nhlGameId);

        if (!$nhlGame) {
            throw new \RuntimeException(sprintf(
                'Unable to import NHL shifts because game %s is not stored.',
                (string) $nhlGameId
            ));
        }

        $url = "https://api.nhle.com/stats/rest/en/shiftcharts?cayenneExp=gameId={$nhlGameId}";
        try {
            $response = $this->getAPIDataFullUrl($url);
        } catch (ConnectionException|RequestException $exception) {
            if ($followUp) {
                throw $exception;
            }
            $status = $exception instanceof RequestException ? $exception->response->status() : null;
            if ($status !== null && $status !== 429 && $status < 500) {
                throw $exception;
            }
            NhlGameSourceStatus::query()->updateOrCreate([
                'nhl_game_id' => (int) $nhlGameId, 'source' => NhlGameSourceStatus::SOURCE_SHIFTS,
            ], [
                'status' => NhlGameSourceStatus::STATUS_UNAVAILABLE, 'reason' => 'request_failed', 'url' => $url,
                'details' => ['message' => $exception->getMessage(), 'http_status' => $status], 'checked_at' => now(),
            ]);
            $count = app(ImportNhlHtmlToiShifts::class)->import((int) $nhlGameId);
            if ($count > 0) {
                return $count;
            }

            // Keep an exhausted provider failure visible when the fallback has no usable shifts.
            throw $exception;
        }

        if ($followUp && (empty($response['data']) || ($response['total'] ?? count($response['data'])) != count($response['data'])
            || collect($response['data'])->contains(fn ($row) => (int) ($row['gameId'] ?? 0) !== (int) $nhlGameId))) {
            throw new \RuntimeException('Incomplete or mismatched final shift chart.');
        }

        NhlGameSourceStatus::query()->updateOrCreate([
            'nhl_game_id' => (int) $nhlGameId, 'source' => NhlGameSourceStatus::SOURCE_SHIFTS,
        ], [
            'status' => empty($response['data']) ? NhlGameSourceStatus::STATUS_EMPTY : NhlGameSourceStatus::STATUS_AVAILABLE,
            'reason' => empty($response['data']) ? 'empty_shiftcharts' : null, 'url' => $url,
            'details' => ['data_count' => count($response['data'] ?? []), 'total' => $response['total'] ?? null], 'checked_at' => now(),
        ]);

        if (empty($response['data'])) {
            return app(ImportNhlHtmlToiShifts::class)->import((int) $nhlGameId);
        }

        $shiftsData = $response['data'];

        $shiftsCount = 0;
        $resolvedShifts = [];
        $candidateShifts = [];

        if (! $followUp) {
            NhlShift::where('nhl_game_id', $nhlGameId)->delete();
        }

        foreach ($shiftsData as $shift) {
            if (!$this->isShiftRow($shift) || !$this->isGameTeamShiftRow($shift, $nhlGame)) {
                continue;
            }

            // Calculate elapsed seconds from period and string times
            $shiftStartSeconds = parseElapsedSeconds($shift['startTime'] ?? null, $shift['period'] ?? 1);
            $shiftEndSeconds = parseElapsedSeconds($shift['endTime'] ?? null, $shift['period'] ?? 1);
            $durationSeconds = parseElapsedSeconds($shift['duration'] ?? null);

            if ($shiftStartSeconds === null || $shiftEndSeconds === null || $shiftEndSeconds <= $shiftStartSeconds) {
                continue;
            }

            $playerId = $shift['playerId'];
            $shiftKey = $this->shiftIntervalKey($shift, $shiftStartSeconds);
            $candidateShift = [
                'player_id' => $playerId,
                'shift_number' => (int) $shift['shiftNumber'],
                'shift_start_seconds' => $shiftStartSeconds,
                'shift_end_seconds' => $shiftEndSeconds,
                'shift_duration_seconds' => $durationSeconds ?? 0,
                'shift' => $shift,
            ];

            $candidateShifts[] = $candidateShift;

            if (
                isset($resolvedShifts[$shiftKey])
                && $resolvedShifts[$shiftKey]['shift_number'] <= (int) $shift['shiftNumber']
            ) {
                continue;
            }

            $resolvedShifts[$shiftKey] = $candidateShift;
        }

        $boxscoreTargets = $this->boxscoreShiftTargets($nhlGameId);
        $allowedPlayerIds = $this->boxscoreOrPbpPlayerIds($nhlGameId);

        if ($allowedPlayerIds !== null) {
            $resolvedShifts = $this->filterShiftchartOnlyPlayers($resolvedShifts, $allowedPlayerIds);
            $candidateShifts = $this->filterShiftchartOnlyPlayers($candidateShifts, $allowedPlayerIds);
        }

        $containedFilteredShifts = $this->removeContainedShiftIntervals($resolvedShifts);
        $normalizedShifts = $this->reconcileWithBoxscoreTargets(
            $this->removeReusedShortShiftNumbers($containedFilteredShifts, $boxscoreTargets),
            $candidateShifts,
            $boxscoreTargets
        );
        $normalizedShifts = $this->reconcileWithToiReports($normalizedShifts, $candidateShifts, $boxscoreTargets, $nhlGame);
        $normalizedShifts = $this->removeIndependentlyUnusedGoalies($normalizedShifts, $nhlGame);
        $normalizedShifts = $this->trimOvertimeShiftsAfterGameEnd($normalizedShifts, $nhlGame);
        $normalizedShifts = $this->removeGoalieEmptyNetArtifacts($normalizedShifts, $nhlGame);
        $normalizedShifts = $this->removeImpossibleOverCapSkaterArtifacts($normalizedShifts, $nhlGame, $boxscoreTargets);
        $duplicateToiCredits = $this->duplicateToiCreditsForTargets(
            $normalizedShifts,
            $candidateShifts,
            $boxscoreTargets
        );

        if ($followUp) {
            $saved = NhlShift::where('nhl_game_id', $nhlGameId)->get();
            $interval = static fn ($player, $period, $number, $start, $end, $duration, $team): string =>
                implode('|', [$player, $period, $number, $start, $end, $duration, $team]);
            $prior = $saved->map(fn ($row) => $interval($row->nhl_player_id, $row->period, $row->shift_number,
                $row->shift_start_seconds, $row->shift_end_seconds, $row->shift_duration_seconds, $row->team_abbrev));
            $incoming = collect($normalizedShifts)->map(fn ($row) => $interval($row['player_id'], $row['shift']['period'] ?? 1,
                $row['shift_number'], $row['shift_start_seconds'], $row['shift_end_seconds'], $row['shift_duration_seconds'],
                $row['shift']['teamAbbrev'] ?? null));
            if ($prior->sort()->values()->all() === $incoming->sort()->values()->all()) {
                $this->reconcileUnusedGoalieAppearances($nhlGame, $shiftsData);

                return $prior->count();
            }
            if ($incoming->isEmpty() || collect($normalizedShifts)->pluck('shift.teamAbbrev')->unique()->count() < 2) {
                throw new \RuntimeException('Final shift evidence does not cover both teams.');
            }
            $changed = true;
            NhlShift::where('nhl_game_id', $nhlGameId)->delete();
        }

        foreach ($normalizedShifts as $resolvedShift) {
            $shift = $resolvedShift['shift'];

            NhlShift::updateOrCreate(
                [
                    'nhl_game_id' => $nhlGameId,
                    'nhl_player_id' => $resolvedShift['player_id'],
                    'shift_start_seconds' => $resolvedShift['shift_start_seconds'],
                    'event_number' => $shift['eventNumber'] ?? null,
                    'type_code' => $shift['typeCode'] ?? null,
                ],
                [
                    'start_time' => $shift['startTime'] ?? null,
                    'end_time' => $shift['endTime'] ?? null,
                    'duration' => $shift['duration'] ?? null,
                    'period' => $shift['period'] ?? 1,
                    'shift_end_seconds' => $resolvedShift['shift_end_seconds'],
                    'shift_duration_seconds' => $resolvedShift['shift_duration_seconds'],
                    'shift_number' => $shift['shiftNumber'] ?? 0,
                    'pos_type' => null, // to be updated later from player data
                    'position' => null, // to be updated later from player data
                    'team_abbrev' => $shift['teamAbbrev'] ?? null,
                    'team_name' => $shift['teamName'] ?? null,
                    'first_name' => $shift['firstName'] ?? null,
                    'last_name' => $shift['lastName'] ?? null,
                    'detail_code' => $shift['detailCode'] ?? null,
                    'event_description' => $shift['eventDescription'] ?? null,
                    'event_details' => $shift['eventDetails'] ?? null,
                    'event_number' => $shift['eventNumber'] ?? null,
                    'type_code' => $shift['typeCode'] ?? null,
                    'hex_value' => $shift['hexValue'] ?? null,
                    'unit_id' => null, // to be assigned later
                ]
            );

            $shiftsCount++;
        }

        // Sum TOI by player for this game
        $toiSums = NhlShift::where('nhl_game_id', $nhlGameId)
            ->where('type_code', self::SHIFT_TYPE_CODE)
            ->where('shift_number', '>', 0)
            ->whereColumn('shift_end_seconds', '>', 'shift_start_seconds')
            ->selectRaw('nhl_player_id, team_abbrev, SUM(shift_duration_seconds) as total_toi, COUNT(*) as shifts')
            ->groupBy('nhl_player_id', 'team_abbrev')
            ->get();
        $summaryTotals = $this->summaryTotalsForTargets($toiSums, $duplicateToiCredits, $boxscoreTargets);

        foreach ($toiSums as $toi) {
            $player = Player::where('nhl_id', $toi->nhl_player_id)->first();
            $summaryTotal = $summaryTotals[(int) $toi->nhl_player_id] ?? [
                'toi' => (int) $toi->total_toi,
                'shifts' => (int) $toi->shifts,
            ];

            if (!isset($player)) {
                $playerImport = new ImportNHLPlayer;
                $playerImport->import($toi->nhl_player_id);
                $player = Player::where('nhl_id', $toi->nhl_player_id)->first();
            }

            $teamId = $nhlGame->getTeamIdByAbbrev($toi->team_abbrev);

            if ($teamId === null) {
                throw new \RuntimeException(sprintf(
                    'Unable to resolve NHL team id for game %s shift player %s with team abbrev %s.',
                    (string) $nhlGameId,
                    (string) $toi->nhl_player_id,
                    (string) $toi->team_abbrev
                ));
            }

            NhlGameSummary::updateOrCreate(
                [
                    'nhl_game_id' => $nhlGameId,
                    'nhl_player_id' => $toi->nhl_player_id,
                ],
                [
                    'toi' => (int) $summaryTotal['toi'],
                    'shifts' => (int) $summaryTotal['shifts'],
                    'nhl_team_id' => $teamId,
                ]
            );
        }

        $this->reconcileUnusedGoalieAppearances($nhlGame, $shiftsData);

        return $shiftsCount;
    }

    /**
     * Bind a report reconciliation to the exact saved game sources, never to a player globally.
     * Source refreshes and corrections invalidate the evidence without inventing shift intervals.
     */
    public static function unusedGoalieEvidenceFingerprint(int $gameId): string
    {
        $evidence = [];
        $columns = [
            'nhl_games' => ['nhl_game_id', 'game_state', 'season_id', 'home_team_id', 'away_team_id'],
            'nhl_boxscores' => ['nhl_player_id', 'nhl_team_id', 'position', 'sweater_number', 'toi_seconds', 'shifts', 'saves', 'shots_against', 'goals_against'],
            'nhl_shifts' => ['nhl_player_id', 'period', 'shift_number', 'shift_start_seconds', 'shift_end_seconds', 'shift_duration_seconds'],
            'play_by_plays' => ['nhl_event_id', 'period', 'period_type', 'type_desc_key', 'event_owner_team_id',
                'shooting_player_id', 'scoring_player_id', 'goalie_in_net_player_id', 'assist1_player_id', 'assist2_player_id',
                'blocking_player_id', 'hitting_player_id', 'hittee_player_id', 'fo_winning_player_id', 'fo_losing_player_id',
                'nhl_player_id', 'committed_by_player_id', 'drawn_by_player_id'],
            'nhl_pbp_processing_states' => ['pending_version', 'processed_version', 'pending_payload', 'last_error', 'removal_candidate'],
        ];
        foreach ($columns as $table => $fields) {
            $query = DB::table($table)->where('nhl_game_id', $gameId);
            if ($table === 'play_by_plays') {
                $query->whereNull('withdrawn_at');
            }
            $evidence[$table] = $query->get($fields)->map(fn (object $row): string => json_encode((array) $row, JSON_THROW_ON_ERROR))
                ->sort()->values()->all();
        }

        return hash('sha256', json_encode($evidence, JSON_THROW_ON_ERROR));
    }

    /**
     * Share only current, source-bound unused-goalie identities with downstream readiness checks.
     *
     * @return array<int,int>
     */
    public static function verifiedUnusedGoalieIds(int $gameId): array
    {
        $source = DB::table('nhl_game_source_statuses')->where('nhl_game_id', $gameId)
            ->where('source', NhlGameSourceStatus::SOURCE_SHIFTS)->first(['status', 'details']);
        $details = json_decode($source->details ?? '{}', true);
        $entries = is_array($details) ? ($details['unused_goalie_appearances'] ?? []) : [];
        if (($source->status ?? null) !== NhlGameSourceStatus::STATUS_AVAILABLE || ! is_array($entries) || $entries === []
            || ! is_string($details['unused_goalie_evidence'] ?? null)
            || ! hash_equals($details['unused_goalie_evidence'], self::unusedGoalieEvidenceFingerprint($gameId))) {
            return [];
        }

        return collect($entries)->filter(fn ($entry, $key): bool => is_array($entry)
            && ($entry['reason'] ?? null) === 'unused_goalie_one_second_boxscore'
            && (int) ($entry['nhl_player_id'] ?? 0) > 0 && (int) $key === (int) $entry['nhl_player_id'])
            ->pluck('nhl_player_id')->map(fn ($id): int => (int) $id)->values()->all();
    }

    /**
     * Record an official-report contradiction only for an otherwise unused one-second goalie.
     * Missing report evidence leaves the existing source failure intact; raw sources are retained.
     *
     * @param array<int,array<string,mixed>> $rawShifts
     */
    private function reconcileUnusedGoalieAppearances(NhlGame $game, array $rawShifts): void
    {
        if (! in_array($game->game_state, ['FINAL', 'OFF'], true)) {
            return;
        }
        $gameId = (int) $game->nhl_game_id;
        if (! NhlBoxscore::query()->where('nhl_game_id', $gameId)->where('position', 'G')->where('toi_seconds', 1)->exists()) {
            return;
        }
        $sourceEvidence = self::unusedGoalieEvidenceFingerprint($gameId);
        $boxes = NhlBoxscore::query()->where('nhl_game_id', $gameId)->get();
        $candidates = $boxes->filter(fn (NhlBoxscore $box): bool => strtoupper((string) $box->position) === 'G'
            && $box->toi_seconds === 1 && (int) $box->shifts === 0
            && $box->saves !== null && (int) $box->saves === 0
            && $box->shots_against !== null && (int) $box->shots_against === 0
            && $box->goals_against !== null && (int) $box->goals_against === 0
            && ! collect($rawShifts)->contains(fn (array $shift): bool => (int) ($shift['playerId'] ?? 0) === (int) $box->nhl_player_id));
        if ($candidates->isEmpty()) {
            return;
        }
        $state = DB::table('nhl_pbp_processing_states')->where('nhl_game_id', $gameId)->first();
        $snapshot = json_decode($state->pending_payload ?? '{}', true);
        $plays = DB::table('play_by_plays')->where('nhl_game_id', $gameId)->whereNull('withdrawn_at')->get();
        $providerIds = collect($snapshot['plays'] ?? [])->pluck('eventId')->map('strval')->sort()->values();
        if ($state === null || (int) $state->pending_version <= 0
            || (int) $state->pending_version !== (int) $state->processed_version
            || $state->last_error !== null || $state->removal_candidate !== null
            || (int) ($snapshot['id'] ?? 0) !== $gameId || $plays->isEmpty()
            || $providerIds->isEmpty() || $providerIds->duplicates()->isNotEmpty()
            || $providerIds->all() !== $plays->pluck('nhl_event_id')->map('strval')->sort()->values()->all()) {
            return;
        }
        $url = 'https://www.nhl.com/scores/htmlreports/'.$game->season_id.'/GS'.substr((string) $gameId, -6).'.HTM';
        try {
            $html = Http::timeout(20)->connectTimeout(5)->accept('text/html')->get($url)->throw()->body();
        } catch (ConnectionException|RequestException $exception) {
            return;
        }
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $html !== '' && $document->loadHTML($html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (! $loaded) {
            return;
        }
        $xpath = new \DOMXPath($document);
        $rows = [];
        foreach ($xpath->query('//tr') as $row) {
            $cells = [];
            foreach ($xpath->query('./td', $row) as $cell) {
                $cells[] = trim(preg_replace('/[\s\x{00a0}]+/u', ' ', $cell->textContent) ?? '');
            }
            if (count($cells) === 12 && $cells[1] === 'G') {
                $rows[] = $cells;
            }
        }
        $reconciliations = [];
        foreach ($candidates as $box) {
            $playerId = (int) $box->nhl_player_id;
            $player = Player::query()->where('nhl_id', $playerId)->first();
            if (! $player || ! $player->first_name || ! $player->last_name || (int) $box->sweater_number <= 0) {
                continue;
            }
            $name = mb_strtoupper($player->last_name.', '.$player->first_name);
            $matching = array_values(array_filter($rows, fn (array $row): bool => (int) $row[0] === (int) $box->sweater_number
                && mb_strtoupper($row[2]) === $name));
            $roles = ['shooting_player_id', 'scoring_player_id', 'goalie_in_net_player_id', 'assist1_player_id',
                'assist2_player_id', 'blocking_player_id', 'hitting_player_id', 'hittee_player_id',
                'fo_winning_player_id', 'fo_losing_player_id', 'nhl_player_id', 'committed_by_player_id', 'drawn_by_player_id'];
            $storedReference = $plays->contains(function (object $play) use ($roles, $playerId): bool {
                foreach ($roles as $role) {
                    if ((int) ($play->{$role} ?? 0) === $playerId) {
                        return true;
                    }
                }

                return false;
            });
            $rawReference = collect($snapshot['plays'] ?? [])->contains(function (array $play) use ($playerId): bool {
                foreach ($play['details'] ?? [] as $key => $value) {
                    if ((str_ends_with($key, 'PlayerId') || $key === 'goalieInNetId') && (int) $value === $playerId) {
                        return true;
                    }
                }

                return false;
            });
            if (count($matching) !== 1 || array_filter(array_slice($matching[0], 3), fn (string $cell): bool => $cell !== '') !== []
                || $storedReference || $rawReference
                || DB::table('nhl_shifts')->where('nhl_game_id', $gameId)->where('nhl_player_id', $playerId)->exists()) {
                continue;
            }
            // A blank row is evidence only beside a same-team goalie with matching official TOI.
            $teammates = $boxes->filter(fn (NhlBoxscore $other): bool => (int) $other->nhl_team_id === (int) $box->nhl_team_id
                && strtoupper((string) $other->position) === 'G' && $other->toi_seconds > 1);
            $corroborated = $teammates->contains(function (NhlBoxscore $other) use ($rows, $gameId): bool {
                $identity = Player::query()->where('nhl_id', $other->nhl_player_id)->first();
                if (! $identity || ! $identity->last_name || ! $identity->first_name) {
                    return false;
                }
                $name = mb_strtoupper($identity->last_name.', '.$identity->first_name);
                $matches = array_values(array_filter($rows, fn (array $row): bool => (int) $row[0] === (int) $other->sweater_number
                    && preg_replace('/\s+\(OT\)$/', '', mb_strtoupper($row[2])) === $name));

                return count($matches) === 1 && preg_match('/^(\d+):(\d{2})$/', $matches[0][6], $clock)
                    && (int) $clock[1] * 60 + (int) $clock[2] === (int) $other->toi_seconds
                    && DB::table('nhl_shifts')->where('nhl_game_id', $gameId)->where('nhl_player_id', $other->nhl_player_id)
                        ->whereColumn('shift_end_seconds', '>', 'shift_start_seconds')->exists();
            });
            if ($corroborated) {
                $reconciliations[(string) $playerId] = ['nhl_player_id' => $playerId, 'report_url' => $url,
                    'boxscore_toi_seconds' => 1, 'report_toi_seconds' => 0,
                    'reason' => 'unused_goalie_one_second_boxscore', 'checked_at' => now()->toIso8601String()];
            }
        }
        if ($reconciliations !== [] && hash_equals($sourceEvidence, self::unusedGoalieEvidenceFingerprint($gameId))) {
            $source = NhlGameSourceStatus::query()->where('nhl_game_id', $gameId)->where('source', NhlGameSourceStatus::SOURCE_SHIFTS)->firstOrFail();
            $source->update(['details' => [...($source->details ?? []), 'unused_goalie_appearances' => $reconciliations,
                'unused_goalie_evidence' => $sourceEvidence]]);
        }
    }

    /**
     * Determine whether a shift chart feed row is an actual player shift interval.
     *
     * @param array<string, mixed> $shift
     * @return bool
     */
    private function isShiftRow(array $shift): bool
    {
        return !empty($shift['playerId'])
            && (int) ($shift['typeCode'] ?? 0) === self::SHIFT_TYPE_CODE
            && (int) ($shift['shiftNumber'] ?? 0) > 0
            && !empty($shift['startTime'])
            && !empty($shift['endTime'])
            && !empty($shift['duration']);
    }

    /**
     * Determine whether a shift row belongs to one of the teams in the stored game.
     *
     * @param array<string, mixed> $shift
     * @return bool
     */
    private function isGameTeamShiftRow(array $shift, NhlGame $game): bool
    {
        $teamAbbrev = (string) ($shift['teamAbbrev'] ?? '');

        return $teamAbbrev !== ''
            && $game->getTeamIdByAbbrev($teamAbbrev) !== null;
    }

    /**
     * Build summary totals after applying tightly-scoped boxscore-backed corrections.
     *
     * @param \Illuminate\Support\Collection<int,object> $toiSums
     * @param array<int,int> $duplicateToiCredits
     * @param array<int,array{shifts:int,toi:int,is_goalie:bool}> $boxscoreTargets
     * @return array<int,array{team_abbrev:string,toi:int,shifts:int}>
     */
    private function summaryTotalsForTargets(
        \Illuminate\Support\Collection $toiSums,
        array $duplicateToiCredits,
        array $boxscoreTargets
    ): array {
        $totals = [];

        foreach ($toiSums as $toi) {
            $playerId = (int) $toi->nhl_player_id;
            $derivedToi = (int) $toi->total_toi + (int) ($duplicateToiCredits[$playerId] ?? 0);
            $derivedShifts = (int) $toi->shifts;

            $totals[$playerId] = [
                'team_abbrev' => (string) $toi->team_abbrev,
                'toi' => $derivedToi,
                'shifts' => $this->summaryShiftCountForTarget(
                    $playerId,
                    $derivedShifts,
                    $derivedToi,
                    $boxscoreTargets,
                ),
            ];
        }

        return $this->reconcileSummaryOnlyToiTransfers($totals, $boxscoreTargets);
    }

    /**
     * Transfer summary-only TOI when paired player totals prove a source misallocation.
     *
     * @param array<int,array{team_abbrev:string,toi:int,shifts:int}> $totals
     * @param array<int,array{shifts:int,toi:int,is_goalie:bool}> $boxscoreTargets
     * @return array<int,array{team_abbrev:string,toi:int,shifts:int}>
     */
    private function reconcileSummaryOnlyToiTransfers(array $totals, array $boxscoreTargets): array
    {
        $underByTeamAndDelta = [];
        $overByTeamAndDelta = [];

        foreach ($totals as $playerId => $total) {
            $target = $boxscoreTargets[$playerId] ?? null;

            if (!$target || $target['is_goalie']) {
                continue;
            }

            $toiDelta = (int) $total['toi'] - (int) $target['toi'];
            $shiftDelta = (int) $total['shifts'] - (int) $target['shifts'];

            if ($toiDelta > 0 && $toiDelta <= self::SHORT_ARTIFACT_MAX_SECONDS && $shiftDelta === 0) {
                $overByTeamAndDelta[$total['team_abbrev'] . '|' . $toiDelta][] = $playerId;
                continue;
            }

            if ($toiDelta < 0 && abs($toiDelta) <= self::SHORT_ARTIFACT_MAX_SECONDS && $shiftDelta === -1) {
                $underByTeamAndDelta[$total['team_abbrev'] . '|' . abs($toiDelta)][] = $playerId;
            }
        }

        $usedOverPlayers = [];

        foreach ($underByTeamAndDelta as $key => $underPlayers) {
            $overPlayers = array_values(array_filter(
                $overByTeamAndDelta[$key] ?? [],
                fn (int $playerId): bool => !isset($usedOverPlayers[$playerId])
            ));

            if (count($underPlayers) !== 1 || count($overPlayers) !== 1) {
                continue;
            }

            [, $delta] = explode('|', $key, 2);
            $deltaSeconds = (int) $delta;
            $underPlayerId = (int) $underPlayers[0];
            $overPlayerId = (int) $overPlayers[0];

            $totals[$overPlayerId]['toi'] -= $deltaSeconds;
            $totals[$underPlayerId]['toi'] += $deltaSeconds;
            $totals[$underPlayerId]['shifts'] += 1;
            $usedOverPlayers[$overPlayerId] = true;
        }

        return $totals;
    }

    /**
     * Borrow official shift count when the feed is missing one count-only skater shift.
     *
     * @param array<int,array{shifts:int,toi:int,is_goalie:bool}> $boxscoreTargets
     */
    private function summaryShiftCountForTarget(
        int $playerId,
        int $derivedShifts,
        int $derivedToi,
        array $boxscoreTargets
    ): int {
        $target = $boxscoreTargets[$playerId] ?? null;

        if (
            !$target
            || $target['is_goalie']
            || $target['shifts'] !== $derivedShifts + 1
            || abs($target['toi'] - $derivedToi) > 1
        ) {
            return $derivedShifts;
        }

        return $target['shifts'];
    }

    /**
     * Build the provider interval identity for a real shift row.
     *
     * @param array<string, mixed> $shift
     * @param int $shiftStartSeconds
     * @return string
     */
    private function shiftIntervalKey(array $shift, int $shiftStartSeconds): string
    {
        return implode('|', [
            (string) ($shift['playerId'] ?? ''),
            (string) ($shift['period'] ?? ''),
            (string) $shiftStartSeconds,
            (string) ($shift['eventNumber'] ?? ''),
            (string) ($shift['typeCode'] ?? ''),
        ]);
    }

    /**
     * Remove provider artifacts where a shift is fully contained inside another shift.
     *
     * @param array<string,array<string,mixed>> $resolvedShifts
     * @return array<int,array<string,mixed>>
     */
    private function removeContainedShiftIntervals(array $resolvedShifts): array
    {
        $kept = [];
        $sortedShifts = collect($resolvedShifts)
            ->sortBy([
                ['shift_start_seconds', 'asc'],
                ['shift_end_seconds', 'desc'],
            ]);

        foreach ($sortedShifts as $resolvedShift) {
            $groupKey = implode('|', [
                (string) $resolvedShift['player_id'],
                (string) ($resolvedShift['shift']['period'] ?? ''),
            ]);

            $kept[$groupKey] ??= [];
            $contained = false;

            foreach ($kept[$groupKey] as $keptShift) {
                if (
                    $resolvedShift['shift_start_seconds'] >= $keptShift['shift_start_seconds']
                    && $resolvedShift['shift_end_seconds'] <= $keptShift['shift_end_seconds']
                ) {
                    $contained = true;
                    break;
                }
            }

            if (!$contained) {
                $kept[$groupKey][] = $resolvedShift;
            }
        }

        return collect($kept)
            ->flatten(1)
            ->sortBy([
                ['shift_start_seconds', 'asc'],
                ['shift_end_seconds', 'asc'],
            ])
            ->values()
            ->all();
    }

    /**
     * Remove tiny provider artifacts when the same shift number is reused later.
     *
     * @param array<int,array<string,mixed>> $resolvedShifts
     * @param array<int,array{shifts:int,toi:int,is_goalie:bool}> $boxscoreTargets
     * @return array<int,array<string,mixed>>
     */
    private function removeReusedShortShiftNumbers(array $resolvedShifts, array $boxscoreTargets): array
    {
        $discardKeys = [];
        $byPlayer = collect($resolvedShifts)->groupBy(fn (array $resolvedShift): int => (int) $resolvedShift['player_id']);
        $byPlayerShiftNumber = collect($resolvedShifts)->groupBy(
            fn (array $resolvedShift): string => implode('|', [
                (string) $resolvedShift['player_id'],
                (string) $resolvedShift['shift_number'],
            ])
        );

        foreach ($byPlayerShiftNumber as $group) {
            if ($group->count() < 2) {
                continue;
            }

            $sortedGroup = $group->sortBy('shift_start_seconds')->values();
            $firstShift = $sortedGroup->first();
            $firstPeriod = (int) ($firstShift['shift']['period'] ?? 0);
            $hasLaterPeriodReuse = $sortedGroup->contains(
                fn (array $resolvedShift): bool => (int) ($resolvedShift['shift']['period'] ?? 0) > $firstPeriod
            );

            if (!$hasLaterPeriodReuse || (int) ($firstShift['shift_duration_seconds'] ?? 0) > 5) {
                continue;
            }

            if ($this->shortShiftDropWouldMissTarget(
                $byPlayer->get((int) $firstShift['player_id'], collect())->values()->all(),
                $firstShift,
                $boxscoreTargets
            )) {
                continue;
            }

            $discardKeys[$this->resolvedShiftIdentity($firstShift)] = true;
        }

        return collect($resolvedShifts)
            ->reject(fn (array $resolvedShift): bool => isset($discardKeys[$this->resolvedShiftIdentity($resolvedShift)]))
            ->values()
            ->all();
    }

    /**
     * Remove goalie shiftchart rows that PBP proves are empty-net artifacts.
     *
     * @param array<int,array<string,mixed>> $resolvedShifts
     * @return array<int,array<string,mixed>>
     */
    private function removeGoalieEmptyNetArtifacts(array $resolvedShifts, NhlGame $game): array
    {
        $artifactKeys = $this->goalieEmptyNetArtifactKeys($game);

        if ($artifactKeys === []) {
            return $resolvedShifts;
        }

        return collect($resolvedShifts)
            ->reject(fn (array $resolvedShift): bool => isset($artifactKeys[$this->goalieEmptyNetShiftKey($resolvedShift)]))
            ->values()
            ->all();
    }

    /**
     * Build shift identities for goalies who were in net for a goal, then empty net immediately after it.
     *
     * @return array<string,bool>
     */
    private function goalieEmptyNetArtifactKeys(NhlGame $game): array
    {
        $plays = PlayByPlay::query()
            ->where('nhl_game_id', $game->nhl_game_id)
            ->orderBy('seconds_in_game')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get([
                'id',
                'event_owner_team_id',
                'period',
                'seconds_in_game',
                'type_desc_key',
                'goalie_in_net_player_id',
                'situation_code',
            ])
            ->values();

        if ($plays->isEmpty()) {
            return [];
        }

        $artifactKeys = [];

        foreach ($plays as $index => $play) {
            if (
                $play->type_desc_key !== 'goal'
                || empty($play->goalie_in_net_player_id)
                || $play->seconds_in_game === null
                || $play->period === null
            ) {
                continue;
            }

            $goalieTeamId = $this->goalieTeamIdForGoal($play, $game);

            if ($goalieTeamId === null) {
                continue;
            }

            $emptyNetPlay = $plays
                ->slice($index + 1)
                ->first(fn (PlayByPlay $nextPlay): bool => $nextPlay->seconds_in_game !== null
                    && (int) $nextPlay->seconds_in_game === (int) $play->seconds_in_game
                    && $this->teamHasEmptyNet($nextPlay->situation_code, $goalieTeamId, $game));

            if (!$emptyNetPlay) {
                continue;
            }

            $teamAbbrev = $this->teamAbbrevForGameTeam($goalieTeamId, $game);

            if ($teamAbbrev === null) {
                continue;
            }

            $artifactKeys[implode('|', [
                (string) $play->goalie_in_net_player_id,
                (string) $play->period,
                (string) $play->seconds_in_game,
                $teamAbbrev,
            ])] = true;
        }

        return $artifactKeys;
    }

    /**
     * Determine the team of the goalie who allowed the goal.
     *
     * @param PlayByPlay $play
     * @param NhlGame $game
     * @return int|null
     */
    private function goalieTeamIdForGoal(PlayByPlay $play, NhlGame $game): ?int
    {
        $eventOwnerTeamId = (int) ($play->event_owner_team_id ?? 0);

        if ($eventOwnerTeamId === (int) $game->home_team_id) {
            return (int) $game->away_team_id;
        }

        if ($eventOwnerTeamId === (int) $game->away_team_id) {
            return (int) $game->home_team_id;
        }

        return null;
    }

    /**
     * Determine whether a situation code has no goalie for the given game team.
     *
     * @param string|null $situationCode
     * @param int $teamId
     * @param NhlGame $game
     * @return bool
     */
    private function teamHasEmptyNet(?string $situationCode, int $teamId, NhlGame $game): bool
    {
        $code = substr((string) $situationCode, 0, 4);

        if (strlen($code) !== 4) {
            return false;
        }

        if ($teamId === (int) $game->away_team_id) {
            return $code[0] === '0';
        }

        if ($teamId === (int) $game->home_team_id) {
            return $code[3] === '0';
        }

        return false;
    }

    /**
     * Resolve the stored abbreviation for a game team id.
     *
     * @param int $teamId
     * @param NhlGame $game
     * @return string|null
     */
    private function teamAbbrevForGameTeam(int $teamId, NhlGame $game): ?string
    {
        if ($teamId === (int) $game->home_team_id) {
            return $game->home_team_abbrev;
        }

        if ($teamId === (int) $game->away_team_id) {
            return $game->away_team_abbrev;
        }

        return null;
    }

    /**
     * Trim shiftchart rows after PBP proves an overtime game ended before the period limit.
     *
     * @param array<int,array<string,mixed>> $resolvedShifts
     * @return array<int,array<string,mixed>>
     */
    private function trimOvertimeShiftsAfterGameEnd(array $resolvedShifts, NhlGame $game): array
    {
        $boundaries = $this->overtimeFinalBoundaries($game);

        if ($boundaries === []) {
            return $resolvedShifts;
        }

        return collect($resolvedShifts)
            ->map(fn (array $resolvedShift): ?array => $this->trimShiftToOvertimeBoundary($resolvedShift, $boundaries))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @return array<int,int>
     */
    private function overtimeFinalBoundaries(NhlGame $game): array
    {
        return PlayByPlay::query()
            ->where('nhl_game_id', $game->nhl_game_id)
            ->where('period_type', 'OT')
            ->whereIn('type_desc_key', ['game-end', 'period-end'])
            ->whereNotNull('period')
            ->whereNotNull('seconds_in_game')
            ->where('seconds_remaining', '>', 0)
            ->orderBy('seconds_in_game')
            ->get(['period', 'seconds_in_game'])
            ->groupBy(fn (PlayByPlay $play): int => (int) $play->period)
            ->map(fn ($plays): int => (int) $plays->min('seconds_in_game'))
            ->all();
    }

    /**
     * @param array<string,mixed> $resolvedShift
     * @param array<int,int> $boundaries
     * @return array<string,mixed>|null
     */
    private function trimShiftToOvertimeBoundary(array $resolvedShift, array $boundaries): ?array
    {
        $period = (int) ($resolvedShift['shift']['period'] ?? 0);
        $boundary = $boundaries[$period] ?? null;

        if ($boundary === null || (int) $resolvedShift['shift_end_seconds'] <= $boundary) {
            return $resolvedShift;
        }

        if ((int) $resolvedShift['shift_start_seconds'] >= $boundary) {
            return null;
        }

        $resolvedShift['shift_end_seconds'] = $boundary;
        $resolvedShift['shift_duration_seconds'] = $boundary - (int) $resolvedShift['shift_start_seconds'];
        $resolvedShift['shift']['endTime'] = $this->formatPeriodSeconds(
            $boundary - (($period - 1) * 1200)
        );
        $resolvedShift['shift']['duration'] = $this->formatPeriodSeconds(
            (int) $resolvedShift['shift_duration_seconds']
        );

        return $resolvedShift;
    }

    /**
     * Format elapsed seconds within a period as mm:ss.
     */
    private function formatPeriodSeconds(int $seconds): string
    {
        $seconds = max(0, $seconds);

        return sprintf('%02d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    /**
     * Build the identity used to compare a shift row against empty-net artifact timestamps.
     *
     * @param array<string,mixed> $resolvedShift
     * @return string
     */
    private function goalieEmptyNetShiftKey(array $resolvedShift): string
    {
        $shift = $resolvedShift['shift'];

        return implode('|', [
            (string) $resolvedShift['player_id'],
            (string) ($shift['period'] ?? ''),
            (string) $resolvedShift['shift_start_seconds'],
            (string) ($shift['teamAbbrev'] ?? ''),
        ]);
    }

    /**
     * Remove skater rows that make a team's on-ice count impossible under PBP manpower.
     *
     * @param array<int,array<string,mixed>> $resolvedShifts
     * @param array<int,array{shifts:int,toi:int,is_goalie:bool}> $boxscoreTargets
     * @return array<int,array<string,mixed>>
     */
    private function removeImpossibleOverCapSkaterArtifacts(
        array $resolvedShifts,
        NhlGame $game,
        array $boxscoreTargets
    ): array {
        if ($boxscoreTargets === [] || $resolvedShifts === []) {
            return $resolvedShifts;
        }

        $artifactKeys = $this->impossibleOverCapSkaterArtifactKeys($resolvedShifts, $game, $boxscoreTargets);

        if ($artifactKeys === []) {
            return $resolvedShifts;
        }

        return collect($resolvedShifts)
            ->reject(fn (array $resolvedShift): bool => isset($artifactKeys[$this->resolvedShiftIdentity($resolvedShift)]))
            ->values()
            ->all();
    }

    /**
     * Build exact artifact identities for impossible team skater counts.
     *
     * @param array<int,array<string,mixed>> $resolvedShifts
     * @param array<int,array{shifts:int,toi:int,is_goalie:bool}> $boxscoreTargets
     * @return array<string,bool>
     */
    private function impossibleOverCapSkaterArtifactKeys(
        array $resolvedShifts,
        NhlGame $game,
        array $boxscoreTargets
    ): array {
        $plays = PlayByPlay::query()
            ->where('nhl_game_id', $game->nhl_game_id)
            ->whereNotNull('seconds_in_game')
            ->whereNotNull('situation_code')
            ->orderBy('seconds_in_game')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'period', 'seconds_in_game', 'situation_code'])
            ->values();

        if ($plays->isEmpty()) {
            return [];
        }

        $playerTotals = collect($resolvedShifts)
            ->groupBy(fn (array $shift): int => (int) $shift['player_id'])
            ->map(fn ($playerShifts): array => [
                'shifts' => $playerShifts->count(),
                'toi' => $this->shiftDurationTotal($playerShifts->values()->all()),
            ]);
        $artifactKeys = [];

        foreach ($plays as $play) {
            $playSecond = (int) $play->seconds_in_game;

            foreach ([(int) $game->away_team_id, (int) $game->home_team_id] as $teamId) {
                $teamAbbrev = $this->teamAbbrevForGameTeam($teamId, $game);
                $maxSkaters = $this->maxSkatersForSituation((string) $play->situation_code, $teamId, $game);

                if ($teamAbbrev === null || $maxSkaters === null) {
                    continue;
                }

                $activeSkaters = collect($resolvedShifts)
                    ->filter(fn (array $shift): bool => (string) ($shift['shift']['teamAbbrev'] ?? '') === $teamAbbrev)
                    ->filter(fn (array $shift): bool => !($boxscoreTargets[(int) $shift['player_id']]['is_goalie'] ?? false))
                    ->filter(fn (array $shift): bool => (int) $shift['shift_start_seconds'] <= $playSecond
                        && (int) $shift['shift_end_seconds'] > $playSecond)
                    ->values();
                $excessSkaters = $activeSkaters->count() - $maxSkaters;

                if ($excessSkaters <= 0) {
                    continue;
                }

                $exactArtifactRows = $activeSkaters
                    ->filter(function (array $shift) use ($boxscoreTargets, $playerTotals): bool {
                        $playerId = (int) $shift['player_id'];
                        $target = $boxscoreTargets[$playerId] ?? null;
                        $total = $playerTotals->get($playerId);

                        if (!$target || !$total) {
                            return false;
                        }

                        return ((int) $total['shifts'] - 1) === (int) $target['shifts']
                            && ((int) $total['toi'] - (int) $shift['shift_duration_seconds']) === (int) $target['toi'];
                    })
                    ->values();

                if ($exactArtifactRows->count() !== $excessSkaters) {
                    continue;
                }

                foreach ($exactArtifactRows as $artifactRow) {
                    $artifactKeys[$this->resolvedShiftIdentity($artifactRow)] = true;
                }
            }
        }

        return $artifactKeys;
    }

    /**
     * Return the max skater count for a team from NHL situation code.
     */
    private function maxSkatersForSituation(string $situationCode, int $teamId, NhlGame $game): ?int
    {
        $code = substr($situationCode, 0, 4);

        if (strlen($code) !== 4) {
            return null;
        }

        if ($teamId === (int) $game->away_team_id) {
            return (int) $code[1];
        }

        if ($teamId === (int) $game->home_team_id) {
            return (int) $code[2];
        }

        return null;
    }

    /**
     * Determine whether dropping a short reused-number shift moves away from official totals.
     *
     * @param array<int,array<string,mixed>> $playerShifts
     * @param array<string,mixed> $dropShift
     * @param array<int,array{shifts:int,toi:int,is_goalie:bool}> $boxscoreTargets
     * @return bool
     */
    private function shortShiftDropWouldMissTarget(array $playerShifts, array $dropShift, array $boxscoreTargets): bool
    {
        $target = $boxscoreTargets[(int) $dropShift['player_id']] ?? null;

        if (!$target) {
            return false;
        }

        $currentDistance = $this->targetDistance(
            count($playerShifts),
            $this->shiftDurationTotal($playerShifts),
            $target
        );
        $afterDistance = $this->targetDistance(
            max(0, count($playerShifts) - 1),
            max(0, $this->shiftDurationTotal($playerShifts) - (int) $dropShift['shift_duration_seconds']),
            $target
        );

        return $afterDistance >= $currentDistance;
    }

    /**
     * Load official boxscore shift and TOI targets when they are already available.
     *
     * @param string $nhlGameId
     * @return array<int,array{shifts:int,toi:int,is_goalie:bool}>
     */
    private function boxscoreShiftTargets(string $nhlGameId): array
    {
        return NhlBoxscore::query()
            ->where('nhl_game_id', $nhlGameId)
            ->whereNotNull('nhl_player_id')
            ->whereNotNull('toi_seconds')
            ->where('toi_seconds', '>', 0)
            ->get(['nhl_player_id', 'shifts', 'toi_seconds', 'position'])
            ->filter(fn (NhlBoxscore $boxscore): bool => (int) ($boxscore->shifts ?? 0) > 0
                || strtoupper((string) ($boxscore->position ?? '')) === 'G')
            ->mapWithKeys(fn (NhlBoxscore $boxscore): array => [
                (int) $boxscore->nhl_player_id => [
                    'shifts' => (int) ($boxscore->shifts ?? 0),
                    'toi' => (int) $boxscore->toi_seconds,
                    'is_goalie' => strtoupper((string) ($boxscore->position ?? '')) === 'G',
                ],
            ])
            ->all();
    }

    /**
     * Return player ids proven by boxscore or PBP, or null when either source is unavailable.
     *
     * @return array<int,bool>|null
     */
    private function boxscoreOrPbpPlayerIds(string $nhlGameId): ?array
    {
        $boxscorePlayerIds = NhlBoxscore::query()
            ->where('nhl_game_id', $nhlGameId)
            ->whereNotNull('nhl_player_id')
            ->pluck('nhl_player_id')
            ->map(fn ($playerId): int => (int) $playerId)
            ->filter(fn (int $playerId): bool => $playerId > 0)
            ->values();

        if ($boxscorePlayerIds->isEmpty()) {
            return null;
        }

        $pbpRows = PlayByPlay::query()
            ->where('nhl_game_id', $nhlGameId)
            ->get([
                'nhl_player_id',
                'fo_winning_player_id',
                'fo_losing_player_id',
                'scoring_player_id',
                'assist1_player_id',
                'assist2_player_id',
                'committed_by_player_id',
                'drawn_by_player_id',
                'shooting_player_id',
                'goalie_in_net_player_id',
                'blocking_player_id',
                'hitting_player_id',
                'hittee_player_id',
            ]);

        if ($pbpRows->isEmpty()) {
            return null;
        }

        $pbpPlayerIds = $pbpRows
            ->flatMap(fn (PlayByPlay $play): array => [
                $play->nhl_player_id,
                $play->fo_winning_player_id,
                $play->fo_losing_player_id,
                $play->scoring_player_id,
                $play->assist1_player_id,
                $play->assist2_player_id,
                $play->committed_by_player_id,
                $play->drawn_by_player_id,
                $play->shooting_player_id,
                $play->goalie_in_net_player_id,
                $play->blocking_player_id,
                $play->hitting_player_id,
                $play->hittee_player_id,
            ])
            ->map(fn ($playerId): int => (int) $playerId)
            ->filter(fn (int $playerId): bool => $playerId > 0);

        return $boxscorePlayerIds
            ->merge($pbpPlayerIds)
            ->unique()
            ->mapWithKeys(fn (int $playerId): array => [$playerId => true])
            ->all();
    }

    /**
     * Remove shiftchart rows for players that neither boxscore nor PBP recognizes for the game.
     *
     * @param array<string|int,array<string,mixed>> $resolvedShifts
     * @param array<int,bool> $allowedPlayerIds
     * @return array<string|int,array<string,mixed>>
     */
    private function filterShiftchartOnlyPlayers(array $resolvedShifts, array $allowedPlayerIds): array
    {
        return collect($resolvedShifts)
            ->filter(fn (array $resolvedShift): bool => isset($allowedPlayerIds[(int) $resolvedShift['player_id']]))
            ->all();
    }

    /**
     * Select an independently witnessed alternative, never a duration-only guess.
     * Every report interval must already exist in this game's API candidates, and
     * the complete nonoverlapping player timeline must match official totals.
     *
     * @param array<int,array<string,mixed>> $normalized
     * @param array<int,array<string,mixed>> $candidates
     * @param array<int,array{shifts:int,toi:int,is_goalie:bool}> $targets
     * @return array<int,array<string,mixed>>
     */
    private function reconcileWithToiReports(array $normalized, array $candidates, array $targets, NhlGame $game): array
    {
        $identity = static fn (array $row): string => implode('|', [
            $row['player_id'], $row['shift']['teamAbbrev'] ?? '', $row['shift']['period'] ?? 0,
            $row['shift_start_seconds'], $row['shift_end_seconds'],
        ]);
        $current = collect($normalized)->groupBy('player_id');
        $raw = collect($candidates)->groupBy('player_id');
        $needed = [];
        foreach ($raw as $id => $rows) {
            if (($targets[$id]['toi'] ?? 0) > 0
                && ($this->shiftDurationTotal($current->get($id, collect())->all()) !== $targets[$id]['toi']
                    || $rows->map($identity)->unique()->sort()->values()->all()
                        !== $current->get($id, collect())->map($identity)->unique()->sort()->values()->all())) {
                $needed[] = (int) $id;
            }
        }
        if ($needed === []) {
            return $normalized;
        }
        $evidence = app(ImportNhlHtmlToiShifts::class)->readReports($game);
        $reports = collect($evidence['rows'])->groupBy('nhl_player_id');
        $selected = [];
        foreach ($needed as $id) {
            $rows = $reports->get($id, collect());
            $target = $targets[$id];
            if ($rows->isEmpty() || (! $target['is_goalie'] && $rows->count() !== $target['shifts'])) {
                continue;
            }
            $matched = [];
            $valid = true;
            foreach ($rows->sortBy('shift_start_seconds') as $row) {
                $start = (int) $row['shift_start_seconds'];
                $end = (int) $row['shift_end_seconds'];
                $period = (int) $row['period'];
                $matches = $raw->get($id)->filter(fn (array $candidate): bool =>
                    (int) ($row['nhl_game_id'] ?? 0) === (int) $game->nhl_game_id
                    && (int) ($candidate['shift']['gameId'] ?? $game->nhl_game_id) === (int) $game->nhl_game_id
                    && ($candidate['shift']['teamAbbrev'] ?? null) === ($row['team_abbrev'] ?? null)
                    && (int) $candidate['shift']['period'] === $period
                    && (int) $candidate['shift_start_seconds'] === $start
                    && (int) $candidate['shift_end_seconds'] === $end
                    && (int) $candidate['shift_duration_seconds'] === $end - $start);
                if ($period < 1 || $start < ($period - 1) * 1200 || $end > $period * 1200
                    || $end <= $start || (int) $row['shift_duration_seconds'] !== $end - $start || $matches->isEmpty()
                    || ($matched !== [] && $start < $matched[array_key_last($matched)]['shift_end_seconds'])) {
                    $valid = false;
                    break;
                }
                $matched[] = $matches->sortBy('shift_number')->first();
            }
            if ($valid && $this->shiftDurationTotal($matched) === $target['toi']
                && collect($matched)->map($identity)->sort()->values()->all()
                    !== $current->get($id, collect())->map($identity)->sort()->values()->all()) {
                $selected[$id] = $matched;
            }
        }
        if ($selected === []) {
            return $normalized;
        }
        $selectedIds = array_keys($selected);
        sort($selectedIds, SORT_NUMERIC);
        NhlGameSourceStatus::query()->updateOrCreate([
            'nhl_game_id' => (int) $game->nhl_game_id, 'source' => NhlGameSourceStatus::SOURCE_HTML_TOI,
        ], [
            'status' => NhlGameSourceStatus::STATUS_AVAILABLE, 'reason' => 'tv_th_reconciliation',
            'url' => collect($evidence['reports'])->first()['url'] ?? null,
            'details' => ['reports' => $evidence['reports'], 'selected_player_ids' => $selectedIds],
            'checked_at' => now(),
        ]);

        return collect($normalized)->reject(fn (array $row): bool => isset($selected[$row['player_id']]))
            ->merge(collect($selected)->flatten(1))->sortBy([
                ['player_id', 'asc'], ['shift_start_seconds', 'asc'], ['shift_end_seconds', 'asc'],
            ])->values()->all();
    }

    /**
     * Reject an unused goalie artifact only when all other measured exposure is independently complete.
     * Provider report rows, official totals and named event actors remain separate evidence.
     *
     * @param array<int,array<string,mixed>> $normalized
     * @return array<int,array<string,mixed>>
     */
    private function removeIndependentlyUnusedGoalies(array $normalized, NhlGame $game): array
    {
        if (! in_array($game->game_state, ['FINAL', 'OFF'], true)) {
            return $normalized;
        }
        $current = collect($normalized)->groupBy('player_id');
        $boxes = NhlBoxscore::where('nhl_game_id', $game->nhl_game_id)->get()->keyBy('nhl_player_id');
        $unused = $current->keys()->filter(function ($id) use ($boxes): bool {
            $b = $boxes[$id] ?? null;

            return $b !== null && strtoupper((string) $b->position) === 'G' && $b->toi_seconds === 0 && (int) $b->shifts === 0
                && $b->saves !== null && (int) $b->saves === 0 && $b->shots_against !== null && (int) $b->shots_against === 0
                && $b->goals_against !== null && (int) $b->goals_against === 0;
        });
        if ($unused->isEmpty()) {
            return $normalized;
        }
        $evidence = app(ImportNhlHtmlToiShifts::class)->readReports($game);
        foreach (['toiAway' => 'TV', 'toiHome' => 'TH'] as $key => $prefix) {
            $url = 'https://www.nhl.com/scores/htmlreports/'.$game->season_id.'/'.$prefix.substr((string) $game->nhl_game_id, -6).'.HTM';
            if (($evidence['reports'][$key]['url'] ?? null) !== $url
                || ! preg_match('/^[a-f0-9]{64}$/', (string) ($evidence['reports'][$key]['sha256'] ?? ''))) {
                return $normalized;
            }
        }
        $independent = collect($evidence['rows'])->groupBy('nhl_player_id');
        $identity = static fn ($row): array => [(int) $row['shift']['period'], (int) $row['shift_start_seconds'],
            (int) $row['shift_end_seconds'], (int) $row['shift_duration_seconds'], $row['shift']['teamAbbrev']];
        foreach ($boxes as $id => $box) {
            $rows = $current->get($id, collect());
            $reports = $independent->get($id, collect());
            if ($unused->contains($id)) {
                if ($reports->isNotEmpty()) {
                    return $normalized;
                }
                continue;
            }
            $stored = $rows->map($identity)->sort()->values()->all();
            $reported = $reports->map(fn ($r) => [(int) $r['period'], (int) $r['shift_start_seconds'],
                (int) $r['shift_end_seconds'], (int) $r['shift_duration_seconds'], $r['team_abbrev']])->sort()->values()->all();
            if ($box->toi_seconds === null || $this->shiftDurationTotal($rows->all()) !== (int) $box->toi_seconds || $stored !== $reported) {
                return $normalized;
            }
        }
        $plays = DB::table('play_by_plays')->where('nhl_game_id', $game->nhl_game_id)->whereNull('withdrawn_at')->get();
        if ($plays->isEmpty()) {
            return $normalized;
        }
        $verified = [];
        foreach ($unused as $id) {
            $actor = $plays->contains(function ($p) use ($id): bool {
                foreach (['nhl_player_id', 'shooting_player_id', 'scoring_player_id', 'assist1_player_id', 'assist2_player_id',
                    'goalie_in_net_player_id', 'blocking_player_id', 'hitting_player_id', 'hittee_player_id',
                    'fo_winning_player_id', 'fo_losing_player_id', 'committed_by_player_id', 'drawn_by_player_id'] as $field) {
                    if ((int) ($p->{$field} ?? 0) === (int) $id) {
                        return true;
                    }
                }

                return false;
            });
            $keeper = $boxes->first(fn ($b) => $b->position === 'G' && (int) $b->nhl_team_id === (int) $boxes[$id]->nhl_team_id
                && (int) $b->nhl_player_id !== (int) $id && (int) $b->toi_seconds > 0);
            if ($actor || $keeper === null) {
                continue;
            }
            $coverage = $current->get($keeper->nhl_player_id, collect());
            if ($current[$id]->every(fn ($row) => $coverage->contains(fn ($other) =>
                (int) $other['shift']['period'] === (int) $row['shift']['period']
                && $other['shift_start_seconds'] <= $row['shift_start_seconds']
                && $other['shift_end_seconds'] >= $row['shift_end_seconds']))) {
                $verified[] = (int) $id;
            }
        }
        if ($verified !== []) {
            NhlGameSourceStatus::updateOrCreate(['nhl_game_id' => $game->nhl_game_id, 'source' => 'html-toi'], [
                'status' => 'available', 'reason' => 'tv_th_reconciliation', 'url' => $evidence['reports']['toiAway']['url'],
                'details' => ['reports' => $evidence['reports'], 'selected_player_ids' => $verified], 'checked_at' => now(),
            ]);
        }

        return collect($normalized)->reject(fn ($row) => in_array((int) $row['player_id'], $verified, true))->values()->all();
    }

    /**
     * Reconcile shiftchart artifacts against official boxscore totals when available.
     *
     * @param array<int,array<string,mixed>> $filteredShifts
     * @param array<int,array<string,mixed>> $candidateShifts
     * @param array<int,array{shifts:int,toi:int,is_goalie:bool}> $boxscoreTargets
     * @return array<int,array<string,mixed>>
     */
    private function reconcileWithBoxscoreTargets(
        array $filteredShifts,
        array $candidateShifts,
        array $boxscoreTargets
    ): array {
        if ($boxscoreTargets === []) {
            return $filteredShifts;
        }

        $candidateByPlayer = collect($candidateShifts)->groupBy(fn (array $shift): int => (int) $shift['player_id']);

        return collect($filteredShifts)
            ->groupBy(fn (array $shift): int => (int) $shift['player_id'])
            ->flatMap(function ($playerShifts, int $playerId) use ($boxscoreTargets, $candidateByPlayer) {
                $target = $boxscoreTargets[$playerId] ?? null;

                if (!$target || $target['toi'] <= 0) {
                    return $playerShifts;
                }

                $normalized = $playerShifts->values()->all();

                if ($target['is_goalie']) {
                    return $this->reconcileGoalieWithBoxscoreToi($normalized, $target);
                }

                $normalized = $this->replaceContainedIntervalsForTarget(
                    $normalized,
                    $candidateByPlayer->get($playerId, collect())->values()->all(),
                    $target
                );
                $normalized = $this->dropShortRowsForTarget($normalized, $target);
                $normalized = $this->dropPenaltyWindowRowsForTarget($normalized, $target);

                return $this->replaceDuplicateAlternativesForTarget(
                    $normalized,
                    $candidateByPlayer->get($playerId, collect())->values()->all(),
                    $target
                );
            })
            ->sortBy([
                ['player_id', 'asc'],
                ['shift_start_seconds', 'asc'],
                ['shift_end_seconds', 'asc'],
            ])
            ->values()
            ->all();
    }

    /**
     * Drop exact goalie TOI overage rows when official goalie TOI proves shiftchart artifacts.
     *
     * @param array<int,array<string,mixed>> $playerShifts
     * @param array{shifts:int,toi:int,is_goalie:bool} $target
     * @return array<int,array<string,mixed>>
     */
    private function reconcileGoalieWithBoxscoreToi(array $playerShifts, array $target): array
    {
        $excessToi = $this->shiftDurationTotal($playerShifts) - $target['toi'];

        if ($excessToi <= 0) {
            return $playerShifts;
        }

        $artifactRows = $this->goalieArtifactCandidateRows($playerShifts);
        $dropRows = $this->findAnyExactDurationSubset($artifactRows, $excessToi);

        if ($dropRows === []) {
            return $playerShifts;
        }

        $dropKeys = collect($dropRows)
            ->mapWithKeys(fn (array $shift): array => [$this->resolvedShiftIdentity($shift) => true])
            ->all();

        return collect($playerShifts)
            ->reject(fn (array $shift): bool => isset($dropKeys[$this->resolvedShiftIdentity($shift)]))
            ->values()
            ->all();
    }

    /**
     * Return goalie rows that look like provider artifacts before attempting exact-duration removal.
     *
     * @param array<int,array<string,mixed>> $playerShifts
     * @return array<int,array<string,mixed>>
     */
    private function goalieArtifactCandidateRows(array $playerShifts): array
    {
        return collect($playerShifts)
            ->filter(fn (array $shift): bool => $this->goalieArtifactScore($shift, $playerShifts) >= 2)
            ->sortByDesc(fn (array $shift): int => $this->goalieArtifactScore($shift, $playerShifts))
            ->values()
            ->all();
    }

    /**
     * Swap duplicate correction rows only when official boxscore totals prove the replacement.
     *
     * @param array<int,array<string,mixed>> $playerShifts
     * @param array<int,array<string,mixed>> $candidateShifts
     * @param array{shifts:int,toi:int} $target
     * @return array<int,array<string,mixed>>
     */
    private function replaceDuplicateAlternativesForTarget(
        array $playerShifts,
        array $candidateShifts,
        array $target
    ): array {
        if (
            count($playerShifts) !== $target['shifts']
            || $this->shiftDurationTotal($playerShifts) === $target['toi']
        ) {
            return $playerShifts;
        }

        $candidateGroups = collect($candidateShifts)
            ->groupBy(fn (array $shift): string => $this->duplicateCorrectionKey($shift))
            ->filter(fn ($group): bool => $group->count() > 1);

        if ($candidateGroups->isEmpty()) {
            return $playerShifts;
        }

        $optionSets = [];
        foreach ($playerShifts as $index => $selectedShift) {
            $group = $candidateGroups->get($this->duplicateCorrectionKey($selectedShift));

            if (!$group) {
                continue;
            }

            $options = $group
                ->unique(fn (array $shift): string => $this->resolvedShiftIdentity($shift))
                ->values()
                ->all();

            if (count($options) < 2) {
                continue;
            }

            $optionSets[] = [
                'index' => $index,
                'options' => $options,
            ];
        }

        if ($optionSets === []) {
            return $playerShifts;
        }

        return $this->findExactDuplicateReplacement($playerShifts, $optionSets, $target) ?? $playerShifts;
    }

    /**
     * @param array<int,array<string,mixed>> $playerShifts
     * @param array<int,array{index:int,options:array<int,array<string,mixed>>}> $optionSets
     * @param array{shifts:int,toi:int} $target
     * @return array<int,array<string,mixed>>|null
     */
    private function findExactDuplicateReplacement(array $playerShifts, array $optionSets, array $target): ?array
    {
        return $this->findExactDuplicateReplacementRecursive($playerShifts, $optionSets, $target, 0);
    }

    /**
     * @param array<int,array<string,mixed>> $playerShifts
     * @param array<int,array{index:int,options:array<int,array<string,mixed>>}> $optionSets
     * @param array{shifts:int,toi:int} $target
     * @return array<int,array<string,mixed>>|null
     */
    private function findExactDuplicateReplacementRecursive(
        array $playerShifts,
        array $optionSets,
        array $target,
        int $offset
    ): ?array {
        if ($offset >= count($optionSets)) {
            return $this->shiftDurationTotal($playerShifts) === $target['toi'] ? $playerShifts : null;
        }

        $optionSet = $optionSets[$offset];

        foreach ($optionSet['options'] as $option) {
            $candidate = $playerShifts;
            $candidate[$optionSet['index']] = $option;

            $result = $this->findExactDuplicateReplacementRecursive(
                $candidate,
                $optionSets,
                $target,
                $offset + 1
            );

            if ($result !== null) {
                return $result;
            }
        }

        return null;
    }

    /**
     * Swap a kept enclosing interval for a contained official interval when that exactly fixes TOI.
     *
     * @param array<int,array<string,mixed>> $playerShifts
     * @param array<int,array<string,mixed>> $candidateShifts
     * @param array{shifts:int,toi:int} $target
     * @return array<int,array<string,mixed>>
     */
    private function replaceContainedIntervalsForTarget(array $playerShifts, array $candidateShifts, array $target): array
    {
        if (count($playerShifts) !== $target['shifts']) {
            return $playerShifts;
        }

        $currentToi = $this->shiftDurationTotal($playerShifts);
        $excessToi = $currentToi - $target['toi'];

        if ($excessToi <= 0) {
            return $playerShifts;
        }

        foreach ($playerShifts as $keptIndex => $keptShift) {
            foreach ($candidateShifts as $candidateShift) {
                if ($this->resolvedShiftIdentity($keptShift) === $this->resolvedShiftIdentity($candidateShift)) {
                    continue;
                }

                if (!$this->isContainedReplacementCandidate($keptShift, $candidateShift)) {
                    continue;
                }

                $replacementDiff = (int) $keptShift['shift_duration_seconds']
                    - (int) $candidateShift['shift_duration_seconds'];

                if ($replacementDiff !== $excessToi) {
                    continue;
                }

                $playerShifts[$keptIndex] = $candidateShift;

                return $playerShifts;
            }
        }

        return $playerShifts;
    }

    /**
     * Drop a subset of short rows when their count and duration exactly reconcile to boxscore.
     *
     * @param array<int,array<string,mixed>> $playerShifts
     * @param array{shifts:int,toi:int} $target
     * @return array<int,array<string,mixed>>
     */
    private function dropShortRowsForTarget(array $playerShifts, array $target): array
    {
        $excessShifts = count($playerShifts) - $target['shifts'];
        $excessToi = $this->shiftDurationTotal($playerShifts) - $target['toi'];

        if ($excessShifts <= 0 || $excessToi <= 0 || $excessShifts > 5) {
            return $playerShifts;
        }

        $artifactMaxSeconds = max(
            self::SHORT_ARTIFACT_BASE_SECONDS,
            min(self::SHORT_ARTIFACT_MAX_SECONDS, $excessToi)
        );

        $shortRows = collect($playerShifts)
            ->filter(fn (array $shift): bool => (int) $shift['shift_duration_seconds'] <= $artifactMaxSeconds)
            ->values()
            ->all();

        // Prefer a uniquely proved alternate of the same numbered shift over an
        // unrelated legitimate shift with the same duration. Totals alone cannot
        // distinguish them; the retained graph must also be free of overlaps.
        $overlappingAlternates = collect($shortRows)->filter(function (array $row) use ($playerShifts, $excessToi): bool {
            if ((int) $row['shift_duration_seconds'] !== $excessToi || (int) $row['shift_number'] <= 0) {
                return false;
            }

            return collect($playerShifts)->contains(fn (array $other): bool =>
                $this->resolvedShiftIdentity($row) !== $this->resolvedShiftIdentity($other)
                && (int) $row['player_id'] === (int) $other['player_id']
                && (int) $row['shift_number'] === (int) $other['shift_number']
                && (int) ($row['shift']['period'] ?? 0) === (int) ($other['shift']['period'] ?? 0)
                && (int) $row['shift_start_seconds'] < (int) $other['shift_end_seconds']
                && (int) $row['shift_end_seconds'] > (int) $other['shift_start_seconds']);
        });
        if ($excessShifts === 1 && $overlappingAlternates->count() === 1) {
            $dropIdentity = $this->resolvedShiftIdentity($overlappingAlternates->first());
            $retained = array_values(array_filter($playerShifts,
                fn (array $row): bool => $this->resolvedShiftIdentity($row) !== $dropIdentity));
            if (! collect($retained)->contains(fn (array $row): bool => $this->overlapsAnotherShift($row, $retained))) {
                return $retained;
            }
        }

        $dropRows = $this->findExactDurationSubset($shortRows, $excessShifts, $excessToi);

        if ($dropRows === []) {
            return $playerShifts;
        }

        $dropKeys = collect($dropRows)
            ->mapWithKeys(fn (array $shift): array => [$this->resolvedShiftIdentity($shift) => true])
            ->all();

        return collect($playerShifts)
            ->reject(fn (array $shift): bool => isset($dropKeys[$this->resolvedShiftIdentity($shift)]))
            ->values()
            ->all();
    }

    /**
     * Drop exact overage rows that are fully inside the player's own major penalty window.
     *
     * @param array<int,array<string,mixed>> $playerShifts
     * @param array{shifts:int,toi:int} $target
     * @return array<int,array<string,mixed>>
     */
    private function dropPenaltyWindowRowsForTarget(array $playerShifts, array $target): array
    {
        $excessShifts = count($playerShifts) - $target['shifts'];
        $excessToi = $this->shiftDurationTotal($playerShifts) - $target['toi'];

        if ($excessShifts <= 0 || $excessToi <= 0 || $excessShifts > 5 || $playerShifts === []) {
            return $playerShifts;
        }

        $playerId = (int) ($playerShifts[0]['player_id'] ?? 0);
        $gameId = (int) ($playerShifts[0]['shift']['gameId'] ?? 0);

        if ($playerId <= 0 || $gameId <= 0) {
            return $playerShifts;
        }

        $windows = $this->majorPenaltyWindows($gameId, $playerId);

        if ($windows === []) {
            return $playerShifts;
        }

        $candidateRows = collect($playerShifts)
            ->filter(fn (array $shift): bool => $this->shiftInsideAnyWindow($shift, $windows))
            ->values()
            ->all();
        $dropRows = $this->findExactDurationSubset($candidateRows, $excessShifts, $excessToi);

        if ($dropRows === []) {
            return $playerShifts;
        }

        $dropKeys = collect($dropRows)
            ->mapWithKeys(fn (array $shift): array => [$this->resolvedShiftIdentity($shift) => true])
            ->all();

        return collect($playerShifts)
            ->reject(fn (array $shift): bool => isset($dropKeys[$this->resolvedShiftIdentity($shift)]))
            ->values()
            ->all();
    }

    /**
     * @return array<int,array{start:int,end:int}>
     */
    private function majorPenaltyWindows(int $gameId, int $playerId): array
    {
        return PlayByPlay::query()
            ->where('nhl_game_id', $gameId)
            ->where('type_desc_key', 'penalty')
            ->where('committed_by_player_id', $playerId)
            ->where(function ($query): void {
                $query->where('duration', '>=', 5)
                    ->orWhereIn(DB::raw("UPPER(COALESCE(penalty_type_code, ''))"), ['MAJ', 'MIS', 'GAM', 'MAT']);
            })
            ->get(['seconds_in_game', 'duration'])
            ->map(function (PlayByPlay $penalty): ?array {
                $start = $penalty->seconds_in_game;
                $duration = $penalty->duration;

                if ($start === null || $duration === null || (int) $duration <= 0) {
                    return null;
                }

                return [
                    'start' => (int) $start,
                    'end' => (int) $start + ((int) $duration * 60),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param array<string,mixed> $shift
     * @param array<int,array{start:int,end:int}> $windows
     */
    private function shiftInsideAnyWindow(array $shift, array $windows): bool
    {
        $start = (int) ($shift['shift_start_seconds'] ?? 0);
        $end = (int) ($shift['shift_end_seconds'] ?? 0);

        if ($end <= $start) {
            return false;
        }

        foreach ($windows as $window) {
            if ($start >= $window['start'] && $end <= $window['end']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Credit duplicate provider intervals as TOI-only when they exactly reconcile official TOI.
     *
     * @param array<int,array<string,mixed>> $normalizedShifts
     * @param array<int,array<string,mixed>> $candidateShifts
     * @param array<int,array{shifts:int,toi:int}> $boxscoreTargets
     * @return array<int,int>
     */
    private function duplicateToiCreditsForTargets(
        array $normalizedShifts,
        array $candidateShifts,
        array $boxscoreTargets
    ): array {
        if ($boxscoreTargets === []) {
            return [];
        }

        $credits = [];
        $candidateByPlayer = collect($candidateShifts)->groupBy(fn (array $shift): int => (int) $shift['player_id']);

        foreach (collect($normalizedShifts)->groupBy(fn (array $shift): int => (int) $shift['player_id']) as $playerId => $playerShifts) {
            $target = $boxscoreTargets[(int) $playerId] ?? null;

            if (!$target || $playerShifts->count() !== $target['shifts']) {
                continue;
            }

            $missingToi = $target['toi'] - $this->shiftDurationTotal($playerShifts->values()->all());

            if ($missingToi <= 0 || $missingToi > self::SHORT_ARTIFACT_MAX_SECONDS) {
                continue;
            }

            $duplicateRows = $this->duplicateProviderRows(
                $candidateByPlayer->get((int) $playerId, collect())->values()->all()
            );
            $creditRows = [];

            for ($size = 1; $size <= min(5, count($duplicateRows)); $size++) {
                $creditRows = $this->findExactDurationSubset($duplicateRows, $size, $missingToi);

                if ($creditRows !== []) {
                    break;
                }
            }

            if ($creditRows !== []) {
                $credits[(int) $playerId] = $missingToi;
            }
        }

        return $credits;
    }

    /**
     * Return extra copies of identical provider shift intervals.
     *
     * @param array<int,array<string,mixed>> $candidateShifts
     * @return array<int,array<string,mixed>>
     */
    private function duplicateProviderRows(array $candidateShifts): array
    {
        return collect($candidateShifts)
            ->groupBy(fn (array $shift): string => $this->duplicateProviderIntervalKey($shift))
            ->flatMap(function ($group) {
                return $group->sortBy('shift.id')->skip(1);
            })
            ->values()
            ->all();
    }

    /**
     * @param array<string,mixed> $keptShift
     * @param array<string,mixed> $candidateShift
     * @return bool
     */
    private function isContainedReplacementCandidate(array $keptShift, array $candidateShift): bool
    {
        return (int) $keptShift['player_id'] === (int) $candidateShift['player_id']
            && (int) ($keptShift['shift']['period'] ?? 0) === (int) ($candidateShift['shift']['period'] ?? 0)
            && (int) $keptShift['shift_number'] === (int) $candidateShift['shift_number']
            && (int) $candidateShift['shift_start_seconds'] >= (int) $keptShift['shift_start_seconds']
            && (int) $candidateShift['shift_end_seconds'] <= (int) $keptShift['shift_end_seconds']
            && (int) $candidateShift['shift_duration_seconds'] < (int) $keptShift['shift_duration_seconds'];
    }

    /**
     * Score goalie artifact likelihood without replacing the exact-duration proof requirement.
     *
     * @param array<string,mixed> $shift
     * @param array<int,array<string,mixed>> $playerShifts
     */
    private function goalieArtifactScore(array $shift, array $playerShifts): int
    {
        $score = 0;

        if ($this->hasDurationMismatch($shift)) {
            $score += 4;
        }

        if (empty($shift['shift']['eventNumber'])) {
            $score += 2;
        }

        if ($this->overlapsAnotherShift($shift, $playerShifts)) {
            $score += 1;
        }

        return $score;
    }

    /**
     * Determine whether a shift row duration conflicts with its start/end interval.
     *
     * @param array<string,mixed> $shift
     */
    private function hasDurationMismatch(array $shift): bool
    {
        $intervalSeconds = (int) $shift['shift_end_seconds'] - (int) $shift['shift_start_seconds'];

        return $intervalSeconds > 0
            && $intervalSeconds !== (int) $shift['shift_duration_seconds'];
    }

    /**
     * Determine whether this row overlaps another row for the same player and period.
     *
     * @param array<string,mixed> $shift
     * @param array<int,array<string,mixed>> $playerShifts
     */
    private function overlapsAnotherShift(array $shift, array $playerShifts): bool
    {
        foreach ($playerShifts as $otherShift) {
            if ($this->resolvedShiftIdentity($shift) === $this->resolvedShiftIdentity($otherShift)) {
                continue;
            }

            if (
                (int) $shift['player_id'] !== (int) $otherShift['player_id']
                || (int) ($shift['shift']['period'] ?? 0) !== (int) ($otherShift['shift']['period'] ?? 0)
            ) {
                continue;
            }

            if (
                (int) $shift['shift_start_seconds'] < (int) $otherShift['shift_end_seconds']
                && (int) $shift['shift_end_seconds'] > (int) $otherShift['shift_start_seconds']
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Find any subset of candidate rows whose durations exactly equal the target.
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    private function findAnyExactDurationSubset(array $rows, int $duration): array
    {
        for ($size = 1; $size <= count($rows); $size++) {
            $subset = $this->findExactDurationSubset($rows, $size, $duration);

            if ($subset !== []) {
                return $subset;
            }
        }

        return [];
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @param int $size
     * @param int $duration
     * @return array<int,array<string,mixed>>
     */
    private function findExactDurationSubset(array $rows, int $size, int $duration): array
    {
        if ($size > count($rows)) {
            return [];
        }

        return $this->findExactDurationSubsetRecursive($rows, $size, $duration);
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @param int $size
     * @param int $duration
     * @param int $offset
     * @param array<int,array<string,mixed>> $selected
     * @return array<int,array<string,mixed>>
     */
    private function findExactDurationSubsetRecursive(
        array $rows,
        int $size,
        int $duration,
        int $offset = 0,
        array $selected = []
    ): array {
        if (count($selected) === $size) {
            return $duration === 0 ? $selected : [];
        }

        for ($index = $offset; $index < count($rows); $index++) {
            $row = $rows[$index];
            $remainingDuration = $duration - (int) $row['shift_duration_seconds'];

            if ($remainingDuration < 0) {
                continue;
            }

            $result = $this->findExactDurationSubsetRecursive(
                $rows,
                $size,
                $remainingDuration,
                $index + 1,
                [...$selected, $row]
            );

            if ($result !== []) {
                return $result;
            }
        }

        return [];
    }

    /**
     * @param array<int,array<string,mixed>> $shifts
     * @return int
     */
    private function shiftDurationTotal(array $shifts): int
    {
        return (int) collect($shifts)->sum(fn (array $shift): int => (int) $shift['shift_duration_seconds']);
    }

    /**
     * Calculate distance from official boxscore shift and TOI targets.
     *
     * @param array{shifts:int,toi:int} $target
     */
    private function targetDistance(int $shifts, int $toi, array $target): int
    {
        return abs($shifts - $target['shifts']) + abs($toi - $target['toi']);
    }

    /**
     * Build an in-memory identity for a resolved shift row.
     *
     * @param array<string,mixed> $resolvedShift
     * @return string
     */
    private function resolvedShiftIdentity(array $resolvedShift): string
    {
        $shift = $resolvedShift['shift'];

        return implode('|', [
            (string) $resolvedShift['player_id'],
            (string) $resolvedShift['shift_number'],
            (string) ($shift['period'] ?? ''),
            (string) $resolvedShift['shift_start_seconds'],
            (string) $resolvedShift['shift_end_seconds'],
            (string) ($shift['eventNumber'] ?? ''),
        ]);
    }

    /**
     * Build the correction identity NHL reuses when publishing alternate end/duration rows.
     *
     * @param array<string,mixed> $resolvedShift
     * @return string
     */
    private function duplicateCorrectionKey(array $resolvedShift): string
    {
        $shift = $resolvedShift['shift'];

        return implode('|', [
            (string) $resolvedShift['player_id'],
            (string) ($shift['period'] ?? ''),
            (string) $resolvedShift['shift_start_seconds'],
            (string) ($shift['eventNumber'] ?? ''),
            (string) ($shift['typeCode'] ?? ''),
        ]);
    }

    /**
     * Build the identity for exact duplicate provider rows.
     *
     * @param array<string,mixed> $resolvedShift
     * @return string
     */
    private function duplicateProviderIntervalKey(array $resolvedShift): string
    {
        $shift = $resolvedShift['shift'];

        return implode('|', [
            (string) $resolvedShift['player_id'],
            (string) $resolvedShift['shift_number'],
            (string) ($shift['period'] ?? ''),
            (string) $resolvedShift['shift_start_seconds'],
            (string) $resolvedShift['shift_end_seconds'],
            (string) $resolvedShift['shift_duration_seconds'],
            (string) ($shift['eventNumber'] ?? ''),
            (string) ($shift['typeCode'] ?? ''),
        ]);
    }
}
