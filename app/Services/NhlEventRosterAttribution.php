<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\NhlUnit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Apply existing independent event-roster evidence without manufacturing shared ice time. */
class NhlEventRosterAttribution
{
    /** Capture independent nonactor absence and unique replacement evidence during canonical game processing. */
    public function captureExclusions(int $gameId): void
    {
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
        if ($game === null || (int) $game->game_type !== 2 || ! in_array($game->game_state, ['OFF', 'FINAL'], true)) {
            return;
        }
        $events = DB::table('play_by_plays')->where('nhl_game_id', $gameId)->whereNull('withdrawn_at')->get();
        $raw = DB::table('nhl_shifts')->where('nhl_game_id', $gameId)->get();
        $boxes = DB::table('nhl_boxscores')->where('nhl_game_id', $gameId)->get();
        $source = DB::table('nhl_game_source_statuses')->where('nhl_game_id', $gameId)->where('source', 'html-pbp')->first();
        $teams = $boxes->mapWithKeys(fn ($box) => [(int) $box->nhl_player_id => (int) $box->nhl_team_id])->all();
        $fingerprint = VerifyNhlHtmlPlayByPlay::participantRosterFingerprint($boxes);
        $independentReports = null;
        $corroboratedGoals = $this->captureGoalRosters($events, $raw, $boxes, $source, $game, $independentReports);
        if ($corroboratedGoals !== []) {
            $source = DB::table('nhl_game_source_statuses')->where('nhl_game_id', $gameId)->where('source', 'html-pbp')->first();
        }
        $candidates = [];
        foreach ($events as $event) {
            if (isset($corroboratedGoals[(int) $event->id])) {
                continue;
            }
            $roster = $this->confirmed($event, $source, $fingerprint, $teams, $game, $raw);
            if ($roster !== null) {
                $ids = $this->absentReportedSkaters($event, $roster, $raw, $boxes, $game);
                if ($ids !== []) {
                    $candidates[(int) $event->id] = $ids;
                }
            }
        }
        if ($candidates === [] || ! $this->officialExposureMatches($raw, $boxes, $game)) {
            return;
        }
        $reports = $independentReports ?? app(ImportNhlHtmlToiShifts::class)->readReports(\App\Models\NhlGame::where('nhl_game_id', $gameId)->firstOrFail());
        if ($this->exclusionReportSignature($reports['reports'], $game) === null) {
            return;
        }
        $independent = collect($reports['rows'])->map(fn ($row) => (object) $row);
        $proofs = $replacements = [];
        $wholeAgreement = ($source->url ?? null) === 'https://www.nhl.com/scores/htmlreports/'.$game->season_id.'/PL'.substr((string) $gameId, -6).'.HTM'
            && $boxes->every(fn ($box) => $this->exposureIntervals($raw->where('nhl_player_id', $box->nhl_player_id))
                === $this->exposureIntervals($independent->where('nhl_player_id', $box->nhl_player_id)));
        $timeline = $wholeAgreement ? NhlPenaltyTimeline::forGame($events, $game, $raw) : null;
        foreach ($candidates as $eventId => $ids) {
            $verified = array_values(array_filter($ids, function ($id) use ($raw, $independent): bool {
                $stored = $this->exposureIntervals($raw->where('nhl_player_id', $id));

                return $stored !== null && $stored !== []
                    && $stored === $this->exposureIntervals($independent->where('nhl_player_id', $id));
            }));
            if ($verified !== []) {
                $proofs[$eventId] = $verified;
                $event = $events->firstWhere('id', $eventId);
                $state = $timeline?->forEvent($eventId);
                $roster = $this->confirmed($event, $source, $fingerprint, $teams, $game, $raw);
                if (count($verified) === 1 && ($state['quality'] ?? null) === 'pass'
                    && ($state['teams'][(int) $event->event_owner_team_id] ?? null) === 'EV' && $roster !== null) {
                    $pair = $this->replacementCandidate($event, $roster, $raw, $boxes, $game, $verified[0]);
                    if ($pair !== null) {
                        $replacements[$eventId] = $pair;
                    }
                }
            }
        }
        if ($proofs === []) {
            return;
        }
        $signature = $this->exclusionInputSignature($raw, $boxes);
        DB::transaction(function () use ($gameId, $game, $events, $source, $reports, $proofs, $replacements, $signature): void {
            $freshRaw = DB::table('nhl_shifts')->where('nhl_game_id', $gameId)->get();
            $freshBoxes = DB::table('nhl_boxscores')->where('nhl_game_id', $gameId)->get();
            $freshSource = DB::table('nhl_game_source_statuses')->where('nhl_game_id', $gameId)->where('source', 'html-pbp')->first();
            if ($signature !== $this->exclusionInputSignature($freshRaw, $freshBoxes)
                || ($source->details ?? null) !== ($freshSource->details ?? null) || $freshSource?->status !== 'available') {
                throw new \DomainException('NHL sources changed during roster exclusion verification. Retry the game.');
            }
            $toi = \App\Models\NhlGameSourceStatus::firstOrNew(['nhl_game_id' => $gameId, 'source' => 'html-toi']);
            $toi->fill(['status' => 'available', 'reason' => $toi->status === 'available' ? $toi->reason : 'tv_th_corroboration',
                'url' => $toi->url ?? $reports['reports']['toiAway']['url'],
                'details' => [...($toi->details ?? []), 'roster_exclusion_reports' => $reports['reports']], 'checked_at' => now()])->save();
            $original = $events->keyBy('id');
            foreach (DB::table('play_by_plays')->where('nhl_game_id', $gameId)->whereIn('id', array_keys($proofs))
                ->whereNull('withdrawn_at')->orderBy('id')->lockForUpdate()->get() as $event) {
                if (VerifyNhlHtmlPlayByPlay::participantFingerprint($event) !== VerifyNhlHtmlPlayByPlay::participantFingerprint($original[$event->id])) {
                    continue;
                }
                $metadata = json_decode($event->metadata ?? '{}', true) ?: [];
                if (($metadata['html_on_ice'] ?? null) !== (json_decode($original[$event->id]->metadata ?? '{}', true)['html_on_ice'] ?? null)) {
                    continue;
                }
                $previous = $metadata['html_roster_exclusions'] ?? null;
                $proof = ['version' => 'shift_supported_absence_v1',
                    'game_id' => $gameId, 'event_id' => (int) $event->id,
                    'event_fingerprint' => VerifyNhlHtmlPlayByPlay::participantFingerprint($event),
                    'input_signature' => $signature, 'reports_signature' => $this->exclusionReportSignature($reports['reports'], $game),
                    'players' => $proofs[$event->id]];
                ksort($proof);
                if (is_array($previous)) {
                    ksort($previous);
                }
                $changed = $proof !== $previous;
                if (isset($replacements[$event->id])) {
                    [$removed, $added] = $replacements[$event->id];
                    $replacement = [...array_diff_key($proof, ['players' => true]), 'version' => 'shift_supported_replacement_v1',
                        'removed_player_id' => $removed, 'added_player_id' => $added,
                        'roster_signature' => $this->reportRosterSignature($metadata['html_on_ice'])];
                    $priorReplacement = $metadata['html_roster_replacement'] ?? null;
                    ksort($replacement);
                    if (is_array($priorReplacement)) {
                        ksort($priorReplacement);
                    }
                    $changed = $changed || $replacement !== $priorReplacement;
                    $metadata['html_roster_replacement'] = $replacement;
                }
                if ($changed) {
                    $metadata['html_roster_exclusions'] = $proof;
                    DB::table('play_by_plays')->where('id', $event->id)->update(['metadata' => json_encode($metadata, JSON_THROW_ON_ERROR)]);
                }
            }
        });
    }

