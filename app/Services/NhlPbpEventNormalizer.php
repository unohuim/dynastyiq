<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Normalizes NHL play-by-play event semantics shared by summaries and imports.
 */
class NhlPbpEventNormalizer
{
    private const END_EVENTS = ['goal', 'penalty', 'stoppage', 'period-end', 'game-end'];

    /** Numerical evidence includes the goalie; penalty history remains the strength authority. */
    public function manpowerStrength(?string $code, ?int $teamId, ?int $homeTeamId, ?int $awayTeamId): ?string
    {
        if (! $teamId || ! $homeTeamId || ! $awayTeamId || ! in_array($teamId, [$homeTeamId, $awayTeamId], true)
            || ! preg_match('/^[01][3-6][3-6][01]$/', (string) $code)) {
            return null;
        }
        $home = (int) $code[2] + (int) $code[3];
        $away = (int) $code[1] + (int) $code[0];
        $own = $teamId === $homeTeamId ? $home : $away;
        $other = $teamId === $homeTeamId ? $away : $home;

        return $own === $other ? 'EV' : ($own > $other ? 'PP' : 'PK');
    }

    /** Recognize ending events and identity-bound proof of a scheduled minor expiry endpoint. */
    public function usesEndingExposure(mixed $event, ?array $freshEvidence = null): bool
    {
        if (in_array($event->type_desc_key, self::END_EVENTS, true)) {
            return true;
        }
        // A named hit at the regulation horn belongs to the ending period.
        if (($event->type_desc_key ?? null) === 'hit' && ($event->period_type ?? null) === 'REG'
            && (int) ($event->period ?? 0) >= 1 && (int) $event->period <= 3
            && ($event->time_remaining ?? null) === '00:00'
            && (int) ($event->seconds_in_game ?? 0) === (int) $event->period * 1200
            && (int) ($event->hitting_player_id ?? 0) > 0 && (int) ($event->hittee_player_id ?? 0) > 0) {
            return true;
        }
        $metadata = $event->metadata ?? [];
        $metadata = is_string($metadata) ? (json_decode($metadata, true) ?: []) : $metadata;
        $state = $freshEvidence ?? data_get($metadata, 'penalty_state', []);
        if ($freshEvidence === null && ($state['version'] ?? null) !== NhlPenaltyTimeline::VERSION) {
            return false;
        }
        $proof = $state['expiry_endpoint'] ?? [];

        return ($state['quality'] ?? null) === 'pass'
            && (int) ($event->id ?? 0) > 0
            && ($proof['event_id'] ?? null) === (int) $event->id
            && ($proof['scheduled_expiry_second'] ?? null) === (int) $event->seconds_in_game
            && is_int($proof['confirmation_event_id'] ?? null) && $proof['confirmation_event_id'] > 0;
    }

