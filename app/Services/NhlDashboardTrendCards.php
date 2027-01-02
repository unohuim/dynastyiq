<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\RefreshNhlDashboardTrendsJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Small public card projections over confirmed saved comparisons; never a trend calculator. */
class NhlDashboardTrendCards
{
    public const VERSION = 'saved_trends_v1';
    public const PRODUCERS = ['player_trends', 'pregame_stories'];
    public const WINDOWS = [5, 10, 20];

    /** Explicit field/strength/unit mapping prevents individual SAT from becoming on-ice SATF. */
    public function catalog(): array
    {
        $out = [];
        foreach (['g' => 'G/GP', 'a' => 'A/GP', 'pts' => 'PTS/GP', 'ppp' => 'PPP/GP', 'h' => 'Hits/GP', 'b' => 'Blocks/GP'] as $metric => $label) {
            $out['production_'.$metric] = ['label' => $label, 'family' => 'production', 'field' => $metric, 'unit' => 'per_appearance', 'position' => 'skaters'];
        }
        foreach (['EV_sog_per_60' => ['EV SOG/60', 'shots_on_goal_per_60'], 'EV_sat_per_60' => ['EV SAT/60', 'shot_attempts_per_60'],
            'EV_share_pct' => ['EV Share', 'percent'], 'PP_share_pct' => ['PP Share', 'percent'],
            'EV_toi_per_game' => ['EV TOI/GP', 'seconds_per_game'], 'PP_toi_per_game' => ['PP TOI/GP', 'seconds_per_game']] as $metric => [$label, $unit]) {
            $out['trend_'.$metric] = ['label' => $label, 'family' => str_ends_with($metric, '_per_60') ? 'shots' : 'usage',
                'field' => $metric, 'unit' => $unit, 'position' => 'skaters'];
        }
        foreach (['sv' => ['Saves/GP', 'per_appearance'], 'sa' => ['SA/GP', 'per_appearance'], 'ga' => ['GA/GP', 'per_appearance'],
            'save_pct' => ['SV%', 'percent_0_100'], 'gaa' => ['GAA', 'goals_per_60_minutes'], 'win_pct' => ['Win%', 'percent_0_100'],
            'gsax' => ['GSAx/GP', 'goals_saved_above_expected_per_appearance']] as $metric => [$label, $unit]) {
            $out['goalie_'.$metric] = ['label' => $label, 'family' => 'goalies', 'field' => $metric, 'unit' => $unit, 'position' => 'goalies'];
        }

        return $out;
    }

    /** All public readers share one Eastern-slate projection regardless of selected window/direction. */
    public function key(string $date): string
    {
        return 'nhl:dashboard:saved-trends:v1:'.$date;
    }

    /** Read only published presentation. No source, roster, schema or model query occurs here. */
    public function read(string $date, int $games = 5): array
    {
        $key = $this->key($date);
        $saved = Cache::get($key);
        $fresh = is_array($saved) && ($saved['prepared_epoch'] ?? 0) > now()->timestamp - 300;
        if (! $fresh) {
            $this->request($date);
        }

        return ['version' => self::VERSION, 'prepared_at' => $saved['prepared_at'] ?? null,
            'status' => Cache::has($key.':error') ? 'failed' : (($fresh && ! Cache::has($key.':requested') && ($saved['availability'] ?? '') !== 'partial') ? 'ready' : (is_array($saved) ? 'refreshing' : 'preparing')),
            'cards' => $saved['windows'][$games] ?? ['skaters' => [], 'goalies' => []],
            'availability' => $saved['availability'] ?? null];
    }

    /** Coalesce background publication requests; optional presentation can never fail a source publisher. */
    public function request(?string $date = null): void
    {
        $at = CarbonImmutable::now('America/Toronto');
        $date ??= ($at->hour < 3 ? $at->subDay() : $at)->toDateString();
        $key = $this->key($date);
        try {
            if (Cache::has($key.':error') || ! Cache::add($key.':requested', true, 300)) {
                return;
            }
            RefreshNhlDashboardTrendsJob::dispatch($date)->afterCommit();
        } catch (\Throwable $error) {
            Cache::forget($key.':requested');
            $this->failed($date);
            report($error);
        }
    }

    /** Retain a successful snapshot while cooling down failed presentation work. */
    public function failed(string $date): void
    {
        Cache::put($this->key($date).':error', true, 300);
    }