    /** Capture corroborated goal counting without modifying native shift or link populations. */
    private function captureGoalRosters(Collection $events, Collection $raw, Collection $boxes, ?object $source,
        object $game, ?array &$independentReports): array
    {
        $base = 'https://www.nhl.com/scores/htmlreports/'.$game->season_id.'/';
        if (($source->status ?? null) !== 'available'
            || $source->url !== $base.'PL'.substr((string) $game->nhl_game_id, -6).'.HTM'
            || ! $this->officialExposureMatches($raw, $boxes, $game)) {
            return [];
        }
        $teams = $boxes->mapWithKeys(fn ($b) => [(int) $b->nhl_player_id => (int) $b->nhl_team_id])->all();
        $rosterFingerprint = VerifyNhlHtmlPlayByPlay::participantRosterFingerprint($boxes);
        $timeline = NhlPenaltyTimeline::forGame($events, $game, $raw);
        $candidates = [];
        foreach ($events as $event) {
            $roster = $this->confirmed($event, $source, $rosterFingerprint, $teams, $game, $raw);
            if ($roster !== null && $this->goalRosterCandidate($event, $roster, $raw, $boxes, $game, $timeline)
                && count($this->supportedTeams($event, $roster, $teams, $raw)) !== 2) {
                $candidates[(int) $event->id] = true;
            }
        }
        if ($candidates === []) {
            return [];
        }
        $url = 'https://www.nhl.com/scores/htmlreports/'.$game->season_id.'/GS'.substr((string) $game->nhl_game_id, -6).'.HTM';
        try {
            $response = \Illuminate\Support\Facades\Http::timeout(20)->get($url);
            $goals = $response->successful() ? $this->parseGoalSummary($response->body(), $boxes, $game) : null;
            if ($goals === null) {
                return [];
            }
            $independentReports ??= app(ImportNhlHtmlToiShifts::class)->readReports(
                \App\Models\NhlGame::where('nhl_game_id', $game->nhl_game_id)->firstOrFail());
        } catch (\Throwable) {
            return []; // Optional corroboration cannot turn unsupported evidence into a pass.
        }
        $independent = collect($independentReports['rows'])->map(fn ($s) => (object) $s);
        foreach ($boxes as $box) {
            if ($this->exposureIntervals($raw->where('nhl_player_id', $box->nhl_player_id))
                !== $this->exposureIntervals($independent->where('nhl_player_id', $box->nhl_player_id))) {
                return [];
            }
        }
        $report = ['url' => $url, 'sha256' => hash('sha256', $response->body()), 'goals' => $goals];
        $evidence = $this->goalReportEvidence($report, $independentReports['reports'], $events, $raw, $boxes, $source, $game, $timeline);
        if ($evidence === null) {
            return [];
        }
        DB::transaction(function () use ($game, $report, $independentReports, $evidence, $candidates): void {
            $id = (int) $game->nhl_game_id;
            $freshEvents = DB::table('play_by_plays')->where('nhl_game_id', $id)->whereNull('withdrawn_at')->orderBy('id')->lockForUpdate()->get();
            $freshRaw = DB::table('nhl_shifts')->where('nhl_game_id', $id)->get();
            $freshBoxes = DB::table('nhl_boxscores')->where('nhl_game_id', $id)->get();
            $freshSource = DB::table('nhl_game_source_statuses')->where('nhl_game_id', $id)->where('source', 'html-pbp')->first();
            $fresh = $this->goalReportEvidence($report, $independentReports['reports'], $freshEvents, $freshRaw, $freshBoxes, $freshSource, $game);
            if ($fresh === null || $fresh['signature'] !== $evidence['signature']) {
                throw new \DomainException('NHL sources changed during goal-roster corroboration. Retry the game.');
            }
            $pbp = \App\Models\NhlGameSourceStatus::where('nhl_game_id', $id)->where('source', 'html-pbp')->firstOrFail();
            $pbp->fill(['details' => [...($pbp->details ?? []), 'goal_summary_report' => $report], 'checked_at' => now()])->save();
            $toi = \App\Models\NhlGameSourceStatus::firstOrNew(['nhl_game_id' => $id, 'source' => 'html-toi']);
            $toi->fill(['status' => 'available', 'reason' => $toi->status === 'available' ? $toi->reason : 'tv_th_corroboration',
                'url' => $toi->url ?? $independentReports['reports']['toiAway']['url'],
                'details' => [...($toi->details ?? []), 'goal_roster_reports' => $independentReports['reports']], 'checked_at' => now()])->save();
            foreach ($freshEvents as $event) {
                if (! isset($candidates[(int) $event->id])) {
                    continue;
                }
                $metadata = json_decode($event->metadata ?? '{}', true) ?: [];
                $proof = ['version' => 'goal_summary_roster_v1', 'game_id' => $id, 'event_id' => (int) $event->id,
                    'event_fingerprint' => VerifyNhlHtmlPlayByPlay::participantFingerprint($event), 'input_signature' => $fresh['signature']];
                $previous = $metadata['html_goal_roster'] ?? null;
                ksort($proof);
                if (is_array($previous)) {
                    ksort($previous);
                }
                if ($previous !== $proof || isset($metadata['html_roster_exclusions'])) {
                    $metadata['html_goal_roster'] = $proof;
                    unset($metadata['html_roster_exclusions']);
                    DB::table('play_by_plays')->where('id', $event->id)->update(['metadata' => json_encode($metadata, JSON_THROW_ON_ERROR)]);
                }
            }
        });

        return $candidates;
    }

