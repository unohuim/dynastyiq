<?php

namespace App\Services;

use App\Models\PlayByPlay;
use App\Models\NhlGame;
use App\Services\ShotGeometryService;
use App\Traits\HasAPITrait;

class ImportNHLPlayByPlay
{
    use HasAPITrait;

    protected function timeStringToSeconds(?string $time): ?int
    {
        if (!$time) return null;
        [$minutes, $seconds] = explode(':', $time) + [1 => '0'];
        return ((int)$minutes * 60) + (int)$seconds;
    }

    /** Initial numerical evidence; the complete penalty timeline reconciles strength after import. */
    public function determineStrength(?string $situationCode, ?int $eventOwnerTeamId, ?int $homeTeamId, ?int $awayTeamId): string
    {
        return app(NhlPbpEventNormalizer::class)->manpowerStrength($situationCode, $eventOwnerTeamId, $homeTeamId, $awayTeamId) ?? 'EV';
    }

    /**
     * Index same-clock penalty-shot penalty situations before importing attempts.
     *
     * @param array<int,array<string,mixed>> $plays
     * @return array<string,string>
     */
    private function penaltyShotSituationCodesByKey(array $plays): array
    {
        $situations = [];

        foreach ($plays as $event) {
            if (! $this->isPenaltyShotPenalty($event)) {
                continue;
            }

            $key = $this->playClockKey($event);
            $situationCode = isset($event['situationCode']) ? (string) $event['situationCode'] : null;

            if ($key !== null && $situationCode !== null && strlen($situationCode) === 4) {
                $situations[$key] = $situationCode;
            }
        }

        return $situations;
    }

    /**
     * Resolve the live manpower situation for a penalty-shot attempt.
     *
     * @param array<string,mixed> $event
     * @param array<string,string> $penaltyShotSituationCodes
     */
    private function penaltyShotAttemptSituationCode(array $event, array $penaltyShotSituationCodes): ?string
    {
        if (! in_array($event['typeDescKey'] ?? null, ['goal', 'shot-on-goal', 'missed-shot'], true)) {
            return null;
        }

        $key = $this->playClockKey($event);

        return $key !== null ? ($penaltyShotSituationCodes[$key] ?? null) : null;
    }

    /**
     * Return the stable same-clock key used to pair penalty-shot events.
     *
     * @param array<string,mixed> $event
     */
    private function playClockKey(array $event): ?string
    {
        $period = $event['periodDescriptor']['number'] ?? null;
        $timeInPeriod = $event['timeInPeriod'] ?? null;

        if ($period === null || $timeInPeriod === null) {
            return null;
        }

        return ((string) $period) . '|' . ((string) $timeInPeriod);
    }

    /**
     * Determine whether the event is the penalty row for a penalty shot.
     *
     * @param array<string,mixed> $event
     */
    private function isPenaltyShotPenalty(array $event): bool
    {
        if (($event['typeDescKey'] ?? null) !== 'penalty') {
            return false;
        }

        $details = $event['details'] ?? [];

        return strtoupper((string) ($details['typeCode'] ?? '')) === 'PS'
            || str_starts_with(strtolower((string) ($details['descKey'] ?? '')), 'ps-');
    }

    /** Compare fresh final events to the accepted checkpoint before running reconciliation. */
    public function refreshCompletedGame(int $gameId): bool
    {
        $version = (int) floor(microtime(true) * 1000000);
        $response = $this->getAPIData('nhl', 'pbp', ['gameId' => $gameId]);
        app(NhlPbpReconciliation::class)->validate($gameId, $response);
        $game = NhlGame::findOrFail($gameId);
        if (! in_array($response['gameState'] ?? null, ['FINAL', 'OFF'], true)
            || (int) $response['gameType'] !== (int) $game->game_type
            || (int) $response['homeTeam']['id'] !== (int) $game->home_team_id
            || (int) $response['awayTeam']['id'] !== (int) $game->away_team_id) {
            throw new \RuntimeException('Expected a final NHL event snapshot.');
        }
        $state = \Illuminate\Support\Facades\DB::table('nhl_pbp_processing_states')->where('nhl_game_id', $gameId)->first();
        if ($state && ! $state->removal_candidate && ! $state->last_error && $state->pending_version === $state->processed_version
            && $state->fingerprint === hash('sha256', json_encode($response['plays'], JSON_THROW_ON_ERROR))) {
            return false;
        }
        $this->processSnapshot($gameId, null, $response, $version);

        return true;
    }

