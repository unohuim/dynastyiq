<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\NhlUnit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Apply existing independent event-roster evidence without manufacturing shared ice time. */
class NhlEventRosterAttribution
{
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
        $result = [];
        foreach ($candidates as $event) {
            if ((int) $event->nhl_game_id !== $gameId
                || ! in_array((int) ($event->event_owner_team_id ?? 0), [(int) $game->home_team_id, (int) $game->away_team_id], true)) {
                continue;
            }
            $roster = $this->confirmed($event, $source, $fingerprint, $teams, $game, $raw);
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
            if (! $boundary || array_diff_key($roster, $touching) !== [] || array_diff_key($interior, $roster) !== []) {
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