    /** Require a known ordinary 5v5 goal and real same-period exposure for every reported participant. */
    private function goalRosterCandidate(object $event, array $roster, Collection $raw, Collection $boxes,
        object $game, NhlPenaltyTimeline $timeline): bool
    {
        $state = $timeline->forEvent((int) $event->id);
        $owner = (int) ($event->event_owner_team_id ?? 0);
        if ($event->type_desc_key !== 'goal' || ($event->withdrawn_at ?? null) !== null
            || (int) $event->period < 1 || (int) $event->period > 3 || ($event->period_type ?? null) !== 'REG'
            || $event->situation_code !== '1551' || ($state['quality'] ?? null) !== 'pass' || ($state['teams'][$owner] ?? null) !== 'EV'
            || app(NhlPbpEventNormalizer::class)->isPenaltyShotAttempt($event)
            || (int) ($event->scoring_player_id ?? 0) <= 0 || (int) ($event->goalie_in_net_player_id ?? 0) <= 0
            || ! isset($roster[(int) $event->scoring_player_id], $roster[(int) $event->goalie_in_net_player_id])) {
            return false;
        }
        $positions = $boxes->keyBy('nhl_player_id');
        $goalies = [];
        foreach ($roster as $id => $_) {
            $box = $positions[$id] ?? null;
            if ($box === null || (int) $box->toi_seconds <= 0
                || ! in_array(strtoupper((string) $box->position), ['C', 'L', 'R', 'LW', 'RW', 'F', 'D', 'LD', 'RD', 'G'], true)
                || ! $raw->contains(fn ($s) => (int) $s->nhl_player_id === (int) $id
                    && (int) $s->period === (int) $event->period && $s->shift_end_seconds > $s->shift_start_seconds)) {
                return false;
            }
            if ($box->position === 'G') {
                $goalies[(int) $box->nhl_team_id][] = (int) $id;
            }
        }
        $scorer = $positions[(int) $event->scoring_player_id] ?? null;
        $opponent = $owner === (int) $game->home_team_id ? (int) $game->away_team_id : (int) $game->home_team_id;

        return count($goalies[$owner] ?? []) === 1 && count($goalies[$opponent] ?? []) === 1
            && $goalies[$opponent][0] === (int) $event->goalie_in_net_player_id
            && $scorer !== null && (int) $scorer->nhl_team_id === $owner && $scorer->position !== 'G';
    }

    /** Parse only complete canonical scoring rows; names never replace jersey-to-player identities. */
    private function parseGoalSummary(string $html, Collection $boxes, object $game): ?array
    {
        $mapping = [];
        foreach ($boxes as $box) {
            $key = (int) $box->nhl_team_id.':'.(int) $box->sweater_number;
            if (isset($mapping[$key])) {
                return null;
            }
            $mapping[$key] = (int) $box->nhl_player_id;
        }
        $document = new \DOMDocument();
        if (! @$document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return null;
        }
        $goals = [];
        foreach ((new \DOMXPath($document))->query('//tr') as $row) {
            $cells = [];
            foreach ($row->childNodes as $cell) {
                if ($cell->nodeType === XML_ELEMENT_NODE && strtolower($cell->nodeName) === 'td') {
                    $cells[] = trim(preg_replace('/\s+/u', ' ', str_replace("\xc2\xa0", ' ', $cell->textContent)));
                }
            }
            if (count($cells) !== 10 || ! ctype_digit($cells[0]) || ! preg_match('/^(EV|PP|SH)(-EN)?$/', $cells[3], $strength)) {
                continue;
            }
            $period = strtoupper($cells[1]) === 'OT' ? 4 : (ctype_digit($cells[1]) ? (int) $cells[1] : 0);
            if ($period < 1 || $period > 4 || ! preg_match('/^(\d{1,2}):([0-5]\d)$/', $cells[2], $clock)) {
                return null;
            }
            $second = (int) $clock[1] * 60 + (int) $clock[2];
            if ($second > ($period === 4 ? 300 : 1200)) {
                return null;
            }
            $team = $cells[4] === $game->home_team_abbrev ? (int) $game->home_team_id
                : ($cells[4] === $game->away_team_abbrev ? (int) $game->away_team_id : 0);
            if ($team === 0) {
                return null;
            }
            $actors = [];
            foreach ([5, 6, 7] as $index) {
                if ($cells[$index] === '' && $index !== 5) {
                    $actors[] = null;
                } elseif (preg_match('/^(\d{1,2})\b/', $cells[$index], $number) && isset($mapping[$team.':'.(int) $number[1]])) {
                    $actors[] = $mapping[$team.':'.(int) $number[1]];
                } else {
                    return null;
                }
            }
            if (($actors[1] !== null && ($actors[1] === $actors[0] || $actors[1] === $actors[2]))
                || ($actors[2] !== null && $actors[2] === $actors[0])) {
                return null;
            }
            $players = [];
            foreach ([8 => (int) $game->away_team_id, 9 => (int) $game->home_team_id] as $column => $side) {
                foreach (preg_split('/\s*,\s*/', $cells[$column]) as $number) {
                    $id = ctype_digit($number) ? ($mapping[$side.':'.(int) $number] ?? null) : null;
                    if ($id === null || isset($players[$id])) {
                        return null;
                    }
                    $players[$id] = true;
                }
            }
            $ids = array_keys($players);
            sort($ids, SORT_NUMERIC);
            $goals[] = ['period' => $period, 'second' => $second, 'team_id' => $team,
                'strength' => $strength[1] === 'SH' ? 'PK' : $strength[1], 'scorer' => $actors[0],
                'assists' => [$actors[1], $actors[2]], 'players' => $ids,
                ...(isset($strength[2]) ? ['empty_net' => true] : [])];
        }

        return $goals !== [] && count($goals) <= 32 ? $goals : null;
    }

