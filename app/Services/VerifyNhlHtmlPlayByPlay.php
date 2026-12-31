<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\NhlGameSourceStatus;
use App\Models\NhlGameValidation;
use App\Models\NhlPbpSourceMismatch;
use App\Models\PlayByPlay;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Verify imported API PBP against NHL's official HTML play-by-play report.
 */
class VerifyNhlHtmlPlayByPlay
{
    public const PARTICIPANT_EVIDENCE_VERSION = 'html_on_ice_v1';

    public function __construct(
        private readonly NhlHtmlPbpReportLocator $locator,
        private readonly NhlHtmlPbpReportParser $parser,
        private readonly NhlValidationTroubleshootingExporter $troubleshootingExporter
    ) {
    }

    /**
     * Verify one game and return the number of parsed HTML events.
     */
    public function verify(int $gameId): int
    {
        $reportUrls = $this->locator->reportUrls($gameId);
        $sourceUrl = $reportUrls['playByPlay'] ?? null;

        if ($sourceUrl === null) {
            $this->storeHtmlSourceStatus(
                $gameId,
                NhlGameSourceStatus::STATUS_EMPTY,
                '',
                'missing_play_by_play_report',
                ['report_urls' => $reportUrls]
            );
            $this->clearValidation($gameId);

            return 0;
        }

        try {
            $html = Http::timeout(30)->accept('text/html')->get($sourceUrl)->throw()->body();
        } catch (\Throwable $throwable) {
            $this->storeHtmlSourceStatus(
                $gameId,
                NhlGameSourceStatus::STATUS_UNAVAILABLE,
                $sourceUrl,
                'html_pbp_fetch_failed',
                ['message' => $throwable->getMessage()]
            );

            $this->clearValidation($gameId);

            return 0;
        }

        try {
            $htmlEvents = $this->parser->parse($html);
        } catch (\Throwable $throwable) {
            $this->storeHtmlSourceStatus(
                $gameId,
                NhlGameSourceStatus::STATUS_UNAVAILABLE,
                $sourceUrl,
                'html_pbp_parse_failed',
                ['message' => $throwable->getMessage()]
            );

            $this->clearValidation($gameId);

            return 0;
        }

        $this->storeHtmlSourceStatus(
            $gameId,
            $htmlEvents === [] ? NhlGameSourceStatus::STATUS_EMPTY : NhlGameSourceStatus::STATUS_AVAILABLE,
            $sourceUrl,
            $htmlEvents === [] ? 'html_pbp_no_events' : null,
            ['events_count' => count($htmlEvents), 'report_sha256' => hash('sha256', $html)]
        );

        if ($htmlEvents === []) {
            $this->clearValidation($gameId);

            return 0;
        }

        $apiEvents = PlayByPlay::query()
            ->where('nhl_game_id', $gameId)
            ->orderBy('seconds_in_game')
            ->orderBy('sort_order')
            ->get();

        $context = $this->comparisonContext($gameId, $apiEvents, $htmlEvents);
        $context['report_sha256'] = hash('sha256', $html);
        $htmlToiShifts = $this->htmlToiShifts($reportUrls, $context);
        $mismatches = $this->compareAndEnrich($apiEvents, $htmlEvents, $sourceUrl, $htmlToiShifts, $context);
        app(NhlEventRosterAttribution::class)->captureExclusions($gameId);

        if ($mismatches === []) {
            $this->persistValidation($gameId, NhlGameValidation::STATUS_APPROVED, []);
        } else {
            $this->clearValidation($gameId);
        }

        return count($htmlEvents);
    }

