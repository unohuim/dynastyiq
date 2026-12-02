<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\NhlCurrentLineup;
use App\Models\Player;
use App\Models\NhlStartingGoalieObservation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** Selects a game's starting goalie using the canonical prediction priority. */
class NhlStartingGoalieSelector
{
    use \App\Traits\HasAPITrait;

    /**
     * For predictions, a started game's designated NHL starter supersedes pregame selections.
     * Provider reads share the 60-second cache; first explicit live starters are persisted once.
     *
     * @return array<string,mixed>|null
     */
    public function selectForPrediction(
        int $nhlGameId,
        string $teamAbbrev,
        ?string $targetSeasonId = null,
        ?string $goalieProjectionVersion = null,
        mixed $providedGoalieId = null
    ): ?array {
        $teamAbbrev = mb_strtoupper($teamAbbrev);
        if (($locked = $this->lockedStarter($nhlGameId, $teamAbbrev)) !== null) {
            return $locked;
        }
        $game = DB::table('nhl_games')->where('nhl_game_id', $nhlGameId)->first();
        $boxscore = null;
        if ($game !== null) {
            $boxscore = app(NhlPredictionInputContext::class)->remember(
                __METHOD__ . ':boxscore', [$nhlGameId], function () use ($nhlGameId): mixed {
                    try {
                        return Cache::remember('nhl:gamecenter:boxscore:' . $nhlGameId, 15, function () use ($nhlGameId): mixed {
                            return Http::acceptJson()->connectTimeout(5)->timeout(15)
                                ->get($this->getApiUrl('nhl', 'boxscore', ['gameId' => $nhlGameId]))->throw()->json();
                        });
                    } catch (\Throwable $exception) {
                        report($exception);

                        return null;
                    }
                }
            );
        }
        $validBoxscore = is_array($boxscore) && (int) ($boxscore['id'] ?? 0) === $nhlGameId;
        $state = mb_strtoupper((string) ($validBoxscore ? ($boxscore['gameState'] ?? '') : ($game->game_state ?? '')));
        if ($state !== '' && ! in_array($state, ['FUT', 'PRE'], true)) {
            if ($validBoxscore) {
                $this->lockBoxscoreStarters($nhlGameId, $boxscore);
            }

            return $this->lockedStarter($nhlGameId, $teamAbbrev);
        }

        return $this->select($nhlGameId, $teamAbbrev, $targetSeasonId, $goalieProjectionVersion, $providedGoalieId);
    }

    /**
     * Select a goalie identity using official, observed, season, and workload evidence.
     *
     * @return array<string,mixed>|null
     */
    public function select(
        int $nhlGameId,
        string $teamAbbrev,
        ?string $targetSeasonId = null,
        ?string $goalieProjectionVersion = null,
        mixed $providedGoalieId = null
    ): ?array {
        $teamAbbrev = mb_strtoupper($teamAbbrev);
        if (($locked = $this->lockedStarter($nhlGameId, $teamAbbrev)) !== null) {
            return $locked;
        }
        $game = DB::table('nhl_games')->where('nhl_game_id', $nhlGameId)->first();
        $blocked = $game === null ? [] : app(NhlLineupAvailability::class)->blocked($game, $teamAbbrev)->pluck('nhl_player_id')->map(fn ($id): int => (int) $id)->all();
        $state = mb_strtoupper((string) ($game->game_state ?? ''));
        if ($state !== '' && ! in_array($state, ['FUT', 'PRE'], true)) {
            return null;
        }
        if ($providedGoalieId !== null && $providedGoalieId !== '') {
            if (in_array((int) $providedGoalieId, $blocked, true)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['goalie_id' => 'The selected goalie is reported out for this game.']);
            }
            return $this->result((int) $providedGoalieId, 'provided', 'projected');
        }

        $observed = $this->observed($nhlGameId, $teamAbbrev, $blocked);
        if ($observed !== null) {
            return $observed;
        }

        $official = $this->official($nhlGameId, $teamAbbrev);
        if ($official !== null && ! in_array((int) $official, $blocked, true)) {
            return $this->result($official, 'nhl_boxscore', 'confirmed');
        }