    /** Revalidate all goal reports, official skater arithmetic and immutable source identities without fetching. */
    private function goalReportEvidence(array $report, array $toiReports, Collection $events, Collection $raw,
        Collection $boxes, ?object $source, object $game, ?NhlPenaltyTimeline $timeline = null): ?array
    {
        $base = 'https://www.nhl.com/scores/htmlreports/'.$game->season_id.'/';
        $suffix = substr((string) $game->nhl_game_id, -6).'.HTM';
        $details = is_string($source->details ?? null) ? json_decode($source->details, true) : ($source->details ?? []);
        $toiSignature = $this->exclusionReportSignature($toiReports, $game);
        if (($source->status ?? null) !== 'available' || $source->url !== $base.'PL'.$suffix
            || ($report['url'] ?? null) !== $base.'GS'.$suffix || $toiSignature === null
            || ! preg_match('/^[a-f0-9]{64}$/', (string) ($report['sha256'] ?? ''))
            || ! preg_match('/^[a-f0-9]{64}$/', (string) ($details['report_sha256'] ?? ''))
            || ! is_array($report['goals'] ?? null) || ! $this->officialExposureMatches($raw, $boxes, $game)) {
            return null;
        }
        $goals = $events->filter(fn ($e) => $e->type_desc_key === 'goal' && ($e->withdrawn_at ?? null) === null && ($e->period_type ?? null) !== 'SO');
        if ($goals->count() !== count($report['goals']) || $goals->isEmpty() || $goals->count() > 32) {
            return null;
        }
        $teams = $boxes->mapWithKeys(fn ($b) => [(int) $b->nhl_player_id => (int) $b->nhl_team_id])->all();
        $positions = $boxes->keyBy('nhl_player_id');
        $rosterFingerprint = VerifyNhlHtmlPlayByPlay::participantRosterFingerprint($boxes);
        $timeline ??= NhlPenaltyTimeline::forGame($events, $game, $raw);
        $stats = $matched = $rosters = [];
        foreach ($boxes as $box) {
            $stats[(int) $box->nhl_player_id] = ['g' => 0, 'a' => 0, 'plus_minus' => 0];
        }
        foreach ($report['goals'] as $row) {
            if (! is_array($row) || ! is_int($row['period'] ?? null) || ! is_int($row['second'] ?? null)
                || ! is_int($row['team_id'] ?? null) || ! is_int($row['scorer'] ?? null)
                || ! is_array($row['assists'] ?? null) || count($row['assists']) !== 2 || ! is_array($row['players'] ?? null)) {
                return null;
            }
            $matches = $goals->filter(fn ($e) => (int) $e->period === $row['period']
                && (int) $e->seconds_in_game - ($row['period'] <= 3 ? ($row['period'] - 1) * 1200 : 3600) === $row['second']
                && (int) $e->event_owner_team_id === $row['team_id'] && (int) ($e->scoring_player_id ?? 0) === $row['scorer']);
            if ($matches->count() !== 1) {
                return null;
            }
            $event = $matches->first();
            $id = (int) $event->id;
            $opponentGoalieIndex = $row['team_id'] === (int) $game->home_team_id ? 0 : 3;
            if (($row['empty_net'] ?? false) && ((int) ($event->goalie_in_net_player_id ?? 0) !== 0
                || ! preg_match('/^[01][3-6][3-6][01]$/', (string) ($event->situation_code ?? ''))
                || $event->situation_code[$opponentGoalieIndex] !== '0')) {
                return null;
            }
            $state = $timeline->forEvent($id);
            $roster = $this->confirmed($event, $source, $rosterFingerprint, $teams, $game, $raw);
            $ids = $roster === null ? [] : array_keys($roster);
            sort($ids, SORT_NUMERIC);
            if (isset($matched[$id]) || $ids !== $row['players'] || ! isset($roster[$row['scorer']])
                || ($state['quality'] ?? null) !== 'pass' || ($state['teams'][$row['team_id']] ?? null) !== ($row['strength'] ?? null)
                || (int) ($event->assist1_player_id ?? 0) !== (int) $row['assists'][0]
                || (int) ($event->assist2_player_id ?? 0) !== (int) $row['assists'][1]
                || ($teams[$row['scorer']] ?? null) !== $row['team_id']) {
                return null;
            }
            $stats[$row['scorer']]['g']++;
            foreach ($row['assists'] as $actor) {
                if ($actor !== null) {
                    if (! is_int($actor) || ($teams[$actor] ?? null) !== $row['team_id']) {
                        return null;
                    }
                    $stats[$actor]['a']++;
                }
            }
            if (in_array($row['strength'], ['EV', 'PK'], true) && ! app(NhlPbpEventNormalizer::class)->isPenaltyShotAttempt($event)) {
                foreach ($ids as $player) {
                    if ($positions[$player]->position !== 'G') {
                        $stats[$player]['plus_minus'] += $teams[$player] === $row['team_id'] ? 1 : -1;
                    }
                }
            }
            $matched[$id] = [$id, $row['period'], $row['second'], $row['team_id'], $row['strength'], $row['scorer'], $row['assists'], $ids];
            $rosters[$id] = $roster;
        }
        $boxProof = [];
        foreach ($boxes as $box) {
            $id = (int) $box->nhl_player_id;
            if ($box->position !== 'G' && ($box->plus_minus === null || $box->goals === null || $box->assists === null || $box->points === null
                || (int) $box->plus_minus !== $stats[$id]['plus_minus'] || (int) $box->goals !== $stats[$id]['g']
                || (int) $box->assists !== $stats[$id]['a'] || (int) $box->points !== $stats[$id]['g'] + $stats[$id]['a'])) {
                return null;
            }
            $boxProof[] = [$id, (int) $box->nhl_team_id, (int) $box->sweater_number, $box->position,
                $box->toi_seconds, $box->goals, $box->assists, $box->points, $box->plus_minus];
        }
        $eventProof = $events->filter(fn ($e) => ($e->withdrawn_at ?? null) === null && ($e->period_type ?? null) !== 'SO')->map(fn ($e) => [
            (int) $e->id, VerifyNhlHtmlPlayByPlay::participantFingerprint($e), $e->scoring_player_id ?? null,
            $e->assist1_player_id ?? null, $e->assist2_player_id ?? null, $e->goalie_in_net_player_id ?? null,
            $e->duration ?? null, $e->penalty_type_code ?? null, $e->desc_key ?? null,
        ])->all();
        sort($boxProof);
        sort($eventProof);
        ksort($matched);
        $signature = hash('sha256', json_encode([$this->exclusionInputSignature($raw, $boxes), $boxProof, $eventProof,
            $source->url, $details['report_sha256'], $report['url'], $report['sha256'], array_values($matched), $toiSignature], JSON_THROW_ON_ERROR));

        return ['signature' => $signature, 'rosters' => $rosters];
    }

    /** Read only proof that still matches both reports, all official skater totals and unchanged raw exposure. */
    private function corroboratedGoalRosters(Collection $events, Collection $raw, Collection $boxes, ?object $source,
        object $game, NhlPenaltyTimeline $timeline): array
    {
        if (! $events->contains(function ($e): bool {
            $metadata = is_string($e->metadata ?? null) ? json_decode($e->metadata, true) : ($e->metadata ?? []);

            return isset($metadata['html_goal_roster']);
        })) {
            return [];
        }
        $details = is_string($source->details ?? null) ? json_decode($source->details, true) : ($source->details ?? []);
        $report = $details['goal_summary_report'] ?? null;
        $toi = DB::table('nhl_game_source_statuses')->where('nhl_game_id', $game->nhl_game_id)->where('source', 'html-toi')->first();
        $toiDetails = json_decode($toi->details ?? '{}', true) ?: [];
        if (! is_array($report) || ($toi->status ?? null) !== 'available') {
            return [];
        }
        $evidence = $this->goalReportEvidence($report, $toiDetails['goal_roster_reports'] ?? [], $events, $raw, $boxes, $source, $game, $timeline);
        if ($evidence === null) {
            return [];
        }
        $valid = [];
        foreach ($events as $event) {
            $metadata = is_string($event->metadata ?? null) ? json_decode($event->metadata, true) : ($event->metadata ?? []);
            $proof = $metadata['html_goal_roster'] ?? null;
            $roster = $evidence['rosters'][(int) $event->id] ?? [];
            if (is_array($proof) && ($proof['version'] ?? null) === 'goal_summary_roster_v1'
                && ($proof['game_id'] ?? null) === (int) $game->nhl_game_id && ($proof['event_id'] ?? null) === (int) $event->id
                && ($proof['event_fingerprint'] ?? null) === VerifyNhlHtmlPlayByPlay::participantFingerprint($event)
                && ($proof['input_signature'] ?? null) === $evidence['signature']
                && $this->goalRosterCandidate($event, $roster, $raw, $boxes, $game, $timeline)) {
                $valid[(int) $event->id] = true;
            }
        }

        return $valid;
    }

