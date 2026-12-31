<?php

namespace App\Services;

use App\Models\PlayByPlay;
use App\Models\NhlUnitShift;
use App\Models\NhlUnit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ConnectEventsToUnitShifts
{
    protected int $gameId;
    private ?NhlPenaltyTimeline $penaltyTimeline = null;
    private array $penaltyTeamIds = [];

    public function __construct(
        int $gameId,
        private readonly NhlHtmlPbpReportLocator $htmlReportLocator,
        private readonly NhlHtmlPbpReportParser $htmlReportParser,
        private readonly ResolveNhlUnit $unitResolver
    ) {
        $this->gameId = $gameId;
    }

    /** Use freshly reconstructed penalty evidence rather than a stale saved endpoint marker. */
    private function usesEndingExposure(object $event): bool
    {
        return app(NhlPbpEventNormalizer::class)->usesEndingExposure(
            $event, $this->penaltyTimeline === null ? null
                : ($this->penaltyTimeline->forEvent((int) $event->id) ?? ['quality' => 'unknown'])
        );
    }

    public function connect(): int
    {
        $unitShifts = NhlUnitShift::where('nhl_game_id', $this->gameId)
            ->join('nhl_units', 'nhl_units.id', '=', 'nhl_unit_shifts.unit_id')
            ->select('nhl_unit_shifts.*', 'nhl_units.unit_type')
            ->orderBy('start_game_seconds')
            ->get();

        $events = PlayByPlay::where('nhl_game_id', $this->gameId)
            ->orderBy('seconds_in_game')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($events->isEmpty()) {
            return 0;
        }
        $game = DB::table('nhl_games')->where('nhl_game_id', $this->gameId)->first();
        if ($game) {
            $this->penaltyTimeline = NhlPenaltyTimeline::forGame($events, $game);
            $this->penaltyTeamIds = [$game->home_team_abbrev => (int) $game->home_team_id, $game->away_team_abbrev => (int) $game->away_team_id];
        }

        DB::table('event_unit_shifts')
            ->whereIn('event_id', $events->pluck('id'))
            ->delete();


        $startsBySecond = [];
        $endsBySecond = [];
        $unitShiftRows = $unitShifts->all();
        $shiftPeriods = $unitShifts->pluck('period', 'id');
        $shiftsById = $unitShifts->keyBy('id');

        foreach ($unitShiftRows as $shift) {
            $startsBySecond[(int) $shift->start_game_seconds][] = (int) $shift->id;
            $endsBySecond[(int) $shift->end_game_seconds][] = (int) $shift->id;
        }

        $eventsCount = 0;
        $startIndex = 0;
        $activeShifts = [];
        $pivotRowsByKey = [];
        $now = now();
        $htmlBoundaryResolver = null;

        foreach ($events as $event) {
            $isCriticalStoppage = $this->usesEndingExposure($event);
            $eventTime = (int) $event->seconds_in_game;

            // 1. Core shifts: start < event time AND end > event time
            while (
                isset($unitShiftRows[$startIndex])
                && (int) $unitShiftRows[$startIndex]->start_game_seconds < $eventTime
            ) {
                $shift = $unitShiftRows[$startIndex];
                $activeShifts[(int) $shift->id] = $shift;
                $startIndex++;
            }

            foreach ($activeShifts as $shiftId => $shift) {
                if ((int) $shift->end_game_seconds <= $eventTime) {
                    unset($activeShifts[$shiftId]);
                    continue;
                }

                if ((int) $shift->period !== (int) $event->period) {
                    continue;
                }

                $this->queuePivotRow($pivotRowsByKey, (int) $event->id, (int) $shiftId, $now);
            }

            // 2. If critical stoppage event, assign to shifts ending exactly at event time
            if ($isCriticalStoppage) {
                foreach ($endsBySecond[$eventTime] ?? [] as $shiftId) {
                    if ((int) $shiftPeriods->get($shiftId) === (int) $event->period
                        && $this->matchesBoundaryStrength($event, $shiftsById->get($shiftId))) {
                        $this->queuePivotRow($pivotRowsByKey, (int) $event->id, (int) $shiftId, $now);
                    }
                }
            }


            // Ordinary events use the new interval; stoppages retain the preceding interval.
            if (! $isCriticalStoppage) {
                foreach ($startsBySecond[$eventTime] ?? [] as $shiftId) {
                    if ((int) $shiftPeriods->get($shiftId) === (int) $event->period
                        && $this->matchesBoundaryStrength($event, $shiftsById->get($shiftId))) {
                        $this->queuePivotRow($pivotRowsByKey, (int) $event->id, (int) $shiftId, $now);
                    }
                }
            }

            $htmlBoundaryResolver ??= $this->htmlBoundaryResolver($events);

            if ($this->isPenaltyShotAttemptEvent($event, $htmlBoundaryResolver)) {
                $this->replaceQueuedEventRows($pivotRowsByKey, (int) $event->id);
                $eventsCount++;

                continue;
            }

            if ($this->hasExactBoundary($eventTime, $startsBySecond, $endsBySecond)) {
                $htmlShiftIds = $htmlBoundaryResolver !== null
                    ? $this->htmlResolvedShiftIds($event, $eventTime, $htmlBoundaryResolver)
                    : [];

                foreach ($htmlShiftIds as $team => $teamShiftIds) {
                    foreach ($pivotRowsByKey as $key => $row) {
                        if ((int) $row['event_id'] === (int) $event->id
                            && $shiftsById->get($row['unit_shift_id'])?->team_abbrev === $team) {
                            unset($pivotRowsByKey[$key]);
                        }
                    }
                    foreach ($teamShiftIds as $shiftId) {
                        $this->queuePivotRow($pivotRowsByKey, (int) $event->id, $shiftId, $now);
                    }
                }
            }

            $htmlShiftIds = $htmlBoundaryResolver !== null
                ? $this->htmlToiCorrectedShiftIds($event, $eventTime, $htmlBoundaryResolver, $pivotRowsByKey)
                : [];

            if ($htmlShiftIds !== []) {
                $this->replaceQueuedEventRows($pivotRowsByKey, (int) $event->id);

                foreach ($htmlShiftIds as $shiftId) {
                    $this->queuePivotRow($pivotRowsByKey, (int) $event->id, $shiftId, $now);
                }
            }

            $eventsCount++;
        }

        $this->insertExistingPivotRows(array_values($pivotRowsByKey));

        return $eventsCount;
    }

    /**
     * Insert links only after the referenced game rows and matching periods are revalidated and locked.
     *
     * @param array<int,array<string,mixed>> $rows
     */
    private function insertExistingPivotRows(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        DB::transaction(function () use ($rows): void {
            $eventIds = array_values(array_unique(array_map('intval', array_column($rows, 'event_id'))));
            $unitShiftIds = array_values(array_unique(array_map('intval', array_column($rows, 'unit_shift_id'))));

            $existingEventPeriods = DB::table('play_by_plays')
                ->where('nhl_game_id', $this->gameId)
                ->whereIn('id', $eventIds)
                ->lockForUpdate()
                ->pluck('period', 'id');

            $existingUnitShiftPeriods = DB::table('nhl_unit_shifts')
                ->where('nhl_game_id', $this->gameId)
                ->whereIn('id', $unitShiftIds)
                ->lockForUpdate()
                ->pluck('period', 'id');

            $filteredRows = array_values(array_filter(
                $rows,
                static fn (array $row): bool => $existingEventPeriods->has((int) $row['event_id'])
                    && $existingUnitShiftPeriods->has((int) $row['unit_shift_id'])
                    && (int) $existingEventPeriods->get((int) $row['event_id']) > 0
                    && (int) $existingEventPeriods->get((int) $row['event_id']) === (int) $existingUnitShiftPeriods->get((int) $row['unit_shift_id'])
            ));

            $droppedRowCount = count($rows) - count($filteredRows);

            if ($droppedRowCount > 0) {
                Log::warning('Skipped invalid NHL event/unit-shift links during connect-events import.', [
                    'game_id' => $this->gameId,
                    'dropped_row_count' => $droppedRowCount,
                    'requested_row_count' => count($rows),
                ]);
            }

            foreach (array_chunk($filteredRows, 1000) as $chunk) {
                DB::table('event_unit_shifts')->insert($chunk);
            }
        }, 3);
    }

    /**
     * Queue a unique event/unit-shift pivot row for batched insertion.
     *
     * @param array<string,array<string,mixed>> $rows
     */
    private function queuePivotRow(array &$rows, int $eventId, int $shiftId, \DateTimeInterface $now): void
    {
        $key = $eventId . ':' . $shiftId;

        if (isset($rows[$key])) {
            return;
        }

        $rows[$key] = [
            'event_id' => $eventId,
            'unit_shift_id' => $shiftId,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * Remove any queued unit links for one event before replacing them with HTML-resolved links.
     *
     * @param array<string,array<string,mixed>> $rows
     */
    private function replaceQueuedEventRows(array &$rows, int $eventId): void
    {
        foreach (array_keys($rows) as $key) {
            if (str_starts_with($key, $eventId . ':')) {
                unset($rows[$key]);
            }
        }
    }

    /**
     * Determine whether shiftchart boundaries make this event's exact on-ice state ambiguous.
     *
     * @param array<int,array<int,int>> $startsBySecond
     * @param array<int,array<int,int>> $endsBySecond
     */
    private function hasExactBoundary(int $eventTime, array $startsBySecond, array $endsBySecond): bool
    {
        return ! empty($startsBySecond[$eventTime]) || ! empty($endsBySecond[$eventTime]);
    }

    /**
     * Build the HTML event and player lookup needed for exact-boundary resolution.
     *
     * @param \Illuminate\Support\Collection<int,PlayByPlay> $events
     * @return array{events:array<string,array<string,mixed>>,players:array<string,array<int,int>>,toi_shifts:array<int,array<string,mixed>>,team_ids:array<string,int>}|null
     */
    private function htmlBoundaryResolver(\Illuminate\Support\Collection $events): ?array
    {
        $reportUrls = $this->htmlReportLocator->reportUrls($this->gameId);
        $url = $reportUrls['playByPlay'] ?? null;

        if ($url === null) {
            return null;
        }

        try {
            $html = Http::timeout(30)->accept('text/html')->get($url)->throw()->body();
            $htmlEvents = $this->htmlReportParser->parse($html);
        } catch (\Throwable $throwable) {
            Log::warning('Failed to resolve NHL HTML PBP boundary event links.', [
                'game_id' => $this->gameId,
                'message' => $throwable->getMessage(),
            ]);

            return null;
        }

        if ($htmlEvents === []) {
            return null;
        }

        $players = $this->nhlPlayerIdsByTeamSweater();
        $teams = $this->teamIdsByAbbrev();
        $matches = $this->matchedHtmlRows($events, $htmlEvents, $players, $teams);
        $rawShifts = DB::table('nhl_shifts')->where('nhl_game_id', $this->gameId)
            ->get(['nhl_player_id', 'period', 'shift_start_seconds', 'shift_end_seconds']);
        foreach ($events as $event) {
            $key = $this->eventKey($event);
            if ($event->type_desc_key === 'penalty' && isset($matches[$key])
                && ! $this->penaltyRosterAdmissible($event, $matches[$key], $players, $teams, $rawShifts)) {
                unset($matches[$key]);
            }
        }

        return [
            'events' => $matches,
            'players' => $players,
            'toi_shifts' => $this->htmlToiShifts($reportUrls),
            'team_ids' => $teams,
            'raw_shifts' => $rawShifts,
        ];
    }

    /**
     * Reject penalty HTML overrides that cannot become independently confirmed roster evidence.
     *
     * @param array<string,mixed> $row
     * @param array<string,array<int,int>> $players
     * @param array<string,int> $teams Home team first, then away, as returned by teamIdsByAbbrev.
     * @param iterable<object> $rawShifts Same-game raw exposure, independent of event links.
     */
    private function penaltyRosterAdmissible(PlayByPlay $event, array $row, array $players, array $teams, iterable $rawShifts): bool
    {
        if (count($teams) !== 2) {
            return false;
        }
        $counts = $seen = [];
        foreach ($row['on_ice_players'] ?? [] as $player) {
            $team = strtoupper((string) ($player['team_abbrev'] ?? ''));
            $id = ! empty($player['nhl_player_id']) ? (int) $player['nhl_player_id']
                : (int) ($players[$team][(int) ($player['sweater_number'] ?? 0)] ?? 0);
            if ($id <= 0 || isset($seen[$id]) || ! isset($teams[$team])
                || ! in_array($id, $players[$team] ?? [], true)) {
                return false;
            }
            $seen[$id] = true;
            $counts[$teams[$team]] = ($counts[$teams[$team]] ?? 0) + 1;
        }
        [$homeId, $awayId] = array_values($teams);

        return NhlHtmlPbpReportParser::rosterCountsMatchSituation($event, $counts, $homeId, $awayId)
            && NhlHtmlPbpReportParser::penaltyRosterMatchesExposure($event, array_keys($seen), $rawShifts);
    }

    /**
     * Match penalties by team and penalized player, never by same-clock row order.
     *
     * @param \Illuminate\Support\Collection<int,PlayByPlay> $events
     * @param array<int,array<string,mixed>> $htmlEvents
     * @param array<string,array<int,int>> $players Game-time team/sweater NHL identities.
     * @param array<string,int> $teams Game team abbreviations and NHL identities.
     * @return array<string,array<string,mixed>>
     */
    private function matchedHtmlRows(\Illuminate\Support\Collection $events, array $htmlEvents, array $players, array $teams): array
    {
        $htmlEvents = array_values($htmlEvents);
        $availableHtmlRows = $htmlEvents;
        $matches = [];

        foreach ($events as $event) {
            $matchIndex = null;

            if (in_array($event->type_desc_key, ['goal', 'shot-on-goal', 'missed-shot', 'blocked-shot'], true)) {
                $sameClock = fn ($row): bool => (int) ($row['period'] ?? 0) === (int) $event->period
                    && $this->normalizeClock((string) ($row['time_in_period'] ?? '')) === $this->normalizeClock((string) $event->time_in_period)
                    && ($row['type'] ?? null) === $event->type_desc_key;
                $apiCount = $events->filter(fn ($candidate): bool => (int) $candidate->period === (int) $event->period
                    && $this->normalizeClock((string) $candidate->time_in_period) === $this->normalizeClock((string) $event->time_in_period)
                    && $candidate->type_desc_key === $event->type_desc_key)->count();
                if ($apiCount > 1) {
                    $rows = array_filter($htmlEvents, $sameClock);
                    $rosters = array_map(fn ($row) => $this->expectedHtmlPlayerIds($this->htmlPlayerIdsByTeamType($row, $players)), $rows);
                    if (count($rows) !== $apiCount || in_array([], $rosters, true)
                        || count(array_unique(array_map('serialize', $rosters))) !== 1) {
                        continue;
                    }
                }
            }

            $repeatedHit = $event->type_desc_key === 'hit' && $events->filter(
                fn (PlayByPlay $candidate): bool => $candidate->type_desc_key === 'hit'
                    && (int) $candidate->period === (int) $event->period
                    && $this->normalizeClock((string) $candidate->time_in_period) === $this->normalizeClock((string) $event->time_in_period)
            )->count() > 1;
            if ($event->type_desc_key === 'penalty' || $repeatedHit) {
                $identityMatch = $event->type_desc_key === 'hit' ? 'hitRowMatches' : 'penaltyRowMatches';
                // Resolve against the original populations: consuming a row must not
                // turn an ambiguous same-actor population into a unique match.
                $candidates = array_filter($htmlEvents,
                    fn (array $row): bool => NhlHtmlPbpReportParser::{$identityMatch}($event, $row, $players, $teams));
                if (count($candidates) !== 1) {
                    continue;
                }
                $index = array_key_first($candidates);
                if (! isset($availableHtmlRows[$index]) || $events->filter(
                    fn (PlayByPlay $candidate): bool => NhlHtmlPbpReportParser::{$identityMatch}($candidate, $candidates[$index], $players, $teams)
                )->count() !== 1) {
                    continue;
                }
                $matches[$this->eventKey($event)] = $candidates[$index];
                unset($availableHtmlRows[$index]);

                continue;
            }

            foreach ($availableHtmlRows as $index => $htmlEvent) {
                if (
                    (int) ($htmlEvent['period'] ?? 0) === (int) $event->period
                    && $this->normalizeClock((string) ($htmlEvent['time_in_period'] ?? '')) === $this->normalizeClock((string) $event->time_in_period)
                    && (string) ($htmlEvent['type'] ?? '') === (string) $event->type_desc_key
                ) {
                    $matchIndex = $index;
                    break;
                }
            }

            if ($matchIndex === null) {
                continue;
            }

            $matches[$this->eventKey($event)] = $availableHtmlRows[$matchIndex];
            unset($availableHtmlRows[$matchIndex]);
        }

        return $matches;
    }

    /**
     * Resolve HTML player sweater rows to existing local unit shifts for the exact event.
     *
     * @param array{events:array<string,array<string,mixed>>,players:array<string,array<int,int>>,toi_shifts:array<int,array<string,mixed>>,team_ids:array<string,int>} $resolver
     * @return array<string,array<int,int>> Complete supported selections by team abbreviation.
     */
    private function htmlResolvedShiftIds(PlayByPlay $event, int $eventTime, array $resolver): array
    {
        $htmlEvent = $resolver['events'][$this->eventKey($event)] ?? null;

        if ($htmlEvent === null) {
            return [];
        }

        $htmlPlayerIdsByTeamType = $this->htmlPlayerIdsByTeamType($htmlEvent, $resolver['players']);

        if ($htmlPlayerIdsByTeamType === []) {
            return [];
        }

        $candidates = DB::table('nhl_unit_shifts as us')
            ->join('nhl_units as units', 'units.id', '=', 'us.unit_id')
            ->join('nhl_unit_players as up', 'up.unit_id', '=', 'units.id')
            ->join('players', 'players.id', '=', 'up.player_id')
            ->where('us.nhl_game_id', $this->gameId)
            ->where('us.period', (int) $event->period)
            ->where('us.start_game_seconds', '<=', $eventTime)
            ->where('us.end_game_seconds', '>=', $eventTime)
            ->get([
                'us.id as unit_shift_id',
                'us.team_abbrev',
                'us.team_id',
                'us.start_game_seconds',
                'us.end_game_seconds',
                'units.unit_type',
                'players.nhl_id as nhl_player_id',
            ])
            ->groupBy('unit_shift_id');

        $membership = $reported = [];
        foreach ($resolver['players'] as $team => $players) {
            foreach ($players as $id) {
                $membership[(int) $id] = (int) ($resolver['team_ids'][$team] ?? 0);
            }
        }
        foreach ($this->expectedHtmlPlayerIds($htmlPlayerIdsByTeamType) as $id) {
            $reported[$id] = true;
        }
        $supported = app(NhlEventRosterAttribution::class)->supportedTeams(
            $event, $reported, $membership, $resolver['raw_shifts'] ?? []
        );
        $uncertainStrength = ($this->penaltyTimeline?->forEvent((int) $event->id)['quality'] ?? null) !== 'pass';
        $seen = $counts = [];
        foreach ($htmlEvent['on_ice_players'] ?? [] as $player) {
            $team = strtoupper((string) ($player['team_abbrev'] ?? ''));
            $teamId = (int) ($resolver['team_ids'][$team] ?? 0);
            $id = (int) ($player['nhl_player_id'] ?? ($resolver['players'][$team][(int) ($player['sweater_number'] ?? 0)] ?? 0));
            $counts[$teamId] = ($counts[$teamId] ?? 0) + 1;
            if ($id <= 0 || isset($seen[$id]) || ($membership[$id] ?? null) !== $teamId || ! isset($reported[$id])) {
                unset($supported[$teamId]);
            }
            $seen[$id] = true;
        }
        if (count($resolver['team_ids']) !== 2) {
            return [];
        }
        [$homeId, $awayId] = array_values($resolver['team_ids']);
        if (! $uncertainStrength && ! NhlHtmlPbpReportParser::rosterCountsMatchSituation($event, $counts, $homeId, $awayId)) {
            return [];
        }
        $shiftIds = [];

        foreach ($candidates as $unitShiftId => $rows) {
            $first = $rows->first();
            if (! $this->matchesBoundaryStrength($event, $first)) {
                continue;
            }
            $team = strtoupper((string) ($first->team_abbrev ?? ''));
            if (! $uncertainStrength && ! isset($supported[(int) ($resolver['team_ids'][$team] ?? 0)])) {
                continue;
            }
            $unitType = (string) ($first->unit_type ?? '');
            $expectedIds = $htmlPlayerIdsByTeamType[$team][$unitType] ?? [];

            if ($expectedIds === []) {
                continue;
            }

            $candidateIds = $rows
                ->pluck('nhl_player_id')
                ->map(fn ($id): int => (int) $id)
                ->sort()
                ->values()
                ->all();

            if ($candidateIds === $expectedIds) {
                $shiftIds[$team][] = (int) $unitShiftId;
            }
        }

        // Preserve the existing ambiguous candidate set when strength cannot yet
        // distinguish its ending and starting intervals. This does not confirm it.
        if ($uncertainStrength) {
            $all = array_merge([], ...array_values($shiftIds));
            if ($this->candidateShiftPlayerIds($all) === $this->expectedHtmlPlayerIds($htmlPlayerIdsByTeamType)) {
                return $shiftIds;
            }

            return [];
        }
        foreach ($shiftIds as $team => $ids) {
            sort($ids, SORT_NUMERIC);
            $selectedPlayers = $this->candidateShiftPlayerIds($ids);
            $memberCount = array_sum(array_map(fn ($id) => $candidates[$id]->count(), $ids));
            if (count($selectedPlayers) !== $memberCount
                || $selectedPlayers !== $this->expectedHtmlPlayerIds([$team => $htmlPlayerIdsByTeamType[$team]])) {
                unset($shiftIds[$team]);
            } else {
                $shiftIds[$team] = $ids;
            }
        }

        return $shiftIds;
    }

    /** Reject opposite-strength skater intervals at a shared endpoint when penalty evidence is known. */
    private function matchesBoundaryStrength(PlayByPlay $event, object $shift): bool
    {
        $second = (int) $event->seconds_in_game;
        if ($shift->unit_type === 'G'
            || ($second !== (int) $shift->start_game_seconds && $second !== (int) $shift->end_game_seconds)) {
            return true;
        }

        $evidence = $this->penaltyTimeline?->forEvent((int) $event->id);
        $expected = ($evidence['quality'] ?? null) === 'pass'
            ? ($evidence['teams'][(int) $shift->team_id] ?? null)
            : null;
        $strength = in_array($shift->unit_type, ['PP', 'PK'], true) ? $shift->unit_type : 'EV';

        // A penalty recorded after a goal or expiry can have a different state from
        // the players ending their shifts at this stoppage. Retain that preceding
        // exposure without assigning the event to the incoming interval instead.
        if ($expected !== null && $expected !== $strength
            && in_array($event->type_desc_key, ['penalty', 'stoppage'], true)
            && $second === (int) $shift->end_game_seconds
            && (int) $shift->start_game_seconds < $second
            && $this->penaltyTimeline?->at((int) $shift->team_id, $second - 1) === $strength) {
            return true;
        }

        return $expected === null || $expected === $strength;
    }

    /**
     * Build source-corrected unit shifts when HTML PBP and TV/TH TOI agree against shiftchart links.
     *
     * @param array{events:array<string,array<string,mixed>>,players:array<string,array<int,int>>,toi_shifts:array<int,array<string,mixed>>,team_ids:array<string,int>} $resolver
     * @param array<string,array<string,mixed>> $queuedRows
     * @return array<int,int>
     */
    private function htmlToiCorrectedShiftIds(PlayByPlay $event, int $eventTime, array $resolver, array $queuedRows): array
    {
        if (($event->period_type ?? null) === 'SO') {
            return [];
        }

        $htmlEvent = $resolver['events'][$this->eventKey($event)] ?? null;

        if ($htmlEvent === null || ($resolver['toi_shifts'] ?? []) === []) {
            return [];
        }

        $htmlPlayerIdsByTeamType = $this->htmlPlayerIdsByTeamType($htmlEvent, $resolver['players']);
        $expectedHtmlIds = $this->expectedHtmlPlayerIds($htmlPlayerIdsByTeamType);

        if ($expectedHtmlIds === []) {
            return [];
        }

        $currentShiftIds = $this->queuedShiftIdsForEvent($queuedRows, (int) $event->id);
        $currentIds = $this->candidateShiftPlayerIds($currentShiftIds);

        if ($currentIds === [] || $currentIds === $expectedHtmlIds) {
            return [];
        }

        $missingFromCurrent = array_values(array_diff($expectedHtmlIds, $currentIds));
        $extraInCurrent = array_values(array_diff($currentIds, $expectedHtmlIds));

        if (! $this->htmlToiSupportsCorrection($resolver['toi_shifts'], $event, $eventTime, $missingFromCurrent, $extraInCurrent)) {
            return [];
        }

        $corrections = [];

        foreach ($this->htmlUnitGroups($htmlPlayerIdsByTeamType, $event) as $group) {
            $window = $this->htmlToiCommonWindow($resolver['toi_shifts'], $group['player_ids'], $event, $eventTime);
            $teamId = $resolver['team_ids'][$group['team_abbrev']] ?? null;

            if ($window === null || $teamId === null) {
                return [];
            }

            $window = $this->strengthBoundedCorrectionWindow($window, $group['unit_type'], (int) $teamId, $event);
            if ($window === null || $this->hasConflictingCorrectionExposure($window, $group, (int) $teamId)) {
                return [];
            }

            $corrections[] = compact('group', 'window', 'teamId');
        }

        // Validate every group before persisting any correction for this event.
        $shiftIds = [];
        foreach ($corrections as $correction) {
            ['group' => $group, 'window' => $window, 'teamId' => $teamId] = $correction;
            $team = $group['team_abbrev'];
            $unit = $this->unitResolver->resolve($group['unit_type'], $group['player_ids'], $team);
            $start = (int) $window['start'];
            $end = (int) $window['end'];

            $unitShift = NhlUnitShift::upsertForImport(
                [
                    'unit_id' => $unit->id,
                    'nhl_game_id' => $this->gameId,
                    'start_game_seconds' => $start,
                ],
                [
                    'period' => (int) $event->period,
                    'start_time' => $this->secondsToTimeString($start),
                    'end_time' => $this->secondsToTimeString($end),
                    'end_game_seconds' => $end,
                    'seconds' => max(0, $end - $start),
                    'team_id' => $teamId,
                    'team_abbrev' => $team,
                ]
            );

            $shiftIds[] = (int) $unitShift->id;
        }

        sort($shiftIds, SORT_NUMERIC);

        return $this->candidateShiftPlayerIds($shiftIds) === $expectedHtmlIds ? $shiftIds : [];
    }

    /**
     * Keep a corrected skater interval inside confirmed exposure of its own strength.
     *
     * @param array{start:int,end:int} $window
     * @return array{start:int,end:int}|null
     */
    private function strengthBoundedCorrectionWindow(array $window, string $type, int $teamId, PlayByPlay $event): ?array
    {
        if ($type === 'G') {
            return $window;
        }

        $expected = in_array($type, ['PP', 'PK'], true) ? $type : 'EV';
        $cuts = [$window['start'], $window['end']];
        foreach ($this->penaltyTimeline?->boundaries() ?? [] as $second) {
            if ($second > $window['start'] && $second < $window['end']) {
                $cuts[] = $second;
            }
        }
        sort($cuts, SORT_NUMERIC);
        $runs = [];
        for ($index = 0; $index < count($cuts) - 1; $index++) {
            if ($this->penaltyTimeline?->at($teamId, $cuts[$index]) !== $expected) {
                continue;
            }
            $last = count($runs) - 1;
            if ($last >= 0 && $runs[$last]['end'] === $cuts[$index]) {
                $runs[$last]['end'] = $cuts[$index + 1];
            } else {
                $runs[] = ['start' => $cuts[$index], 'end' => $cuts[$index + 1]];
            }
        }

        $second = (int) $event->seconds_in_game;
        foreach ($runs as $run) {
            if ($run['start'] <= $second && $run['end'] > $second) {
                return $run;
            }
        }
        if ($this->usesEndingExposure($event)) {
            foreach ($runs as $run) {
                if ($run['end'] === $second) {
                    return $run;
                }
            }
        }

        return null;
    }

    /**
     * Reject overlapping skater exposure; only the correction's own natural key may be replaced.
     *
     * @param array{start:int,end:int} $window
     * @param array{team_abbrev:string,unit_type:string,player_ids:array<int,int>} $group
     */
    private function hasConflictingCorrectionExposure(array $window, array $group, int $teamId): bool
    {
        if ($group['unit_type'] === 'G') {
            return false;
        }

        $overlaps = DB::table('nhl_unit_shifts as us')
            ->join('nhl_units as u', 'u.id', '=', 'us.unit_id')
            ->join('nhl_unit_players as up', 'up.unit_id', '=', 'u.id')
            ->join('players as p', 'p.id', '=', 'up.player_id')
            ->where('us.nhl_game_id', $this->gameId)
            ->where('us.team_id', $teamId)
            ->where('u.unit_type', '<>', 'G')
            ->whereIn('p.nhl_id', $group['player_ids'])
            ->where('us.start_game_seconds', '<', $window['end'])
            ->where('us.end_game_seconds', '>', $window['start'])
            ->distinct()->get(['us.unit_id', 'us.start_game_seconds', 'u.unit_type']);

        // Different starts or unit types create another interval, even at the same strength.
        if ($overlaps->contains(fn ($row): bool => (int) $row->start_game_seconds !== $window['start']
            || $row->unit_type !== $group['unit_type'])) {
            return true;
        }
        if ($overlaps->isEmpty()) {
            return false;
        }

        $members = DB::table('nhl_unit_players as up')->join('players as p', 'p.id', '=', 'up.player_id')
            ->whereIn('up.unit_id', $overlaps->pluck('unit_id')->unique())
            ->get(['up.unit_id', 'p.nhl_id'])->groupBy('unit_id');
        $expected = array_map('intval', $group['player_ids']);
        sort($expected, SORT_NUMERIC);
        foreach ($overlaps as $row) {
            $actual = $members->get($row->unit_id, collect())->pluck('nhl_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
            if ($actual !== $expected) {
                return true;
            }
        }

        return false;
    }

    /**
     * Penalty-shot attempts are tracked as events, but they do not have normal on-ice units.
     *
     * @param array{events:array<string,array<string,mixed>>,players:array<string,array<int,int>>,toi_shifts:array<int,array<string,mixed>>,team_ids:array<string,int>}|null $resolver
     */
    private function isPenaltyShotAttemptEvent(PlayByPlay $event, ?array $resolver): bool
    {
        if (! in_array((string) $event->type_desc_key, ['shot-on-goal', 'goal', 'missed-shot'], true)) {
            return false;
        }

        $metadata = is_array($event->metadata) ? $event->metadata : [];

        if (($metadata['is_penalty_shot_attempt'] ?? false) === true) {
            return true;
        }

        if ((string) $event->desc_key === 'penalty-shot-attempt') {
            return true;
        }

        $htmlEvent = $resolver['events'][$this->eventKey($event)] ?? null;

        return $htmlEvent !== null
            && str_contains(strtolower((string) ($htmlEvent['description'] ?? '')), 'penalty shot');
    }

    /**
     * Build HTML on-ice player sets by team and unit type.
     *
     * @param array<string,mixed> $htmlEvent
     * @param array<string,array<int,int>> $nhlPlayerIdsByTeamSweater
     * @return array<string,array<string,array<int,int>>>
     */
    private function htmlPlayerIdsByTeamType(array $htmlEvent, array $nhlPlayerIdsByTeamSweater): array
    {
        $playersByTeamType = [];

        foreach ($htmlEvent['on_ice_players'] ?? [] as $player) {
            $team = strtoupper((string) ($player['team_abbrev'] ?? ''));
            $sweater = (int) ($player['sweater_number'] ?? 0);
            $position = (string) ($player['position_code'] ?? '');
            $nhlPlayerId = ! empty($player['nhl_player_id'])
                ? (int) $player['nhl_player_id']
                : ($nhlPlayerIdsByTeamSweater[$team][$sweater] ?? null);

            if ($team === '' || $nhlPlayerId === null) {
                continue;
            }

            $unitType = match ($position) {
                'LW', 'C', 'RW' => 'F',
                'D', 'LD', 'RD' => 'D',
                'G' => 'G',
                default => null,
            };

            if ($unitType === null) {
                continue;
            }

            $playersByTeamType[$team][$unitType][] = $nhlPlayerId;

            if ($unitType !== 'G') {
                $playersByTeamType[$team]['SK'][] = $nhlPlayerId;
            }
        }

        foreach ($playersByTeamType as $team => $types) {
            foreach ($types as $unitType => $ids) {
                $ids = array_values(array_unique(array_map('intval', $ids)));
                sort($ids, SORT_NUMERIC);

                $playersByTeamType[$team][$unitType === 'SK' ? 'PP' : $unitType] = $ids;
                $playersByTeamType[$team][$unitType === 'SK' ? 'PK' : $unitType] = $ids;

                if ($unitType === 'SK') {
                    unset($playersByTeamType[$team]['SK']);
                }
            }
        }

        return $playersByTeamType;
    }

    /**
     * Return all unique NHL player IDs represented by candidate unit shifts.
     *
     * @param array<int,int> $shiftIds
     * @return array<int,int>
     */
    private function candidateShiftPlayerIds(array $shiftIds): array
    {
        if ($shiftIds === []) {
            return [];
        }

        return DB::table('nhl_unit_shifts as us')
            ->join('nhl_unit_players as up', 'up.unit_id', '=', 'us.unit_id')
            ->join('players', 'players.id', '=', 'up.player_id')
            ->whereIn('us.id', $shiftIds)
            ->pluck('players.nhl_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Return all unique NHL player IDs from the parsed HTML event.
     *
     * @param array<string,array<string,array<int,int>>> $htmlPlayerIdsByTeamType
     * @return array<int,int>
     */
    private function expectedHtmlPlayerIds(array $htmlPlayerIdsByTeamType): array
    {
        $ids = [];

        foreach ($htmlPlayerIdsByTeamType as $types) {
            foreach ($types as $unitType => $playerIds) {
                if (in_array($unitType, ['PP', 'PK'], true)) {
                    continue;
                }

                $ids = [...$ids, ...$playerIds];
            }
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    /**
     * Return the actual unit groups represented by one HTML PBP on-ice row.
     *
     * @param array<string,array<string,array<int,int>>> $htmlPlayerIdsByTeamType
     * @return array<int,array{team_abbrev:string,unit_type:string,player_ids:array<int,int>}>
     */
    private function htmlUnitGroups(array $htmlPlayerIdsByTeamType, PlayByPlay $event): array
    {
        $teams = array_keys($htmlPlayerIdsByTeamType);
        $skaterCounts = [];

        foreach ($teams as $team) {
            $skaterCounts[$team] = count($htmlPlayerIdsByTeamType[$team]['F'] ?? [])
                + count($htmlPlayerIdsByTeamType[$team]['D'] ?? []);
        }

        $specialTeams = count($skaterCounts) === 2
            && count(array_unique(array_values($skaterCounts))) > 1
            && min($skaterCounts) <= 4;
        $groups = [];

        foreach ($htmlPlayerIdsByTeamType as $team => $types) {
            $goalies = $types['G'] ?? [];
            $evidence = $this->penaltyTimeline?->forEvent((int) $event->id);
            $penaltyStrength = ($evidence['quality'] ?? null) === 'pass' ? ($evidence['teams'][$this->penaltyTeamIds[$team] ?? 0] ?? null) : null;
            $teamSpecial = $penaltyStrength !== null ? $penaltyStrength !== 'EV' : $specialTeams;

            if ($teamSpecial) {
                $skaters = array_values(array_unique([
                    ...($types['F'] ?? []),
                    ...($types['D'] ?? []),
                ]));
                sort($skaters, SORT_NUMERIC);

                if ($skaters !== []) {
                    $groups[] = [
                        'team_abbrev' => $team,
                        'unit_type' => $penaltyStrength ?? ($skaterCounts[$team] === max($skaterCounts) ? 'PP' : 'PK'),
                        'player_ids' => $skaters,
                    ];
                }
            } else {
                foreach (['F', 'D'] as $unitType) {
                    $playerIds = $types[$unitType] ?? [];

                    if ($playerIds !== []) {
                        $groups[] = [
                            'team_abbrev' => $team,
                            'unit_type' => $unitType,
                            'player_ids' => $playerIds,
                        ];
                    }
                }
            }

            if ($goalies !== []) {
                $groups[] = [
                    'team_abbrev' => $team,
                    'unit_type' => 'G',
                    'player_ids' => $goalies,
                ];
            }
        }

        return $groups;
    }

    /**
     * @param array<string,array<string,mixed>> $queuedRows
     * @return array<int,int>
     */
    private function queuedShiftIdsForEvent(array $queuedRows, int $eventId): array
    {
        $shiftIds = [];

        foreach ($queuedRows as $key => $row) {
            if (! str_starts_with($key, $eventId . ':')) {
                continue;
            }

            $shiftIds[] = (int) $row['unit_shift_id'];
        }

        $shiftIds = array_values(array_unique($shiftIds));
        sort($shiftIds, SORT_NUMERIC);

        return $shiftIds;
    }

    /**
     * TV/TH must support every HTML-only player and reject every shiftchart-only player.
     *
     * @param array<int,array<string,mixed>> $toiShifts
     * @param array<int,int> $missingFromCurrent
     * @param array<int,int> $extraInCurrent
     */
    private function htmlToiSupportsCorrection(
        array $toiShifts,
        PlayByPlay $event,
        int $eventTime,
        array $missingFromCurrent,
        array $extraInCurrent
    ): bool {
        $differentIds = array_values(array_unique([
            ...$missingFromCurrent,
            ...$extraInCurrent,
        ]));

        if ($differentIds === []) {
            return false;
        }

        $knownToiIds = collect($toiShifts)
            ->pluck('nhl_player_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if (array_diff($differentIds, $knownToiIds) !== []) {
            return false;
        }

        $activeToiIds = $this->activeHtmlToiIds($toiShifts, $event, $eventTime);

        if (array_diff($missingFromCurrent, $activeToiIds) !== []) {
            return false;
        }

        return array_intersect($extraInCurrent, $activeToiIds) === [];
    }

    /**
     * @param array<int,array<string,mixed>> $toiShifts
     * @return array<int,int>
     */
    private function activeHtmlToiIds(array $toiShifts, PlayByPlay $event, int $eventTime): array
    {
        return collect($toiShifts)
            ->filter(fn (array $shift): bool => $this->htmlToiShiftContainsEvent($shift, $event, $eventTime))
            ->pluck('nhl_player_id')
            ->map(fn ($id): int => (int) $id)
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Find the shared TV/TH window for a group of HTML on-ice players.
     *
     * @param array<int,array<string,mixed>> $toiShifts
     * @param array<int,int> $playerIds
     * @return array{start:int,end:int}|null
     */
    private function htmlToiCommonWindow(array $toiShifts, array $playerIds, PlayByPlay $event, int $eventTime): ?array
    {
        $activeRows = collect($toiShifts)
            ->filter(fn (array $shift): bool => (
                in_array((int) ($shift['nhl_player_id'] ?? 0), $playerIds, true)
                && $this->htmlToiShiftContainsEvent($shift, $event, $eventTime)
            ))
            ->groupBy(fn (array $shift): int => (int) $shift['nhl_player_id']);

        if ($activeRows->keys()->map(fn ($id): int => (int) $id)->sort()->values()->all() !== array_values($playerIds)) {
            return null;
        }

        $starts = [];
        $ends = [];

        foreach ($activeRows as $rows) {
            $row = $rows->first();
            $starts[] = (int) $row['start_game_seconds'];
            $ends[] = (int) $row['end_game_seconds'];
        }

        $start = max($starts);
        $end = min($ends);

        return $start <= $eventTime && $end >= $eventTime && $end > $start
            ? ['start' => $start, 'end' => $end]
            : null;
    }

    /**
     * @param array<string,mixed> $shift
     */
    private function htmlToiShiftContainsEvent(array $shift, PlayByPlay $event, int $eventTime): bool
    {
        if ((int) ($shift['period'] ?? 0) !== (int) $event->period) {
            return false;
        }

        $start = (int) ($shift['start_game_seconds'] ?? 0);
        $end = (int) ($shift['end_game_seconds'] ?? 0);

        if ($start <= $eventTime && $end > $eventTime) {
            return true;
        }

        return $this->usesEndingExposure($event)
            && $end === $eventTime;
    }

    /**
     * Resolve NHL IDs by team abbreviation and sweater number from imported boxscore rows.
     *
     * @return array<string,array<int,int>>
     */
    private function nhlPlayerIdsByTeamSweater(): array
    {
        $game = DB::table('nhl_games')
            ->where('nhl_game_id', $this->gameId)
            ->first(['home_team_id', 'home_team_abbrev', 'away_team_id', 'away_team_abbrev']);

        if ($game === null) {
            return [];
        }

        $teamAbbrevsById = [
            (int) $game->home_team_id => strtoupper((string) $game->home_team_abbrev),
            (int) $game->away_team_id => strtoupper((string) $game->away_team_abbrev),
        ];

        $lookup = [];

        DB::table('nhl_boxscores')
            ->where('nhl_game_id', $this->gameId)
            ->whereIn('nhl_team_id', array_keys($teamAbbrevsById))
            ->whereNotNull('sweater_number')
            ->get(['nhl_team_id', 'sweater_number', 'nhl_player_id'])
            ->each(function (object $row) use (&$lookup, $teamAbbrevsById): void {
                $team = $teamAbbrevsById[(int) $row->nhl_team_id] ?? null;

                if ($team === null) {
                    return;
                }

                $lookup[$team][(int) $row->sweater_number] = (int) $row->nhl_player_id;
            });

        return $lookup;
    }

    /**
     * Resolve NHL team IDs by abbreviation for corrected unit-shift rows.
     *
     * @return array<string,int>
     */
    private function teamIdsByAbbrev(): array
    {
        $game = DB::table('nhl_games')
            ->where('nhl_game_id', $this->gameId)
            ->first(['home_team_id', 'home_team_abbrev', 'away_team_id', 'away_team_abbrev']);

        if ($game === null) {
            return [];
        }

        return [
            strtoupper((string) $game->home_team_abbrev) => (int) $game->home_team_id,
            strtoupper((string) $game->away_team_abbrev) => (int) $game->away_team_id,
        ];
    }

    /**
     * Parse TV/TH HTML TOI reports into source shift windows.
     *
     * @param array<string,string> $reportUrls
     * @return array<int,array<string,mixed>>
     */
    private function htmlToiShifts(array $reportUrls): array
    {
        $game = DB::table('nhl_games')
            ->where('nhl_game_id', $this->gameId)
            ->first(['home_team_abbrev', 'away_team_abbrev']);

        if ($game === null) {
            return [];
        }

        $playerIds = $this->nhlPlayerIdsByTeamSweater();

        return [
            ...$this->parseHtmlToiShifts(
                $this->fetchOptionalHtmlReport($reportUrls['toiAway'] ?? null),
                strtoupper((string) $game->away_team_abbrev),
                $playerIds
            ),
            ...$this->parseHtmlToiShifts(
                $this->fetchOptionalHtmlReport($reportUrls['toiHome'] ?? null),
                strtoupper((string) $game->home_team_abbrev),
                $playerIds
            ),
        ];
    }

    /**
     * @param array<string,array<int,int>> $playerIds
     * @return array<int,array<string,mixed>>
     */
    private function parseHtmlToiShifts(string $html, string $teamAbbrev, array $playerIds): array
    {
        if ($html === '' || $teamAbbrev === '') {
            return [];
        }

        $document = new \DOMDocument();
        $previousUseErrors = libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previousUseErrors);

        $currentPlayer = null;
        $shifts = [];

        foreach ($document->getElementsByTagName('tr') as $tableRow) {
            $cells = [];

            foreach ($tableRow->getElementsByTagName('td') as $cell) {
                $cells[] = trim(preg_replace('/\s+/', ' ', html_entity_decode($cell->textContent, ENT_QUOTES | ENT_HTML5)) ?? '');
            }

            $cells = array_values(array_filter($cells, fn (string $cell): bool => $cell !== ''));

            if ($cells === []) {
                continue;
            }

            if (preg_match('/^(\d{1,2})\s+(.+),\s+(.+)$/u', $cells[0], $matches)) {
                $sweater = (int) $matches[1];
                $currentPlayer = [
                    'nhl_player_id' => $playerIds[$teamAbbrev][$sweater] ?? null,
                    'team_abbrev' => $teamAbbrev,
                    'sweater_number' => $sweater,
                ];

                continue;
            }

            if ($currentPlayer === null || ! $this->isHtmlToiShiftCells($cells)) {
                continue;
            }

            $period = $this->htmlToiPeriod($cells[1]);
            $start = $this->htmlToiGameSeconds($cells[1], $cells[2]);
            $end = $this->htmlToiGameSeconds($cells[1], $cells[3]);

            if (($currentPlayer['nhl_player_id'] ?? null) === null || $period === null || $start === null || $end === null) {
                continue;
            }

            $shifts[] = [
                ...$currentPlayer,
                'shift_number' => (int) $cells[0],
                'period' => $period,
                'start_game_seconds' => $start,
                'end_game_seconds' => $end,
                'start_time' => $this->htmlToiElapsedClock($cells[2]),
                'end_time' => $this->htmlToiElapsedClock($cells[3]),
                'duration' => $cells[4],
            ];
        }

        return $shifts;
    }

    /**
     * @param array<int,string> $cells
     */
    private function isHtmlToiShiftCells(array $cells): bool
    {
        return count($cells) >= 5
            && preg_match('/^\d+$/', $cells[0]) === 1
            && preg_match('/^(?:\d+|OT)$/', $cells[1]) === 1
            && str_contains($cells[2], '/')
            && str_contains($cells[3], '/')
            && preg_match('/^\d{1,3}:\d{2}$/', $cells[4]) === 1;
    }

    private function htmlToiPeriod(string $period): ?int
    {
        $period = strtoupper(trim($period));

        if ($period === 'OT') {
            return 4;
        }

        return ctype_digit($period) ? (int) $period : null;
    }

    private function htmlToiElapsedClock(string $clockPair): ?string
    {
        $parts = array_map('trim', explode('/', $clockPair));
        $clock = $parts[0] ?? null;

        return is_string($clock) && preg_match('/^\d{1,2}:\d{2}$/', $clock) === 1 ? $this->normalizeClock($clock) : null;
    }

    private function htmlToiGameSeconds(string $period, string $clockPair): ?int
    {
        $normalizedPeriod = $this->htmlToiPeriod($period);
        $clock = $this->htmlToiElapsedClock($clockPair);

        if ($normalizedPeriod === null || $clock === null) {
            return null;
        }

        return $this->periodElapsedSeconds($normalizedPeriod, $clock);
    }

    private function periodElapsedSeconds(int $period, string $time): ?int
    {
        if (! preg_match('/^(\d{1,2}):(\d{2})$/', trim($time), $matches)) {
            return null;
        }

        return $this->periodOffset($period) + ((int) $matches[1] * 60) + (int) $matches[2];
    }

    private function periodOffset(int $period): int
    {
        if ($period <= 1) {
            return 0;
        }

        if ($period <= 3) {
            return ($period - 1) * 1200;
        }

        return 3600 + (($period - 4) * 300);
    }

    private function periodFromSeconds(int $seconds): int
    {
        if ($seconds < 3600) {
            return intdiv($seconds, 1200) + 1;
        }

        return intdiv($seconds - 3600, 300) + 4;
    }

    private function secondsToTimeString(int $seconds): string
    {
        $period = $this->periodFromSeconds($seconds);
        $periodSeconds = $seconds - $this->periodOffset($period);

        return sprintf('%02d:%02d', intdiv($periodSeconds, 60), $periodSeconds % 60);
    }

    private function fetchOptionalHtmlReport(?string $url): string
    {
        if ($url === null || $url === '') {
            return '';
        }

        try {
            return Http::timeout(30)->accept('text/html')->get($url)->throw()->body();
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Stable key for matching one API event to one parsed HTML row.
     */
    private function eventKey(PlayByPlay $event): string
    {
        return implode(':', [
            (string) $event->id,
            (string) $event->nhl_event_id,
            (string) $event->sort_order,
        ]);
    }

    /**
     * Normalize report/API clocks to the same display shape.
     */
    private function normalizeClock(string $clock): string
    {
        if (! preg_match('/^(\d{1,2}):(\d{2})$/', trim($clock), $matches)) {
            return trim($clock);
        }

        return ((int) $matches[1]) . ':' . $matches[2];
    }




    protected function normalizeZoneCode($event, int $referenceTeamId): ?string
    {
        $zone = $event->zone_code;

        if (is_null($zone)) {
            return null;
        }

        // If event_owner_team_id matches reference team, zone is correct
        if ($event->event_owner_team_id == $referenceTeamId) {
            return $zone;
        }

        // Otherwise, flip zone: offensive <-> defensive, neutral stays the same
        return match ($zone) {
            'O' => 'D',
            'D' => 'O',
            default => $zone,
        };
    }


    public function printEventUnitShiftCounts(): void
    {
        $events = PlayByPlay::where('nhl_game_id', $this->gameId)
            ->orderBy('seconds_in_game')
            ->get();

        $unitShifts = NhlUnitShift::where('nhl_game_id', $this->gameId)
            ->get();

        $maxEventTime = $events->max('seconds_in_game');

        foreach ($events as $event) {
            $count = $unitShifts->filter(function ($shift) use ($event, $maxEventTime) {
                return $shift->start_game_seconds <= $event->seconds_in_game
                    && (
                        ($event->seconds_in_game == $maxEventTime && $shift->end_game_seconds >= $event->seconds_in_game) ||
                        ($event->seconds_in_game != $maxEventTime && $shift->end_game_seconds > $event->seconds_in_game)
                    );
            })->count();

            if ($count != 6) {
                echo "<p>Event ID: {$event->id} - Unit Shifts Count: {$count} </p>";
            }
        }
    }


    public function showTopLine(?int $gameId = null, ?string $posType = null)
    {
        $query = NhlUnitShift::query()
            ->selectRaw('unit_id, SUM(seconds) as total_seconds')
            ->groupBy('unit_id');

        if ($gameId) {
            $query->where('nhl_game_id', $gameId);
        }

        if ($posType) {
            $query->whereHas('unit', fn($q) => $q->where('unit_type', $posType));
        }

        $unitSeconds = $query->orderByDesc('total_seconds')->get();

        // Load units with players and attach total_seconds
        $units = NhlUnit::with('players', 'events')
            ->whereIn('id', $unitSeconds->pluck('unit_id'))
            ->get()
            ->keyBy('id');

        return $unitSeconds->map(fn($item) => [
            'unit' => $units->get($item->unit_id),
            'total_seconds' => $item->total_seconds,
        ])->values();
    }

}