    /** Bounded metadata selection covers off-night teams without choosing the furthest future game. */
    private function scopes(string $date): Collection
    {
        return DB::table('nhl_research_fact_scopes as s')->join('nhl_games as g', 'g.nhl_game_id', '=', 's.nhl_game_id')
            ->whereIn('s.producer', self::PRODUCERS)->where('g.game_type', 2)->whereNotIn('g.game_state', ['PPD', 'CNCL'])
            ->whereBetween('g.game_date', [CarbonImmutable::parse($date)->subDays(7)->toDateString(), CarbonImmutable::parse($date)->addDays(7)->toDateString()])
            ->orderBy('g.game_date')->orderBy('s.nhl_game_id')->limit(1000)->get(['s.nhl_game_id', 's.producer', 's.generation']);
    }

    /** One saved game per delivery, including all three windows, followed by generation-aware reconciliation. */
    public function advance(string $date): bool
    {
        $key = $this->key($date);
        if (! app(NhlResearchFacts::class)->available() || ! Schema::hasTable(NhlPlayerPregameTrends::TABLE)) {
            $this->publish($date, [], 'storage_unavailable');
            Cache::forget($key.':requested');
            return true;
        }
        $scopes = $this->scopes($date);
        $ids = $scopes->pluck('nhl_game_id')->map('intval')->unique()->values()->all();
        $work = Cache::get($key.':work', ['done' => []]);
        $dirty = [];
        foreach ($ids as $id) {
            $generations = $scopes->where('nhl_game_id', $id)->mapWithKeys(fn ($s): array => [$s->producer => (int) $s->generation])->all();
            if (($work['done'][$id] ?? null) !== $generations || ! Cache::has($key.':game:'.$id)) {
                $dirty[] = $id;
            }
        }
        if ($dirty !== []) {
            $id = $dirty[0];
            $page = DB::transaction(function () use ($id): array {
                if (DB::getDriverName() === 'pgsql') {
                    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                    DB::statement("SET LOCAL statement_timeout = '5s'");
                }
                return $this->game($id);
            });
            Cache::put($key.':game:'.$id, $page['observations'], 86400);
            $work['done'][$id] = $page['generations'];
            Cache::put($key.':work', $work, 86400);
            // First usable cards can appear before the rest of the league finishes preparation.
            $this->publishPages($date, array_values(array_intersect($ids, array_keys($work['done']))), count($dirty) > 1);
            return false;
        }
        $this->publishPages($date, $ids, false);
        Cache::forget($key.':requested');
        Cache::forget($key.':error');
        Cache::forget($key.':work');
        return true;
    }

    /** Merge current scope pages, excluding removed scopes and keeping published content atomic. */
    private function publishPages(string $date, array $ids, bool $partial): void
    {
        $observations = [];
        foreach ($ids as $id) {
            foreach (Cache::get($this->key($date).':game:'.$id, []) as $observation) {
                $identity = $observation['player_id'].':'.$observation['family'];
                if (! isset($observations[$identity]) || $this->newer($observation, $observations[$identity])) {
                    $observations[$identity] = $observation;
                }
            }
        }
        $values = collect($observations)->filter(fn ($o): bool => $o['values'] !== []);
        if ($values->isNotEmpty()) {
            $boundaries = $this->teamBoundaries($values->pluck('season_id')->unique()->all());
            $teams = DB::table('players')->whereIn('nhl_id', $values->pluck('player_id'))->pluck('nhl_team_id', 'nhl_id');
            foreach ($observations as &$observation) {
                if ($observation['values'] === []) {
                    continue;
                }
                $boundary = $boundaries[$observation['season_id'].':'.$observation['team_id']] ?? [];
                if (($boundary['unknown'] ?? false) || (int) $teams->get($observation['player_id']) !== $observation['team_id']
                    || $observation['team_game_number'] !== ($boundary['games'] ?? 0) + 1
                    || (isset($boundary['latest']) && CarbonImmutable::parse($observation['cutoff'])->lte(CarbonImmutable::parse($boundary['latest'], 'UTC')))) {
                    $observation['values'] = [];
                }
            }
            unset($observation);
        }
        $this->publish($date, array_values($observations), $partial ? 'partial' : 'assessed');
    }

    /** Choose a more recent source cutoff, then the nearest target game, with stable identity ties. */
    private function newer(array $a, array $b): bool
    {
        return [$a['cutoff'], -$a['target_rank'], -$a['target_time'], -$a['game_id'], $a['record_id']]
            > [$b['cutoff'], -$b['target_rank'], -$b['target_time'], -$b['game_id'], $b['record_id']];
    }