    /**
     * Read exclusions without fetching reports, changing shifts or inventing replacement participants.
     *
     * @param array<int,bool> $roster Authenticated original roster from confirmed, not a shortened population.
     * @return array<int,bool> Independently supported absent NHL skaters only.
     */
    public function excludedPlayers(object $event, array $roster, Collection $raw, Collection $boxes, object $game, ?object $toi): array
    {
        $metadata = is_string($event->metadata ?? null) ? json_decode($event->metadata, true) : ($event->metadata ?? []);
        $proof = $metadata['html_roster_exclusions'] ?? null;
        $details = is_string($toi->details ?? null) ? json_decode($toi->details, true) : ($toi->details ?? []);
        $signature = ($toi->status ?? null) === 'available'
            ? $this->exclusionReportSignature($details['roster_exclusion_reports'] ?? [], $game) : null;
        if (! is_array($proof) || $signature === null || ($proof['version'] ?? null) !== 'shift_supported_absence_v1'
            || ($proof['game_id'] ?? null) !== (int) $game->nhl_game_id || ($proof['event_id'] ?? null) !== (int) $event->id
            || ($proof['event_fingerprint'] ?? null) !== VerifyNhlHtmlPlayByPlay::participantFingerprint($event)
            || ($proof['input_signature'] ?? null) !== $this->exclusionInputSignature($raw, $boxes)
            || ($proof['reports_signature'] ?? null) !== $signature || ! is_array($proof['players'] ?? null)
            || ! $this->officialExposureMatches($raw, $boxes, $game)) {
            return [];
        }
        $eligible = $this->absentReportedSkaters($event, $roster, $raw, $boxes, $game);

        return array_fill_keys(array_values(array_filter($proof['players'], fn ($id) => is_int($id) && in_array($id, $eligible, true))), true);
    }

    /**
     * Identify one same-team, same-position-group nonactor substitution supported by all other raw participants.
     *
     * @param array<int,bool> $roster Authenticated original report population.
     * @return array{int,int}|null Removed and added NHL player IDs.
     */
    private function replacementCandidate(object $event, array $roster, Collection $raw, Collection $boxes, object $game, int $removed): ?array
    {
        if (! in_array($event->type_desc_key, ['shot-on-goal', 'missed-shot', 'blocked-shot'], true)
            || $event->situation_code !== '1551' || $event->strength !== 'EV'
            || ($event->period_type ?? null) !== 'REG' || (int) $event->period < 1 || (int) $event->period > 3
            || ($event->withdrawn_at ?? null) !== null || app(NhlPbpEventNormalizer::class)->isPenaltyShotAttempt($event)
            || ! in_array($removed, $this->absentReportedSkaters($event, $roster, $raw, $boxes, $game), true)) {
            return null;
        }
        $interior = [];
        foreach ($raw as $shift) {
            if ((int) $shift->period === (int) $event->period && $shift->shift_start_seconds < $event->seconds_in_game
                && $shift->shift_end_seconds > $event->seconds_in_game) {
                $interior[(int) $shift->nhl_player_id] = true;
            }
        }
        $missing = array_keys(array_diff_key($interior, $roster));
        if (count($missing) !== 1) {
            return null;
        }
        $added = $missing[0];
        foreach (['nhl_player_id', 'shooting_player_id', 'scoring_player_id', 'assist1_player_id', 'assist2_player_id',
            'goalie_in_net_player_id', 'blocking_player_id', 'hitting_player_id', 'hittee_player_id',
            'fo_winning_player_id', 'fo_losing_player_id', 'committed_by_player_id', 'drawn_by_player_id'] as $field) {
            if (in_array((int) ($event->{$field} ?? 0), [$removed, $added], true)) {
                return null;
            }
        }
        $positions = $boxes->keyBy('nhl_player_id');
        $from = $positions[$removed] ?? null;
        $to = $positions[$added] ?? null;
        $group = static fn ($p) => in_array($p, ['D', 'LD', 'RD'], true) ? 'D'
            : (in_array($p, ['C', 'L', 'R', 'LW', 'RW', 'F'], true) ? 'F' : null);
        if ($from === null || $to === null || (int) $from->nhl_team_id !== (int) $to->nhl_team_id
            || (int) $from->toi_seconds <= 0 || (int) $to->toi_seconds <= 0
            || $group($from->position) === null || $group($from->position) !== $group($to->position)) {
            return null;
        }
        $corrected = $roster;
        unset($corrected[$removed]);
        $corrected[$added] = true;
        $teams = $boxes->mapWithKeys(fn ($b) => [(int) $b->nhl_player_id => (int) $b->nhl_team_id])->all();
        $shooter = (int) ($event->shooting_player_id ?? 0);
        $goalie = (int) ($event->goalie_in_net_player_id ?? 0);
        $blocker = (int) ($event->blocking_player_id ?? 0);
        $owner = (int) $event->event_owner_team_id;
        $opponent = $owner === (int) $game->home_team_id ? (int) $game->away_team_id : (int) $game->home_team_id;
        $goalies = [];
        foreach ($corrected as $id => $_) {
            $position = $positions[$id]->position ?? null;
            if ($position === 'G') {
                $goalies[$teams[$id] ?? 0][] = $id;
            } elseif ($group($position) === null) {
                return null;
            }
        }
        if (! in_array($owner, [(int) $game->home_team_id, (int) $game->away_team_id], true)
            || count($goalies[$owner] ?? []) !== 1 || count($goalies[$opponent] ?? []) !== 1
            || ($goalie > 0 && $goalies[$opponent][0] !== $goalie)
            || ! isset($corrected[$shooter]) || ($teams[$shooter] ?? null) !== $owner
            || ($positions[$shooter]->position ?? 'G') === 'G'
            || ($event->type_desc_key !== 'blocked-shot' && (! isset($corrected[$goalie])
                || ($teams[$goalie] ?? null) !== $opponent || ($positions[$goalie]->position ?? null) !== 'G'))
            || ($event->type_desc_key === 'blocked-shot' && (! isset($corrected[$blocker])
                || ($teams[$blocker] ?? null) !== $opponent || ($positions[$blocker]->position ?? 'G') === 'G'))
            || count($this->supportedTeams($event, $corrected, $teams, $raw)) !== 2) {
            return null;
        }

        return [$removed, $added];
    }

    /** Bind a correction to the original authenticated report population, retaining that original evidence. */
    private function reportRosterSignature(array $evidence): string
    {
        $players = array_map(fn ($p) => [(int) $p['nhl_player_id'], (int) $p['team_id']], $evidence['players']);
        sort($players);

        return hash('sha256', json_encode([$evidence['source_url'], $evidence['report_sha256'], $players], JSON_THROW_ON_ERROR));
    }

