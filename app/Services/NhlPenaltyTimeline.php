<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Game-local penalty clocks, independent of goalie substitutions and raw skater counts. */
class NhlPenaltyTimeline
{
    public const VERSION = 'penalty_state_v1';

    private array $active = [];
    private array $waiting = [];
    private array $events = [];
    private array $frames = [];
    /** @var array<int,array> Invocation-local scheduled expiries, retained for one-second endpoint proof only. */
    private array $scheduledExpiries = [];
    private array $issues = [];
    private int $sequence = 0;
    private readonly NhlPbpEventNormalizer $normalizer;

    /**
     * Process active events without changing their provider identities.
     *
     * @param array<int,array> $manpowerEvidence Internal proof validated by forGame or processing-only acquisition.
     */
    public function __construct(
        private readonly Collection $plays,
        private readonly int $homeId,
        private readonly int $awayId,
        private readonly array $manpowerEvidence = [],
    ) {
        $this->normalizer = new NhlPbpEventNormalizer();
        $ordered = $plays->filter(fn ($play) => ($play->withdrawn_at ?? null) === null && ($play->period_type ?? null) !== 'SO')
            ->sortBy([['seconds_in_game', 'asc'], ['sort_order', 'asc'], ['id', 'asc']])->values();
        $groups = $ordered->where('type_desc_key', 'penalty')->groupBy(fn ($play) => ($play->period ?? 0).':'.($play->seconds_in_game ?? 'unknown'));
        if ($ordered->isEmpty() || $homeId <= 0 || $awayId <= 0 || $homeId === $awayId) {
            $this->issues['penalty_history_unconfirmed'] = true;
        }
        $first = $ordered->first();
        if ($first && $first->type_desc_key !== 'penalty' && (int) $first->seconds_in_game > 0
            && (in_array($first->strength ?? null, ['PP', 'PK'], true)
                || in_array($this->normalizer->manpowerStrength($first->situation_code ?? null, $homeId, $homeId, $awayId), ['PP', 'PK'], true))) {
            $this->issues['penalty_history_unconfirmed'] = true;
        }
        $this->frame(0);
        $expiryBoundary = null;
        $assessmentTransitions = [];
        foreach ($ordered as $index => $play) {
            if ($play->seconds_in_game === null) {
                $this->issues['missing_event_clock'] = true;
                continue;
            }
            $second = (int) $play->seconds_in_game;
            foreach (array_keys($this->scheduledExpiries) as $expiredAt) {
                if ($expiredAt < $second - 1) {
                    unset($this->scheduledExpiries[$expiredAt]);
                }
            }
            if (($expiryBoundary['second'] ?? null) !== $second) {
                $expiryBoundary = null;
            }
            $roundedGoal = $this->reconcileOpposingGoalExpiry($play, $ordered, $index);
            if ($roundedGoal !== null) {
                $assessmentTransitions[$roundedGoal['faceoff_event_id']] = [
                    'teams' => [$this->homeId => 'EV', $this->awayId => 'EV'],
                    'quality' => 'pass', 'issues' => [], 'expiry_adjustment' => $roundedGoal,
                ];
            }
            $this->advance(max(0, $second - 1));
            $beforeExpiry = $this->state();
            $expiring = [];
            foreach ($this->active as $team => $penalties) {
                foreach ($penalties as $penalty) {
                    if ($penalty['end'] === $second) {
                        $expiring[] = ['team' => (int) $team, 'penalty' => $penalty];
                    }
                }
            }
            $this->advance($second);
            $adjustment = $roundedGoal ?? $this->reconcileRoundedMinorExpiry($play, $ordered->get($index + 1));
            $state = $this->state();
            if ($expiring !== []) {
                $expiryBoundary = ['second' => $second, 'before' => $beforeExpiry, 'after' => $state, 'expiring' => $expiring];
            } elseif ($expiryBoundary !== null && $expiryBoundary['after'] === $state) {
                $beforeExpiry = $expiryBoundary['before'];
                $expiring = $expiryBoundary['expiring'];
            }
            $confirmation = $ordered->get($index + 1);
            $periodBoundary = false;
            if ($expiring !== []) {
                // A neutral whistle carries no new assessment or goal termination.
                // Keep the look-ahead bounded, and never skip either of those state changes.
                $ended = false;
                $confirmation = $ordered->slice($index + 1, 4)->first(function ($candidate) use ($play, $beforeExpiry, $state, $second, &$ended, &$periodBoundary): bool {
                    $boundary = (int) $play->period * 1200;
                    if ($second >= $boundary - 5 && (int) $candidate->seconds_in_game === $boundary
                        && $this->normalizer->manpowerStrength($candidate->situation_code ?? null, $this->homeId, $this->homeId, $this->awayId) === $state[$this->homeId]) {
                        if ($candidate->type_desc_key === 'period-end' && (int) $candidate->period === (int) $play->period) {
                            $ended = true;
                            return false;
                        }
                        if ($ended && $candidate->type_desc_key === 'period-start' && (int) $candidate->period === (int) $play->period + 1) {
                            $periodBoundary = true;
                            return false;
                        }
                    }
                    if ($candidate->type_desc_key === 'stoppage') {
                        return false;
                    }
                    // Several ordinary plays may share the rounded expiry clock.
                    // Skip only those independently agreeing with the same preceding state.
                    return ! ($beforeExpiry !== $state
                        && (int) $candidate->seconds_in_game === $second && (int) $candidate->period === (int) $play->period
                        && in_array($candidate->type_desc_key, ['faceoff', 'shot-on-goal', 'missed-shot', 'blocked-shot', 'hit', 'giveaway', 'takeaway'], true)
                        && ! $this->normalizer->isPenaltyShotAttempt($candidate)
                        && in_array((int) $candidate->event_owner_team_id, [$this->homeId, $this->awayId], true)
                        && preg_match('/^1[3-5][3-5]1$/', (string) ($candidate->situation_code ?? ''))
                        && $this->normalizer->manpowerStrength($candidate->situation_code, $this->homeId, $this->homeId, $this->awayId) === $beforeExpiry[$this->homeId]);
                });
            }
            $transition = $this->assessmentExpiryEndpoint($play, $ordered, $index, $beforeExpiry, $expiring,
                $groups->get(($play->period ?? 0).':'.$second, collect()));
            if ($transition !== null) {
                $assessmentTransitions[(int) $play->id] = $transition['penalty'];
                $assessmentTransitions[$transition['faceoff_id']] = $transition['faceoff'];
            }
            $endpoint = $this->settledPeriodStart($play, $ordered->get($index + 1), $state)
                ?? $this->emptyNetFinalRestart($play, $ordered, $index, $state)
                ?? $this->overtimeGoalExpiryEndpoint($play, $ordered, $index, $beforeExpiry, $state, $expiring)
                ?? $this->terminalGameExpiryEndpoint($play, $ordered, $index, $beforeExpiry, $state, $expiring)
                ?? $this->minorExpiryEndpoint($play, $confirmation, $beforeExpiry, $state, $expiring, $periodBoundary);
            $this->events[(int) $play->id] = $assessmentTransitions[(int) $play->id] ?? $endpoint ?? $this->eventState($play, $state);
            if ($adjustment !== null) {
                $this->events[(int) $play->id]['expiry_adjustment'] = $adjustment;
            }
            if ($play->type_desc_key === 'goal' && $this->events[(int) $play->id]['quality'] === 'pass'
                && ! $this->normalizer->isPenaltyShotAttempt($play)) {
                $owner = (int) $play->event_owner_team_id;
                $opponent = $owner === $this->homeId ? $this->awayId : $this->homeId;
                $expiredRelease = $this->roundedGoalExpiry($play, $ordered, $index);
                if ($expiredRelease !== null) {
                    $this->events[(int) $play->id]['goal_expiry_endpoint'] = $expiredRelease;
                }
                $continuation = $expiredRelease === null ? $this->equalSkaterGoalContinuation($play, $ordered, $index) : null;
                if ($continuation !== null) {
                    $this->events[(int) $play->id]['minor_continuation'] = $continuation;
                }
                if ($expiredRelease === null && $continuation === null && in_array($owner, [$this->homeId, $this->awayId], true) && ($state[$owner] ?? null) === 'PP') {
                    $minor = collect($this->active[$opponent] ?? [])->filter(fn ($penalty) => $penalty['minor'] && ! ($penalty['coincidental'] ?? false))
                        ->sortBy([['end', 'asc'], ['order', 'asc']])->keys()->first();
                    $release = $this->sourceConfirmedMinorRelease($play, $ordered, $index, $opponent);
                    if ($release !== null) {
                        $minor = $release['key'];
                        $this->events[(int) $play->id]['goal_release'] = $release['proof'];
                    }
                    if ($minor !== null) {
                        $this->finish($opponent, $minor, $second);
                        $this->startWaiting($opponent, $second);
                    }
                }
            }
            if ($play->type_desc_key === 'penalty') {
                $group = $groups->get(($play->period ?? 0).':'.$second, collect());
                // Apply the stoppage's assessments together, after its final penalty record.
                if ((int) $group->last()->id === (int) $play->id) {
                    $next = $ordered->slice($index + 1, 6)->first(fn ($candidate) => $candidate->type_desc_key !== 'stoppage');
                    $this->assess($group, $second, $next);
                }
            }
            if (in_array($play->type_desc_key, ['goal', 'penalty'], true)) {
                $expiryBoundary = null;
            }
            $this->frame($second);
        }
        $this->advance(max((int) $ordered->max('seconds_in_game'), 3600));
    }

    /** Load/reconcile only one game's derived strength fields through the canonical processing paths. */
    public static function reconcileGame(int $gameId): ?self
    {
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
        if ($game === null) {
            return null;
        }
        $plays = DB::table('play_by_plays')->where('nhl_game_id', $gameId)->whereNull('withdrawn_at')->get();

        return self::reconcilePlays($plays, $game);
    }

    /** Canonical processing entrypoint for an already loaded game; inspection uses forGame instead. */
    public static function reconcilePlays(Collection $plays, object $game): self
    {
        $id = (int) $game->nhl_game_id;
        if ($plays->contains(fn ($play) => (int) ($play->nhl_game_id ?? 0) !== $id)) {
            throw new \DomainException('Penalty state may only update its own game.');
        }
        $timeline = self::forGame($plays, $game)->corroborateManpower($game);
        $timeline->persist($id);

        return $timeline;
    }

    /** Inspect stored evidence without updating rows, cache, jobs or controls. */
    public static function inspectGame(int $gameId): ?self
    {
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
        if (! $game) {
            return null;
        }
        $plays = DB::table('play_by_plays')->where('nhl_game_id', $gameId)->whereNull('withdrawn_at')->get();

        return self::forGame($plays, $game);
    }