    /** Share source-supported endpoint timing and pre-stoppage team exposure across consumers. */
    public function exposureSecond(mixed $event, object $unit, iterable $units, ?int $homeTeamId = null, ?int $awayTeamId = null): int
    {
        $second = (int) $event->seconds_in_game;
        if ($unit->unit_type !== 'G' && $second === (int) $unit->end_game_seconds) {
            return max(0, $second - 1);
        }
        // A linked attempt at the horn belongs to the ending period's goalie,
        // even when a later period means this is not the game's final second.
        if ($unit->unit_type === 'G' && $second > 0
            && $second === (int) $unit->end_game_seconds && $unit->start_game_seconds < $second
            && (int) ($event->period ?? 0) > 0
            && (int) ($event->period ?? 0) === (int) ($unit->period ?? 0)
            && (($event->time_remaining ?? null) === '00:00'
                || $second === (int) $event->period * 1200)
            && $this->isShotAttempt($event)) {
            return $second - 1;
        }
        // A source-linked attempt can precede a goalie pull at the same clock.
        // Physical goalie presence decides this endpoint, not EV/PP/PK strength.
        $code = (string) ($event->situation_code ?? '');
        if ($unit->unit_type === 'G' && $second > 0
            && $second === (int) $unit->end_game_seconds && $unit->start_game_seconds < $second
            && (int) ($event->period ?? 0) > 0
            && (int) $event->period === (int) ($unit->period ?? 0)
            && $homeTeamId && $awayTeamId && $homeTeamId !== $awayTeamId
            && preg_match('/^[01][3-6][3-6][01]$/', $code)
            && (((int) $unit->team_id === $homeTeamId && $code[3] === '1')
                || ((int) $unit->team_id === $awayTeamId && $code[0] === '1'))
            && $this->isShotAttempt($event)) {
            return $second - 1;
        }
        // The provider can record a shot immediately before a same-clock penalty,
        // expiry or goal termination. Use the matching skater state for this goalie
        // without moving a following shot that already matches the new state.
        $expected = $unit->unit_type === 'G' && isset($unit->team_id)
            ? $this->teamEventStrength($event, (int) $unit->team_id, $homeTeamId, $awayTeamId) : null;
        if ($unit->unit_type === 'G' && $second > 0 && $this->isShotAttempt($event)
            && (int) ($event->period ?? 0) > 0 && (int) $event->period === (int) ($unit->period ?? 0)
            && (int) $unit->start_game_seconds < $second && (int) $unit->end_game_seconds >= $second
            && $expected !== null && $this->teamStrengthAt($units, (int) $unit->team_id, $second - 1) === $expected
            && $this->teamStrengthAt($units, (int) $unit->team_id, $second) !== $expected) {
            return $second - 1;
        }
        if (! $this->usesEndingExposure($event) || $second <= 0) {
            return $second;
        }
        if (($second === (int) $unit->end_game_seconds && $unit->start_game_seconds < $second)
            || ($unit->unit_type === 'G' && $second === (int) $unit->start_game_seconds)) {
            return $second - 1;
        }
        $expected = $this->teamEventStrength($event, (int) $unit->team_id, $homeTeamId, $awayTeamId);
        if ($unit->unit_type === 'G' && $expected !== null
            && $this->teamStrengthAt($units, (int) $unit->team_id, $second - 1) === $expected
            && $this->teamStrengthAt($units, (int) $unit->team_id, $second) !== $expected) {
            return $second - 1;
        }

        return $second;
    }

    /** A disagreement among simultaneous skater groups remains unknown, never a majority vote. */
    public function teamStrengthAt(iterable $units, int $teamId, int $second): ?string
    {
        $strengths = [];
        foreach ($units as $unit) {
            if ((int) $unit->team_id === $teamId && $unit->unit_type !== 'G'
                && $unit->start_game_seconds <= $second && $unit->end_game_seconds > $second) {
                $strengths[in_array($unit->unit_type, ['PP', 'PK'], true) ? $unit->unit_type : 'EV'] = true;
            }
        }

        return count($strengths) === 1 ? array_key_first($strengths) : null;
    }

    /** Stored event strength is from the event owner's perspective. */
    public function teamEventStrength(mixed $event, int $teamId, ?int $homeTeamId = null, ?int $awayTeamId = null): ?string
    {
        $strength = strtoupper((string) ($event->strength ?? ''));
        if ($teamId <= 0 || (int) ($event->event_owner_team_id ?? 0) <= 0 || ! in_array($strength, ['EV', 'PP', 'PK'], true)) {
            return null;
        }

        $expected = (int) $event->event_owner_team_id === $teamId ? $strength : ['EV' => 'EV', 'PP' => 'PK', 'PK' => 'PP'][$strength];
        $metadata = $event->metadata ?? [];
        $metadata = is_string($metadata) ? (json_decode($metadata, true) ?: []) : $metadata;
        if (data_get($metadata, 'penalty_state.version') === NhlPenaltyTimeline::VERSION
            && data_get($metadata, 'penalty_state.quality') === 'pass') {
            return $expected;
        }
        $manpower = $this->manpowerStrength($event->situation_code ?? null, $teamId, $homeTeamId, $awayTeamId);
        if ($manpower !== null && $expected !== $manpower) {
            return null;
        }

        return $expected;
    }