    /** Preserve ordinary provider and previously accepted snapshot entry points. */
    public function import($gameId, ?array $snapshot = null): int
    {
        return $this->processSnapshot($gameId, $snapshot);
    }

    /** A fresh follow-up still needs the normal removal confirmation and revision history. */
    private function processSnapshot($gameId, ?array $snapshot, ?array $fresh = null, ?int $version = null): int
    {
        $shotGeometryService = app(ShotGeometryService::class);

        try {
            \Log::warning("Trying Pbp import for game {$gameId}");

            $sourceVersion = $version ?? (int) floor(microtime(true) * 1000000);
            $response = $snapshot ?? $fresh ?? $this->getAPIData('nhl', 'pbp', ['gameId' => $gameId]);

            if ($snapshot === null && ! empty($response['plays'])) {
                $reconciler = app(NhlPbpReconciliation::class);
                $version = $sourceVersion;
                $reconciler->accept((int) $gameId, $response, $version, true);
                $state = \Illuminate\Support\Facades\DB::table('nhl_pbp_processing_states')->where('nhl_game_id', $gameId)->first();
                if ($state->fingerprint !== hash('sha256', json_encode($response['plays'], JSON_THROW_ON_ERROR))) {
                    $version = (int) floor(microtime(true) * 1000000);
                    $response = $this->getAPIData('nhl', 'pbp', ['gameId' => $gameId]);
                    $reconciler->accept((int) $gameId, $response, $version, true);
                    $state = \Illuminate\Support\Facades\DB::table('nhl_pbp_processing_states')->where('nhl_game_id', $gameId)->first();
                }
                if ($state->fingerprint !== hash('sha256', json_encode($response['plays'], JSON_THROW_ON_ERROR))) {
                    throw new \RuntimeException('PBP removal requires another complete source snapshot before import can advance.');
                }
                (new \App\Jobs\ProcessNhlLivePbpJob((int) $gameId))->handle($reconciler, app(BuildNhlShotAttemptFacts::class));
                try {
                    app(NhlGameContextImporter::class)->import((int) $gameId);
                } catch (\Throwable $exception) {
                    report($exception);
                }
                return count($response['plays']);
            }
            if (empty($response['plays'])) {
                return 0;
            }

            $eligibility = app(NhlGameImportEligibility::class);

            if (! $eligibility->allowsGameType($response['gameType'] ?? null)) {
                throw new \DomainException(sprintf(
                    'Unsupported NHL game type %s for game %s. Allowed game types: %s.',
                    (string) ($response['gameType'] ?? 'missing'),
                    (string) $gameId,
                    $eligibility->allowedGameTypeList()
                ));
            }

            $periodLengthSeconds = 1200; // 20 minutes per regulation period


            $gameDate = $response['gameDate'] ?? null;
            $gameDow = $gameDate ? \Carbon\Carbon::parse($gameDate)->format('l') : 'Unknown';
            $gameMonth = $gameDate ? \Carbon\Carbon::parse($gameDate)->format('F') : 'Unknown';
            $homeTeamId = $response['homeTeam']['id'] ?? null;
            $awayTeamId = $response['awayTeam']['id'] ?? null;


            // Upsert NHL game details once
            NhlGame::updateOrCreate(
                ['nhl_game_id' => $gameId],
                [
                    'season_id' => $response['season'] ?? null,
                    'game_type' => $response['gameType'] ?? null,
                    'game_date' => $response['gameDate'] ?? null,
                    'game_dow'  => $gameDow,
                    'game_month'=> $gameMonth,
                    'home_team_id' => $response['homeTeam']['id'] ?? null,
                    'away_team_id' => $response['awayTeam']['id'] ?? null,
                    'home_team_common_name' => $response['homeTeam']['commonName']['default'] ?? null,
                    'away_team_common_name' => $response['awayTeam']['commonName']['default'] ?? null,
                    'home_team_abbrev' => $response['homeTeam']['abbrev'] ?? null,
                    'away_team_abbrev' => $response['awayTeam']['abbrev'] ?? null,
                    'home_team_score' => $response['homeTeam']['score'] ?? 0,
                    'away_team_score' => $response['awayTeam']['score'] ?? 0,
                    'home_team_sog' => $response['homeTeam']['sog'] ?? 0,
                    'away_team_sog' => $response['awayTeam']['sog'] ?? 0,
                    'home_team_logo' => $response['homeTeam']['logo'] ?? null,
                    'home_team_dark_logo' => $response['homeTeam']['darkLogo'] ?? null,
                    'home_team_place_name' => $response['homeTeam']['placeName']['default'] ?? null,
                    'away_team_logo' => $response['awayTeam']['logo'] ?? null,
                    'away_team_dark_logo' => $response['awayTeam']['darkLogo'] ?? null,
                    'away_team_place_name' => $response['awayTeam']['placeName']['default'] ?? null,
                    'limited_scoring' => $response['limitedScoring'] ?? false,
                    'venue' => $response['venue']['default'] ?? null,
                    'venue_location' => $response['venueLocation']['default'] ?? null,
                    'start_time_utc' => $response['startTimeUTC'] ?? null,
                    'eastern_utc_offset' => $response['easternUTCOffset'] ?? null,
                    'venue_utc_offset' => $response['venueUTCOffset'] ?? null,
                    'shootout_in_use' => $response['shootoutInUse'] ?? false,
                    'ot_in_use' => $response['otInUse'] ?? false,
                    'game_state' => $response['gameState'] ?? null,
                    'game_schedule_state' => $response['gameScheduleState'] ?? null,
                    'current_period' => $response['periodDescriptor']['number'] ?? null,
                    'period_type' => $response['periodDescriptor']['periodType'] ?? null,
                    'max_regulation_periods' => $response['periodDescriptor']['maxRegulationPeriods'] ?? null,
                    'clock_time_remaining' => $response['clock']['timeRemaining'] ?? null,
                    'clock_seconds_remaining' => $response['clock']['secondsRemaining'] ?? null,
                    'clock_running' => $response['clock']['running'] ?? false,
                    'clock_in_intermission' => $response['clock']['inIntermission'] ?? false,
                    'clock_display_period' => $response['clock']['displayPeriod'] ?? null,
                    'clock_max_periods' => $response['clock']['maxPeriods'] ?? null,
                    'tv_broadcasts' => $response['tvBroadcasts'] ?? null,
                    'game_outcome' => $response['gameOutcome'] ?? null,
                ]
            );

            try {
                if ($snapshot === null) {
                    app(NhlGameContextImporter::class)->import((int) $gameId);
                }
            } catch (\Throwable $throwable) {
                \Log::warning('NHL right-rail game context import failed without blocking PBP import.', [
                    'game_id' => $gameId,
                    'message' => $throwable->getMessage(),
                ]);
            }

            $existing = PlayByPlay::withoutGlobalScope('active')->where('nhl_game_id', $gameId)->get()->keyBy('nhl_event_id');
            $playCount = 0;
            $penaltyShotSituationCodes = $this->penaltyShotSituationCodesByKey($response['plays']);

            foreach ($response['plays'] as $event) {
                $old = $existing->get($event['eventId'] ?? null);
                if ($old !== null && $old->withdrawn_at === null && ($old->metadata['event'] ?? null) == $event) {
                    $playCount++;
                    continue;
                }
                $details = $event['details'] ?? [];

                $timeInPeriod = $event['timeInPeriod'] ?? null;
                $timeRemaining = $event['timeRemaining'] ?? null;
                $period = $event['periodDescriptor']['number'] ?? 1;

                $secondsInPeriod = $this->timeStringToSeconds($timeInPeriod);
                $secondsRemaining = $this->timeStringToSeconds($timeRemaining);

                $secondsInGame = $secondsInPeriod !== null ? $secondsInPeriod + ($period - 1) * $periodLengthSeconds : null;

                $isPenaltyShotAttempt = $this->penaltyShotAttemptSituationCode($event, $penaltyShotSituationCodes) !== null;
                $descKey = $details['descKey'] ?? null;

                if ($isPenaltyShotAttempt && $descKey === null) {
                    $descKey = 'penalty-shot-attempt';
                }

                $data = [
                    'withdrawn_at' => null,
                    'nhl_game_id' => $gameId,
                    'nhl_event_id' => $event['eventId'] ?? null,
                    
                    'away_score' => $details['awayScore'] ?? 0,
                    'home_score' => $details['homeScore'] ?? 0,

                    'period' => $period,
                    'period_type' => $event['periodDescriptor']['periodType'] ?? null,
                    'time_in_period' => $timeInPeriod,
                    'time_remaining' => $timeRemaining,
                    'seconds_in_period' => $secondsInPeriod,
                    'seconds_remaining' => $secondsRemaining,
                    'seconds_in_game' => $secondsInGame,

                    'situation_code' => isset($event['situationCode']) ? (string)$event['situationCode'] : null,
                    'type_code' => $event['typeCode'] ?? null,
                    'type_desc_key' => $event['typeDescKey'] ?? null,
                    'desc_key' => $descKey,
                    'sort_order' => $event['sortOrder'] ?? null,
                    'event_owner_team_id' => $details['eventOwnerTeamId'] ?? null,
                    'home_team_defending_side' => $event['homeTeamDefendingSide'] ?? null,

                    'x_coord' => $details['xCoord'] ?? null,
                    'y_coord' => $details['yCoord'] ?? null,
                    'zone_code' => $details['zoneCode'] ?? null,
                    'shot_distance' => null,
                    'shot_angle' => null,

                    'scoring_player_id' => $details['scoringPlayerId'] ?? null,
                    'scoring_player_total' => $details['scoringPlayerTotal'] ?? 0,
                    'assist1_player_id' => $details['assist1PlayerId'] ?? null,
                    'assist1_player_total' => $details['assist1PlayerTotal'] ?? 0,
                    'assist2_player_id' => $details['assist2PlayerId'] ?? null,
                    'assist2_player_total' => $details['assist2PlayerTotal'] ?? 0,

                    'committed_by_player_id' => $details['committedByPlayerId'] ?? null,
                    'drawn_by_player_id' => $details['drawnByPlayerId'] ?? null,
                    'fo_winning_player_id' => $details['winningPlayerId'] ?? null,
                    'fo_losing_player_id' => $details['losingPlayerId'] ?? null,
                    'shooting_player_id' => $details['shootingPlayerId'] ?? null,
                    'goalie_in_net_player_id' => $details['goalieInNetId'] ?? null,
                    'blocking_player_id' => $details['blockingPlayerId'] ?? null,
                    'hitting_player_id' => $details['hittingPlayerId'] ?? null,
                    'hittee_player_id' => $details['hitteePlayerId'] ?? null,
                    'nhl_player_id' => $details['playerId'] ?? null,

                    'duration' => $details['duration'] ?? null,
                    'penalty_type_code' => $details['typeCode'] ?? null,
                    'strength' => null, // will be assigned below
                    'reason' => $details['reason'] ?? null,
                    'secondary_reason' => $details['secondaryReason'] ?? null,
                    'shot_type' => $details['shotType'] ?? null,

                    'highlight_clip_sharing_url' => $details['highlightClipSharingUrl'] ?? null,
                    'highlight_clip_id' => $details['highlightClip'] ?? null,
                    'metadata' => [
                        'is_penalty_shot_attempt' => $isPenaltyShotAttempt,
                        'event' => $event,
                        'details' => $details,
                    ],
                ];

                $strengthSituationCode = $this->penaltyShotAttemptSituationCode($event, $penaltyShotSituationCodes)
                    ?? $data['situation_code'];

                $data['strength'] = $this->determineStrength(
                    $strengthSituationCode,
                    $data['event_owner_team_id'],
                    $homeTeamId,
                    $awayTeamId,
                );

                if ($shotGeometryService->isShotAttempt($data['type_desc_key'], $data['shot_type'])) {
                    $geometry = $shotGeometryService->computeFromContext(
                        $data['x_coord'],
                        $data['y_coord'],
                        $data['event_owner_team_id'],
                        $data['home_team_defending_side'],
                        $data['period'],
                        $homeTeamId,
                        $awayTeamId,
                    );

                    if ($geometry) {
                        $data['shot_distance'] = $geometry['distance'];
                        $data['shot_angle'] = $geometry['angle'];
                    }
                }

                PlayByPlay::withoutGlobalScope('active')->updateOrCreate(
                    [
                        'nhl_game_id' => $gameId,
                        'nhl_event_id' => $data['nhl_event_id'],
                    ],
                    $data
                );

                $playCount++;
            }
            NhlPenaltyTimeline::reconcileGame($gameId);

        } catch (\Throwable $e) {

            \Log::error("Pbp failed for game {$gameId}: {$e->getMessage()}");
            throw $e;
        }

        \Log::warning("Completed Pbp import for game {$gameId}");
        return $playCount;
    }
}