    /** Observe current metadata only, not whole private trend histories or source event tables. */
    private function metadata(int $gameId): Collection
    {
        $latest = DB::table(NhlPlayerPregameTrends::TABLE)->where('nhl_game_id', $gameId)->whereIn('version', [NhlPlayerPregameTrends::VERSION, NhlPlayerPregameTrends::STORY_VERSION])
            ->select(['version', 'source_cutoff_at', 'cohort_hash'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY version ORDER BY source_cutoff_at DESC, admitted_at DESC, id DESC) AS preference');
        return DB::table(NhlPlayerPregameTrends::TABLE.' as t')->joinSub(DB::query()->fromSub($latest, 'heads')->where('preference', 1), 'h', fn ($j) => $j
            ->on('t.version', '=', 'h.version')->on('t.source_cutoff_at', '=', 'h.source_cutoff_at')->on('t.cohort_hash', '=', 'h.cohort_hash'))
            ->where('t.nhl_game_id', $gameId)->limit(201)->get(['t.id', 't.version', 't.nhl_player_id', 't.team_id', 't.status', 't.source_cutoff_at',
                't.payload->team_game_number as team_game_number', 't.payload->proof as proof',
                't.payload->categories->production->confirmed as production_confirmed',
                't.payload->categories->goalies->confirmed as goalies_confirmed',
                't.payload->categories->availability->confirmed as availability_confirmed',
                't.payload->categories->streaks->confirmed as streaks_confirmed']);
    }

    /** Convert only proven public comparison families; latest unavailable observations prevent resurrection. */
    public function game(int $gameId): array
    {
        $saved = app(NhlResearchFacts::class)->presentationRows($gameId, self::PRODUCERS);
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
        $metadata = $this->metadata($gameId);
        $players = DB::table('players')->whereIn('nhl_id', $metadata->pluck('nhl_player_id'))
            ->get(['nhl_id', 'nhl_team_id', 'full_name', 'team_abbrev', 'position', 'is_goalie', 'head_shot_url'])->keyBy('nhl_id');
        $allCounts = $this->teamBoundaries([(string) $game->season_id]);
        $counts = [];
        foreach ([$game->home_team_id, $game->away_team_id] as $team) {
            $counts[$team] = $allCounts[$game->season_id.':'.$team] ?? [];
        }
        $out = [];
        foreach ($metadata as $meta) {
            $player = $players->get($meta->nhl_player_id);
            $legacy = $meta->version === NhlPlayerPregameTrends::VERSION;
            $families = $legacy ? ['usage', 'shots'] : ['production', 'goalies'];
            $proof = is_string($meta->proof) ? json_decode($meta->proof, true, flags: JSON_THROW_ON_ERROR) : (array) $meta->proof;
            $fresh = ! ($counts[$meta->team_id]['unknown'] ?? false) && $player !== null && (int) $player->nhl_team_id === (int) $meta->team_id
                && (int) $meta->team_game_number === ($counts[$meta->team_id]['games'] ?? 0) + 1
                && CarbonImmutable::parse($meta->source_cutoff_at, 'UTC')->lte(CarbonImmutable::now('UTC'))
                && (! isset($counts[$meta->team_id]['latest']) || CarbonImmutable::parse($meta->source_cutoff_at, 'UTC')->gt(CarbonImmutable::parse($counts[$meta->team_id]['latest'], 'UTC')))
                && in_array($meta->status, ['complete', 'partial'], true);
            foreach ($families as $family) {
                $producer = $legacy ? 'player_trends' : 'pregame_stories';
                $fact = $saved['facts']->first(fn ($f): bool => $f->producer === $producer && $f->fact_key === 'player:'.$meta->nhl_player_id.':'.$family);
                $data = json_decode($fact?->data ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                $confirmed = $legacy ? ($proof[$family] ?? false) : $this->confirmed($meta->{$family.'_confirmed'});
                $eligible = $fresh && $confirmed && $fact !== null && $fact->state === 'confirmed'
                    && (int) ($data['team_id'] ?? 0) === (int) $meta->team_id
                    && CarbonImmutable::parse($fact->data_cutoff_at, 'UTC')->eq(CarbonImmutable::parse($meta->source_cutoff_at, 'UTC'));
                $observation = ['season_id' => (string) $game->season_id, 'team_id' => (int) $meta->team_id, 'team_game_number' => (int) $meta->team_game_number, 'player_id' => (int) $meta->nhl_player_id, 'family' => $family, 'game_id' => $gameId,
                    'target_rank' => in_array($game->game_state, ['FUT', 'PRE'], true) ? 0 : 1,
                    'target_time' => CarbonImmutable::parse($game->start_time_utc ?? $game->game_date, 'UTC')->timestamp,
                    'record_id' => (int) $meta->id, 'cutoff' => CarbonImmutable::parse($meta->source_cutoff_at, 'UTC')->utc()->toIso8601String(), 'values' => []];
                if ($eligible) {
                    $baseline = $data['baseline'] ?? $data['baseline_definition'] ?? [];
                    $context = ['fact_id' => $fact->fact_id, 'revision' => (int) $fact->revision, 'game_id' => $gameId,
                        'cutoff_at' => $observation['cutoff'], 'baseline' => $baseline, 'stories' => $this->stories($saved['facts'], $meta, $metadata)];
                    $comparisons = $data['comparisons'] ?? [];
                    if ($family === 'goalies' && ($data['gsax']['confirmed'] ?? false) === true) {
                        foreach ($data['gsax']['comparisons'] ?? [] as $comparison) {
                            $comparisons[] = [...$comparison, 'model_id' => $data['gsax']['model_id']];
                        }
                    }
                    foreach ($this->catalog() as $key => $definition) {
                        if ($definition['family'] !== $family || ($definition['position'] === 'goalies') !== (bool) ($player->is_goalie || $player->position === 'G')) {
                            continue;
                        }
                        foreach (self::WINDOWS as $n) {
                            $comparison = collect($comparisons)->first(fn ($c): bool => ($c['metric'] ?? null) === $definition['field'] && ($c['window'] ?? null) === 'last_'.$n);
                            $value = $comparison === null ? null : $this->comparison($comparison, $definition, $baseline);
                            if ($value !== null) {
                                $observation['values'][$n][$key] = [...$value, ...$context, 'player' => [
                                    'nhl_player_id' => (int) $player->nhl_id, 'name' => $player->full_name, 'position' => $player->position,
                                    'team' => $player->team_abbrev, 'avatar' => $player->head_shot_url,
                                    'team_logo' => $player->team_abbrev ? 'https://assets.nhle.com/logos/nhl/svg/'.$player->team_abbrev.'_light.svg' : null,
                                    'url' => 'https://www.nhl.com/player/'.$player->nhl_id, 'sample_games' => $value['sample']['games']]];
                            }
                        }
                    }
                }
                $out[] = $observation;
            }
        }
        // A removal may no longer have a row in the latest roster cohort. Its saved
        // tombstone must still prevent a former game's comparison from reappearing.
        foreach ($saved['facts'] as $fact) {
            $parts = explode(':', $fact->fact_key);
            if (count($parts) !== 3 || $parts[0] !== 'player'
                || ! in_array($parts[2], ['usage', 'shots', 'production', 'goalies'], true)) {
                continue;
            }
            $matching = $metadata->contains(fn ($meta): bool => (int) $meta->nhl_player_id === (int) $fact->nhl_subject_id
                && $meta->version === ($fact->producer === 'player_trends' ? NhlPlayerPregameTrends::VERSION : NhlPregameStoryFacts::VERSION)
                && CarbonImmutable::parse($meta->source_cutoff_at, 'UTC')->eq(CarbonImmutable::parse($fact->data_cutoff_at, 'UTC')));
            if ($fact->state !== 'withdrawn' && $matching) {
                continue;
            }
            $out[] = ['player_id' => (int) $fact->nhl_subject_id, 'family' => $parts[2], 'game_id' => $gameId,
                'target_rank' => in_array($game->game_state, ['FUT', 'PRE'], true) ? 0 : 1,
                'target_time' => CarbonImmutable::parse($game->start_time_utc ?? $game->game_date, 'UTC')->timestamp,
                'record_id' => PHP_INT_MAX, 'cutoff' => CarbonImmutable::parse($fact->data_cutoff_at, 'UTC')->utc()->toIso8601String(), 'values' => []];
        }
        return ['observations' => $out, 'generations' => $saved['generations']];
    }

    /** Current completed-result boundaries are metadata, not a recalculation of player trends. */
    private function teamBoundaries(array $seasons): array
    {
        $counts = [];
        $games = DB::table('nhl_games')->whereIn('season_id', $seasons)->where('game_type', 2)->whereIn('game_state', ['OFF', 'FINAL'])
            ->get(['season_id', 'nhl_game_id', 'home_team_id', 'away_team_id', 'start_time_utc']);
        foreach ($games as $completed) {
            foreach ([$completed->home_team_id, $completed->away_team_id] as $teamId) {
                $team = $completed->season_id.':'.$teamId;
                $counts[$team]['games'] = ($counts[$team]['games'] ?? 0) + 1;
                $counts[$team]['latest'] = max($counts[$team]['latest'] ?? '', $completed->start_time_utc ?? '');
                $counts[$team]['unknown'] = ($counts[$team]['unknown'] ?? false) || $completed->start_time_utc === null
                    || CarbonImmutable::parse($completed->start_time_utc, 'UTC')->isFuture();
            }
        }
        return $counts;
    }

    /** Public comparison normalization validates the saved value, unit, samples and component weights. */
    public function comparison(array $c, array $definition, array $baseline): ?array
    {
        if (($c['unit'] ?? '') !== $definition['unit'] || ! $this->number($c['recent'] ?? null) || ! $this->number($c['baseline'] ?? null)
            || ! $this->number($c['signed_change'] ?? null) || abs(($c['recent'] - $c['baseline']) - $c['signed_change']) > 0.00011
            || ! $this->sample($c['sample'] ?? [])) {
            return null;
        }
        foreach (['historical' => 'historical_weight', 'season' => 'season_weight'] as $part => $weight) {
            if (! isset($baseline[$weight]) || ($baseline[$weight] > 0 && ! $this->sample($c[$part.'_sample'] ?? []))) {
                return null;
            }
        }
        $samples = [$c['sample']];
        foreach (['historical' => 'historical_weight', 'season' => 'season_weight'] as $part => $weight) {
            if ($baseline[$weight] > 0) {
                $samples[] = $c[$part.'_sample'];
            }
        }
        $denominator = str_ends_with($definition['field'], '_per_60') ? 'toi_seconds'
            : (str_ends_with($definition['field'], '_share_pct') ? 'team_seconds' : null);
        if ($denominator !== null && collect($samples)->contains(fn ($sample): bool => ($sample[$denominator] ?? 0) <= 0)) {
            return null;
        }
        if ($definition['field'] !== 'gsax' && ($c['recent'] < 0 || $c['baseline'] < 0)) {
            return null;
        }
        if (str_starts_with($definition['unit'], 'percent') && ($c['recent'] > 100 || $c['baseline'] > 100)) {
            return null;
        }
        return ['value' => (float) $c['recent'], 'baseline_value' => (float) $c['baseline'], 'delta' => (float) $c['signed_change'],
            'unit' => $definition['unit'], 'percentage_change' => $c['baseline'] == 0 ? null : round(100 * $c['signed_change'] / abs($c['baseline']), 4),
            'sample' => $c['sample'], 'historical_sample' => $c['historical_sample'] ?? null, 'season_sample' => $c['season_sample'] ?? null,
            'model_id' => $c['model_id'] ?? null];
    }

    /** A count or rate is public only when it has an actual known appearance sample. */
    private function sample(array $sample): bool
    {
        return ($sample['games'] ?? 0) > 0 && isset($sample['missing_games']) && (int) $sample['missing_games'] === 0;
    }

    /** JSON selectors return native booleans in SQLite and textual booleans in PostgreSQL. */
    private function confirmed(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 'true'], true);
    }