    /** Read saved corroboration against current sources; inspection never fetches reports or writes. */
    public static function forGame(Collection $plays, object $game, ?Collection $shifts = null): self
    {
        $proofs = [];
        foreach ($plays as $play) {
            $metadata = is_string($play->metadata ?? null) ? json_decode($play->metadata, true) : ($play->metadata ?? []);
            $proof = $metadata['penalty_state']['manpower_corroboration'] ?? null;
            if (is_array($proof)) {
                $proofs[(int) $play->id] = $proof;
            }
        }
        $trusted = [];
        if ($proofs !== []) {
            $id = (int) $game->nhl_game_id;
            $shifts ??= DB::table('nhl_shifts')->where('nhl_game_id', $id)->get();
            $boxes = DB::table('nhl_boxscores')->where('nhl_game_id', $id)->get();
            $source = DB::table('nhl_game_source_statuses')->where('nhl_game_id', $id)->where('source', 'html-toi')->first();
            $details = json_decode($source->details ?? '{}', true) ?: [];
            $reports = ($source->status ?? null) === 'available'
                ? self::manpowerReportSignature($details['manpower_reports'] ?? [], $game) : null;
            $rawSignature = self::manpowerRawSignature($shifts);
            $rosterSignature = VerifyNhlHtmlPlayByPlay::participantRosterFingerprint($boxes);
            foreach ($plays as $play) {
                $proof = $proofs[(int) $play->id] ?? null;
                if ($proof === null || $reports === null || ($proof['version'] ?? null) !== 'raw_manpower_v1'
                    || ($proof['game_id'] ?? null) !== $id || ($proof['event_id'] ?? null) !== (int) $play->id
                    || ($proof['event_fingerprint'] ?? null) !== VerifyNhlHtmlPlayByPlay::participantFingerprint($play)
                    || ($proof['raw_shift_signature'] ?? null) !== $rawSignature
                    || ($proof['roster_fingerprint'] ?? null) !== $rosterSignature
                    || ($proof['reports_signature'] ?? null) !== $reports) {
                    continue;
                }
                $population = self::manpowerPopulation($play, $game, $shifts, $boxes);
                if ($population !== null && self::sameManpowerIntervals($proof['intervals'] ?? null, $population)) {
                    $trusted[(int) $play->id] = $proof;
                }
            }
        }

        return new self($plays, (int) $game->home_team_id, (int) $game->away_team_id, $trusted);
    }

    /** Processing-only acquisition: independent full player intervals must match stored raw exposure. */
    private function corroborateManpower(object $game): self
    {
        $candidates = $this->plays->filter(function ($play): bool {
            $state = $this->forEvent((int) $play->id);

            return ($state['quality'] ?? null) === 'unknown'
                && ($state['issues'] ?? []) === ['penalty_state_manpower_disagreement']
                && in_array($play->type_desc_key, ['shot-on-goal', 'missed-shot', 'blocked-shot'], true)
                && in_array($state['teams'][$this->homeId] ?? null, ['PP', 'PK'], true);
        });
        if ($candidates->isEmpty()) {
            return $this;
        }
        $id = (int) $game->nhl_game_id;
        $raw = DB::table('nhl_shifts')->where('nhl_game_id', $id)->get();
        $boxes = DB::table('nhl_boxscores')->where('nhl_game_id', $id)->get();
        $populations = [];
        foreach ($candidates as $play) {
            $population = self::manpowerPopulation($play, $game, $raw, $boxes);
            if ($population !== null) {
                $populations[(int) $play->id] = $population;
            }
        }
        if ($populations === []) {
            return $this;
        }
        $playSignature = self::manpowerPlaySignature($this->plays);
        $model = \App\Models\NhlGame::where('nhl_game_id', $id)->firstOrFail();
        $independent = app(ImportNhlHtmlToiShifts::class)->readReports($model);
        $signature = self::manpowerReportSignature($independent['reports'], $game);
        if ($signature === null) {
            return $this;
        }
        $rawSignature = self::manpowerRawSignature($raw);
        $rosterSignature = VerifyNhlHtmlPlayByPlay::participantRosterFingerprint($boxes);
        if (self::manpowerRawSignature(DB::table('nhl_shifts')->where('nhl_game_id', $id)->get()) !== $rawSignature
            || VerifyNhlHtmlPlayByPlay::participantRosterFingerprint(DB::table('nhl_boxscores')->where('nhl_game_id', $id)->get()) !== $rosterSignature) {
            throw new \DomainException('NHL source intervals changed during manpower corroboration. Retry the game.');
        }
        $currentPlays = DB::table('play_by_plays')->where('nhl_game_id', $id)->whereNull('withdrawn_at')->get()->keyBy('id');
        if (self::manpowerPlaySignature($currentPlays) !== $playSignature) {
            throw new \DomainException('NHL event identity changed during manpower corroboration. Retry the game.');
        }
        $proofs = $this->manpowerEvidence;
        foreach ($candidates as $play) {
            $current = $currentPlays[(int) $play->id] ?? null;
            if ($current === null || $current->withdrawn_at !== null
                || VerifyNhlHtmlPlayByPlay::participantFingerprint($current) !== VerifyNhlHtmlPlayByPlay::participantFingerprint($play)) {
                continue;
            }
            $population = $populations[(int) $play->id] ?? null;
            $reported = self::manpowerPopulation($play, $game,
                collect($independent['rows'])->map(fn ($row) => (object) $row), $boxes);
            if ($population === null || $reported !== $population) {
                continue;
            }
            $proofs[(int) $play->id] = ['version' => 'raw_manpower_v1', 'game_id' => $id,
                'event_id' => (int) $play->id, 'event_fingerprint' => VerifyNhlHtmlPlayByPlay::participantFingerprint($play),
                'raw_shift_signature' => $rawSignature,
                'roster_fingerprint' => $rosterSignature,
                'reports_signature' => $signature, 'intervals' => $population];
        }
        $verified = new self($this->plays, $this->homeId, $this->awayId, $proofs);
        if (! $candidates->contains(fn ($play) => isset($verified->forEvent((int) $play->id)['manpower_corroboration']))) {
            return $this;
        }
        $source = \App\Models\NhlGameSourceStatus::where('nhl_game_id', $id)->where('source', 'html-toi')->first();
        \App\Models\NhlGameSourceStatus::updateOrCreate(['nhl_game_id' => $id, 'source' => 'html-toi'], [
            'status' => 'available', 'reason' => $source?->status === 'available' ? $source->reason : 'tv_th_corroboration',
            'url' => $source?->url ?? $independent['reports']['toiAway']['url'],
            'details' => [...($source?->details ?? []), 'manpower_reports' => $independent['reports']], 'checked_at' => now(),
        ]);

        return $verified;
    }

    /** Bind corroboration to both official game reports, with no arbitrary report URL acceptance. */
    private static function manpowerReportSignature(array $reports, object $game): ?string
    {
        if (! isset($game->season_id, $game->nhl_game_id)) {
            return null;
        }
        $identity = [];
        foreach (['toiAway' => 'TV', 'toiHome' => 'TH'] as $key => $prefix) {
            $url = 'https://www.nhl.com/scores/htmlreports/'.$game->season_id.'/'.$prefix.substr((string) $game->nhl_game_id, -6).'.HTM';
            if (($reports[$key]['url'] ?? null) !== $url
                || ! preg_match('/^[a-f0-9]{64}$/', (string) ($reports[$key]['sha256'] ?? ''))) {
                return null;
            }
            $identity[$key] = [$url, $reports[$key]['sha256']];
        }

        return hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
    }

    /** JSON object order is not evidence; preserve strict scalar types and ordered participant identity. */
    private static function sameManpowerIntervals(mixed $saved, array $current): bool
    {
        if (! is_array($saved) || ! array_is_list($saved)) {
            return false;
        }
        $normalized = [];
        foreach ([$saved, $current] as $index => $rows) {
            foreach ($rows as &$row) {
                if (! is_array($row)) {
                    return false;
                }
                ksort($row);
            }
            unset($row);
            $normalized[$index] = $rows;
        }

        return $normalized[0] === $normalized[1];
    }