        // Team-level workload cannot identify which split squad a goalie belongs to.
        $gameDate = DB::table('nhl_games')->where('nhl_game_id', $nhlGameId)->value('game_date');
        if ($gameDate !== null && DB::table('nhl_games')
            ->whereDate('game_date', $gameDate)
            ->where(fn ($query) => $query->where('home_team_abbrev', $teamAbbrev)
                ->orWhere('away_team_abbrev', $teamAbbrev))
            ->count() > 1) {
            return null;
        }

        $targetSeasonId ??= $this->latestTargetSeasonId();
        if ($targetSeasonId === null) {
            return null;
        }

        $goalieProjectionVersion ??= $this->latestGoalieProjectionVersion($targetSeasonId);
        $projected = $goalieProjectionVersion === null
            ? null
            : NhlGoalieProjectionRefresh::usable(DB::table('nhl_goalie_season_projections'), 'nhl_goalie_season_projections')
                ->where('target_season_id', $targetSeasonId)
                ->where('projection_version', $goalieProjectionVersion)
                ->where('target_team_abbrev', $teamAbbrev)->whereNotIn('goalie_player_id', $blocked)
                ->orderByDesc('projected_starts')
                ->orderByDesc('projected_games')
                ->value('goalie_player_id');
        if ($projected !== null) {
            return $this->result((int) $projected, 'goalie_projection', 'projected');
        }

        if (! Schema::hasTable('nhl_goalie_workload_projections')) {
            return null;
        }

        $workload = NhlGoalieProjectionRefresh::usable(DB::table('nhl_goalie_workload_projections'), 'nhl_goalie_workload_projections')
            ->where('target_season_id', $targetSeasonId)
            ->where('target_team_abbrev', $teamAbbrev)->whereNotIn('goalie_player_id', $blocked)
            ->orderByDesc('projected_starts')
            ->orderByDesc('projected_games')
            ->value('goalie_player_id');