    /** Reject nonfinite payload values before sorting or serializing public cards. */
    private function number(mixed $value): bool
    {
        return is_numeric($value) && is_finite((float) $value);
    }

    /** Attach only same-game/team/cutoff stories; they never participate in numeric ranking. */
    private function stories(Collection $facts, object $meta, Collection $metadata): array
    {
        $out = [];
        foreach ($facts as $fact) {
            if ((int) $fact->nhl_subject_id !== (int) $meta->nhl_player_id || $fact->state === 'withdrawn'
                || ! CarbonImmutable::parse($fact->data_cutoff_at, 'UTC')->eq(CarbonImmutable::parse($meta->source_cutoff_at, 'UTC'))) {
                continue;
            }
            $owner = $metadata->first(fn ($row): bool => (int) $row->nhl_player_id === (int) $meta->nhl_player_id
                && $row->version === ($fact->producer === 'player_trends' ? NhlPlayerPregameTrends::VERSION : NhlPregameStoryFacts::VERSION));
            if ($owner === null || ! in_array($owner->status, ['complete', 'partial'], true)
                || ! CarbonImmutable::parse($owner->source_cutoff_at, 'UTC')->eq(CarbonImmutable::parse($meta->source_cutoff_at, 'UTC'))) {
                continue;
            }
            $data = json_decode($fact->data, true, flags: JSON_THROW_ON_ERROR);
            if ((int) ($data['team_id'] ?? 0) !== (int) $meta->team_id) {
                continue;
            }
            if ($fact->kind === 'pregame_availability' && $this->confirmed($owner->availability_confirmed)) {
                if (($data['role_changed'] ?? false) && ($data['new_role']['line_key'] ?? null) !== null) {
                    if (($data['old_role']['line_key'] ?? null) !== $data['new_role']['line_key']) {
                        $out[] = ['text' => ($data['old_role']['line_key'] ?? 'Unknown').' → '.$data['new_role']['line_key'], 'state' => $fact->state];
                    }
                    if (($data['old_role']['power_play_unit'] ?? null) !== ($data['new_role']['power_play_unit'] ?? null)) {
                        $out[] = ['text' => 'PP '.($data['old_role']['power_play_unit'] ?? 'none').' → '.($data['new_role']['power_play_unit'] ?? 'none'), 'state' => $fact->state];
                    }
                }
                if (in_array($data['return_status'] ?? '', ['expected', 'confirmed'], true)) {
                    $out[] = ['text' => $data['return_status'] === 'expected' ? 'Expected injury return' : 'Confirmed injury return', 'state' => $fact->state];
                }
            }
            if ($fact->kind === 'pregame_streaks' && $this->confirmed($owner->streaks_confirmed)) {
                foreach ($data['runs'] ?? [] as $key => $run) {
                    if (($run['qualifies'] ?? false) === true) {
                        $out[] = ['text' => $run['length_at_least'].'+ straight · '.str_replace('_', ' ', $key), 'state' => 'confirmed'];
                    }
                }
            }
            $ownerProof = is_string($owner->proof) ? json_decode($owner->proof, true, flags: JSON_THROW_ON_ERROR) : (array) $owner->proof;
            if ($fact->kind === 'player_deployment_trend' && ($ownerProof['deployment'] ?? false)) {
                foreach (array_slice($data['findings'] ?? [], 0, 2) as $finding) {
                    $out[] = ['text' => $finding['text'], 'state' => 'confirmed'];
                }
            }
        }
        return array_slice($out, 0, 4);
    }