    /** SQL counterpart for strength fragments; no event time or provider row is rewritten. */
    public function exposureSecondSql(?string $beforeStrengthSql = null, ?string $currentStrengthSql = null): string
    {
        $state = static function (string $second): string {
            $strength = "CASE WHEN eu.unit_type IN ('PP','PK') THEN eu.unit_type ELSE 'EV' END";

            return "(SELECT CASE WHEN COUNT(DISTINCT {$strength}) = 1 THEN MIN({$strength}) ELSE NULL END
                FROM nhl_unit_shifts es JOIN nhl_units eu ON eu.id = es.unit_id
                WHERE es.nhl_game_id = p.nhl_game_id AND es.team_id = us.team_id AND eu.unit_type <> 'G'
                AND es.start_game_seconds <= {$second} AND es.end_game_seconds > {$second})";
        };
        $before = $beforeStrengthSql ?? $state('(p.seconds_in_game - 1)');
        $current = $currentStrengthSql ?? $state('p.seconds_in_game');
        $stored = "(CASE WHEN p.event_owner_team_id = us.team_id THEN UPPER(p.strength)
            WHEN p.event_owner_team_id IS NOT NULL THEN CASE UPPER(p.strength) WHEN 'EV' THEN 'EV' WHEN 'PP' THEN 'PK' WHEN 'PK' THEN 'PP' END END)";
        $own = "CASE WHEN us.team_id = us.home_team_id THEN CAST(SUBSTR(p.situation_code,3,1) AS INTEGER) + CAST(SUBSTR(p.situation_code,4,1) AS INTEGER) ELSE CAST(SUBSTR(p.situation_code,2,1) AS INTEGER) + CAST(SUBSTR(p.situation_code,1,1) AS INTEGER) END";
        $other = "CASE WHEN us.team_id = us.home_team_id THEN CAST(SUBSTR(p.situation_code,2,1) AS INTEGER) + CAST(SUBSTR(p.situation_code,1,1) AS INTEGER) ELSE CAST(SUBSTR(p.situation_code,3,1) AS INTEGER) + CAST(SUBSTR(p.situation_code,4,1) AS INTEGER) END";
        $manpower = "(CASE WHEN ({$own}) = ({$other}) THEN 'EV'
            WHEN ({$own}) > ({$other}) THEN 'PP' ELSE 'PK' END)";
        $grammar = \Illuminate\Support\Facades\DB::connection()->getQueryGrammar();
        $version = $grammar->wrap('p.metadata->penalty_state->version');
        $quality = $grammar->wrap('p.metadata->penalty_state->quality');
        $expected = "(CASE WHEN {$version} = '".NhlPenaltyTimeline::VERSION."' AND {$quality} = 'pass' THEN {$stored}
            WHEN LENGTH(p.situation_code) = 4 AND SUBSTR(p.situation_code,1,1) IN ('0','1')
            AND SUBSTR(p.situation_code,4,1) IN ('0','1') AND SUBSTR(p.situation_code,2,1) BETWEEN '3' AND '6'
            AND SUBSTR(p.situation_code,3,1) BETWEEN '3' AND '6'
            THEN CASE WHEN {$stored} = {$manpower} THEN {$stored} END ELSE {$stored} END)";
        $endEvents = "'".implode("','", self::END_EVENTS)."'";
        $proofId = $grammar->wrap('p.metadata->penalty_state->expiry_endpoint->event_id');
        $proofSecond = $grammar->wrap('p.metadata->penalty_state->expiry_endpoint->scheduled_expiry_second');
        $confirmation = $grammar->wrap('p.metadata->penalty_state->expiry_endpoint->confirmation_event_id');
        $driver = \Illuminate\Support\Facades\DB::connection()->getDriverName();
        $integerProof = match ($driver) {
            'pgsql' => "jsonb_typeof(CAST(p.metadata AS jsonb) #> '{penalty_state,expiry_endpoint,event_id}') = 'number'
                AND jsonb_typeof(CAST(p.metadata AS jsonb) #> '{penalty_state,expiry_endpoint,scheduled_expiry_second}') = 'number'
                AND jsonb_typeof(CAST(p.metadata AS jsonb) #> '{penalty_state,expiry_endpoint,confirmation_event_id}') = 'number'",
            'mysql', 'mariadb' => "JSON_TYPE(JSON_EXTRACT(p.metadata, '$.penalty_state.expiry_endpoint.event_id')) = 'INTEGER'
                AND JSON_TYPE(JSON_EXTRACT(p.metadata, '$.penalty_state.expiry_endpoint.scheduled_expiry_second')) = 'INTEGER'
                AND JSON_TYPE(JSON_EXTRACT(p.metadata, '$.penalty_state.expiry_endpoint.confirmation_event_id')) = 'INTEGER'",
            default => "json_type(p.metadata, '$.penalty_state.expiry_endpoint.event_id') = 'integer'
                AND json_type(p.metadata, '$.penalty_state.expiry_endpoint.scheduled_expiry_second') = 'integer'
                AND json_type(p.metadata, '$.penalty_state.expiry_endpoint.confirmation_event_id') = 'integer'",
        };
        $text = in_array($driver, ['mysql', 'mariadb'], true) ? 'CHAR' : 'TEXT';
        $confirmationDigits = "CAST({$confirmation} AS {$text})";
        foreach (range(0, 9) as $digit) {
            $confirmationDigits = "REPLACE({$confirmationDigits}, '{$digit}', '')";
        }
        $hornHit = "(p.type_desc_key = 'hit' AND p.period_type = 'REG' AND p.period BETWEEN 1 AND 3
            AND p.time_remaining = '00:00' AND p.seconds_in_game = p.period * 1200
            AND p.hitting_player_id > 0 AND p.hittee_player_id > 0)";
        $ending = "(p.type_desc_key IN ({$endEvents}) OR {$hornHit} OR ({$version} = '".NhlPenaltyTimeline::VERSION."'
            AND {$quality} = 'pass' AND CAST({$proofId} AS {$text}) = CAST(p.id AS {$text})
            AND CAST({$proofSecond} AS {$text}) = CAST(p.seconds_in_game AS {$text})
            AND {$integerProof} AND {$confirmationDigits} = ''
            AND SUBSTR(CAST({$confirmation} AS {$text}), 1, 1) BETWEEN '1' AND '9'))";
        $linkedAttempt = $this->shotAttemptSqlPredicate('p');
        $goaliePresent = "(us.home_team_id <> us.away_team_id AND LENGTH(p.situation_code) = 4
            AND SUBSTR(p.situation_code,1,1) IN ('0','1') AND SUBSTR(p.situation_code,4,1) IN ('0','1')
            AND SUBSTR(p.situation_code,2,1) BETWEEN '3' AND '6' AND SUBSTR(p.situation_code,3,1) BETWEEN '3' AND '6'
            AND ((us.team_id = us.home_team_id AND SUBSTR(p.situation_code,4,1) = '1')
                OR (us.team_id = us.away_team_id AND SUBSTR(p.situation_code,1,1) = '1')))";

        return "(CASE WHEN u.unit_type = 'G' AND {$linkedAttempt}
            AND p.period > 0 AND p.period = us.period AND p.seconds_in_game > 0
            AND p.seconds_in_game = us.original_end_game_seconds
            AND us.original_start_game_seconds < p.seconds_in_game
            AND (p.time_remaining = '00:00' OR p.seconds_in_game = p.period * 1200 OR {$goaliePresent})
            THEN p.seconds_in_game - 1
            WHEN u.unit_type = 'G' AND {$linkedAttempt} AND p.period > 0 AND p.period = us.period
            AND p.seconds_in_game > 0 AND us.original_start_game_seconds < p.seconds_in_game
            AND us.original_end_game_seconds >= p.seconds_in_game
            AND {$expected} IN ('EV','PP','PK') AND {$before} = {$expected}
            AND COALESCE({$current}, '') <> {$expected}
            THEN p.seconds_in_game - 1
            WHEN {$ending} AND p.seconds_in_game > 0 AND
            ((p.seconds_in_game = us.original_end_game_seconds AND us.original_start_game_seconds < p.seconds_in_game)
            OR (u.unit_type = 'G' AND p.seconds_in_game = us.original_start_game_seconds)
            OR (u.unit_type = 'G' AND {$expected} IN ('EV','PP','PK') AND {$before} = {$expected}
                AND COALESCE({$current}, '') <> {$expected}))
            THEN p.seconds_in_game - 1 ELSE p.seconds_in_game END)";
    }

    public function isShootout(mixed $event): bool
    {
        return ($event->period_type ?? null) === 'SO';
    }

    public function isBoxscoreComparable(mixed $event): bool
    {
        return ! $this->isShootout($event);
    }

    public function isPenaltyShotAttempt(mixed $event): bool
    {
        // A PS assessment awards an attempt; it is still an ordinary penalty event.
        if (! in_array((string) ($event->type_desc_key ?? ''), ['shot-on-goal', 'goal', 'missed-shot'], true)) {
            return false;
        }

        $metadata = $event->metadata ?? [];

        if (is_string($metadata)) {
            $metadata = json_decode($metadata, true) ?: [];
        }

        if (is_array($metadata) && ($metadata['is_penalty_shot_attempt'] ?? false) === true) {
            return true;
        }

        $details = is_array($metadata) ? ($metadata['details'] ?? []) : [];
        $description = strtolower((string) ($event->description ?? $event->html_description ?? ''));

        return str_starts_with(strtolower((string) ($event->desc_key ?? $details['descKey'] ?? '')), 'ps-')
            || str_contains($description, 'penalty shot');
    }

    public function isShotOnGoal(mixed $event): bool
    {
        if (! $this->isBoxscoreComparable($event)) {
            return false;
        }

        if (($event->type_desc_key ?? null) === 'shot-on-goal') {
            return true;
        }

        return ($event->type_desc_key ?? null) === 'goal' && $this->goalCountsAsShotOnGoal($event);
    }

    public function isShotAttempt(mixed $event): bool
    {
        if (! $this->isBoxscoreComparable($event)) {
            return false;
        }

        return $this->isShotOnGoal($event)
            || in_array(($event->type_desc_key ?? null), ['missed-shot', 'blocked-shot'], true);
    }

    public function isUnblockedShotAttempt(mixed $event): bool
    {
        if (! $this->isBoxscoreComparable($event)) {
            return false;
        }

        return $this->isShotOnGoal($event) || ($event->type_desc_key ?? null) === 'missed-shot';
    }

    public function normalizedPenaltyMinutes(mixed $event): int
    {
        $minutes = (int) ($event->duration ?? 0);

        if (strtoupper((string) ($event->penalty_type_code ?? '')) === 'MAT') {
            return $minutes + 10;
        }

        return $minutes;
    }

    public function isEmptyNetAgainst(mixed $event, ?int $homeTeamId, ?int $awayTeamId): bool
    {
        if ($this->isShootout($event)) {
            return false;
        }

        $ownerTeamId = (int) ($event->event_owner_team_id ?? 0);
        if (!$ownerTeamId || !$homeTeamId || !$awayTeamId) {
            return false;
        }

        $situationCode = substr((string) ($event->situation_code ?? ''), 0, 4);
        if (strlen($situationCode) < 4) {
            return false;
        }

        if ($ownerTeamId === $homeTeamId) {
            return $situationCode[0] === '0';
        }

        if ($ownerTeamId === $awayTeamId) {
            return $situationCode[3] === '0';
        }

        return false;
    }

    public function goalCountsAsShotOnGoal(mixed $event): bool
    {
        return !empty($event->shot_type);
    }

    public function boxscoreSogSqlPredicate(string $alias = 'p'): string
    {
        return "(COALESCE({$alias}.period_type,'') <> 'SO' "
            . "AND NOT {$this->penaltyShotAttemptSql($alias)} "
            . "AND {$this->shotOnGoalSql($alias)})";
    }

    public function shotAttemptSqlPredicate(string $alias = 'p'): string
    {
        return "(COALESCE({$alias}.period_type,'') <> 'SO' "
            . "AND NOT {$this->penaltyShotAttemptSql($alias)} "
            . "AND ({$this->shotOnGoalSql($alias)} OR {$alias}.type_desc_key IN ('missed-shot','blocked-shot')))";
    }

    public function unblockedShotAttemptSqlPredicate(string $alias = 'p'): string
    {
        return "(COALESCE({$alias}.period_type,'') <> 'SO' "
            . "AND NOT {$this->penaltyShotAttemptSql($alias)} "
            . "AND ({$this->shotOnGoalSql($alias)} OR {$alias}.type_desc_key = 'missed-shot'))";
    }

    public function penaltyMinutesSqlExpression(string $alias = 'p'): string
    {
        return "(COALESCE({$alias}.duration,0) + CASE WHEN UPPER(COALESCE({$alias}.penalty_type_code,'')) = 'MAT' THEN 10 ELSE 0 END)";
    }

    private function shotOnGoalSql(string $alias): string
    {
        return "({$alias}.type_desc_key = 'shot-on-goal' "
            . "OR ({$alias}.type_desc_key = 'goal' "
            . "AND {$alias}.shot_type IS NOT NULL))";
    }

    private function penaltyShotAttemptSql(string $alias): string
    {
        return 'FALSE';
    }
}