    /** Read only a current, independently captured unique substitution; invalid proof retains the original conflict. */
    private function replacementRoster(object $event, array $roster, array $metadata, object $game,
        Collection $raw, Collection $boxes, NhlPenaltyTimeline $timeline): array
    {
        $proof = $metadata['html_roster_replacement'] ?? null;
        if (! is_array($proof) || ($proof['version'] ?? null) !== 'shift_supported_replacement_v1'
            || ($proof['game_id'] ?? null) !== (int) $game->nhl_game_id || ($proof['event_id'] ?? null) !== (int) $event->id
            || ($proof['event_fingerprint'] ?? null) !== VerifyNhlHtmlPlayByPlay::participantFingerprint($event)
            || ! is_int($proof['removed_player_id'] ?? null) || ! is_int($proof['added_player_id'] ?? null)
            || ($metadata['html_on_ice']['source_url'] ?? null) !== 'https://www.nhl.com/scores/htmlreports/'.$game->season_id.'/PL'.substr((string) $game->nhl_game_id, -6).'.HTM'
            || ($proof['roster_signature'] ?? null) !== $this->reportRosterSignature($metadata['html_on_ice'])) {
            return $roster;
        }
        $source = DB::table('nhl_game_source_statuses')->where('nhl_game_id', $game->nhl_game_id)->where('source', 'html-toi')->first();
        $details = json_decode($source->details ?? '{}', true) ?: [];
        if (($source->status ?? null) !== 'available' || ! $this->officialExposureMatches($raw, $boxes, $game)
            || ($proof['input_signature'] ?? null) !== $this->exclusionInputSignature($raw, $boxes)
            || ($proof['reports_signature'] ?? null) !== $this->exclusionReportSignature($details['roster_exclusion_reports'] ?? [], $game)
            || $this->replacementCandidate($event, $roster, $raw, $boxes, $game, $proof['removed_player_id'])
                !== [$proof['removed_player_id'], $proof['added_player_id']]) {
            return $roster;
        }
        $state = $timeline->forEvent((int) $event->id);
        if (($state['quality'] ?? null) !== 'pass' || ($state['teams'][(int) $event->event_owner_team_id] ?? null) !== 'EV') {
            return $roster;
        }
        unset($roster[$proof['removed_player_id']]);
        $roster[$proof['added_player_id']] = true;

        return $roster;
    }

    /** Exclude neither a named event actor, a goalie, a boundary participant nor a player lacking recorded ice time. */
    private function absentReportedSkaters(object $event, array $roster, Collection $raw, Collection $boxes, object $game): array
    {
        if ((int) $event->nhl_game_id !== (int) $game->nhl_game_id || ($event->withdrawn_at ?? null) !== null
            || $event->seconds_in_game === null || (int) $event->period < 1
            || ($event->period_type ?? null) === 'SO' || ! in_array($event->type_desc_key, ['goal', 'shot-on-goal', 'missed-shot', 'blocked-shot', 'hit', 'faceoff'], true)
            || ($event->type_desc_key === 'goal' && (int) ($event->scoring_player_id ?? 0) <= 0)
            || app(NhlPbpEventNormalizer::class)->isPenaltyShotAttempt($event)) {
            return [];
        }
        $actors = [];
        foreach (['shooting_player_id', 'scoring_player_id', 'assist1_player_id', 'assist2_player_id', 'blocking_player_id', 'goalie_in_net_player_id',
            'hitting_player_id', 'hittee_player_id', 'fo_winning_player_id', 'fo_losing_player_id'] as $field) {
            $actors[] = (int) ($event->{$field} ?? 0);
        }
        $positions = $boxes->keyBy('nhl_player_id');
        $absent = [];
        foreach ($roster as $id => $_) {
            if (! isset($positions[$id]) || $positions[$id]->position === 'G'
                || (int) $positions[$id]->toi_seconds <= 0 || in_array((int) $id, $actors, true)) {
                continue;
            }
            if (! $raw->contains(fn ($row) => (int) $row->nhl_player_id === (int) $id && (int) $row->period === (int) $event->period
                && $row->shift_end_seconds > $row->shift_start_seconds
                && $row->shift_start_seconds <= $event->seconds_in_game && $row->shift_end_seconds >= $event->seconds_in_game)) {
                $absent[] = (int) $id;
            }
        }

        return $absent;
    }

    /** Official totals must match complete positive nonoverlapping source intervals for every game participant. */
    private function officialExposureMatches(Collection $raw, Collection $boxes, object $game): bool
    {
        if ($boxes->isEmpty() || $raw->isEmpty()) {
            return false;
        }
        $players = $boxes->keyBy('nhl_player_id');
        foreach ($raw as $row) {
            $box = $players[(int) $row->nhl_player_id] ?? null;
            $team = (int) ($box->nhl_team_id ?? 0);
            $abbrev = $team === (int) $game->home_team_id ? $game->home_team_abbrev : $game->away_team_abbrev;
            if ($box === null || (int) ($row->nhl_game_id ?? 0) !== (int) $game->nhl_game_id
                || ! in_array($team, [(int) $game->home_team_id, (int) $game->away_team_id], true) || $row->team_abbrev !== $abbrev) {
                return false;
            }
        }
        foreach ($boxes as $box) {
            $intervals = $this->exposureIntervals($raw->where('nhl_player_id', $box->nhl_player_id));
            if ($box->toi_seconds === null || $intervals === null
                || array_sum(array_column($intervals, 3)) !== (int) $box->toi_seconds) {
                return false;
            }
        }

        return true;
    }

    /** Preserve each whole recorded interval; reject duplicate, overlapping or malformed evidence. */
    private function exposureIntervals(Collection $rows): ?array
    {
        $intervals = [];
        foreach ($rows as $row) {
            $from = (int) ($row->shift_start_seconds ?? -1);
            $to = (int) ($row->shift_end_seconds ?? -1);
            $duration = (int) ($row->shift_duration_seconds ?? -1);
            if ($from < 0 || $to <= $from || $duration !== $to - $from || (int) ($row->period ?? 0) < 1 || (int) ($row->nhl_game_id ?? 0) <= 0) {
                return null;
            }
            $intervals[] = [(int) $row->period, $from, $to, $duration, (string) ($row->team_abbrev ?? ''), (int) $row->nhl_game_id];
        }
        sort($intervals);
        $ends = [];
        foreach ($intervals as [$period, $from, $to]) {
            if (($ends[$period] ?? -1) > $from) {
                return null;
            }
            $ends[$period] = $to;
        }

        return $intervals;
    }

    /** Bind saved absence to all raw intervals and official identity, position and ice-time evidence. */
    private function exclusionInputSignature(Collection $raw, Collection $boxes): string
    {
        $shifts = $raw->map(fn ($s) => [(int) $s->nhl_game_id, (int) $s->nhl_player_id, (int) $s->period,
            (int) $s->shift_start_seconds, (int) $s->shift_end_seconds, (int) $s->shift_duration_seconds, (string) $s->team_abbrev])->all();
        $players = $boxes->map(fn ($b) => [(int) $b->nhl_player_id, (int) $b->nhl_team_id, (string) $b->position, $b->toi_seconds])->all();
        sort($shifts);
        sort($players);

        return hash('sha256', json_encode([$shifts, $players], JSON_THROW_ON_ERROR));
    }