    /**
     * Compare source rows and write contextual player positions.
     *
     * @param \Illuminate\Support\Collection<int,PlayByPlay> $apiEvents
     * @param array<int,array<string,mixed>> $htmlEvents
     * @param array<int,array<string,mixed>> $htmlToiShifts
     * @param array<string,mixed> $context Game-local indexes, never shared across calls.
     * @return array<int,array<string,mixed>>
     */
    private function compareAndEnrich(
        \Illuminate\Support\Collection $apiEvents,
        array $htmlEvents,
        string $sourceUrl,
        array $htmlToiShifts,
        array $context
    ): array {
        $mismatches = [];
        $matchedApiEventKeys = [];
        $positions = [];
        $participantEvidence = [];
        $apiCounts = $apiEvents->countBy(fn ($event) => $this->participantMatchKey($event->period, $event->time_in_period, $event->type_desc_key));
        $htmlCounts = collect($htmlEvents)->countBy(fn ($event) => $this->participantMatchKey($event['period'] ?? 0, $event['time_in_period'] ?? '', $event['type'] ?? ''));

        foreach ($htmlEvents as $htmlEvent) {
            $apiEvent = $this->matchApiEvent($apiEvents, $htmlEvent, $matchedApiEventKeys);
            $uniqueIdentity = false;
            $identityMatch = match ($htmlEvent['type'] ?? null) {
                'penalty' => 'penaltyRowMatches', 'hit' => 'hitRowMatches', default => null,
            };
            if ($identityMatch !== null) {
                $identityCandidates = $apiEvents->filter(fn (PlayByPlay $event): bool => NhlHtmlPbpReportParser::{$identityMatch}(
                    $event, $htmlEvent, $context['penalty_players'], $context['team_ids']));
                if ($identityCandidates->count() === 1) {
                    $candidate = $identityCandidates->first();
                    $reportMatches = collect($htmlEvents)->filter(fn (array $row): bool => NhlHtmlPbpReportParser::{$identityMatch}(
                        $candidate, $row, $context['penalty_players'], $context['team_ids']));
                    if ($reportMatches->count() === 1 && ! isset($matchedApiEventKeys[$this->apiEventKey($candidate)])) {
                        $apiEvent = $candidate;
                        $uniqueIdentity = true;
                    }
                }
            }

            if (! $apiEvent) {
                $mismatches[] = $this->mismatch('event_missing_in_api', NhlPbpSourceMismatch::SEVERITY_HIGH, null, $htmlEvent, $sourceUrl);
                continue;
            }

            $matchedApiEventKeys[$this->apiEventKey($apiEvent)] = true;

            $eventMismatches = $this->fieldMismatches($apiEvent, $htmlEvent, $sourceUrl);
            $mismatches = [...$mismatches, ...$eventMismatches];

            if ($this->isPenaltyShotAttemptEvent($apiEvent, $htmlEvent)) {
                continue;
            }

            $resolvedHtmlPlayers = $this->resolvedHtmlOnIcePlayers($htmlEvent, $context);
            $key = $this->participantMatchKey($apiEvent->period, $apiEvent->time_in_period, $apiEvent->type_desc_key);
            $uniqueParticipants = ($htmlEvent['type'] ?? null) === 'penalty' ? $uniqueIdentity
                : ($uniqueIdentity || (($apiCounts[$key] ?? 0) === 1 && ($htmlCounts[$key] ?? 0) === 1)
                    || $this->sameClockRosterAgrees($apiEvent, $htmlEvents, $apiCounts[$key] ?? 0, $context));
            if ($eventMismatches === [] && $uniqueParticipants) {
                $evidence = $this->participantEvidence($apiEvent, $htmlEvent, $resolvedHtmlPlayers, $sourceUrl, $context);
                if ($evidence !== null) {
                    $participantEvidence[(int) $apiEvent->id] = $evidence;
                }
            }

            $this->collectPositions($apiEvent, $resolvedHtmlPlayers, $context, $positions);
            $onIceMismatch = $this->onIceMismatch(
                $apiEvent,
                $htmlEvent,
                $resolvedHtmlPlayers,
                $sourceUrl,
                $htmlToiShifts,
                $context
            );

            if ($onIceMismatch !== null) {
                $mismatches[] = $onIceMismatch;
            }
        }

        $this->writePositions($positions);
        $this->writeParticipantEvidence($apiEvents, $participantEvidence);

        return $mismatches;
    }

    /** Stable identity for one provider event, independent of derived strength and verification metadata. */
    public static function participantFingerprint(object $event): string
    {
        $metadata = $event->metadata ?? [];
        $metadata = is_string($metadata) ? (json_decode($metadata, true) ?: []) : $metadata;
        $identity = [];
        foreach (['id', 'nhl_game_id', 'nhl_event_id', 'period', 'period_type', 'time_in_period',
            'seconds_in_game', 'sort_order', 'type_desc_key', 'event_owner_team_id', 'situation_code'] as $field) {
            $identity[$field] = isset($event->{$field}) ? (string) $event->{$field} : null;
        }
        if ($event->type_desc_key === 'penalty') {
            $identity['committed_by_player_id'] = isset($event->committed_by_player_id) ? (string) $event->committed_by_player_id : null;
        }
        $identity['provider_event'] = $metadata['event'] ?? null;

        return hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
    }

    /** Fingerprint the game's jersey-to-canonical-player mapping, not the derived event links. */
    public static function participantRosterFingerprint(iterable $rows): string
    {
        $identities = [];
        foreach ($rows as $row) {
            $identities[] = [(int) $row->nhl_team_id, (int) $row->sweater_number, (int) $row->nhl_player_id];
        }
        sort($identities);

        return hash('sha256', json_encode($identities, JSON_THROW_ON_ERROR));
    }

    /** Normalize the matching fields without treating ambiguous same-clock source rows as unique. */
    private function participantMatchKey(mixed $period, mixed $clock, mixed $type): string
    {
        return (int) $period.':'.$this->normalizeClock((string) $clock).':'.(string) $type;
    }