        return $workload === null
            ? null
            : $this->result((int) $workload, 'workload_projection', 'projected');
    }

    /** Persist each side's first resolved NHL starter after puck drop, atomically. */
    public function lockBoxscoreStarters(int $nhlGameId, array $boxscore): void
    {
        $state = mb_strtoupper((string) ($boxscore['gameState'] ?? ''));
        if ((int) ($boxscore['id'] ?? 0) !== $nhlGameId || $state === '' || in_array($state, ['FUT', 'PRE'], true)) {
            return;
        }
        $game = DB::table('nhl_games')->where('nhl_game_id', $nhlGameId)->first();
        if ($game === null) {
            return;
        }
        foreach (['away', 'home'] as $side) {
            $teamField = $side . '_team_abbrev';
            $column = $side . '_starter_lock';
            if ($game->{$column} !== null) {
                continue;
            }
            if (mb_strtoupper((string) data_get($boxscore, $side . 'Team.abbrev')) !== mb_strtoupper((string) $game->{$teamField})) {
                continue;
            }
            $starter = $this->boxscoreStarter($nhlGameId, $boxscore, $side);
            if ($starter === null) {
                continue;
            }
            DB::table('nhl_games')->where('nhl_game_id', $nhlGameId)->whereNull($column)->update([
                $column => json_encode([
                    'nhl_player_id' => (int) $starter['playerId'],
                    'name' => data_get($starter, 'name.default'),
                    'locked_at' => now()->toIso8601String(),
                ], JSON_THROW_ON_ERROR),
            ]);
        }
    }

    /**
     * Resolve official starter identity without using projected workload or list order.
     *
     * @param array<string,mixed> $boxscore
     * @return array<string,mixed>|null
     */
    private function boxscoreStarter(int $gameId, array $boxscore, string $side): ?array
    {
        $rows = collect(data_get($boxscore, "playerByGameStats.{$side}Team.goalies", []))
            ->filter(fn ($row): bool => is_array($row) && (int) ($row['playerId'] ?? 0) > 0)
            ->keyBy('playerId');
        $explicit = $rows->filter(fn (array $row): bool => ($row['starter'] ?? false) === true);
        if ($explicit->isNotEmpty()) {
            return $explicit->count() === 1 ? $explicit->first() : null;
        }
        $played = $rows->filter(fn (array $row): bool => preg_match('/[1-9]/', (string) ($row['toi'] ?? '')) === 1);
        if ($played->count() === 1) {
            return $played->first();
        }
        if ($played->count() < 2) {
            return null;
        }

        $events = app(NhlPredictionInputContext::class)->remember(
            __METHOD__ . ':events', [$gameId], function () use ($gameId): ?array {
                try {
                    $response = Cache::remember('nhl:starter-events:' . $gameId, 60, function () use ($gameId): mixed {
                        return Http::acceptJson()->connectTimeout(5)->timeout(15)
                            ->get($this->getApiUrl('nhl', 'pbp', ['gameId' => $gameId]))->throw()->json();
                    });

                    return is_array($response) && (int) ($response['id'] ?? 0) === $gameId ? $response : null;
                } catch (\Throwable $exception) {
                    report($exception);

                    return null;
                }
            }
        );
        if ($events === null
            || data_get($events, "{$side}Team.abbrev") !== data_get($boxscore, "{$side}Team.abbrev")) {
            return null;
        }
        $event = collect($events['plays'] ?? [])
            ->filter(fn ($play): bool => is_array($play) && isset($play['sortOrder'])
                && $played->has((int) data_get($play, 'details.goalieInNetId')))
            ->sortBy('sortOrder')->first();

        return $event === null ? null : $played->get((int) data_get($event, 'details.goalieInNetId'));
    }

    /** Read a durable starter independently of cache, observations or later provider corrections. */
    public function lockedStarter(int $nhlGameId, string $teamAbbrev): ?array
    {
        $game = DB::table('nhl_games')->where('nhl_game_id', $nhlGameId)->first();
        foreach (['away', 'home'] as $side) {
            $teamField = $side . '_team_abbrev';
            if ($game === null || mb_strtoupper((string) $game->{$teamField}) !== mb_strtoupper($teamAbbrev)) {
                continue;
            }
            $column = $side . '_starter_lock';
            $lock = json_decode((string) ($game->{$column} ?? ''), true);
            if (! is_array($lock) || empty($lock['nhl_player_id'])) {
                return null;
            }
            $selected = $this->result((int) $lock['nhl_player_id'], 'nhl_boxscore', 'confirmed');

            return [...$selected, 'name' => $lock['name'] ?: $selected['name'],
                'provider' => 'nhl_boxscore', 'locked_at' => $lock['locked_at']];
        }

        return null;
    }

    /** Return every canonical team goalie, including prospects outside the NHL. */
    public function teamGoalies(string $teamAbbrev): Collection
    {
        return Player::query()->where('team_abbrev', mb_strtoupper($teamAbbrev))
            ->where(fn ($query) => $query->where('is_goalie', true)->orWhere('position', 'G')->orWhere('pos_type', 'G'))
            ->orderBy('full_name')->get(['id', 'nhl_id', 'full_name', 'head_shot_url', 'current_league_abbrev']);
    }

    /**
     * Resolve effective upcoming goalie slots without rewriting reported evidence.
     * Keep a supplied backup, swap an existing G2, then use strictly prior NHL GP.
     *
     * @param array<int,array<string,mixed>> $players
     * @param array<string,mixed>|null $starter
     * @return array<int,array<string,mixed>>
     */
    public function withGoaliePair(object $game, string $teamAbbrev, array $players, ?array $starter): array
    {
        $availability = app(NhlLineupAvailability::class);
        if (! $availability->applies($game)) {
            return $players;
        }
        $teamAbbrev = mb_strtoupper($teamAbbrev);
        $blocked = $availability->blocked($game, $teamAbbrev)->pluck('nhl_player_id')
            ->merge(collect($players)->where('lineup_role', 'scratch')->pluck('nhl_player_id'))
            ->filter()->map(fn ($id): int => (int) $id);
        $eligible = $this->teamGoalies($teamAbbrev)->toBase()->filter(fn (Player $player): bool =>
            (int) $player->nhl_id > 0 && ! $blocked->contains((int) $player->nhl_id))->keyBy('nhl_id');
        $listed = collect($players)->where('lineup_role', 'goalie')->where('line_key', 'G')
            ->whereIn('slot_index', [1, 2])->sortBy('slot_index')
            ->filter(fn (array $row): bool => $eligible->has((int) ($row['nhl_player_id'] ?? 0)));
        $starterId = (int) ($starter['nhl_player_id'] ?? $listed->first()['nhl_player_id'] ?? 0);
        $ranked = null;
        if ($starterId === 0 && $starter === null) {
            $splitSquad = DB::table('nhl_games')->whereDate('game_date', $game->game_date)
                ->where(fn ($query) => $query->where('away_team_abbrev', $teamAbbrev)->orWhere('home_team_abbrev', $teamAbbrev))
                ->count() > 1;
            if (! $splitSquad) {
                $ranked = $this->goaliesByPriorGames($game, $eligible);
                $starterId = (int) ($ranked->first()?->nhl_id ?? 0);
            }
        }
        if (! $eligible->has($starterId)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'goalies' => 'A resolved, eligible starting goalie belonging to '.$teamAbbrev.' is required.',
            ]);
        }
        $backupId = (int) data_get($starter, 'backup.nhl_player_id', 0);
        if ($backupId === $starterId || ! $eligible->has($backupId)) {
            $other = $listed->reject(fn (array $row): bool => (int) $row['nhl_player_id'] === $starterId);
            $backupId = (int) (($other->firstWhere('slot_index', 2) ?? $other->first())['nhl_player_id'] ?? 0);
        }
        if ($backupId === 0) {
            $current = NhlCurrentLineup::query()->with('observation.players')
                ->where('nhl_game_id', $game->nhl_game_id)->where('team_abbrev', $teamAbbrev)->first();
            $currentPlayers = $current?->observation?->isEligibleForGameDate(Carbon::parse($game->game_date))
                ? $current->observation->players : [];
            $previousGoalies = collect($currentPlayers)->where('lineup_role', 'goalie')
                ->where('line_key', 'G')->whereIn('slot_index', [1, 2])
                ->filter(fn ($row): bool => $eligible->has((int) $row['nhl_player_id']) && (int) $row['nhl_player_id'] !== $starterId);
            $backupId = (int) (($previousGoalies->firstWhere('slot_index', 2) ?? $previousGoalies->first())['nhl_player_id'] ?? 0);
        }
        if ($backupId === 0) {
            $ranked ??= $this->goaliesByPriorGames($game, $eligible);
            $backupId = (int) ($ranked->except($starterId)->first()?->nhl_id ?? 0);
        }
        if ($backupId === 0) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'goalies' => 'Two distinct eligible goalies are required for '.$teamAbbrev.'. No eligible backup could be found.',
            ]);
        }
        $rows = collect([$starterId, $backupId])->map(function (int $id, int $index) use ($eligible, $listed): array {
            $player = $eligible->get($id);

            return [...($listed->firstWhere('nhl_player_id', $id) ?? []),
                'player_id' => (int) $player->id, 'nhl_player_id' => $id, 'player_name' => $player->full_name,
                'lineup_role' => 'goalie', 'line_key' => 'G', 'slot_index' => $index + 1,
                'position' => 'G', 'resolution_status' => 'resolved', 'is_starter' => $index === 0];
        });

        return collect($players)->reject(fn (array $row): bool => ($row['lineup_role'] ?? null) === 'goalie')
            ->concat($rows)->values()->all();
    }

    /**
     * Rank current team members by actual prior regular-season appearances.
     * Last-season GP breaks ties, then NHL identity makes zero-history selection stable.
     *
     * @param Collection<int,Player> $eligible
     * @return Collection<int,Player>
     */
    private function goaliesByPriorGames(object $game, Collection $eligible): Collection
    {
        $season = (string) $game->season_id;
        $previous = ((int) substr($season, 0, 4) - 1).substr($season, 0, 4);
        $cutoff = min(Carbon::parse($game->game_date)->toDateString(), now('America/Toronto')->toDateString());
        $games = DB::table('nhl_game_summaries as summary')
            ->join('nhl_games as history', 'history.nhl_game_id', '=', 'summary.nhl_game_id')
            ->whereIn('summary.nhl_player_id', $eligible->keys())->where('summary.toi', '>', 0)
            ->whereIn('history.game_state', ['FINAL', 'OFF'])->where('history.game_type', 2)
            ->whereIn('history.season_id', [$season, $previous])->where('history.game_date', '<', $cutoff)
            ->selectRaw('summary.nhl_player_id, history.season_id, COUNT(*) as games')
            ->groupBy('summary.nhl_player_id', 'history.season_id')->get()
            ->keyBy(fn (object $row): string => $row->nhl_player_id.':'.$row->season_id);

        return $eligible->sort(function (Player $a, Player $b) use ($games, $season, $previous): int {
            foreach ([$season, $previous] as $period) {
                $comparison = (int) ($games->get($b->nhl_id.':'.$period)?->games ?? 0)
                    <=> (int) ($games->get($a->nhl_id.':'.$period)?->games ?? 0);
                if ($comparison !== 0) {
                    return $comparison;
                }
            }

            return (int) $a->nhl_id <=> (int) $b->nhl_id;
        });
    }

    private function official(int $nhlGameId, string $teamAbbrev): ?int
    {
        if (! Schema::hasTable('nhl_game_summaries') || ! Schema::hasColumn('nhl_game_summaries', 'goalie_started')) {
            return null;
        }

        $game = DB::table('nhl_games')->where('nhl_game_id', $nhlGameId)->first();
        if ($game === null) {
            return null;
        }
        $teamId = $game->home_team_abbrev === $teamAbbrev ? $game->home_team_id : $game->away_team_id;
        $goalieId = DB::table('nhl_game_summaries')
            ->where('nhl_game_id', $nhlGameId)
            ->where('nhl_team_id', $teamId)
            ->where('goalie_started', true)
            ->value('nhl_player_id');

        return $goalieId === null ? null : (int) $goalieId;
    }

    /** @return array<string,mixed>|null */
    private function observed(int $nhlGameId, string $teamAbbrev, array $blocked = []): ?array
    {
        if (! Schema::hasTable('nhl_starting_goalie_observations')) {
            return null;
        }

        $date = DB::table('nhl_starting_goalie_observations')
            ->where('nhl_game_id', $nhlGameId)
            ->where('team_abbrev', $teamAbbrev)
            ->value('game_date');
        $row = $date === null ? null : $this->rankedObservations(Carbon::parse($date), $nhlGameId, $blocked)
            ->first(fn (NhlStartingGoalieObservation $observation): bool => (int) $observation->nhl_game_id === $nhlGameId
                && $observation->team_abbrev === $teamAbbrev
                && ! in_array((int) $observation->nhl_player_id, $blocked, true)
                && ($observation->nhl_player_id !== null || $observation->provider === 'manual')
                && in_array($observation->status, ['confirmed', 'expected'], true));

        $manual = $row !== null && ($row->provider === 'manual' || (bool) $row->getAttribute('manual_lineup'));
        if ($manual && $row->nhl_player_id === null) {
            return [
                'nhl_player_id' => null, 'name' => $row->player_name,
                'avatar_url' => Player::query()->whereKey($row->player_id)->value('head_shot_url'),
                'status' => 'expected', 'selection_source' => 'manual_starter_override', 'provider' => 'manual',
            ];
        }

        return $row === null ? null : [
            ...$this->result((int) $row->nhl_player_id, $manual ? 'manual_starter_override' : 'starting_goalie_observation', (string) $row->status),
            'name' => $row->player_name,
            'provider' => $row->provider,
            'observed_at' => $row->getRawOriginal('fetched_at'),
            'backup' => data_get($row->raw_evidence, 'backup'),
        ];
    }

    /**
     * Rank current provider evidence consistently for public payloads and predictions.
     * Inspect the entire date before filtering a game: a split-squad conflict may
     * exist only in the other game's row. Historical evidence remains immutable.
     *
     * @return Collection<int, NhlStartingGoalieObservation>
     */
    public function rankedObservations(Carbon $date, ?int $nhlGameId = null, array $blocked = []): Collection
    {
        $game = $nhlGameId === null ? null : DB::table('nhl_games')->where('nhl_game_id', $nhlGameId)->first();
        $rows = NhlStartingGoalieObservation::query()
            ->whereDate('game_date', $date->toDateString())
            ->when($nhlGameId !== null, fn ($query) => $query->where(function ($query) use ($nhlGameId, $game): void {
                $query->where('nhl_game_id', $nhlGameId)
                    // Keep same-team RotoWire evidence to detect split-squad conflicts.
                    ->orWhere(fn ($query) => $query->where('provider', 'rotowire')
                        ->whereIn('team_abbrev', array_filter([$game?->away_team_abbrev, $game?->home_team_abbrev])));
            }))
            ->orderByDesc('fetched_at')->orderByDesc('id')->get();
        $lineupIds = $rows->whereIn('provider', ['public_lineup', 'manual'])->map(
            fn (NhlStartingGoalieObservation $row) => data_get($row->raw_evidence, 'lineup_observation_id')
        )->filter()->unique();
        $currentLineups = NhlCurrentLineup::query()->with('observation.players')
            ->whereIn('nhl_lineup_observation_id', $lineupIds)->get()
            ->filter(fn (NhlCurrentLineup $current): bool => $current->observation !== null
                && $current->observation->isEligibleForGameDate($date)
                && $current->hasVerifiedPlayers())
            ->keyBy('nhl_lineup_observation_id');
        // Stable sorting retains descending server observation time/id among
        // eligible reports; provider and confirmation status do not override it.
        $rows = $rows->filter(function (NhlStartingGoalieObservation $row) use ($currentLineups, $blocked): bool {
            if (in_array((int) $row->nhl_player_id, $blocked, true)) {
                return false;
            }
            $lineupId = data_get($row->raw_evidence, 'lineup_observation_id');
            if (! in_array($row->provider, ['public_lineup', 'manual'], true) || ! $lineupId) {
                return true;
            }
            $current = $currentLineups->get($lineupId);
            // Read-only annotation also recognizes manual evidence written before
            // manual submissions received their own goalie provider value.
            $row->setAttribute('manual_lineup', (bool) data_get($current?->observation?->raw_evidence, 'manual_override', false));

            return $current !== null && (int) $current->nhl_game_id === (int) $row->nhl_game_id
                && $current->team_abbrev === $row->team_abbrev;
        })->sortBy(fn (NhlStartingGoalieObservation $row): int =>
            in_array($row->status, ['confirmed', 'expected'], true) ? 0 : 1)
            ->unique(fn (NhlStartingGoalieObservation $row): string => $row->provider . ':'
                . ($row->nhl_game_id ?? $row->game_date->toDateString()) . ':' . $row->team_abbrev);

        $identities = [];
        $normalizer = app(PlayerIdentityNormalizer::class);
        foreach ($rows as $row) {
            if ($row->provider !== 'rotowire' || $row->nhl_game_id === null) {
                continue;
            }

            // Either canonical/provider identity or normalized name can expose a
            // duplicate, including observations recorded before name resolution.
            $keys = array_filter([
                $row->nhl_player_id ? 'nhl:' . $row->nhl_player_id : null,
                $row->provider_player_key ? 'provider:' . $row->provider_player_key : null,
                ($name = $normalizer->compactNormalizedName($row->player_name)) ? 'name:' . $name : null,
            ]);
            foreach ($keys as $key) {
                $identities[$row->team_abbrev . ':' . $key][$row->nhl_game_id][] = $row->id;
            }
        }

        $conflicting = [];
        foreach ($identities as $games) {
            if (count($games) > 1) {
                foreach ($games as $ids) {
                    foreach ($ids as $id) {
                        $conflicting[$id] = true;
                    }
                }
            }
        }

        return $rows->reject(fn (NhlStartingGoalieObservation $row): bool => isset($conflicting[$row->id]))->values();
    }

    /** @return array<string,mixed> */
    private function result(int $goalieId, string $source, string $status): array
    {
        $player = DB::table('players')->where('nhl_id', $goalieId)->first(['full_name', 'head_shot_url']);

        return [
            'nhl_player_id' => $goalieId,
            'name' => $player?->full_name ?? (string) $goalieId,
            'avatar_url' => $player?->head_shot_url,
            'status' => $status,
            'selection_source' => $source,
        ];
    }

    private function latestTargetSeasonId(): ?string
    {
        return Schema::hasTable('nhl_goalie_season_projections')
            ? DB::table('nhl_goalie_season_projections')->max('target_season_id')
            : null;
    }

    private function latestGoalieProjectionVersion(string $targetSeasonId): ?string
    {
        if (! Schema::hasTable('nhl_goalie_season_projections')
            || ! Schema::hasTable('nhl_goalie_projection_chance_buckets')) {
            return null;
        }

        return NhlGoalieProjectionRefresh::usable(DB::table('nhl_goalie_season_projections as projections'))
            ->join('nhl_goalie_projection_chance_buckets as buckets', function ($join): void {
                $join->on('buckets.projection_version', '=', 'projections.projection_version')
                    ->on('buckets.target_season_id', '=', 'projections.target_season_id')
                    ->on('buckets.goalie_player_id', '=', 'projections.goalie_player_id')
                    ->whereIn('buckets.projection_strength', ['ev', 'all']);
            })
            ->where('projections.target_season_id', $targetSeasonId)
            ->groupBy('projections.projection_version')
            ->orderByDesc(DB::raw('MAX(projections.projected_at)'))
            ->orderByDesc('projections.projection_version')
            ->value('projections.projection_version');
    }
}