    /** Accept only both canonical NHL time-on-ice report identities for this game. */
    private function exclusionReportSignature(array $reports, object $game): ?string
    {
        if (! isset($game->season_id, $game->nhl_game_id)) {
            return null;
        }
        $identity = [];
        foreach (['toiAway' => 'TV', 'toiHome' => 'TH'] as $key => $prefix) {
            $url = 'https://www.nhl.com/scores/htmlreports/'.$game->season_id.'/'.$prefix.substr((string) $game->nhl_game_id, -6).'.HTM';
            if (($reports[$key]['url'] ?? null) !== $url || ! preg_match('/^[a-f0-9]{64}$/', (string) ($reports[$key]['sha256'] ?? ''))) {
                return null;
            }
            $identity[] = [$url, $reports[$key]['sha256']];
        }

        return hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
    }

    /**
     * Identify independently usable teams without converting a bad report player into missing raw data.
     *
     * @param array<int,bool> $roster Already identity-validated report participants.
     * @param array<int,int> $teams Game-time player membership.
     * @return array<int,bool> Teams whose complete reported population is supported at this clock.
     */
    public function supportedTeams(object $event, array $roster, array $teams, iterable $shifts): array
    {
        $supported = $touching = $interior = [];
        foreach ($roster as $id => $_) {
            if (isset($teams[$id])) {
                $supported[$teams[$id]] = true;
            }
        }
        foreach ($shifts as $shift) {
            if ((int) $shift->period !== (int) $event->period || $shift->shift_end_seconds <= $shift->shift_start_seconds) {
                continue;
            }
            $id = (int) $shift->nhl_player_id;
            if ($shift->shift_start_seconds <= $event->seconds_in_game && $shift->shift_end_seconds >= $event->seconds_in_game) {
                $touching[$id] = true;
            }
            if ($shift->shift_start_seconds < $event->seconds_in_game && $shift->shift_end_seconds > $event->seconds_in_game) {
                $interior[$id] = true;
            }
        }
        foreach (array_diff_key($roster, $touching) + array_diff_key($interior, $roster) as $id => $_) {
            unset($supported[$teams[$id] ?? 0]);
        }

        return $supported;
    }