    /**
     * Retain independent, fully resolved provider rosters even when saved links disagree.
     *
     * @param array<string,mixed> $htmlEvent
     * @param \Illuminate\Support\Collection<int,array<string,mixed>> $players
     * @param array<string,mixed> $context
     * @return array<string,mixed>|null
     */
    private function participantEvidence(PlayByPlay $event, array $htmlEvent, \Illuminate\Support\Collection $players, string $url, array $context): ?array
    {
        if ($this->skipsOnIceComparison($event) || $event->period_type === 'SO'
            || (int) $event->period <= 0 || $event->seconds_in_game === null
            || empty($context['boundary_players'][(int) $event->seconds_in_game])
            || $players->isEmpty() || $players->count() !== count($htmlEvent['on_ice_players'] ?? [])
            || $players->count() !== $this->htmlIdentityCandidates($htmlEvent)->count()) {
            return null;
        }
        $roster = [];
        foreach ($players as $player) {
            $id = (int) $player['nhl_player_id'];
            $team = $context['team_ids'][strtoupper((string) $player['team_abbrev'])] ?? null;
            if ($team === null || isset($roster[$id]) || ($context['participant_teams'][$id] ?? null) !== $team) {
                return null;
            }
            $roster[$id] = ['nhl_player_id' => $id, 'team_id' => $team];
        }
        $counts = collect($roster)->countBy('team_id');
        $game = $context['game'];
        if ($game === null || ! NhlHtmlPbpReportParser::rosterCountsMatchSituation(
            $event, $counts->all(), (int) $game->home_team_id, (int) $game->away_team_id
        )) {
            return null;
        }
        if (! NhlHtmlPbpReportParser::penaltyRosterMatchesExposure($event, array_keys($roster), $context['raw_shifts'] ?? [])) {
            return null;
        }
        ksort($roster, SORT_NUMERIC);

        return ['version' => self::PARTICIPANT_EVIDENCE_VERSION, 'game_id' => (int) $event->nhl_game_id,
            'event_id' => (int) $event->id, 'fingerprint' => self::participantFingerprint($event),
            'source_url' => $url, 'report_sha256' => $context['report_sha256'],
            'roster_fingerprint' => $context['roster_fingerprint'],
            'checked_at' => now()->toIso8601String(), 'players' => array_values($roster)];
    }

    /**
     * Repeated same-clock attempts may share roster proof only when every report row agrees.
     * This proves participants, not a fabricated one-to-one event-number correspondence.
     *
     * @param array<int,array<string,mixed>> $htmlEvents
     * @param array<string,mixed> $context
     */
    private function sameClockRosterAgrees(PlayByPlay $event, array $htmlEvents, int $apiCount, array $context): bool
    {
        if ($apiCount < 2 || ! in_array($event->type_desc_key, ['goal', 'shot-on-goal', 'missed-shot', 'blocked-shot'], true)) {
            return false;
        }
        $key = $this->participantMatchKey($event->period, $event->time_in_period, $event->type_desc_key);
        $rows = array_filter($htmlEvents, fn ($row) => $this->participantMatchKey(
            $row['period'] ?? 0, $row['time_in_period'] ?? '', $row['type'] ?? '') === $key);
        if (count($rows) !== $apiCount) {
            return false;
        }
        $roster = null;
        foreach ($rows as $row) {
            $players = $this->resolvedHtmlOnIcePlayers($row, $context);
            if ($this->participantEvidence($event, $row, $players, 'same-clock-proof', $context) === null) {
                return false;
            }
            $ids = $players->pluck('nhl_player_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            if ($roster !== null && $roster !== $ids) {
                return false;
            }
            $roster = $ids;
        }

        return $roster !== null;
    }

    /**
     * Merge bounded metadata writes under row locks; clear obsolete confirmations on unmatched events.
     *
     * @param \Illuminate\Support\Collection<int,PlayByPlay> $events
     * @param array<int,array<string,mixed>> $evidence
     */
    private function writeParticipantEvidence(\Illuminate\Support\Collection $events, array $evidence): void
    {
        foreach ($events->chunk(200) as $chunk) {
            DB::transaction(function () use ($chunk, $evidence): void {
                $snapshots = $chunk->keyBy('id');
                $rows = [];
                $current = DB::table('play_by_plays')->where('nhl_game_id', $chunk->first()->nhl_game_id)
                    ->whereIn('id', $chunk->pluck('id'))->whereNull('withdrawn_at')->orderBy('id')->lockForUpdate()->get();
                foreach ($current as $event) {
                    if (self::participantFingerprint($event) !== self::participantFingerprint($snapshots[$event->id])) {
                        continue;
                    }
                    $metadata = is_string($event->metadata) ? (json_decode($event->metadata, true) ?: []) : ($event->metadata ?? []);
                    $previous = $metadata;
                    unset($metadata['html_on_ice']);
                    if (isset($evidence[$event->id])) {
                        $metadata['html_on_ice'] = $evidence[$event->id];
                    }
                    if ($metadata !== $previous) {
                        $rows[] = ['id' => $event->id, 'nhl_game_id' => $event->nhl_game_id,
                            'nhl_event_id' => $event->nhl_event_id, 'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
                            'created_at' => $event->created_at, 'updated_at' => $event->updated_at];
                    }
                }
                if ($rows !== []) {
                    DB::table('play_by_plays')->upsert($rows, ['id'], ['metadata']);
                }
            });
        }
    }