    /** Deterministic per-metric orders; magnitude ranking never mixes units or labels GAA as improvement. */
    public function rank(array $values, string $mode): array
    {
        $values = array_filter($values, fn ($v): bool => $mode === 'all' || ($mode === 'up' ? $v['delta'] > 0 : $v['delta'] < 0));
        usort($values, fn ($a, $b): int => (abs($b['delta']) <=> abs($a['delta']))
            ?: ($b['sample']['games'] <=> $a['sample']['games']) ?: ($a['player']['nhl_player_id'] <=> $b['player']['nhl_player_id']));
        return array_slice($values, 0, 10);
    }

    /** Publish only compact card candidates and mode indexes; do not repeat each player three times per mode. */
    private function publish(string $date, array $observations, string $availability): void
    {
        $windows = [];
        foreach (self::WINDOWS as $n) {
            $boards = ['skaters' => [], 'goalies' => []];
            foreach ($this->catalog() as $key => $definition) {
                $values = array_values(array_filter(array_map(fn ($o) => $o['values'][$n][$key] ?? null, $observations)));
                $candidates = $orders = [];
                foreach (['all', 'up', 'down'] as $mode) {
                    $orders[$mode] = [];
                    foreach ($this->rank($values, $mode) as $value) {
                        $id = $value['player']['nhl_player_id'];
                        if (! isset($candidates[$id])) {
                            $candidates[$id] = $value;
                        }
                        $orders[$mode][] = (int) $id;
                    }
                }
                $boards[$definition['position']][] = ['metric' => $key, 'label' => $definition['label'], 'kind' => 'comparison',
                    'unit' => $definition['unit'], 'candidates' => $candidates, 'orders' => $orders];
            }
            $windows[$n] = $boards;
        }
        $written = Cache::put($this->key($date), ['version' => self::VERSION, 'windows' => $windows, 'availability' => $availability,
            'prepared_at' => now()->toIso8601String(), 'prepared_epoch' => now()->timestamp], 86400);
        if (! $written) {
            throw new \RuntimeException('Saved trend cards could not be published.');
        }
    }
}