    /** Exclude surrogate identities and observation clocks from the exact source-interval signature. */
    private static function manpowerRawSignature(Collection $shifts): string
    {
        $rows = $shifts->map(fn ($row) => [(int) $row->nhl_player_id, (int) $row->period,
            (string) $row->team_abbrev, (int) $row->shift_start_seconds, (int) $row->shift_end_seconds,
            (int) $row->shift_duration_seconds])->all();
        sort($rows);

        return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    /** Fence provider/penalty changes during processing-only report acquisition, ignoring derived annotations. */
    private static function manpowerPlaySignature(Collection $plays): string
    {
        $rows = $plays->filter(fn ($play) => ($play->withdrawn_at ?? null) === null)->map(function ($play): array {
            $row = [VerifyNhlHtmlPlayByPlay::participantFingerprint($play)];
            foreach (['duration', 'penalty_type_code', 'committed_by_player_id', 'scoring_player_id', 'shooting_player_id',
                'blocking_player_id', 'goalie_in_net_player_id', 'fo_winning_player_id', 'fo_losing_player_id'] as $field) {
                $row[] = isset($play->{$field}) ? (string) $play->{$field} : null;
            }

            return $row;
        })->all();
        sort($rows);

        return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    /** Strict interior membership only: rounded line changes, empty nets and unknown actors cannot corroborate. */
    private static function manpowerPopulation(object $play, object $game, Collection $shifts, Collection $boxes): ?array
    {
        if ((int) ($play->nhl_game_id ?? 0) !== (int) $game->nhl_game_id
            || ! in_array((int) $play->period, [1, 2, 3], true) || ($play->period_type ?? null) === 'SO'
            || ! in_array($play->type_desc_key, ['shot-on-goal', 'missed-shot', 'blocked-shot'], true)
            || ! preg_match('/^1[3-5][3-5]1$/', (string) $play->situation_code)
            || app(NhlPbpEventNormalizer::class)->isPenaltyShotAttempt($play)) {
            return null;
        }
        $participants = $boxes->keyBy('nhl_player_id');
        $population = $goalies = [];
        foreach ($shifts as $shift) {
            foreach (['nhl_game_id', 'nhl_player_id', 'period', 'shift_start_seconds', 'shift_end_seconds',
                'shift_duration_seconds', 'team_abbrev'] as $field) {
                if (! isset($shift->{$field})) {
                    return null;
                }
            }
            if ((int) $shift->period !== (int) $play->period) {
                continue;
            }
            $from = (int) $shift->shift_start_seconds;
            $to = (int) $shift->shift_end_seconds;
            $second = (int) $play->seconds_in_game;
            if ($to <= $from || $from > $second || $to < $second) {
                continue;
            }
            $id = (int) $shift->nhl_player_id;
            $box = $participants[$id] ?? null;
            $team = (int) ($box->nhl_team_id ?? 0);
            $abbrev = $team === (int) $game->home_team_id ? $game->home_team_abbrev : $game->away_team_abbrev;
            if ($from === $second || $to === $second || isset($population[$id]) || $box === null
                || $to - $from !== (int) $shift->shift_duration_seconds
                || ! in_array($team, [(int) $game->home_team_id, (int) $game->away_team_id], true)
                || (int) $shift->nhl_game_id !== (int) $game->nhl_game_id || $shift->team_abbrev !== $abbrev) {
                return null;
            }
            $position = strtoupper((string) $box->position);
            if (! in_array($position, ['G', 'C', 'L', 'R', 'LW', 'RW', 'F', 'D', 'LD', 'RD'], true)) {
                return null;
            }
            $population[$id] = ['nhl_player_id' => $id, 'team_id' => $team, 'period' => (int) $play->period,
                'start' => $from, 'end' => $to, 'goalie' => $position === 'G'];
            if ($position === 'G') {
                $goalies[$team][] = $id;
            }
        }
        $owner = (int) $play->event_owner_team_id;
        $opponent = $owner === (int) $game->home_team_id ? (int) $game->away_team_id : (int) $game->home_team_id;
        $shooter = $population[(int) ($play->shooting_player_id ?? 0)] ?? null;
        $goalie = (int) ($play->goalie_in_net_player_id ?? 0);
        $blocker = $population[(int) ($play->blocking_player_id ?? 0)] ?? null;
        if (count($goalies[(int) $game->home_team_id] ?? []) !== 1 || count($goalies[(int) $game->away_team_id] ?? []) !== 1
            || $shooter === null || $shooter['team_id'] !== $owner || $shooter['goalie']
            || ($goalie > 0 && $goalie !== $goalies[$opponent][0])
            || ($goalie === 0 && ($play->type_desc_key !== 'blocked-shot' || $blocker === null
                || $blocker['team_id'] !== $opponent || $blocker['goalie']))) {
            return null;
        }
        ksort($population, SORT_NUMERIC);

        return array_values($population);
    }

    /** Persist changed derived fields in batches; retain provider metadata and event clocks verbatim. */
    public function persist(int $gameId): void
    {
        if ($this->plays->contains(fn ($play) => (int) ($play->nhl_game_id ?? 0) !== $gameId)) {
            throw new \DomainException('Penalty state may only update its own game.');
        }
        $rows = [];
        foreach ($this->plays as $play) {
            $state = $this->events[(int) $play->id] ?? null;
            if (! $state || $this->normalizer->isPenaltyShotAttempt($play)) {
                continue;
            }
            $strength = $state['quality'] === 'pass' ? ($state['teams'][(int) $play->event_owner_team_id] ?? 'EV') : $play->strength;
            $metadata = $this->metadata($play);
            $marker = ['version' => self::VERSION, 'quality' => $state['quality'], 'issues' => $state['issues']];
            if (isset($state['expiry_endpoint'])) {
                $marker['expiry_endpoint'] = $state['expiry_endpoint'];
            }
            if (isset($state['expiry_adjustment'])) {
                $marker['expiry_adjustment'] = $state['expiry_adjustment'];
            }
            if (isset($state['goal_expiry_endpoint'])) {
                $marker['goal_expiry_endpoint'] = $state['goal_expiry_endpoint'];
            }
            if (isset($state['assessment_expiry_endpoint'])) {
                $marker['assessment_expiry_endpoint'] = $state['assessment_expiry_endpoint'];
            }
            if (isset($state['minor_continuation'])) {
                $marker['minor_continuation'] = $state['minor_continuation'];
            }
            if (isset($state['goal_release'])) {
                $marker['goal_release'] = $state['goal_release'];
            }
            if (isset($state['manpower_corroboration'])) {
                $marker['manpower_corroboration'] = $state['manpower_corroboration'];
            }
            if ($play->strength === $strength && ($metadata['penalty_state'] ?? null) === $marker) {
                continue;
            }
            $metadata['penalty_state'] = $marker;
            $rows[] = ['id' => $play->id, 'nhl_game_id' => $gameId, 'nhl_event_id' => $play->nhl_event_id,
                'strength' => $strength, 'metadata' => json_encode($metadata), 'created_at' => $play->created_at, 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('play_by_plays')->upsert($chunk, ['id'], ['strength', 'metadata', 'updated_at']);
        }
    }

    /**
     * Reconcile one rounded second only when a named 4v4 goal, settled faceoff and
     * following normal play prove the expiry of one opposing terminal minor.
     * Raw assessment clocks and all physical player intervals remain unchanged.
     *
     * @return array<string,int>|null Identity-bound derived boundary adjustment.
     */
    private function reconcileOpposingGoalExpiry(object $goal, Collection $ordered, int $index): ?array
    {
        if ($this->issues !== [] || $goal->type_desc_key !== 'goal' || $goal->situation_code !== '1441'
            || (int) ($goal->period ?? 0) < 1 || (int) $goal->period > 3
            || (int) ($goal->scoring_player_id ?? 0) <= 0 || (int) ($goal->goalie_in_net_player_id ?? 0) <= 0
            || ! in_array((int) $goal->event_owner_team_id, [$this->homeId, $this->awayId], true)
            || $this->normalizer->isPenaltyShotAttempt($goal)
            || count($this->active[$this->homeId] ?? []) !== 1 || count($this->active[$this->awayId] ?? []) !== 1
            || ! empty($this->waiting[$this->homeId]) || ! empty($this->waiting[$this->awayId])) {
            return null;
        }
        $second = (int) $goal->seconds_in_game;
        $candidate = null;
        foreach ([$this->homeId, $this->awayId] as $team) {
            foreach ($this->active[$team] as $key => $penalty) {
                if (! $penalty['minor'] || ($penalty['coincidental'] ?? false) || $penalty['remaining'] !== []
                    || ! is_numeric($penalty['player']) || (int) $penalty['player'] <= 0) {
                    return null;
                }
                if ($penalty['end'] === $second - 1) {
                    if ($candidate !== null) {
                        return null;
                    }
                    $candidate = ['team' => $team, 'key' => $key, 'penalty' => $penalty];
                } elseif ($penalty['end'] <= $second) {
                    return null;
                }
            }
        }
        if ($candidate === null) {
            return null;
        }
        $other = $candidate['team'] === $this->homeId ? $this->awayId : $this->homeId;
        $remaining = array_values($this->active[$other])[0];
        if ((int) $remaining['player'] === (int) $candidate['penalty']['player']) {
            return null;
        }
        $faceoff = $ordered->slice($index + 1, 4)->first(fn ($p) => $p->type_desc_key !== 'stoppage');
        if ($faceoff === null || $faceoff->type_desc_key !== 'faceoff' || $faceoff->situation_code !== '1441'
            || (int) $faceoff->seconds_in_game !== $second || (int) $faceoff->period !== (int) $goal->period
            || (int) ($faceoff->fo_winning_player_id ?? 0) <= 0 || (int) ($faceoff->fo_losing_player_id ?? 0) <= 0
            || $faceoff->fo_winning_player_id === $faceoff->fo_losing_player_id
            || ! in_array((int) $faceoff->event_owner_team_id, [$this->homeId, $this->awayId], true)) {
            return null;
        }
        $position = $ordered->search(fn ($p) => (int) $p->id === (int) $faceoff->id);
        $next = $ordered->slice($position + 1, 4)->first(fn ($p) => $p->type_desc_key !== 'stoppage');
        $code = $candidate['team'] === $this->homeId ? '1451' : '1541';
        if ($next === null || ! in_array($next->type_desc_key,
            ['faceoff', 'shot-on-goal', 'missed-shot', 'blocked-shot', 'hit', 'giveaway', 'takeaway'], true)
            || $next->situation_code !== $code || (int) $next->period !== (int) $goal->period
            || (int) $next->seconds_in_game <= $second || (int) $next->seconds_in_game > $second + 60
            || (int) $next->seconds_in_game >= $remaining['end']
            || ! in_array((int) $next->event_owner_team_id, [$this->homeId, $this->awayId], true)
            || $this->normalizer->isPenaltyShotAttempt($next)) {
            return null;
        }
        $this->active[$candidate['team']][$candidate['key']]['end'] = $second;

        return ['team_id' => $candidate['team'], 'penalty_player_id' => (int) $candidate['penalty']['player'],
            'scheduled_expiry_second' => $second - 1, 'effective_expiry_second' => $second,
            'goal_event_id' => (int) $goal->id, 'faceoff_event_id' => (int) $faceoff->id,
            'confirmation_event_id' => (int) $next->id];
    }

    /**
     * Resolve a one-second terminal-minor expiry only from a settled faceoff and the next play.
     *
     * @return array<string,int>|null Auditable derived adjustment; provider clocks remain untouched.
     */
    private function reconcileRoundedMinorExpiry(object $play, ?object $next): ?array
    {
        if ($this->issues !== [] || $play->type_desc_key !== 'faceoff' || $next === null
            || ! preg_match('/^1[3-5][3-5]1$/', (string) ($play->situation_code ?? ''))
            || (int) ($play->fo_winning_player_id ?? 0) <= 0 || (int) ($play->fo_losing_player_id ?? 0) <= 0
            || $play->fo_winning_player_id === $play->fo_losing_player_id
            || ! in_array((int) ($play->event_owner_team_id ?? 0), [$this->homeId, $this->awayId], true)
            || ! in_array((int) ($next->event_owner_team_id ?? 0), [$this->homeId, $this->awayId], true)
            || (int) ($play->period ?? 0) <= 0 || (int) $next->period !== (int) $play->period
            || ! in_array($next->type_desc_key, ['faceoff', 'shot-on-goal', 'missed-shot', 'blocked-shot', 'hit', 'giveaway', 'takeaway'], true)
            || ! empty($this->waiting[$this->homeId]) || ! empty($this->waiting[$this->awayId])) {
            return null;
        }
        $second = (int) $play->seconds_in_game;
        $nextSecond = (int) ($next->seconds_in_game ?? 0);
        $recorded = $this->normalizer->manpowerStrength($play->situation_code, $this->homeId, $this->homeId, $this->awayId);
        if ($recorded === $this->state()[$this->homeId] || $nextSecond <= $second || $nextSecond > $second + 60
            || $this->normalizer->manpowerStrength($next->situation_code ?? null, $this->homeId, $this->homeId, $this->awayId) !== $recorded) {
            return null;
        }
        $candidates = [];
        foreach ([$this->homeId, $this->awayId] as $team) {
            foreach ($this->active[$team] ?? [] as $key => $penalty) {
                if ($penalty['end'] === $second + 1 && $penalty['minor'] && $penalty['remaining'] === []
                    && is_numeric($penalty['player']) && (int) $penalty['player'] > 0) {
                    $candidates[] = ['team' => $team, 'key' => $key, 'penalty' => $penalty];
                } elseif ($penalty['end'] <= $nextSecond) {
                    // Another expiry or successive segment would make the confirmation ambiguous.
                    return null;
                }
            }
        }
        if (count($candidates) !== 1) {
            return null;
        }
        $candidate = $candidates[0];
        $home = count($this->active[$this->homeId] ?? []) - (int) ($candidate['team'] === $this->homeId);
        $away = count($this->active[$this->awayId] ?? []) - (int) ($candidate['team'] === $this->awayId);
        $afterExpiry = $home === $away ? 'EV' : ($home < $away ? 'PP' : 'PK');
        if ($afterExpiry !== $recorded) {
            return null;
        }
        $this->finish($candidate['team'], $candidate['key'], $second);

        return ['team_id' => $candidate['team'], 'penalty_player_id' => (int) $candidate['penalty']['player'],
            'scheduled_expiry_second' => $second + 1, 'effective_expiry_second' => $second,
            'faceoff_event_id' => (int) $play->id, 'confirmation_event_id' => (int) $next->id];
    }

    /**
     * Preserve a source-confirmed play at a terminal penalty's rounded expiry clock.
     * This changes that event only: exposure and the following play keep the expired state.
     *
     * @param array<int,string> $before Strength immediately before the scheduled expiry.
     * @param array<int,string> $after Strength after expiring the recorded clocks.
     * @param array<int,array{team:int,penalty:array}> $expiring Exact-clock expirations.
     * @return array<string,mixed>|null
     */
    private function minorExpiryEndpoint(object $play, ?object $next, array $before, array $after, array $expiring, bool $periodBoundary = false): ?array
    {
        $emptyNet = $next !== null && ($this->emptyNetExpiryConfirmed($play, $next, $expiring)
            || $this->shorthandedGoalExpiryConfirmed($play, $next, $expiring)
            || $this->emptyNetExpiryTransition($play, $next, $expiring));
        if ($this->issues !== [] || count($expiring) !== 1 || $before === $after || $next === null
            || ! empty($this->waiting[$this->homeId]) || ! empty($this->waiting[$this->awayId])
            || ! in_array($play->type_desc_key, ['faceoff', 'shot-on-goal', 'missed-shot', 'blocked-shot', 'goal', 'hit', 'giveaway', 'takeaway'], true)
            || ! in_array($next->type_desc_key, ['faceoff', 'shot-on-goal', 'missed-shot', 'blocked-shot', 'hit', 'giveaway', 'takeaway', 'goal', 'penalty', 'delayed-penalty'], true)
            || $this->normalizer->isPenaltyShotAttempt($play) || $this->normalizer->isPenaltyShotAttempt($next)
            || (int) ($play->period ?? 0) <= 0
            || ((int) ($next->period ?? 0) !== (int) $play->period && ! ($periodBoundary
                && (int) $next->period === (int) $play->period + 1 && (int) $next->period <= 3
                && empty($this->active[$this->homeId]) && empty($this->active[$this->awayId])
                && $next->type_desc_key === 'faceoff' && (int) $next->seconds_in_game === (int) $play->period * 1200
                && (int) ($next->fo_winning_player_id ?? 0) > 0 && (int) ($next->fo_losing_player_id ?? 0) > 0
                && $next->fo_winning_player_id !== $next->fo_losing_player_id))
            || ! in_array((int) ($play->event_owner_team_id ?? 0), [$this->homeId, $this->awayId], true)
            || ! in_array((int) ($next->event_owner_team_id ?? 0), [$this->homeId, $this->awayId], true)
            || (! $emptyNet && ! preg_match('/^1[3-5][3-5]1$/', (string) ($play->situation_code ?? '')))
            || (! $emptyNet && ! preg_match('/^1[3-5][3-5]1$/', (string) ($next->situation_code ?? '')))) {
            return null;
        }
        if ($next->type_desc_key === 'penalty' && ((int) ($next->duration ?? 0) !== 2
            || strtoupper((string) ($next->penalty_type_code ?? '')) !== 'MIN'
            || (int) ($next->committed_by_player_id ?? 0) <= 0)) {
            return null;
        }
        $second = (int) $play->seconds_in_game;
        $nextSecond = (int) ($next->seconds_in_game ?? -1);
        $penalty = $expiring[0]['penalty'];
        $terminalMajor = ! $penalty['minor'] && is_numeric($penalty['player']) && (int) $penalty['player'] > 0
            && empty($this->active[$this->homeId]) && empty($this->active[$this->awayId]);
        if ((! $penalty['minor'] && ! $terminalMajor) || $penalty['remaining'] !== [] || $nextSecond < $second
            || $this->normalizer->manpowerStrength($play->situation_code, $this->homeId, $this->homeId, $this->awayId) !== $before[$this->homeId]) {
            return null;
        }
        $remaining = [$this->homeId => count($this->active[$this->homeId] ?? []),
            $this->awayId => count($this->active[$this->awayId] ?? [])];
        foreach ($this->active as $team => $penalties) {
            foreach ($penalties as $active) {
                if ($active['end'] <= $nextSecond) {
                    // No assessments or terminations were skipped. A separate terminal
                    // named clock may expire before the next recorded ordinary play.
                    if ($active['remaining'] !== [] || ! is_numeric($active['player']) || (int) $active['player'] <= 0) {
                        return null;
                    }
                    $remaining[$team]--;
                }
            }
        }
        $expected = $remaining[$this->homeId] === $remaining[$this->awayId] ? 'EV'
            : ($remaining[$this->homeId] < $remaining[$this->awayId] ? 'PP' : 'PK');
        if ($this->normalizer->manpowerStrength($next->situation_code, $this->homeId, $this->homeId, $this->awayId) !== $expected) {
            return null;
        }

        return ['teams' => $before, 'quality' => 'pass', 'issues' => [], 'expiry_endpoint' => [
            'team_id' => $expiring[0]['team'], 'scheduled_expiry_second' => $second,
            'event_id' => (int) $play->id, 'confirmation_event_id' => (int) $next->id,
        ]];
    }

    /** Retain one named 4v3 overtime winner only when exact-clock terminal markers confirm expiry. */
    private function overtimeGoalExpiryEndpoint(object $goal, Collection $ordered, int $index,
        array $before, array $after, array $expiring): ?array
    {
        $owner = (int) ($goal->event_owner_team_id ?? 0);
        $periodEnd = $ordered->get($index + 1);
        $gameEnd = $ordered->get($index + 2);
        $penalty = $expiring[0]['penalty'] ?? null;
        if ($this->issues !== [] || $goal->type_desc_key !== 'goal' || (int) $goal->period !== 4
            || ($goal->period_type ?? null) !== 'OT' || (int) $goal->seconds_in_game <= 3600 || (int) $goal->seconds_in_game > 3900
            || ! in_array($owner, [$this->homeId, $this->awayId], true)
            || $goal->situation_code !== ($owner === $this->homeId ? '1341' : '1431')
            || (int) ($goal->scoring_player_id ?? 0) <= 0 || (int) ($goal->goalie_in_net_player_id ?? 0) <= 0
            || $this->normalizer->isPenaltyShotAttempt($goal) || count($expiring) !== 1 || $penalty === null
            || $expiring[0]['team'] === $owner || ! $penalty['minor'] || ($penalty['coincidental'] ?? false)
            || $penalty['remaining'] !== [] || ! is_numeric($penalty['player']) || (int) $penalty['player'] <= 0
            || ($before[$owner] ?? null) !== 'PP' || ($after[$owner] ?? null) !== 'EV'
            || ! empty($this->active[$this->homeId]) || ! empty($this->active[$this->awayId])
            || ! empty($this->waiting[$this->homeId]) || ! empty($this->waiting[$this->awayId])
            || $periodEnd === null || $gameEnd === null || $periodEnd->type_desc_key !== 'period-end'
            || $gameEnd->type_desc_key !== 'game-end' || $periodEnd->situation_code !== '1331'
            || ! in_array($gameEnd->situation_code, ['1331', '0440'], true) || $ordered->count() !== $index + 3) {
            return null;
        }
        foreach ([$periodEnd, $gameEnd] as $marker) {
            if ((int) $marker->period !== 4 || ($marker->period_type ?? null) !== 'OT'
                || (int) $marker->seconds_in_game !== (int) $goal->seconds_in_game || ! empty($marker->event_owner_team_id)) {
                return null;
            }
        }

        return ['teams' => $before, 'quality' => 'pass', 'issues' => [], 'expiry_endpoint' => [
            'team_id' => $expiring[0]['team'], 'scheduled_expiry_second' => (int) $goal->seconds_in_game,
            'event_id' => (int) $goal->id, 'confirmation_event_id' => (int) $gameEnd->id,
        ]];
    }

    /** Confirm a named shorthanded empty-net goal at one terminal minor's exact expiry. */
    private function shorthandedGoalExpiryConfirmed(object $goal, object $faceoff, array $expiring): bool
    {
        $owner = (int) ($goal->event_owner_team_id ?? 0);
        $penalty = $expiring[0]['penalty'] ?? null;

        return $goal->type_desc_key === 'goal' && (int) ($goal->period ?? 0) >= 1 && (int) $goal->period <= 3
            && in_array($owner, [$this->homeId, $this->awayId], true)
            && $goal->situation_code === ($owner === $this->homeId ? '0641' : '1460')
            && (int) ($goal->scoring_player_id ?? 0) > 0 && (int) ($goal->goalie_in_net_player_id ?? 0) === 0
            && count($expiring) === 1 && ($expiring[0]['team'] ?? null) === $owner
            && $penalty !== null && $penalty['minor'] && ! ($penalty['coincidental'] ?? false)
            && is_numeric($penalty['player']) && (int) $penalty['player'] > 0 && $penalty['remaining'] === []
            && empty($this->active[$this->homeId]) && empty($this->active[$this->awayId])
            && empty($this->waiting[$this->homeId]) && empty($this->waiting[$this->awayId])
            && $faceoff->type_desc_key === 'faceoff' && $faceoff->situation_code === '1551'
            && (int) $faceoff->period === (int) $goal->period
            && (int) $faceoff->seconds_in_game === (int) $goal->seconds_in_game
            && in_array((int) $faceoff->event_owner_team_id, [$this->homeId, $this->awayId], true)
            && (int) ($faceoff->fo_winning_player_id ?? 0) > 0 && (int) ($faceoff->fo_losing_player_id ?? 0) > 0
            && $faceoff->fo_winning_player_id !== $faceoff->fo_losing_player_id;
    }

    /** A same-clock named opening draw settles a stale administrative period-start population. */
    private function settledPeriodStart(object $play, ?object $next, array $state): ?array
    {
        if ($play->type_desc_key !== 'period-start' || $next === null || $this->issues !== []
            || (int) $play->period < 2 || (int) $play->period > 3
            || (int) $play->seconds_in_game !== ((int) $play->period - 1) * 1200
            || $next->type_desc_key !== 'faceoff' || (int) $next->seconds_in_game !== (int) $play->seconds_in_game
            || (int) $next->period !== (int) $play->period || $next->situation_code !== '1551'
            || (int) ($next->fo_winning_player_id ?? 0) <= 0 || (int) ($next->fo_losing_player_id ?? 0) <= 0
            || $next->fo_winning_player_id === $next->fo_losing_player_id
            || ! in_array((int) $next->event_owner_team_id, [$this->homeId, $this->awayId], true)
            || $state !== [$this->homeId => 'EV', $this->awayId => 'EV']
            || ! empty($this->active[$this->homeId]) || ! empty($this->active[$this->awayId])
            || ! empty($this->waiting[$this->homeId]) || ! empty($this->waiting[$this->awayId])) {
            return null;
        }

        return ['teams' => $state, 'quality' => 'pass', 'issues' => []];
    }

    /** Rule 16.2: confirm that an equal-skater empty-net goal did not release the existing minor. */
    private function equalSkaterGoalContinuation(object $goal, Collection $ordered, int $index): ?array
    {
        $owner = (int) $goal->event_owner_team_id;
        $other = $owner === $this->homeId ? $this->awayId : $this->homeId;
        $active = array_values($this->active[$other] ?? []);
        $minor = $active[0] ?? null;
        $second = (int) $goal->seconds_in_game;
        if ($this->issues !== [] || (int) $goal->period < 1 || (int) $goal->period > 3
            || ! in_array($owner, [$this->homeId, $this->awayId], true)
            || $goal->situation_code !== ($owner === $this->homeId ? '0551' : '1550')
            || (int) ($goal->scoring_player_id ?? 0) <= 0 || (int) ($goal->goalie_in_net_player_id ?? 0) !== 0
            || count($active) !== 1 || ! $minor['minor'] || $minor['remaining'] !== [] || ($minor['coincidental'] ?? false)
            || ! is_numeric($minor['player']) || (int) $minor['player'] <= 0 || $minor['end'] <= $second
            || ! empty($this->active[$owner]) || ! empty($this->waiting[$owner]) || ! empty($this->waiting[$other])) {
            return null;
        }
        $penalty = $ordered->get($index + 1);
        $faceoff = $ordered->get($index + 2);
        $next = $ordered->get($index + 3);
        if ($penalty === null || $penalty->type_desc_key !== 'penalty' || (int) $penalty->event_owner_team_id !== $owner
            || (int) $penalty->seconds_in_game !== $second || (int) $penalty->period !== (int) $goal->period
            || (int) $penalty->duration !== 2 || strtoupper((string) $penalty->penalty_type_code) !== 'MIN'
            || (int) ($penalty->committed_by_player_id ?? 0) <= 0
            || $penalty->committed_by_player_id === $minor['player'] || $this->normalizer->isPenaltyShotAttempt($penalty)
            || str_starts_with(strtolower((string) ($penalty->desc_key ?? '')), 'ps-')
            || $faceoff === null || $faceoff->type_desc_key !== 'faceoff' || $faceoff->situation_code !== '1441'
            || (int) $faceoff->seconds_in_game !== $second || (int) $faceoff->period !== (int) $goal->period
            || ! in_array((int) $faceoff->event_owner_team_id, [$this->homeId, $this->awayId], true)
            || (int) ($faceoff->fo_winning_player_id ?? 0) <= 0 || (int) ($faceoff->fo_losing_player_id ?? 0) <= 0
            || $faceoff->fo_winning_player_id === $faceoff->fo_losing_player_id
            || $next === null || ! in_array($next->type_desc_key, ['shot-on-goal', 'missed-shot', 'blocked-shot', 'hit', 'giveaway', 'takeaway'], true)
            || $next->situation_code !== '1441' || (int) $next->period !== (int) $goal->period
            || (int) $next->seconds_in_game <= $second || (int) $next->seconds_in_game >= min($minor['end'], $second + 61)
            || ! in_array((int) $next->event_owner_team_id, [$this->homeId, $this->awayId], true)
            || $this->normalizer->isPenaltyShotAttempt($next)) {
            return null;
        }

        $actorField = match ($next->type_desc_key) {
            'shot-on-goal', 'missed-shot', 'blocked-shot' => 'shooting_player_id',
            'hit' => 'hitting_player_id',
            default => 'nhl_player_id',
        };
        if ((int) ($next->{$actorField} ?? 0) <= 0) {
            return null;
        }

        return ['penalty_player_id' => (int) $minor['player'], 'expiry_second' => $minor['end'],
            'goal_event_id' => (int) $goal->id, 'assessment_event_id' => (int) $penalty->id,
            'faceoff_event_id' => (int) $faceoff->id, 'confirmation_event_id' => (int) $next->id];
    }

    /** Confirm a named terminal expiry across a goalie substitution without changing its clock. */
    private function emptyNetExpiryTransition(object $play, object $next, array $expiring): bool
    {
        $owner = (int) ($play->event_owner_team_id ?? 0);
        $penalty = $expiring[0]['penalty'] ?? null;
        if ($this->issues !== [] || count($expiring) !== 1 || $penalty === null || ! $penalty['minor']
            || $penalty['remaining'] !== [] || ($penalty['coincidental'] ?? false)
            || ! is_numeric($penalty['player']) || (int) $penalty['player'] <= 0
            || ! in_array($owner, [$this->homeId, $this->awayId], true)
            || (int) $play->period < 1 || (int) $play->period > 3 || (int) $next->period !== (int) $play->period
            || ! in_array((int) $next->event_owner_team_id, [$this->homeId, $this->awayId], true)
            || ! empty($this->active[$this->homeId]) || ! empty($this->active[$this->awayId])
            || ! empty($this->waiting[$this->homeId]) || ! empty($this->waiting[$this->awayId])
            || $this->normalizer->isPenaltyShotAttempt($play) || $this->normalizer->isPenaltyShotAttempt($next)) {
            return false;
        }
        $namedFaceoff = static fn ($p): bool => $p->type_desc_key === 'faceoff'
            && (int) ($p->fo_winning_player_id ?? 0) > 0 && (int) ($p->fo_losing_player_id ?? 0) > 0
            && $p->fo_winning_player_id !== $p->fo_losing_player_id;
        $second = (int) $play->seconds_in_game;
        if ($play->type_desc_key === 'goal') {
            return $expiring[0]['team'] !== $owner && (int) ($play->scoring_player_id ?? 0) > 0
                && (int) ($play->goalie_in_net_player_id ?? 0) > 0
                && $play->situation_code === ($owner === $this->homeId ? '1460' : '0641')
                && $namedFaceoff($next) && (int) $next->seconds_in_game === $second && $next->situation_code === '1551';
        }
        $ppHome = $expiring[0]['team'] === $this->awayId;

        return $namedFaceoff($play) && $play->situation_code === ($ppHome ? '1451' : '1541')
            && in_array($next->type_desc_key, ['shot-on-goal', 'missed-shot', 'blocked-shot'], true)
            && (int) ($next->shooting_player_id ?? 0) > 0 && (int) $next->seconds_in_game > $second
            && (int) $next->seconds_in_game <= $second + 60
            && in_array($next->situation_code, ['1560', '0651'], true);
    }

    /** Confirm a last-second restart without assuming a pulled goalie has been replaced. */
    private function emptyNetFinalRestart(object $play, Collection $ordered, int $index, array $state): ?array
    {
        $goal = $ordered->get($index - 1);
        $end = $ordered->get($index + 1);
        $finished = $ordered->get($index + 2);
        $code = $play->situation_code ?? '';
        if ($this->issues !== [] || $play->type_desc_key !== 'faceoff' || (int) $play->period !== 3
            || (int) $play->seconds_in_game !== 3599 || ! in_array($code, ['1550', '0551'], true)
            || ! in_array((int) $play->event_owner_team_id, [$this->homeId, $this->awayId], true)
            || (int) ($play->fo_winning_player_id ?? 0) <= 0 || (int) ($play->fo_losing_player_id ?? 0) <= 0
            || $play->fo_winning_player_id === $play->fo_losing_player_id
            || $state !== [$this->homeId => 'EV', $this->awayId => 'EV']
            || ! empty($this->active[$this->homeId]) || ! empty($this->active[$this->awayId])
            || ! empty($this->waiting[$this->homeId]) || ! empty($this->waiting[$this->awayId])
            || $goal === null || $goal->type_desc_key !== 'goal' || (int) $goal->period !== 3
            || (int) $goal->seconds_in_game !== 3599 || (int) ($goal->scoring_player_id ?? 0) <= 0
            || (int) ($goal->goalie_in_net_player_id ?? 0) !== 0
            || $this->normalizer->isPenaltyShotAttempt($goal)
            || (int) $goal->event_owner_team_id !== ($code === '1550' ? $this->awayId : $this->homeId)
            || $goal->situation_code !== ($code === '1550' ? '1560' : '0651')
            || $end === null || $end->type_desc_key !== 'period-end'
            || $finished === null || $finished->type_desc_key !== 'game-end'
            || $ordered->get($index + 3) !== null) {
            return null;
        }
        foreach ([$end, $finished] as $marker) {
            if ((int) $marker->period !== 3 || (int) $marker->seconds_in_game !== 3600
                || $marker->situation_code !== $code || ! empty($marker->event_owner_team_id)) {
                return null;
            }
        }

        return ['teams' => $state, 'quality' => 'pass', 'issues' => []];
    }

    /** Confirm a named empty-net attempt or turnover at one terminal minor's exact expiry. */
    private function emptyNetExpiryConfirmed(object $play, object $next, array $expiring): bool
    {
        $owner = (int) ($play->event_owner_team_id ?? 0);
        $penalty = $expiring[0]['penalty'] ?? null;
        $attempt = in_array($play->type_desc_key, ['shot-on-goal', 'missed-shot', 'blocked-shot'], true)
            && (int) ($play->shooting_player_id ?? 0) > 0;
        $settledAttempt = in_array($next->type_desc_key, ['shot-on-goal', 'missed-shot', 'blocked-shot'], true)
            && (int) ($next->shooting_player_id ?? 0) > 0;
        $turnoverGoal = $next->type_desc_key === 'goal' && (int) ($next->scoring_player_id ?? 0) > 0
            && (int) ($next->goalie_in_net_player_id ?? 0) === 0
            && (int) $next->event_owner_team_id === ($owner === $this->homeId ? $this->awayId : $this->homeId);
        $turnover = $play->type_desc_key === 'giveaway' && (int) ($play->nhl_player_id ?? 0) > 0
            && ($turnoverGoal || $settledAttempt)
            && (int) $next->seconds_in_game <= (int) $play->seconds_in_game + 5;
        if (count($expiring) !== 1 || $penalty === null || ! $penalty['minor'] || $penalty['remaining'] !== []
            || ! is_numeric($penalty['player']) || (int) $penalty['player'] <= 0
            || ! in_array($owner, [$this->homeId, $this->awayId], true) || $expiring[0]['team'] === $owner
            || ! in_array((int) ($play->period ?? 0), [1, 2, 3], true) || (int) $next->period !== (int) $play->period
            || (! $attempt && ! $turnover)
            || ! in_array($next->type_desc_key, ['goal', 'shot-on-goal', 'missed-shot', 'blocked-shot'], true)
            || (int) $next->seconds_in_game <= (int) $play->seconds_in_game
            || (int) $next->seconds_in_game > (int) $play->seconds_in_game + 60
            || ! empty($this->active[$this->homeId]) || ! empty($this->active[$this->awayId])) {
            return false;
        }

        $ordinaryEmptyAttack = $play->situation_code === ($owner === $this->homeId ? '1460' : '0641')
            && $next->situation_code === ($owner === $this->homeId ? '1560' : '0651');
        $penalizedEmptyNet = $turnover && $settledAttempt
            && $play->situation_code === ($owner === $this->homeId ? '0551' : '1550')
            && $next->situation_code === ($owner === $this->homeId ? '0651' : '1560');

        return $ordinaryEmptyAttack || $penalizedEmptyNet;
    }

    /**
     * Retain a final-second attempt only when both final markers witness one named minor's expiry.
     * The attacking goalie must remain absent; no penalty clock or positive exposure is extended.
     *
     * @param array<int,string> $before Strength before the exact scheduled expiry.
     * @param array<int,string> $after Strength after the exact scheduled expiry.
     * @param array<int,array{team:int,penalty:array}> $expiring Exact-clock expirations.
     * @return array<string,mixed>|null
     */
    private function terminalGameExpiryEndpoint(object $play, Collection $ordered, int $index, array $before, array $after, array $expiring): ?array
    {
        $periodEnd = $ordered->get($index + 1);
        $gameEnd = $ordered->get($index + 2);
        if ($this->issues !== [] || count($expiring) !== 1 || $before === $after
            || (int) $play->period !== 3 || (int) $play->seconds_in_game !== 3599
            || ! in_array($play->type_desc_key, ['shot-on-goal', 'missed-shot', 'blocked-shot'], true)
            || $this->normalizer->isPenaltyShotAttempt($play)
            || ! in_array((int) $play->event_owner_team_id, [$this->homeId, $this->awayId], true)
            || ! empty($this->active[$this->homeId]) || ! empty($this->active[$this->awayId])
            || ! empty($this->waiting[$this->homeId]) || ! empty($this->waiting[$this->awayId])
            || ! $expiring[0]['penalty']['minor'] || $expiring[0]['penalty']['remaining'] !== []
            || ! is_numeric($expiring[0]['penalty']['player']) || (int) $expiring[0]['penalty']['player'] <= 0
            || $periodEnd === null || $gameEnd === null
            || $periodEnd->type_desc_key !== 'period-end' || $gameEnd->type_desc_key !== 'game-end') {
            return null;
        }
        $code = $play->situation_code ?? '';
        $expected = $before[$this->homeId] === 'PP' ? '1460' : '0641';
        $settled = $before[$this->homeId] === 'PP' ? '1560' : '0651';
        if ($code !== $expected) {
            return null;
        }
        foreach ([$periodEnd, $gameEnd] as $marker) {
            if ((int) $marker->period !== 3 || (int) $marker->seconds_in_game !== 3600
                || $marker->situation_code !== $settled
                || $this->normalizer->manpowerStrength($marker->situation_code, $this->homeId, $this->homeId, $this->awayId) !== $after[$this->homeId]) {
                return null;
            }
        }

        return ['teams' => $before, 'quality' => 'pass', 'issues' => [], 'expiry_endpoint' => [
            'team_id' => $expiring[0]['team'], 'scheduled_expiry_second' => (int) $play->seconds_in_game,
            'event_id' => (int) $play->id, 'confirmation_event_id' => (int) $gameEnd->id,
        ]];
    }

    /**
     * Resolve a double-minor/terminal-minor release only when the next named
     * faceoff and ordinary play independently prove that a player returned.
     * This never reclassifies the goal or extends either penalty clock.
     *
     * @return array{key:int|string,proof:array}|null
     */
    private function sourceConfirmedMinorRelease(object $goal, Collection $ordered, int $index, int $opponent): ?array
    {
        $owner = (int) $goal->event_owner_team_id;
        $penalties = $this->active[$opponent] ?? [];
        if ($this->issues !== [] || count($penalties) !== 2 || ! empty($this->active[$owner])
            || ! empty($this->waiting[$opponent]) || ! empty($this->waiting[$owner])) {
            return null;
        }
        $terminal = collect($penalties)->filter(fn ($p) => $p['minor'] && ! $p['coincidental'] && $p['remaining'] === []);
        $double = collect($penalties)->filter(fn ($p) => $p['minor'] && ! $p['coincidental']
            && count($p['remaining']) === 1 && $p['remaining'][0]['minor'] && ! $p['remaining'][0]['coincidental']);
        if ($terminal->count() !== 1 || $double->count() !== 1
            || ! is_numeric($terminal->first()['player']) || (int) $terminal->first()['player'] <= 0
            || ! is_numeric($double->first()['player']) || (int) $double->first()['player'] <= 0
            || $terminal->first()['player'] === $double->first()['player']) {
            return null;
        }
        $faceoff = $ordered->slice($index + 1, 4)->first(fn ($p) => $p->type_desc_key !== 'stoppage');
        $code = $owner === $this->homeId ? '1451' : '1541';
        if ($goal->situation_code !== ($owner === $this->homeId ? '1351' : '1531')
            || $faceoff === null || $faceoff->type_desc_key !== 'faceoff' || $faceoff->situation_code !== $code
            || (int) $faceoff->period !== (int) $goal->period || (int) $faceoff->seconds_in_game !== (int) $goal->seconds_in_game
            || (int) ($faceoff->fo_winning_player_id ?? 0) <= 0 || (int) ($faceoff->fo_losing_player_id ?? 0) <= 0
            || $faceoff->fo_winning_player_id === $faceoff->fo_losing_player_id
            || ! in_array((int) $faceoff->event_owner_team_id, [$this->homeId, $this->awayId], true)) {
            return null;
        }
        $position = $ordered->search(fn ($p) => (int) $p->id === (int) $faceoff->id);
        $next = $ordered->slice($position + 1, 4)->first(fn ($p) => $p->type_desc_key !== 'stoppage');
        if ($next === null || ! in_array($next->type_desc_key, ['faceoff', 'shot-on-goal', 'missed-shot', 'blocked-shot', 'hit', 'giveaway', 'takeaway'], true)
            || $next->situation_code !== $code || (int) $next->period !== (int) $goal->period
            || (int) $next->seconds_in_game <= (int) $goal->seconds_in_game
            || (int) $next->seconds_in_game > min((int) $goal->seconds_in_game + 60, $terminal->first()['end'] - 1, $double->first()['end'] - 1)
            || ! in_array((int) $next->event_owner_team_id, [$this->homeId, $this->awayId], true)
            || $this->normalizer->isPenaltyShotAttempt($next)) {
            return null;
        }

        return ['key' => $terminal->keys()->first(), 'proof' => ['penalty_player_id' => (int) $terminal->first()['player'],
            'goal_event_id' => (int) $goal->id, 'faceoff_event_id' => (int) $faceoff->id,
            'confirmation_event_id' => (int) $next->id]];
    }

    /**
     * Keep a later minor running when source-confirmed 5v3 -> 5v4 goal evidence
     * identifies a terminal minor expiring at that clock or one rounded second earlier.
     * No penalty duration or provider clock is extended to manufacture exposure.
     */
    private function roundedGoalExpiry(object $goal, Collection $ordered, int $index): ?array
    {
        $second = (int) $goal->seconds_in_game;
        $expired = [...($this->scheduledExpiries[$second - 1] ?? []), ...($this->scheduledExpiries[$second] ?? [])];
        $owner = (int) $goal->event_owner_team_id;
        $opponent = $owner === $this->homeId ? $this->awayId : $this->homeId;
        if ($this->issues !== [] || count($expired) !== 1
            || ! in_array($owner, [$this->homeId, $this->awayId], true)
            || (int) $goal->period < 1 || (int) $goal->period > 3
            || ! empty($this->active[$owner]) || count($this->active[$opponent] ?? []) !== 1
            || ! empty($this->waiting[$this->homeId]) || ! empty($this->waiting[$this->awayId])
            || $goal->situation_code !== ($owner === $this->homeId ? '1351' : '1531')) {
            return null;
        }
        $prior = $expired[0]['penalty'];
        $remaining = array_values($this->active[$opponent])[0];
        if ($expired[0]['team'] !== $opponent || ! $prior['minor'] || ($prior['coincidental'] ?? false)
            || $prior['remaining'] !== [] || ! is_numeric($prior['player']) || (int) $prior['player'] <= 0
            || ! $remaining['minor'] || ($remaining['coincidental'] ?? false) || $remaining['remaining'] !== []
            || ! is_numeric($remaining['player']) || (int) $remaining['player'] <= 0
            || (int) $remaining['player'] === (int) $prior['player']) {
            return null;
        }
        $faceoff = $ordered->slice($index + 1, 4)->first(fn ($play) => $play->type_desc_key !== 'stoppage');
        $code = $owner === $this->homeId ? '1451' : '1541';
        if ($faceoff === null || $faceoff->type_desc_key !== 'faceoff' || $faceoff->situation_code !== $code
            || (int) $faceoff->seconds_in_game !== $second || (int) $faceoff->period !== (int) $goal->period
            || ! in_array((int) $faceoff->event_owner_team_id, [$this->homeId, $this->awayId], true)
            || (int) ($faceoff->fo_winning_player_id ?? 0) <= 0 || (int) ($faceoff->fo_losing_player_id ?? 0) <= 0
            || $faceoff->fo_winning_player_id === $faceoff->fo_losing_player_id) {
            return null;
        }
        $faceoffIndex = $ordered->search(fn ($play) => (int) $play->id === (int) $faceoff->id);
        $next = $ordered->slice($faceoffIndex + 1, 4)->first(fn ($play) => $play->type_desc_key !== 'stoppage');
        $assessmentProof = [];
        $confirmationCode = $code;
        if ($next !== null && $next->type_desc_key === 'penalty') {
            $confirmed = $this->goalExpiryAssessmentConfirmation($goal, $next, $ordered, $opponent, $remaining, $code);
            if ($confirmed === null) {
                return null;
            }
            $assessmentProof = $confirmed['proof'];
            $next = $confirmed['play'];
            $confirmationCode = $goal->situation_code;
        }
        if ($next === null || ! in_array($next->type_desc_key,
            ['faceoff', 'shot-on-goal', 'missed-shot', 'blocked-shot', 'hit', 'giveaway', 'takeaway'], true)
            || (int) $next->period !== (int) $goal->period || (int) $next->seconds_in_game <= $second
            || (int) $next->seconds_in_game > $second + 60 || (int) $next->seconds_in_game >= $remaining['end']
            || $next->situation_code !== $confirmationCode || $this->normalizer->isPenaltyShotAttempt($next)
            || ! in_array((int) $next->event_owner_team_id, [$this->homeId, $this->awayId], true)) {
            return null;
        }

        return ['team_id' => $opponent, 'penalty_player_id' => (int) $prior['player'],
            'scheduled_expiry_second' => $prior['end'], 'goal_event_id' => (int) $goal->id,
            'faceoff_event_id' => (int) $faceoff->id, 'confirmation_event_id' => (int) $next->id,
            'continuing_penalty_player_id' => (int) $remaining['player'], 'continuing_expiry_second' => $remaining['end'], ...$assessmentProof];
    }

    /**
     * Confirm an intervening independently named minor from its pre-assessment
     * 5v4 population, immediate named 5v3 faceoff and following ordinary play.
     *
     * @return array{play:object,proof:array<string,int>}|null
     */
    private function goalExpiryAssessmentConfirmation(object $goal, object $penalty, Collection $ordered,
        int $opponent, array $remaining, string $code): ?array
    {
        $second = (int) $penalty->seconds_in_game;
        if ((int) $penalty->event_owner_team_id !== $opponent || (int) $penalty->duration !== 2
            || strtoupper((string) $penalty->penalty_type_code) !== 'MIN' || $penalty->situation_code !== $code
            || (int) ($penalty->committed_by_player_id ?? 0) <= 0
            || (int) $penalty->committed_by_player_id === (int) $remaining['player']
            || (int) $penalty->period !== (int) $goal->period || $second <= (int) $goal->seconds_in_game
            || $second >= $remaining['end'] || $second > (int) $goal->seconds_in_game + 60
            || str_starts_with(strtolower((string) ($penalty->desc_key ?? '')), 'ps-')) {
            return null;
        }
        $position = $ordered->search(fn ($p) => (int) $p->id === (int) $penalty->id);
        $faceoff = $ordered->slice($position + 1, 4)->first(fn ($p) => $p->type_desc_key !== 'stoppage');
        if ($faceoff === null || $faceoff->type_desc_key !== 'faceoff' || $faceoff->situation_code !== $goal->situation_code
            || (int) $faceoff->seconds_in_game !== $second || (int) $faceoff->period !== (int) $goal->period
            || ! in_array((int) $faceoff->event_owner_team_id, [$this->homeId, $this->awayId], true)
            || (int) ($faceoff->fo_winning_player_id ?? 0) <= 0 || (int) ($faceoff->fo_losing_player_id ?? 0) <= 0
            || $faceoff->fo_winning_player_id === $faceoff->fo_losing_player_id) {
            return null;
        }
        $position = $ordered->search(fn ($p) => (int) $p->id === (int) $faceoff->id);
        $next = $ordered->slice($position + 1, 4)->first(fn ($p) => $p->type_desc_key !== 'stoppage');
        if ($next === null || (int) $next->seconds_in_game <= $second) {
            return null;
        }

        return ['play' => $next, 'proof' => ['confirmation_penalty_event_id' => (int) $penalty->id,
            'confirmation_faceoff_event_id' => (int) $faceoff->id]];
    }

    /**
     * Prove event-only states when an opposing minor starts in the rounded expiry second.
     * The penalty and four-on-four faceoff can precede the old clock's fractional expiry;
     * interval exposure still switches at its existing integer boundary.
     */
    private function assessmentExpiryEndpoint(object $play, Collection $ordered, int $index, array $before, array $expiring, Collection $group): ?array
    {
        if ($play->type_desc_key !== 'penalty' || $group->count() !== 1 || count($expiring) !== 1 || $this->issues !== []
            || ! empty($this->active[$this->homeId]) || ! empty($this->active[$this->awayId])
            || ! empty($this->waiting[$this->homeId]) || ! empty($this->waiting[$this->awayId])
            || (int) ($play->period ?? 0) < 1 || (int) $play->period > 3
            || (int) ($play->duration ?? 0) !== 2 || strtoupper((string) ($play->penalty_type_code ?? '')) !== 'MIN'
            || (int) ($play->committed_by_player_id ?? 0) <= 0
            || str_starts_with(strtolower((string) ($play->desc_key ?? '')), 'ps-')) {
            return null;
        }
        $expired = $expiring[0]['penalty'];
        $expiredTeam = $expiring[0]['team'];
        $assessedTeam = (int) $play->event_owner_team_id;
        if (! $expired['minor'] || $expired['remaining'] !== [] || ($expired['coincidental'] ?? false)
            || ! is_numeric($expired['player']) || (int) $expired['player'] <= 0
            || ! in_array($assessedTeam, [$this->homeId, $this->awayId], true) || $assessedTeam === $expiredTeam
            || ($before[$expiredTeam] ?? null) !== 'PK' || ($before[$assessedTeam] ?? null) !== 'PP'
            || ! preg_match('/^1[3-5][3-5]1$/', (string) ($play->situation_code ?? ''))
            || $this->normalizer->manpowerStrength($play->situation_code, $this->homeId, $this->homeId, $this->awayId) !== $before[$this->homeId]) {
            return null;
        }
        $faceoff = $ordered->slice($index + 1, 4)->first(fn ($candidate) => $candidate->type_desc_key !== 'stoppage');
        if ($faceoff === null || $faceoff->type_desc_key !== 'faceoff' || $faceoff->situation_code !== '1441'
            || (int) $faceoff->period !== (int) $play->period || (int) $faceoff->seconds_in_game !== (int) $play->seconds_in_game
            || ! in_array((int) $faceoff->event_owner_team_id, [$this->homeId, $this->awayId], true)
            || (int) ($faceoff->fo_winning_player_id ?? 0) <= 0 || (int) ($faceoff->fo_losing_player_id ?? 0) <= 0
            || (int) $faceoff->fo_winning_player_id === (int) $faceoff->fo_losing_player_id) {
            return null;
        }
        $faceoffIndex = $ordered->search(fn ($candidate) => (int) $candidate->id === (int) $faceoff->id);
        $confirmation = $ordered->slice($faceoffIndex + 1, 4)->first(fn ($candidate) => $candidate->type_desc_key !== 'stoppage');
        $after = [$expiredTeam => 'PP', $assessedTeam => 'PK'];
        if ($confirmation === null || ! in_array($confirmation->type_desc_key,
            ['faceoff', 'shot-on-goal', 'missed-shot', 'blocked-shot', 'hit', 'giveaway', 'takeaway'], true)
            || (int) $confirmation->period !== (int) $play->period
            || (int) $confirmation->seconds_in_game <= (int) $play->seconds_in_game
            || (int) $confirmation->seconds_in_game >= (int) $play->seconds_in_game + 120
            || ! in_array((int) $confirmation->event_owner_team_id, [$this->homeId, $this->awayId], true)
            || $this->normalizer->isPenaltyShotAttempt($confirmation)
            || ! preg_match('/^1[3-5][3-5]1$/', (string) ($confirmation->situation_code ?? ''))
            || $this->normalizer->manpowerStrength($confirmation->situation_code, $this->homeId, $this->homeId, $this->awayId) !== $after[$this->homeId]) {
            return null;
        }
        $proof = ['scheduled_expiry_second' => (int) $play->seconds_in_game,
            'expiring_team_id' => $expiredTeam, 'expiring_player_id' => (int) $expired['player'],
            'assessed_team_id' => $assessedTeam, 'assessed_player_id' => (int) $play->committed_by_player_id,
            'assessment_event_id' => (int) $play->id, 'faceoff_event_id' => (int) $faceoff->id,
            'confirmation_event_id' => (int) $confirmation->id];

        return ['faceoff_id' => (int) $faceoff->id,
            'penalty' => ['teams' => $before, 'quality' => 'pass', 'issues' => [], 'assessment_expiry_endpoint' => $proof],
            'faceoff' => ['teams' => [$this->homeId => 'EV', $this->awayId => 'EV'], 'quality' => 'pass', 'issues' => [],
                'assessment_expiry_endpoint' => $proof]];
    }

    /** Return event-before-termination evidence; unknown inputs never become a fabricated EV decision. */
    public function forEvent(int $playId): ?array
    {
        return $this->events[$playId] ?? null;
    }

    /** Strength for exposure immediately after all changes at a clock, including goal termination. */
    public function at(int $teamId, int $second): ?string
    {
        $frame = null;
        foreach ($this->frames as $time => $value) {
            if ($time > $second) {
                break;
            }
            $frame = $value;
        }

        return $frame && $frame['quality'] === 'pass' ? ($frame['teams'][$teamId] ?? null) : null;
    }

    /** Include penalty starts, releases and expirations in shift segmentation. */
    public function boundaries(): array
    {
        return array_map('intval', array_keys($this->frames));
    }

    /** Human-readable evidence gaps; machine issue keys remain stable in the metadata. */
    public static function describeIssues(array $issues): string
    {
        $labels = ['missing_event_clock' => 'An event clock is missing',
            'unsupported_penalty_assessment' => 'A penalty duration or team needs review',
            'complex_coincidental_penalties' => 'Coincidental minor/major timing needs review',
            'penalty_start_order_unconfirmed' => 'Simultaneous queued penalty start order needs review',
            'penalty_state_manpower_disagreement' => 'Penalty clocks and recorded on-ice players disagree',
            'penalty_history_unconfirmed' => 'Earlier penalty history is unconfirmed'];

        return implode('; ', array_map(fn ($issue) => $labels[$issue] ?? 'Penalty evidence needs review', $issues));
    }

    /** Advance queued and successive penalty segments without dropping elapsed exposure. */
    private function advance(int $second): void
    {
        while (true) {
            $next = collect($this->active)->flatMap(fn ($rows) => array_values($rows))->min('end');
            if ($next === null || $next > $second) {
                return;
            }
            foreach ([$this->homeId, $this->awayId] as $team) {
                foreach ($this->active[$team] ?? [] as $key => $penalty) {
                    if ($penalty['end'] <= $next) {
                        $this->scheduledExpiries[(int) $next][] = ['team' => $team, 'penalty' => $penalty];
                        $this->finish($team, $key, (int) $next);
                    }
                }
                $this->startWaiting($team, (int) $next);
            }
            $this->frame((int) $next);
        }
    }

    /** A goal ends one minor segment; majors continue and double minors retain their next segment. */
    private function finish(int $team, int|string $key, int $second): void
    {
        $penalty = $this->active[$team][$key];
        unset($this->active[$team][$key]);
        if ($penalty['remaining']) {
            $segment = array_shift($penalty['remaining']);
            $penalty['end'] = $second + $segment['seconds'];
            $penalty['minor'] = $segment['minor'];
            $penalty['coincidental'] = $segment['coincidental'] ?? false;
            $this->active[$team][$key] = $penalty;
        }
    }

    /** The third penalty clock waits until one of the two running clocks releases a slot. */
    private function startWaiting(int $team, int $second): void
    {
        while (count($this->active[$team] ?? []) < 2 && ! empty($this->waiting[$team])) {
            $penalty = array_shift($this->waiting[$team]);
            $segment = array_shift($penalty['remaining']);
            $penalty['end'] = $second + $segment['seconds'];
            $penalty['minor'] = $segment['minor'];
            $penalty['coincidental'] = $segment['coincidental'] ?? false;
            $this->active[$team][$penalty['order']] = $penalty;
        }
    }

    /** Match coincidental segments first; keep the single-minor-each full-strength exception on both clocks. */
    private function assess(Collection $group, int $second, ?object $next = null): void
    {
        $segments = [];
        foreach ($group as $play) {
            $team = (int) $play->event_owner_team_id;
            $minutes = (int) ($play->duration ?? 0);
            $type = strtoupper((string) ($play->penalty_type_code ?? ''));
            if (in_array($type, ['MIS', 'GAM', 'GM', 'PS'], true) || $minutes === 0 || $this->normalizer->isPenaltyShotAttempt($play)
                || str_starts_with(strtolower((string) ($play->desc_key ?? '')), 'ps-')) {
                continue;
            }
            if (! in_array($team, [$this->homeId, $this->awayId], true) || ! in_array($minutes, [2, 4, 5], true)) {
                $this->issues['unsupported_penalty_assessment'] = true;
                continue;
            }
            $metadata = $this->metadata($play);
            $server = $metadata['details']['servedByPlayerId'] ?? null;
            // A bench minor has a named server rather than a committing player.
            $key = $play->committed_by_player_id ?? ($type === 'BEN' && $minutes === 2
                && is_int($server) && $server > 0 ? $server : ('event-'.$play->id));
            for ($index = 0; $index < ($minutes === 4 ? 2 : 1); $index++) {
                $segments[$team][] = ['seconds' => $minutes === 5 ? 300 : 120, 'minor' => $minutes !== 5, 'player' => $key, 'coincidental' => false];
            }
        }
        $home = $segments[$this->homeId] ?? [];
        $away = $segments[$this->awayId] ?? [];
        $singlePair = count($home) === 1 && count($away) === 1 && $home[0]['minor'] && $away[0]['minor']
            && (int) ($group->first()->period ?? 1) <= 3
            && empty($this->active[$this->homeId]) && empty($this->active[$this->awayId]);
        if ($singlePair) {
            $home[0]['coincidental'] = $away[0]['coincidental'] = true;
        }
        $originalHome = $home;
        $originalAway = $away;
        if (! $singlePair) {
            foreach ([false, true] as $minor) {
                foreach ($home as $hi => $h) {
                    if ($h['minor'] !== $minor) {
                        continue;
                    }
                    foreach ($away as $ai => $a) {
                        if ($a['minor'] === $minor) {
                            unset($home[$hi], $away[$ai]);
                            break;
                        }
                    }
                }
            }
        }
        if (! $singlePair) {
            [$home, $away] = $this->minorOffsetSelection($originalHome, $originalAway, $home, $away, $next, $second);
        }
        if (($home && $away) && collect([...$home, ...$away])->pluck('minor')->unique()->count() > 1) {
            $homePlayers = collect($home)->pluck('player')->unique();
            $awayPlayers = collect($away)->pluck('player')->unique();
            // Empty per-team arrays are retained after clocks finish.
            $independent = $this->independentMixedAssessment($group, $homePlayers->all(), $awayPlayers->all(), $next, $second);
            $simple = ((empty($this->active[$this->homeId]) && empty($this->active[$this->awayId])) || $independent)
                && empty($this->waiting[$this->homeId]) && empty($this->waiting[$this->awayId])
                && (($homePlayers->count() === 1 && $awayPlayers->count() === 1) || $independent)
                && ($homePlayers->count() === 1 || $this->equivalentMinorOrder($this->homeId, collect($home)->groupBy('player'), $second))
                && ($awayPlayers->count() === 1 || $this->equivalentMinorOrder($this->awayId, collect($away)->groupBy('player'), $second))
                && collect($home)->pluck('minor')->unique()->count() === 1
                && collect($away)->pluck('minor')->unique()->count() === 1
                && $home[array_key_first($home)]['minor'] !== $away[array_key_first($away)]['minor'];
            if (! $simple) {
                $this->issues['complex_coincidental_penalties'] = true;
            } elseif ((int) ($group->first()->period ?? 1) >= 4 || $second >= 3300) {
                $minorHome = $home[array_key_first($home)]['minor'];
                $minorRows = $minorHome ? $home : $away;
                $majorRows = $minorHome ? $away : $home;
                if (count($majorRows) !== 1 || ! in_array(count($minorRows), [1, 2], true)) {
                    $this->issues['complex_coincidental_penalties'] = true;
                } else {
                    $majorRows = array_values($majorRows);
                    $majorRows[0]['seconds'] -= array_sum(array_column($minorRows, 'seconds'));
                    [$home, $away] = $minorHome ? [[], $majorRows] : [$majorRows, []];
                }
            }
        }
        foreach ([$this->homeId => $home, $this->awayId => $away] as $team => $rows) {
            $byPlayer = collect($rows)->sortBy('minor')->groupBy('player');
            if ($byPlayer->count() > 1 && count($this->active[$team] ?? []) + $byPlayer->count() > 2
                && ! $this->equivalentMinorOrder((int) $team, $byPlayer, $second)) {
                $this->issues['penalty_start_order_unconfirmed'] = true;
            }
            foreach ($byPlayer as $parts) {
                $existing = collect($this->active[$team] ?? [])->search(fn ($penalty) => $penalty['player'] === $parts->first()['player']);
                if ($existing !== false) {
                    $this->active[$team][$existing]['remaining'] = [...$this->active[$team][$existing]['remaining'], ...$parts->values()->all()];
                } else {
                    $this->waiting[$team][] = ['order' => ++$this->sequence, 'player' => $parts->first()['player'], 'remaining' => $parts->values()->all()];
                }
            }
            $this->startWaiting((int) $team, $second);
        }
    }

    /**
     * Equal named single minors have the same numerical clocks under either queue order.
     * Decline if a player's existing or later segment could make that equivalence false.
     *
     * @param Collection<int|string,Collection<int,array>> $byPlayer
     */
    private function equivalentMinorOrder(int $team, Collection $byPlayer, int $second): bool
    {
        if ($byPlayer->count() !== 2) {
            return false;
        }
        $players = array_map('intval', $byPlayer->keys()->all());
        if (count(array_unique($players)) !== 2 || min($players) <= 0) {
            return false;
        }
        foreach ($byPlayer as $parts) {
            if ($parts->count() !== 1 || ! $parts->first()['minor']
                || $parts->first()['seconds'] !== 120 || $parts->first()['coincidental']) {
                return false;
            }
        }
        $horizon = $second + 240;
        foreach ($this->active[$team] ?? [] as $penalty) {
            if (in_array((int) $penalty['player'], $players, true)) {
                return false;
            }
            $horizon += max(0, $penalty['end'] - $second)
                + array_sum(array_column($penalty['remaining'], 'seconds'));
        }
        foreach ($this->waiting[$team] ?? [] as $penalty) {
            if (in_array((int) $penalty['player'], $players, true)) {
                return false;
            }
            $horizon += array_sum(array_column($penalty['remaining'], 'seconds'));
        }
        foreach ($this->plays as $play) {
            if (($play->withdrawn_at ?? null) !== null || $play->type_desc_key !== 'penalty'
                || (int) $play->event_owner_team_id !== $team || (int) $play->seconds_in_game <= $second
                || (int) $play->seconds_in_game > $horizon) {
                continue;
            }
            $metadata = $this->metadata($play);
            $player = $play->committed_by_player_id ?? ($metadata['details']['servedByPlayerId'] ?? null);
            if ($player === null || in_array((int) $player, $players, true)) {
                return false;
            }
        }

        return true;
    }

    /** Verify independent named clocks and the resulting recorded faceoff before the late-game differential rule. */
    private function independentMixedAssessment(Collection $group, array $homePlayers, array $awayPlayers, ?object $next, int $second): bool
    {
        if ($this->issues !== [] || $second >= 3300 || (int) ($group->first()->period ?? 0) > 3
            || $next === null || $next->type_desc_key !== 'faceoff' || (int) $next->seconds_in_game !== $second
            || (int) $next->period !== (int) $group->first()->period
            || (int) ($next->fo_winning_player_id ?? 0) <= 0 || (int) ($next->fo_losing_player_id ?? 0) <= 0
            || $next->fo_winning_player_id === $next->fo_losing_player_id
            || ! in_array((int) $next->event_owner_team_id, [$this->homeId, $this->awayId], true)
            || ! preg_match('/^1[3-5][3-5]1$/', (string) ($next->situation_code ?? ''))) {
            return false;
        }
        foreach ([$this->homeId => $homePlayers, $this->awayId => $awayPlayers] as $team => $newPlayers) {
            if (! in_array(count($newPlayers), [1, 2], true)
                || collect($newPlayers)->contains(fn ($player) => ! is_numeric($player) || (int) $player <= 0)
                || ! empty($this->waiting[$team]) || count($this->active[$team] ?? []) > 1) {
                return false;
            }
            foreach ($this->active[$team] ?? [] as $penalty) {
                if ($penalty['remaining'] !== [] || ! is_numeric($penalty['player']) || (int) $penalty['player'] <= 0
                    || in_array((int) $penalty['player'], array_map('intval', $newPlayers), true)) {
                    return false;
                }
            }
            $recordedSkaters = (int) $next->situation_code[$team === $this->homeId ? 2 : 1];
            if ($recordedSkaters !== 5 - min(2, count($newPlayers) + count($this->active[$team] ?? []))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Resolve an offset choice only when the same-clock faceoff uniquely identifies a stacked minor clock.
     * Provider assessments, penalty minutes and player identities are not rewritten.
     */
    private function minorOffsetSelection(array $originalHome, array $originalAway, array $home, array $away, ?object $faceoff, int $second): array
    {
        if ($faceoff === null || $faceoff->type_desc_key !== 'faceoff' || (int) ($faceoff->period ?? 0) > 3
            || (int) ($faceoff->seconds_in_game ?? -1) !== $second
            || ! preg_match('/^(?:1[3-5][3-5]1|0[4-6][3-5]1|1[3-5][4-6]0)$/', (string) ($faceoff->situation_code ?? ''))
            || (int) ($faceoff->fo_winning_player_id ?? 0) <= 0 || (int) ($faceoff->fo_losing_player_id ?? 0) <= 0
            || $faceoff->fo_winning_player_id === $faceoff->fo_losing_player_id
            || ! empty($this->active[$this->homeId]) || ! empty($this->active[$this->awayId])
            || ! empty($this->waiting[$this->homeId]) || ! empty($this->waiting[$this->awayId])
            || collect([...$originalHome, ...$originalAway])->contains(fn ($row) => ! $row['minor'])) {
            return [$home, $away];
        }
        $code = $faceoff->situation_code;
        foreach ([true, false] as $isHome) {
            $remaining = $isHome ? $home : $away;
            $other = $isHome ? $away : $home;
            $expected = 6 - (int) $code[$isHome ? 2 : 1] - (int) $code[$isHome ? 3 : 0];
            $opposing = 6 - (int) $code[$isHome ? 1 : 2] - (int) $code[$isHome ? 0 : 3];
            if ($expected !== 1 || $opposing !== 0 || $other !== [] || count($remaining) < 2
                || collect($remaining)->pluck('player')->unique()->count() <= 1) {
                continue;
            }
            $candidates = collect($isHome ? $originalHome : $originalAway)->groupBy('player')
                ->filter(fn ($rows, $player) => is_numeric($player) && (int) $player > 0 && $rows->count() >= count($remaining));
            if ($candidates->count() === 1) {
                $selected = $candidates->first()->take(count($remaining))->values()->all();

                return $isHome ? [$selected, []] : [[], $selected];
            }
        }

        return [$home, $away];
    }

    /** Relative penalty clocks determine strength; goalie substitutions do not enter this calculation. */
    private function state(): array
    {
        $home = count($this->active[$this->homeId] ?? []);
        $away = count($this->active[$this->awayId] ?? []);

        return [$this->homeId => $home === $away ? 'EV' : ($home < $away ? 'PP' : 'PK'),
            $this->awayId => $home === $away ? 'EV' : ($away < $home ? 'PP' : 'PK')];
    }

    /** Validate total on-ice players separately; equal skaters with one net empty can still be PK. */
    private function eventState(object $play, array $state): array
    {
        if ($this->normalizer->isPenaltyShotAttempt($play)) {
            return ['teams' => $state, 'quality' => $this->issues ? 'unknown' : 'pass', 'issues' => array_keys($this->issues)];
        }
        $owner = (int) ($play->event_owner_team_id ?? 0);
        $recorded = $this->normalizer->manpowerStrength($play->situation_code ?? null, $this->homeId, $this->homeId, $this->awayId);
        if ($recorded !== null) {
            if ($recorded !== $state[$this->homeId] && ! in_array($play->type_desc_key, ['penalty', 'stoppage', 'period-end', 'game-end'], true)) {
                $proof = $this->manpowerEvidence[(int) $play->id] ?? null;
                $counts = $proof === null ? [] : array_count_values(array_column($proof['intervals'], 'team_id'));
                if ($this->issues === [] && in_array($state[$this->homeId], ['PP', 'PK'], true)
                    && ($counts[$this->homeId] ?? 0) === 6 - count($this->active[$this->homeId] ?? [])
                    && ($counts[$this->awayId] ?? 0) === 6 - count($this->active[$this->awayId] ?? [])
                    && empty($this->waiting[$this->homeId]) && empty($this->waiting[$this->awayId])) {
                    return ['teams' => $state, 'quality' => 'pass', 'issues' => [], 'manpower_corroboration' => $proof];
                }
                $this->issues['penalty_state_manpower_disagreement'] = true;
            } elseif ($recorded === $state[$this->homeId] && $play->type_desc_key === 'faceoff') {
                unset($this->issues['penalty_state_manpower_disagreement'], $this->issues['penalty_history_unconfirmed']);
            }
        } elseif (in_array($owner, [$this->homeId, $this->awayId], true)
            && in_array($play->strength ?? null, ['PP', 'PK'], true) && $state[$owner] === 'EV') {
            $this->issues['penalty_history_unconfirmed'] = true;
        }

        return ['teams' => $state, 'quality' => $this->issues ? 'unknown' : 'pass', 'issues' => array_keys($this->issues)];
    }

    /** Save post-event frames in chronological order, without copying event populations into storage. */
    private function frame(int $second): void
    {
        $value = ['teams' => $this->state(), 'quality' => $this->issues ? 'unknown' : 'pass'];
        if (end($this->frames) === $value && ! isset($this->frames[$second])) {
            return;
        }
        $this->frames[$second] = $value;
        ksort($this->frames, SORT_NUMERIC);
    }

    /** Preserve the complete imported provider evidence when adding a small derived marker. */
    private function metadata(object $play): array
    {
        $metadata = $play->metadata ?? [];

        return is_string($metadata) ? (json_decode($metadata, true) ?: []) : (is_array($metadata) ? $metadata : []);
    }
}