    /**
     * Match a parsed HTML event to one imported API PBP row.
     *
     * @param \Illuminate\Support\Collection<int,PlayByPlay> $apiEvents
     * @param array<string,mixed> $htmlEvent
     * @param array<string,bool> $matchedApiEventKeys
     */
    private function matchApiEvent(\Illuminate\Support\Collection $apiEvents, array $htmlEvent, array $matchedApiEventKeys = []): ?PlayByPlay
    {
        $period = (int) ($htmlEvent['period'] ?? 0);
        $time = $this->normalizeClock((string) ($htmlEvent['time_in_period'] ?? ''));
        $type = (string) ($htmlEvent['type'] ?? '');

        $availableApiEvents = $apiEvents->reject(
            fn (PlayByPlay $event): bool => isset($matchedApiEventKeys[$this->apiEventKey($event)])
        );

        $matches = $availableApiEvents->filter(fn (PlayByPlay $event): bool => (
            (int) $event->period === $period
            && $this->normalizeClock((string) $event->time_in_period) === $time
        ));

        $typeMatches = $matches->filter(
            fn (PlayByPlay $event): bool => $this->eventTypesMatch($event, $type)
        );

        if ($typeMatches->count() === 1) {
            return $typeMatches->first();
        }

        if ($typeMatches->count() > 1) {
            $challengeMatch = $this->sameClockStoppageMatch($typeMatches, $htmlEvent);

            if ($challengeMatch instanceof PlayByPlay) {
                return $challengeMatch;
            }

            return $typeMatches->first();
        }

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /**
     * Stable identity for marking one API event as consumed by one HTML row.
     */
    private function apiEventKey(PlayByPlay $event): string
    {
        if ($event->getKey() !== null) {
            return 'id:' . $event->getKey();
        }

        return implode(':', [
            'event',
            (string) $event->nhl_event_id,
            (string) $event->sort_order,
            (string) $event->period,
            (string) $event->time_in_period,
            (string) $event->type_desc_key,
        ]);
    }

    /**
     * Return field-level mismatches for a matched event.
     *
     * @param array<string,mixed> $htmlEvent
     * @return array<int,array<string,mixed>>
     */
    private function fieldMismatches(PlayByPlay $apiEvent, array $htmlEvent, string $sourceUrl): array
    {
        $mismatches = [];

        foreach (['period', 'time_in_period', 'type_desc_key'] as $field) {
            $htmlField = $field === 'type_desc_key' ? 'type' : $field;

            if ($field === 'time_in_period') {
                $apiValue = $this->normalizeClock((string) $apiEvent->{$field});
                $htmlValue = $this->normalizeClock((string) ($htmlEvent[$htmlField] ?? ''));
            } else {
                $apiValue = (string) $apiEvent->{$field};
                $htmlValue = (string) ($htmlEvent[$htmlField] ?? '');
            }

            if ($field === 'type_desc_key' && $this->eventTypesMatch($apiEvent, $htmlValue)) {
                continue;
            }

            if ($apiValue !== $htmlValue) {
                $mismatches[] = $this->mismatch(
                    $field === 'type_desc_key' ? 'event_type_mismatch' : 'event_clock_mismatch',
                    NhlPbpSourceMismatch::SEVERITY_HIGH,
                    $apiEvent,
                    $htmlEvent,
                    $sourceUrl
                );
            }
        }

        return $mismatches;
    }

    private function eventTypesMatch(PlayByPlay $event, string $htmlType): bool
    {
        $apiType = (string) $event->type_desc_key;

        if ($apiType === $htmlType) {
            return true;
        }

        return $this->isShootoutAttempt($event)
            && $apiType === 'failed-shot-attempt'
            && $htmlType === 'missed-shot';
    }

    private function isShootoutAttempt(PlayByPlay $event): bool
    {
        return (string) $event->period_type === 'SO' || (int) $event->period >= 5;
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

    /**
     * Pick the right same-clock stoppage when NHL records a challenge as multiple presentation rows.
     *
     * @param \Illuminate\Support\Collection<int,PlayByPlay> $matches
     * @param array<string,mixed> $htmlEvent
     */
    private function sameClockStoppageMatch(\Illuminate\Support\Collection $matches, array $htmlEvent): ?PlayByPlay
    {
        if (($htmlEvent['type'] ?? null) !== 'stoppage') {
            return null;
        }

        $description = strtolower((string) ($htmlEvent['description'] ?? ''));
        $wantsChallenge = str_contains($description, 'chlg') || str_contains($description, 'challenge');
        $wantsTvTimeout = str_contains($description, 'tv timeout');

        if ($wantsChallenge) {
            return $matches->first(function (PlayByPlay $event): bool {
                $details = $event->metadata['details'] ?? [];
                $reason = strtolower((string) ($details['reason'] ?? ''));
                $secondaryReason = strtolower((string) ($details['secondaryReason'] ?? ''));

                return str_contains($reason, 'chlg') || str_contains($secondaryReason, 'chlg');
            });
        }

        if ($wantsTvTimeout) {
            return $matches->first(function (PlayByPlay $event): bool {
                $details = $event->metadata['details'] ?? [];
                $reason = strtolower((string) ($details['reason'] ?? ''));
                $secondaryReason = strtolower((string) ($details['secondaryReason'] ?? ''));

                return str_contains($reason, 'tv-timeout') || str_contains($secondaryReason, 'tv-timeout');
            });
        }

        if (! str_contains($description, 'official')) {
            return null;
        }

        return $matches->first(function (PlayByPlay $event): bool {
            $details = $event->metadata['details'] ?? [];
            $reason = strtolower((string) ($details['reason'] ?? ''));

            return str_contains($reason, 'referee') || str_contains($reason, 'linesman') || str_contains($reason, 'official');
        });
    }

    /**
     * Penalty-shot attempts are tracked as events, but not as normal on-ice unit events.
     *
     * @param array<string,mixed> $htmlEvent
     */
    private function isPenaltyShotAttemptEvent(PlayByPlay $event, array $htmlEvent): bool
    {
        if (! in_array((string) $event->type_desc_key, ['shot-on-goal', 'goal', 'missed-shot'], true)) {
            return false;
        }

        $metadata = is_array($event->metadata) ? $event->metadata : [];

        return ($metadata['is_penalty_shot_attempt'] ?? false) === true
            || (string) $event->desc_key === 'penalty-shot-attempt'
            || str_contains(strtolower((string) ($htmlEvent['description'] ?? '')), 'penalty shot');
    }

    /**
     * Collect each linked shift/player once; the last matching HTML position wins.
     *
     * @param array<string,mixed> $context
     * @param array<string,array<string,mixed>> $positions
     */
    private function collectPositions(PlayByPlay $apiEvent, \Illuminate\Support\Collection $players, array $context, array &$positions): void
    {
        foreach ($players as $player) {
            if (empty($player['position_code'])) {
                continue;
            }
            $playerId = (int) $player['player_id'];
            $shiftId = $context['position_shifts'][$apiEvent->id][$playerId] ?? null;
            if ($shiftId === null) {
                continue;
            }
            $positions[$shiftId.':'.$playerId] = [
                'unit_shift_id' => $shiftId, 'player_id' => $playerId, 'position_code' => $player['position_code'],
            ];
        }
    }

    /**
     * Bulk update natural keys without replacing row identities or creation timestamps.
     *
     * @param array<string,array<string,mixed>> $positions
     */
    private function writePositions(array $positions): void
    {
        $now = now();
        foreach (array_chunk(array_values($positions), 100) as $chunk) {
            $rows = array_map(fn (array $row): array => [...$row, 'created_at' => $now, 'updated_at' => $now], $chunk);
            DB::table('nhl_unit_shift_players')->upsert(
                $rows, ['unit_shift_id', 'player_id'], ['position_code', 'updated_at']
            );
        }
    }

    /**
     * Compare HTML on-ice IDs to linked unit-shift player IDs.
     *
     * @param array<string,mixed> $htmlEvent
     * @param \Illuminate\Support\Collection<int,array{player_id:int,nhl_player_id:int,position_code:string|null,sweater_number:int|null,team_abbrev:string|null,side:string|null,text:string|null}> $resolvedHtmlPlayers
     * @param array<int,array<string,mixed>> $htmlToiShifts
     * @param array<string,mixed> $context
     * @return array<string,mixed>|null
     */
    private function onIceMismatch(
        PlayByPlay $apiEvent,
        array $htmlEvent,
        \Illuminate\Support\Collection $resolvedHtmlPlayers,
        string $sourceUrl,
        array $htmlToiShifts,
        array $context
    ): ?array {
        if ($this->skipsOnIceComparison($apiEvent)) {
            return null;
        }

        $unresolvedPlayers = $this->htmlIdentityCandidates($htmlEvent)->count() - $resolvedHtmlPlayers->count();

        if ($unresolvedPlayers > 0) {
            return $this->mismatch(
                'on_ice_player_unresolved',
                NhlPbpSourceMismatch::SEVERITY_MEDIUM,
                $apiEvent,
                [
                    ...$htmlEvent,
                    'unresolved_on_ice_players' => $unresolvedPlayers,
                ],
                $sourceUrl
            );
        }

        $htmlIds = $resolvedHtmlPlayers
            ->pluck('nhl_player_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();

        if ($htmlIds === []) {
            return null;
        }

        $linkedPlayers = $context['event_players'][$apiEvent->id] ?? collect();
        $linkedIds = $linkedPlayers
            ->pluck('nhl_player_id')
            ->map(fn ($id): int => (int) $id)
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        if ($linkedIds === [] || $linkedIds === $htmlIds) {
            return null;
        }

        if ($this->isExactBoundaryOnIceMismatch($apiEvent, $htmlIds, $linkedIds, $context)) {
            return null;
        }

        if ($this->htmlToiResolvesOnIceMismatch($apiEvent, $htmlIds, $linkedIds, $htmlToiShifts)) {
            return null;
        }

        return $this->mismatch(
            'on_ice_player_mismatch',
            NhlPbpSourceMismatch::SEVERITY_MEDIUM,
            $apiEvent,
            [
                ...$htmlEvent,
                'resolved_html_on_ice_player_ids' => $htmlIds,
                'resolved_html_on_ice_players' => $resolvedHtmlPlayers->values()->all(),
                'linked_on_ice_player_ids' => $linkedIds,
                'linked_on_ice_players' => $linkedPlayers->values()->all(),
            ],
            $sourceUrl
        );
    }

    private function skipsOnIceComparison(PlayByPlay $event): bool
    {
        return in_array((string) $event->type_desc_key, ['period-end', 'game-end'], true);
    }

    /**
     * Shiftcharts do not consistently tell whether an exact-second line change happened before or after the event.
     *
     * @param array<int,int> $htmlIds
     * @param array<int,int> $linkedIds
     * @param array<string,mixed> $context
     */
    private function isExactBoundaryOnIceMismatch(PlayByPlay $apiEvent, array $htmlIds, array $linkedIds, array $context): bool
    {
        $eventSecond = $apiEvent->seconds_in_game;

        if ($eventSecond === null) {
            return false;
        }

        $differentPlayerIds = array_values(array_unique([
            ...array_diff($htmlIds, $linkedIds),
            ...array_diff($linkedIds, $htmlIds),
        ]));

        if ($differentPlayerIds === []) {
            return false;
        }

        $boundaryPlayerIds = array_keys($context['boundary_players'][(int) $eventSecond] ?? []);

        return $boundaryPlayerIds !== [] && array_diff($differentPlayerIds, $boundaryPlayerIds) === [];
    }

    /**
     * TV/TH TOI can arbitrate source disagreements when it independently supports HTML PBP.
     *
     * @param array<int,int> $htmlIds
     * @param array<int,int> $linkedIds
     * @param array<int,array<string,mixed>> $htmlToiShifts
     */
    private function htmlToiResolvesOnIceMismatch(
        PlayByPlay $apiEvent,
        array $htmlIds,
        array $linkedIds,
        array $htmlToiShifts
    ): bool {
        if ($htmlToiShifts === [] || $apiEvent->seconds_in_game === null) {
            return false;
        }

        $missingFromLinked = array_values(array_diff($htmlIds, $linkedIds));
        $extraInLinked = array_values(array_diff($linkedIds, $htmlIds));

        if ($missingFromLinked === [] && $extraInLinked === []) {
            return false;
        }

        $knownToiIds = collect($htmlToiShifts)
            ->pluck('nhl_player_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (array_diff([...$missingFromLinked, ...$extraInLinked], $knownToiIds) !== []) {
            return false;
        }

        $activeToiIds = collect($htmlToiShifts)
            ->filter(fn (array $shift): bool => (
                (int) ($shift['period'] ?? 0) === (int) $apiEvent->period
                && $this->htmlToiShiftContainsEvent($shift, $apiEvent, (int) $apiEvent->seconds_in_game)
            ))
            ->pluck('nhl_player_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (array_diff($missingFromLinked, $activeToiIds) !== []) {
            return false;
        }

        return array_intersect($extraInLinked, $activeToiIds) === [];
    }

    /**
     * @param array<string,mixed> $shift
     */
    private function htmlToiShiftContainsEvent(array $shift, PlayByPlay $apiEvent, int $eventSecond): bool
    {
        $start = (int) ($shift['start_game_seconds'] ?? 0);
        $end = (int) ($shift['end_game_seconds'] ?? 0);

        if ($start <= $eventSecond && $end > $eventSecond) {
            return true;
        }

        if (
            in_array((string) $apiEvent->type_desc_key, ['stoppage', 'penalty', 'goal', 'period-end', 'game-end'], true)
            && $end === $eventSecond
        ) {
            return true;
        }

        return false;
    }

    /**
     * Load game-local evidence once; keep all indexes local to this verification call.
     *
     * @param \Illuminate\Support\Collection<int,PlayByPlay> $apiEvents
     * @param array<int,array<string,mixed>> $htmlEvents
     * @return array<string,mixed>
     */
    private function comparisonContext(int $gameId, \Illuminate\Support\Collection $apiEvents, array $htmlEvents): array
    {
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)
            ->first(['home_team_id', 'home_team_abbrev', 'away_team_id', 'away_team_abbrev']);
        $teamIds = $game === null ? [] : [
            strtoupper((string) $game->home_team_abbrev) => (int) $game->home_team_id,
            strtoupper((string) $game->away_team_abbrev) => (int) $game->away_team_id,
        ];
        $boxscores = DB::table('nhl_boxscores')->where('nhl_game_id', $gameId)
            ->get(['nhl_team_id', 'sweater_number', 'nhl_player_id']);
        $jerseys = $boxscores->keyBy(fn (object $row): string => ((int) $row->nhl_team_id).':'.((int) $row->sweater_number));
        $penaltyPlayers = [];
        foreach ($teamIds as $abbrev => $teamId) {
            foreach ($boxscores->where('nhl_team_id', $teamId) as $box) {
                if ($box->sweater_number !== null) {
                    $penaltyPlayers[$abbrev][(int) $box->sweater_number] = (int) $box->nhl_player_id;
                }
            }
        }
        $explicitIds = collect($htmlEvents)->flatMap(fn (array $event) => $this->htmlIdentityCandidates($event))
            ->pluck('nhl_player_id')->map(fn ($id): int => (int) $id);
        $playerIds = DB::table('players')->whereIn('nhl_id', $boxscores->pluck('nhl_player_id')->merge($explicitIds)->filter()->unique())
            ->pluck('id', 'nhl_id');
        $shiftPlayers = DB::table('nhl_unit_shifts as us')
            ->join('nhl_units as units', 'units.id', '=', 'us.unit_id')
            ->join('nhl_unit_players as up', 'up.unit_id', '=', 'units.id')
            ->join('players', 'players.id', '=', 'up.player_id')->where('us.nhl_game_id', $gameId)
            ->orderBy('us.team_id')->orderBy('units.unit_type')->orderBy('players.nhl_id')
            ->get(['us.id as unit_shift_id', 'us.nhl_game_id', 'us.period', 'us.start_time', 'us.end_time',
                'us.start_game_seconds', 'us.end_game_seconds', 'us.seconds', 'us.team_id', 'us.team_abbrev',
                'units.id as unit_id', 'units.unit_type', 'up.player_id', 'players.nhl_id as nhl_player_id',
                'players.full_name', 'players.position', 'players.team_abbrev as player_team_abbrev'])
            ->map(fn (object $row): array => (array) $row);
        $byShift = $shiftPlayers->groupBy('unit_shift_id');
        $boundaries = [];
        foreach ($shiftPlayers as $player) {
            foreach (['start_game_seconds', 'end_game_seconds'] as $edge) {
                if (! empty($player['nhl_player_id'])) {
                    $boundaries[(int) $player[$edge]][(int) $player['nhl_player_id']] = true;
                }
            }
        }
        $links = DB::table('event_unit_shifts as eus')->join('nhl_unit_shifts as us', 'us.id', '=', 'eus.unit_shift_id')
            ->where('us.nhl_game_id', $gameId)->whereIn('eus.event_id', $apiEvents->pluck('id'))
            ->orderBy('eus.unit_shift_id')->orderBy('eus.id')->get(['eus.event_id', 'eus.unit_shift_id']);
        $eventPlayers = [];
        $positionShifts = [];
        foreach ($links as $link) {
            foreach ($byShift->get($link->unit_shift_id, collect()) as $player) {
                $eventPlayers[$link->event_id][] = ['event_id' => (int) $link->event_id, ...$player];
                $positionShifts[$link->event_id][(int) $player['player_id']] ??= (int) $link->unit_shift_id;
            }
        }
        foreach ($eventPlayers as &$players) {
            $players = collect($players)->sortBy([['team_id', 'asc'], ['unit_type', 'asc'], ['nhl_player_id', 'asc']])->values();
        }
        unset($players);

        return ['game' => $game, 'boxscores' => $boxscores, 'team_ids' => $teamIds, 'jerseys' => $jerseys,
            'penalty_players' => $penaltyPlayers,
            'roster_fingerprint' => self::participantRosterFingerprint($boxscores),
            'participant_teams' => $boxscores->mapWithKeys(fn ($row) => [(int) $row->nhl_player_id => (int) $row->nhl_team_id])->all(),
            'player_ids' => $playerIds, 'event_players' => $eventPlayers, 'position_shifts' => $positionShifts,
            'boundary_players' => $boundaries,
            'raw_shifts' => DB::table('nhl_shifts')->where('nhl_game_id', $gameId)
                ->get(['nhl_player_id', 'period', 'shift_start_seconds', 'shift_end_seconds'])];
    }

    /**
     * Resolve HTML on-ice jersey/position rows to local player IDs.
     *
     * @param array<string,mixed> $htmlEvent
     * @param array<string,mixed> $context
     * @return \Illuminate\Support\Collection<int,array{player_id:int,nhl_player_id:int,position_code:string|null,sweater_number:int|null,team_abbrev:string|null,side:string|null,text:string|null}>
     */
    private function resolvedHtmlOnIcePlayers(array $htmlEvent, array $context): \Illuminate\Support\Collection
    {
        $htmlPlayers = $this->htmlIdentityCandidates($htmlEvent);
        $teamIdsByAbbrev = $context['team_ids'];
        $nhlIdsByJersey = $context['jerseys'];
        $playerIdsByNhlId = $context['player_ids'];

        return $htmlPlayers
            ->map(function (array $player) use ($teamIdsByAbbrev, $nhlIdsByJersey, $playerIdsByNhlId): ?array {
                $nhlPlayerId = ! empty($player['nhl_player_id']) ? (int) $player['nhl_player_id'] : null;
                $teamId = $teamIdsByAbbrev[strtoupper((string) ($player['team_abbrev'] ?? ''))] ?? null;

                if ($nhlPlayerId === null && $teamId !== null && ! empty($player['sweater_number'])) {
                    $row = $nhlIdsByJersey->get($teamId.':'.((int) $player['sweater_number']));
                    $nhlPlayerId = $row !== null ? (int) $row->nhl_player_id : null;
                }

                $playerId = $nhlPlayerId !== null ? ($playerIdsByNhlId[(string) $nhlPlayerId] ?? null) : null;

                if (! $playerId) {
                    return null;
                }

                return [
                    'player_id' => (int) $playerId,
                    'nhl_player_id' => $nhlPlayerId,
                    'position_code' => isset($player['position_code']) ? (string) $player['position_code'] : null,
                    'sweater_number' => isset($player['sweater_number']) ? (int) $player['sweater_number'] : null,
                    'team_abbrev' => isset($player['team_abbrev']) ? (string) $player['team_abbrev'] : null,
                    'side' => isset($player['side']) ? (string) $player['side'] : null,
                    'text' => isset($player['text']) ? (string) $player['text'] : null,
                ];
            })
            ->filter()
            ->values();
    }

    /**
     * Return HTML players with enough information to identify a player.
     *
     * @param array<string,mixed> $htmlEvent
     * @return \Illuminate\Support\Collection<int,array<string,mixed>>
     */
    private function htmlIdentityCandidates(array $htmlEvent): \Illuminate\Support\Collection
    {
        return collect($htmlEvent['on_ice_players'] ?? [])
            ->filter(fn (array $player): bool => ! empty($player['nhl_player_id']) || (
                ! empty($player['team_abbrev']) && ! empty($player['sweater_number'])
            ))
            ->values();
    }

    /**
     * Parse TV/TH report shift windows for the game.
     *
     * @param array<string,string> $reportUrls
     * @param array<string,mixed> $context
     * @return array<int,array<string,mixed>>
     */
    private function htmlToiShifts(array $reportUrls, array $context): array
    {
        $game = $context['game'];

        if ($game === null) {
            return [];
        }

        $teamAbbrevsById = [
            (int) $game->away_team_id => strtoupper((string) $game->away_team_abbrev),
            (int) $game->home_team_id => strtoupper((string) $game->home_team_abbrev),
        ];
        $nhlIdsByTeamSweater = $context['boxscores']
            ->mapWithKeys(function (object $row) use ($teamAbbrevsById): array {
                $team = $teamAbbrevsById[(int) $row->nhl_team_id] ?? null;
                $sweater = (int) $row->sweater_number;
                $nhlPlayerId = (int) $row->nhl_player_id;

                if ($team === null || $sweater <= 0 || $nhlPlayerId <= 0) {
                    return [];
                }

                return [$team . ':' . $sweater => $nhlPlayerId];
            })
            ->all();

        return [
            ...$this->parseHtmlToiShifts(
                $this->fetchOptionalHtmlReport($reportUrls['toiAway'] ?? null),
                strtoupper((string) $game->away_team_abbrev),
                $nhlIdsByTeamSweater
            ),
            ...$this->parseHtmlToiShifts(
                $this->fetchOptionalHtmlReport($reportUrls['toiHome'] ?? null),
                strtoupper((string) $game->home_team_abbrev),
                $nhlIdsByTeamSweater
            ),
        ];
    }

    /**
     * @param array<string,int> $nhlIdsByTeamSweater
     * @return array<int,array<string,mixed>>
     */
    private function parseHtmlToiShifts(string $html, string $teamAbbrev, array $nhlIdsByTeamSweater): array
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
                    'nhl_player_id' => $nhlIdsByTeamSweater[$teamAbbrev . ':' . $sweater] ?? null,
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
     * Build a persisted mismatch row payload.
     *
     * @param array<string,mixed>|null $htmlEvent
     * @return array<string,mixed>
     */
    private function mismatch(
        string $type,
        string $severity,
        ?PlayByPlay $apiEvent,
        ?array $htmlEvent,
        string $sourceUrl
    ): array {
        return [
            'play_by_play_id' => $apiEvent?->id,
            'nhl_event_id' => $apiEvent?->nhl_event_id ?? ($htmlEvent['event_number'] ?? null),
            'mismatch_type' => $type,
            'severity' => $severity,
            'period' => $apiEvent?->period ?? ($htmlEvent['period'] ?? null),
            'time_in_period' => $apiEvent?->time_in_period ?? ($htmlEvent['time_in_period'] ?? null),
            'source_url' => $sourceUrl,
            'api_event' => $apiEvent ? $this->apiSnapshot($apiEvent) : null,
            'html_event' => $htmlEvent,
        ];
    }

    /**
     * Persist one validation header and replace its mismatch rows.
     *
     * @param array<int,array<string,mixed>> $mismatches
     */
    private function persistValidation(int $gameId, string $status, array $mismatches): NhlGameValidation
    {
        return DB::transaction(function () use ($gameId, $status, $mismatches): NhlGameValidation {
            $validation = NhlGameValidation::query()->updateOrCreate(
                [
                    'nhl_game_id' => $gameId,
                    'validation_type' => NhlGameValidation::TYPE_PBP_HTML_REPORT,
                ],
                [
                    'status' => $status,
                    'mismatch_count' => count($mismatches),
                    'checked_at' => now(),
                    'approved_at' => $status === NhlGameValidation::STATUS_APPROVED ? now() : null,
                    'approved_by' => null,
                    'resolution' => null,
                    'resolution_note' => null,
                ]
            );

            $validation->pbpSourceMismatches()->delete();

            foreach ($mismatches as $mismatch) {
                $validation->pbpSourceMismatches()->create($mismatch);
            }

            return $validation->refresh();
        });
    }

    /**
     * Remove non-blocking HTML PBP review rows from the actionable validation surface.
     */
    private function clearValidation(int $gameId): void
    {
        DB::transaction(function () use ($gameId): void {
            NhlGameValidation::query()
                ->where('nhl_game_id', $gameId)
                ->where('validation_type', NhlGameValidation::TYPE_PBP_HTML_REPORT)
                ->each(function (NhlGameValidation $validation): void {
                    $validation->pbpSourceMismatches()->delete();
                    $validation->delete();
                });
        });

        $this->troubleshootingExporter->deleteGameDirectory($gameId);
    }

    /**
     * Store HTML PBP source status.
     *
     * @param array<string,mixed> $details
     */
    private function storeHtmlSourceStatus(
        int $gameId,
        string $status,
        string $url,
        ?string $reason,
        array $details
    ): void {
        NhlGameSourceStatus::query()->updateOrCreate(
            [
                'nhl_game_id' => $gameId,
                'source' => NhlGameSourceStatus::SOURCE_HTML_PBP,
            ],
            [
                'status' => $status,
                'reason' => $reason,
                'url' => $url,
                'details' => $details,
                'checked_at' => now(),
            ]
        );
    }

    /**
     * Snapshot comparable API PBP fields.
     *
     * @return array<string,mixed>
     */
    private function apiSnapshot(PlayByPlay $event): array
    {
        return [
            'id' => $event->id,
            'nhl_event_id' => $event->nhl_event_id,
            'sort_order' => $event->sort_order,
            'period' => $event->period,
            'time_in_period' => $event->time_in_period,
            'type_desc_key' => $event->type_desc_key,
            'event_owner_team_id' => $event->event_owner_team_id,
            'scoring_player_id' => $event->scoring_player_id,
            'committed_by_player_id' => $event->committed_by_player_id,
            'shooting_player_id' => $event->shooting_player_id,
        ];
    }
}