    /**
     * Authenticate saved report identity independently of derived event links.
     * Ordinary raw-exposure support is checked separately by supportedTeams/load.
     *
     * @param array<int,int> $participantTeams Game-time boxscore membership.
     * @param iterable<object> $rawShifts Same-game source intervals.
     * @return array<int,bool>|null
     */
    public function confirmed(object $event, ?object $source, string $rosterFingerprint, array $participantTeams, object $game, iterable $rawShifts): ?array
    {
        $metadata = is_string($event->metadata) ? (json_decode($event->metadata, true) ?: []) : ($event->metadata ?? []);
        $evidence = $metadata['html_on_ice'] ?? null;
        $details = is_string($source->details ?? null) ? (json_decode($source->details, true) ?: []) : ($source->details ?? []);
        if (! is_array($evidence) || ($evidence['version'] ?? null) !== VerifyNhlHtmlPlayByPlay::PARTICIPANT_EVIDENCE_VERSION
            || ($source->status ?? null) !== 'available' || empty($source->url)
            || ($evidence['source_url'] ?? null) !== $source->url
            || ! is_string($evidence['report_sha256'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/', $evidence['report_sha256'])
            || $evidence['report_sha256'] !== ($details['report_sha256'] ?? null)
            || ($evidence['game_id'] ?? null) !== (int) $event->nhl_game_id
            || ($evidence['event_id'] ?? null) !== (int) $event->id
            || ($evidence['fingerprint'] ?? null) !== VerifyNhlHtmlPlayByPlay::participantFingerprint($event)
            || ($evidence['roster_fingerprint'] ?? null) !== $rosterFingerprint
            || ! is_array($evidence['players'] ?? null) || $evidence['players'] === []) {
            return null;
        }
        $players = $counts = [];
        foreach ($evidence['players'] as $player) {
            if (! is_array($player) || ! is_int($player['nhl_player_id'] ?? null) || ! is_int($player['team_id'] ?? null)) {
                return null;
            }
            $id = $player['nhl_player_id'];
            $team = $player['team_id'];
            if ($id <= 0 || isset($players[$id]) || ! in_array($team, [(int) $game->home_team_id, (int) $game->away_team_id], true)
                || ($participantTeams[$id] ?? null) !== $team) {
                return null;
            }
            $players[$id] = true;
            $counts[$team] = ($counts[$team] ?? 0) + 1;
        }
        if (! NhlHtmlPbpReportParser::rosterCountsMatchSituation($event, $counts, (int) $game->home_team_id, (int) $game->away_team_id)) {
            return null;
        }

        return NhlHtmlPbpReportParser::penaltyRosterMatchesExposure($event, array_keys($players), $rawShifts) ? $players : null;
    }

    /**
     * Prepare verified event participants and canonical combinations once per game.
     * Creating missing combinations is permitted only inside canonical summarization.
     * Inspection leaves missing combinations unresolved and performs no writes or provider calls.
     *
     * @return array<int,array{event:object,players:array,groups:array}>
     */
    public function load(int $gameId, Collection $events, ?object $game = null, ?Collection $raw = null, bool $createUnits = false): array
    {
        $candidates = $events->filter(function ($event): bool {
            $metadata = is_string($event->metadata ?? null) ? json_decode($event->metadata, true) : ($event->metadata ?? []);

            return isset($metadata['html_on_ice'])
                && in_array($event->type_desc_key ?? null, ['goal', 'shot-on-goal', 'missed-shot', 'blocked-shot', 'hit', 'faceoff', 'penalty'], true)
                && ($event->withdrawn_at ?? null) === null
                && ($event->period_type ?? null) !== 'SO'
                && ! app(NhlPbpEventNormalizer::class)->isPenaltyShotAttempt($event);
        });
        if ($candidates->isEmpty()) {
            return [];
        }
        $game ??= DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
        if ($game === null) {
            return [];
        }
        $raw ??= DB::table('nhl_shifts')->where('nhl_game_id', $gameId)->get();
        $boxes = DB::table('nhl_boxscores')->where('nhl_game_id', $gameId)->get();
        $teams = $boxes->mapWithKeys(fn ($box) => [(int) $box->nhl_player_id => (int) $box->nhl_team_id])->all();
        $fingerprint = VerifyNhlHtmlPlayByPlay::participantRosterFingerprint($boxes);
        $source = DB::table('nhl_game_source_statuses')->where('nhl_game_id', $gameId)->where('source', 'html-pbp')->first();
        $players = DB::table('players')->whereIn('nhl_id', array_keys($teams))->get()->keyBy('nhl_id');
        $positions = $boxes->keyBy('nhl_player_id');
        $timeline = NhlPenaltyTimeline::forGame($events, $game, $raw);
        $corroboratedGoals = $this->corroboratedGoalRosters($events, $raw, $boxes, $source, $game, $timeline);
        $result = [];
        foreach ($candidates as $event) {
            if ((int) $event->nhl_game_id !== $gameId
                || ! in_array((int) ($event->event_owner_team_id ?? 0), [(int) $game->home_team_id, (int) $game->away_team_id], true)) {
                continue;
            }
            $roster = $this->confirmed($event, $source, $fingerprint, $teams, $game, $raw);
            if ($roster !== null) {
                $metadata = is_string($event->metadata ?? null) ? json_decode($event->metadata, true) : ($event->metadata ?? []);
                $roster = $this->replacementRoster($event, $roster, $metadata, $game, $raw, $boxes, $timeline);
            }
            $state = $timeline->forEvent((int) $event->id);
            if ($roster === null || ($state['quality'] ?? null) !== 'pass') {
                continue;
            }
            $touching = $interior = [];
            $boundary = false;
            $second = (int) $event->seconds_in_game;
            foreach ($raw as $shift) {
                $from = (int) $shift->shift_start_seconds;
                $to = (int) $shift->shift_end_seconds;
                if ((int) $shift->period !== (int) $event->period || $to <= $from) {
                    continue;
                }
                if ($from <= $second && $to >= $second) {
                    $touching[(int) $shift->nhl_player_id] = true;
                    $boundary = $boundary || $from === $second || $to === $second;
                }
                if ($from < $second && $to > $second) {
                    $interior[(int) $shift->nhl_player_id] = true;
                }
            }
            if (! isset($corroboratedGoals[(int) $event->id])
                && (! $boundary || array_diff_key($roster, $touching) !== [] || array_diff_key($interior, $roster) !== [])) {
                continue;
            }
            $groups = $resolved = [];
            foreach ($roster as $id => $_) {
                $player = $players[$id] ?? null;
                $position = strtoupper((string) ($positions[$id]->position ?? $player->pos_type ?? ''));
                $type = match ($position) {
                    'C', 'L', 'R', 'LW', 'RW', 'F' => 'F', 'LD', 'RD', 'D' => 'D', 'G' => 'G', default => null,
                };
                if ($player === null || $type === null) {
                    continue 2;
                }
                $team = $teams[$id];
                $strength = $state['teams'][$team] ?? null;
                if (! in_array($strength, ['EV', 'PP', 'PK'], true)) {
                    continue 2;
                }
                $type = $type === 'G' ? 'G' : ($strength === 'EV' ? $type : $strength);
                $abbrev = $team === (int) $game->home_team_id ? $game->home_team_abbrev : $game->away_team_abbrev;
                $resolved[$id] = ['nhl_player_id' => $id, 'player_id' => (int) $player->id, 'team_id' => $team,
                    'team_abbrev' => $abbrev, 'strength' => $strength, 'unit_type' => $type];
                $key = $team.':'.$type;
                $groups[$key] ??= ['team_id' => $team, 'team_abbrev' => $abbrev, 'unit_type' => $type,
                    'strength' => $strength, 'player_ids' => []];
                $groups[$key]['player_ids'][] = $id;
            }
            foreach ([(int) $game->home_team_id => 3, (int) $game->away_team_id => 0] as $team => $codeIndex) {
                $goalies = count($groups[$team.':G']['player_ids'] ?? []);
                $code = (string) ($event->situation_code ?? '');
                if ($goalies > 1 || (preg_match('/^[01][3-6][3-6][01]$/', $code) && $goalies !== (int) $code[$codeIndex])) {
                    continue 2;
                }
            }
            foreach ($groups as &$group) {
                sort($group['player_ids'], SORT_NUMERIC);
                $group['composition_hash'] = app(ResolveNhlUnit::class)->compositionHash($group['unit_type'], $group['player_ids']);
            }
            unset($group);
            $result[(int) $event->id] = ['event' => $event, 'players' => $resolved, 'groups' => array_values($groups)];
        }
        $hashes = collect($result)->flatMap(fn ($row) => array_column($row['groups'], 'composition_hash'))->unique();
        $catalog = $hashes->isEmpty() ? collect() : NhlUnit::whereIn('composition_hash', $hashes)->get()
            ->keyBy(fn ($unit) => $unit->team_abbrev.':'.$unit->composition_hash);
        foreach ($result as &$row) {
            foreach ($row['groups'] as &$group) {
                $key = $group['team_abbrev'].':'.$group['composition_hash'];
                $unit = $catalog[$key] ?? null;
                if ($createUnits && $unit === null) {
                    $unit = app(ResolveNhlUnit::class)->resolve($group['unit_type'], $group['player_ids'], $group['team_abbrev']);
                    $catalog[$key] = $unit;
                }
                $group['unit_id'] = $unit?->id;
            }
            unset($group);
        }
        unset($row);

        return $result;
    }

    /** Existing unit event counters, evaluated from one team's perspective. */
    public function counts(object $event, int $team): array
    {
        $normalizer = app(NhlPbpEventNormalizer::class);
        $for = (int) ($event->event_owner_team_id ?? 0) === $team;
        $type = $event->type_desc_key ?? '';
        $goal = $type === 'goal' && ($event->period_type ?? null) !== 'SO';
        $faceoff = $type === 'faceoff';
        $zone = strtoupper((string) ($event->zone_code ?? ''));
        $draw = isset($event->fo_winning_player_id);
        $penalty = $type === 'penalty';
        $sog = $normalizer->isShotOnGoal($event);
        $sat = $normalizer->isShotAttempt($event);
        $unblocked = $normalizer->isUnblockedShotAttempt($event);
        $pim = $penalty ? $normalizer->normalizedPenaltyMinutes($event) : 0;

        return [
            'ozs' => (int) ($faceoff && ((in_array($zone, ['O', 'OZ'], true) && $for) || (in_array($zone, ['D', 'DZ'], true) && ! $for))),
            'dzs' => (int) ($faceoff && ((in_array($zone, ['D', 'DZ'], true) && $for) || (in_array($zone, ['O', 'OZ'], true) && ! $for))),
            'nzs' => (int) ($faceoff && in_array($zone, ['N', 'NZ'], true)),
            'gf' => (int) ($goal && $for), 'ga' => (int) ($goal && ! $for),
            'sf' => (int) ($sog && $for), 'sa' => (int) ($sog && ! $for),
            'satf' => (int) ($sat && $for), 'sata' => (int) ($sat && ! $for),
            'ff' => (int) ($unblocked && $for), 'fa' => (int) ($unblocked && ! $for),
            'bf' => (int) ($type === 'blocked-shot' && ! $for), 'ba' => (int) ($type === 'blocked-shot' && $for),
            'hf' => (int) (isset($event->hitting_player_id) && $for), 'ha' => (int) (isset($event->hitting_player_id) && ! $for),
            'fow' => (int) ($draw && $for), 'fol' => (int) ($draw && ! $for),
            'pim_f' => $for ? $pim : 0, 'pim_a' => $for ? 0 : $pim,
            'penalties_f' => (int) ($penalty && $for), 'penalties_a' => (int) ($penalty && ! $for),
        ];
    }

}
