<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\NhlCurrentLineup;
use App\Models\NhlGame;
use App\Models\NhlLineupObservation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Builds public and partner-facing anticipated-lineup payloads from current projections. */
class NhlAnticipatedLineupPayload
{
    /** Create the payload builder with official live-game enrichment. */
    public function __construct(
        private readonly NhlGameLiveContext $liveContext,
        private readonly NhlGameLineupProjectionBuilder $projections,
        private readonly NhlAvailabilityPayload $availability,
    ) {
    }

    /**
     * Read every scheduled matchup without live provider requests or prediction assembly.
     *
     * @return array<string,mixed>
     */
    public function schedule(Carbon $date, NhlStartingGoalieSelector $goalies, ?int $nhlGameId = null): array
    {
        $lineups = collect($this->build($date, $nhlGameId, true)['anticipated_lineups'])
            ->keyBy(fn (array $lineup): string => $lineup['nhl_game_id'] . ':' . $lineup['team_abbrev']);
        $teamIds = DB::table('nhl_teams')->pluck('nhl_id', 'abbrev');
        $games = NhlGame::query()->whereDate('game_date', $date->toDateString())
            ->when($nhlGameId, fn ($query) => $query->where('nhl_game_id', $nhlGameId))
            ->orderBy('start_time_utc')->orderBy('nhl_game_id')->get()
            ->map(function (NhlGame $game) use ($lineups, $teamIds, $goalies): array {
                $teams = [];
                foreach (['away', 'home'] as $side) {
                    $abbrev = (string) $game->{$side . '_team_abbrev'};
                    $lineup = $lineups->get($game->nhl_game_id . ':' . $abbrev);
                    $starter = $goalies->select((int) $game->nhl_game_id, $abbrev, (string) $game->season_id);
                    if ($starter === null && app(NhlLineupAvailability::class)->applies($game)) {
                        $first = collect($lineup['players'] ?? [])->where('lineup_role', 'goalie')->firstWhere('slot_index', 1);
                        $starter = $first === null ? null : ['nhl_player_id' => $first['nhl_player_id'],
                            'name' => $first['player_name'], 'selection_source' => 'prediction_starter', 'status' => 'projected'];
                    }
                    $teams[$side] = [
                        'team_id' => $game->{$side . '_team_id'} ?? $teamIds->get($abbrev),
                        'team_abbrev' => $abbrev,
                        'lineup_status' => match (true) {
                            $lineup === null => 'not_reported',
                            ($lineup['evidence_status'] ?? null) === 'projected' => 'projected',
                            (bool) ($lineup['manual_override'] ?? false) => 'manual',
                            $lineup['evidence_status'] === 'official' => 'official',
                            default => 'reported',
                        },
                        'evidence_status' => $lineup['evidence_status'] ?? null,
                        'updated_at' => $lineup['last_observed_at'] ?? null,
                        'players' => $lineup['players'] ?? [],
                        'sources' => $lineup['sources'] ?? [],
                        'prediction_revision_id' => $lineup['prediction_revision_id'] ?? null,
                        'predicted_at' => $lineup['predicted_at'] ?? null,
                        'starting_goalie' => $starter,
                    ];
                }

                return [
                    'nhl_game_id' => $game->nhl_game_id,
                    'game_date' => $game->game_date->toDateString(),
                    'start_time_utc' => $game->start_time_utc?->toIso8601String(),
                    'game_state' => $game->game_state,
                    'teams' => $teams,
                ];
            });

        return ['games' => $games, 'meta' => [
            'date' => $date->toDateString(), 'count' => $games->count(),
            'generated_at' => now()->toIso8601String(),
        ]];
    }

    /**
     * Return compact schedule/score facts without assembling lineups or predictions.
     *
     * @return array<string,mixed>
     */
    public function scoreboard(Carbon $start, Carbon $end): array
    {
        $games = NhlGame::query()->whereBetween('game_date', [$start->toDateString(), $end->toDateString()])
            ->orderBy('game_date')->orderBy('start_time_utc')->orderBy('nhl_game_id')->get();
        $probabilities = $this->scoreboardWinProbabilities($games);
        $rows = $games->map(function (NhlGame $game) use ($probabilities): array {
            $storedState = mb_strtoupper((string) $game->game_state);
            $finished = in_array($storedState, ['FINAL', 'OFF'], true);
            $hasFinalScore = $finished && $game->away_team_score !== null && $game->home_team_score !== null;
            $today = Carbon::now('UTC')->startOfDay();
            $older = $game->game_date->toDateString() < $today->copy()->subDay()->toDateString();
            if ($hasFinalScore) {
                $live = null;
            } elseif (($older && ! in_array($storedState, ['PPD', 'CNCL'], true))
                || ($finished && $game->game_date->toDateString() <= $today->toDateString())) {
                $this->liveContext->refreshFinalScore($game);
                $live = null;
            } else {
                $live = $this->recentGameContext($game, true);
            }
            $provider = $live['live_game'] ?? null;
            $state = mb_strtoupper((string) ($provider['game_state'] ?? $live['state'] ?? $game->game_state));
            $liveState = $state !== '' && ! in_array($state, ['FUT', 'PRE', 'FINAL', 'OFF', 'PPD', 'CNCL'], true);
            $available = ! $liveState || $provider !== null;
            $showScore = ! in_array($state, ['', 'FUT', 'PRE', 'PPD', 'CNCL'], true)
                && ($provider !== null || ($live['show_score'] ?? false)
                    || (in_array($state, ['FINAL', 'OFF'], true)
                        && $game->away_team_score !== null && $game->home_team_score !== null));
            $teams = [];
            foreach (['away', 'home'] as $side) {
                $team = $provider[$side] ?? null;
                $teams[$side] = [
                    'team_abbrev' => $available ? ($team['team_abbrev'] ?? $game->{$side.'_team_abbrev'}) : null,
                    'team_logo' => $available ? ($team['team_logo'] ?? $game->{$side.'_team_logo'}) : null,
                    'score' => $showScore && $available ? ($team['score'] ?? $game->{$side.'_team_score'}) : null,
                ];
                // Live identity and scores must come only from provider JSON.
                if ($provider !== null) {
                    $teams[$side] = ['team_abbrev' => $team['team_abbrev'] ?? null,
                        'team_logo' => $team['team_logo'] ?? null, 'score' => $showScore ? ($team['score'] ?? null) : null];
                }
                $market = collect($probabilities->get($game->nhl_game_id, []))->first(fn (array $row): bool =>
                    ($row['market_key'] ?? null) === 'moneyline' && ($row['period_key'] ?? null) === 'full_game'
                    && ($row['selection_key'] ?? null) === $side
                    && ($row['team_abbrev'] ?? null) === $teams[$side]['team_abbrev']);
                $probability = $market['probability'] ?? null;
                $teams[$side]['win_probability'] = in_array($state, ['FUT', 'PRE'], true) && $available
                    && is_numeric($probability) && is_finite((float) $probability)
                    && $probability >= 0 && $probability <= 1 ? (float) $probability : null;
            }

            return ['nhl_game_id' => $game->nhl_game_id, 'href' => route('games.show', $game->nhl_game_id),
                'game_date' => $game->game_date->toDateString(),
                'start_time_utc' => $liveState ? ($provider['start_time_utc'] ?? null)
                    : ($provider['start_time_utc'] ?? $game->start_time_utc?->toIso8601String()),
                'game_state' => $state, 'live_data_unavailable' => ! $available,
                'time_remaining' => $provider['time_remaining'] ?? null,
                'in_intermission' => $provider['in_intermission'] ?? null,
                'period_number' => $provider['period_number'] ?? null,
                'period_type' => $provider['period_type'] ?? null, ...$teams];
        });
        $bounds = NhlGame::query()->selectRaw('MIN(game_date) AS first_date, MAX(game_date) AS last_date')->first();

        return ['games' => $rows, 'meta' => ['start' => $start->toDateString(), 'end' => $end->toDateString(),
            'min_date' => $bounds?->first_date, 'max_date' => $bounds?->last_date,
            'timezone' => 'America/Toronto', 'generated_at' => now()->toIso8601String()]];
    }

    /** Read only saved public moneyline probabilities, in one batch, without prediction assembly.
     * @param Collection<int,NhlGame> $games
     * @return Collection<int,array<int,array<string,mixed>>>
     */
    private function scoreboardWinProbabilities(Collection $games): Collection
    {
        $ids = $games->filter(fn (NhlGame $game): bool => in_array(mb_strtoupper((string) $game->game_state), ['FUT', 'PRE'], true))
            ->pluck('nhl_game_id');
        if ($ids->isEmpty() || ! Schema::hasTable('nhl_game_prediction_revisions')) {
            return collect();
        }
        $latest = DB::table('nhl_game_prediction_revisions')->whereIn('nhl_game_id', $ids)
            ->where('is_canonical', true)->where('prediction_available', true)
            ->selectRaw('MAX(id) as id')->groupBy('nhl_game_id');

        return DB::table('nhl_game_prediction_revisions')->whereIn('id', $latest)
            ->get(['nhl_game_id', 'payload->market_probabilities as markets'])->keyBy('nhl_game_id')
            ->map(function (object $row): array {
                $markets = is_string($row->markets) ? json_decode($row->markets, true) : $row->markets;
                return is_array($markets) ? array_values(array_filter($markets, 'is_array')) : [];
            });
    }

    /** @return array<string,mixed> */
    public function page(Carbon $date): array
    {
        $lineups = collect($this->build($date)['anticipated_lineups'])
            ->keyBy(fn (array $lineup): string => $lineup['nhl_game_id'] . ':' . $lineup['team_abbrev']);
        $games = NhlGame::query()
            ->whereDate('game_date', $date->toDateString())
            ->orderBy('start_time_utc')
            ->orderBy('nhl_game_id')
            ->get();
        $scoreGameIds = $this->processedScoreGameIds($games);
        $games = $games->map(function (NhlGame $game) use ($lineups, $scoreGameIds): array {
            $live = $this->recentGameContext($game);

            return $this->game(
                $game,
                $lineups,
                $scoreGameIds->contains((int) $game->nhl_game_id) || ($live['show_score'] ?? false),
                $live
            );
        });

        return [
            'games' => $games,
            'meta' => [
                'date' => $date->toDateString(),
                'count' => $games->count(),
                'generated_at' => now()->toIso8601String(),
            ],
        ];
    }

    /** @return array<string,mixed> */
    public function gamePage(int $nhlGameId): array
    {
        $game = NhlGame::query()->findOrFail($nhlGameId);
        $lineups = collect($this->build($game->game_date, $nhlGameId)['anticipated_lineups'])
            ->keyBy(fn (array $lineup): string => $lineup['nhl_game_id'] . ':' . $lineup['team_abbrev']);

        $live = $this->recentGameContext($game);

        $detail = $this->game($game, $lineups, (bool) ($live['show_score'] ?? false), $live);
        if (! ($detail['live_mode'] ?? false)) {
            $season = (string) $game->season_id;
            $modelId = $this->projections->latestUsableSatModelId($season);
            foreach (['away', 'home'] as $side) {
                $team = (string) $detail[$side]['team_abbrev'];
                $detail[$side] = [...$detail[$side], ...$this->projections->teamPreview(
                    $detail[$side]['lineup'], $team, $season, (int) $game->game_type, $modelId
                )];
                $detail[$side]['injuries'] = $team === '' ? [] : $this->availability->injuries($team)['injuries'];
            }
        }

        return ['game' => $detail];
    }

    /**
     * Read current authoritative lineups, optionally filling missing teams from saved predictions.
     *
     * @return array<string,mixed>
     */
    public function build(Carbon $date, ?int $nhlGameId = null, bool $preferPrediction = false): array
    {
        $games = DB::table('nhl_games')->whereDate('game_date', $date->toDateString())
            ->when($nhlGameId, fn ($query) => $query->where('nhl_game_id', $nhlGameId))
            ->get()->keyBy('nhl_game_id');
        $rows = NhlCurrentLineup::query()->with([
            'observation.players',
            'observation.source',
            'components.observation.players',
            'components.observation.source',
        ])
            ->whereIn('nhl_game_id', $games->keys())->orderBy('nhl_game_id')->orderBy('team_abbrev')->get()
            ->filter(fn (NhlCurrentLineup $row): bool => $this->isEligible($row, $date));
        $lineups = $rows->toBase()->map(function (NhlCurrentLineup $row) use ($games): ?array {
            $lineup = $this->withGoalies($this->lineup($row), $games->get($row->nhl_game_id));

            return app(NhlLineupAvailability::class)->errors(
                $games->get($row->nhl_game_id), $row->team_abbrev, $lineup['players']
            ) === [] ? $lineup : null;
        })->filter()->keyBy(fn (array $lineup): string => $lineup['nhl_game_id'].':'.$lineup['team_abbrev']);
        // Avoid loading large saved revisions when both current team rosters are already usable.
        $missing = $games->filter(fn (object $game): bool => ! $lineups->has($game->nhl_game_id.':'.$game->away_team_abbrev)
            || ! $lineups->has($game->nhl_game_id.':'.$game->home_team_abbrev));
        $saved = $preferPrediction ? $this->savedPredictionLineups($missing) : collect();
        $lineups = $saved->merge($lineups)->sortKeys()->values();

        return [
            'anticipated_lineups' => $lineups->values(),
            'meta' => [
                'date' => $date->toDateString(),
                'nhl_game_id' => $nhlGameId,
                'count' => $lineups->count(),
                'generated_at' => now()->toIso8601String(),
            ],
        ];
    }

    /** Compare effective player assignments independently of source metadata and timestamps. */
    public static function playerFingerprint(iterable $players): string
    {
        $slots = collect($players)->map(fn ($player): array => [
            'identity' => data_get($player, 'nhl_player_id') ?: mb_strtolower(trim((string) (
                data_get($player, 'player_name') ?? data_get($player, 'name', '')
            ))),
            'role' => data_get($player, 'lineup_role'),
            'line' => data_get($player, 'line_key'),
            'slot' => (int) data_get($player, 'slot_index'),
            'pp' => data_get($player, 'power_play_unit'),
            'pk' => data_get($player, 'penalty_kill_unit'),
        ])->sortBy(fn (array $slot): string => json_encode($slot, JSON_THROW_ON_ERROR))->values()->all();

        return hash('sha256', json_encode($slots, JSON_THROW_ON_ERROR));
    }

    /** Read the same latest successful revisions as the prediction API, without rebuilding inputs or writing reports. */
    private function savedPredictionLineups(Collection $games): Collection
    {
        $available = app(NhlLineupAvailability::class);
        $games = $games->filter(fn (object $game): bool => $available->applies($game));
        if ($games->isEmpty()) {
            return collect();
        }
        $latest = DB::table('nhl_game_prediction_revisions')->whereIn('nhl_game_id', $games->keys())
            ->where('prediction_available', true)->select('nhl_game_id')->selectRaw('MAX(id) AS revision_id')->groupBy('nhl_game_id');
        $revisions = DB::table('nhl_game_prediction_revisions as revision')->joinSub($latest, 'latest',
            fn ($join) => $join->on('revision.id', '=', 'latest.revision_id'))
            ->get(['revision.id', 'revision.nhl_game_id', 'revision.predicted_at', 'revision.payload']);
        $lineups = collect();
        foreach ($revisions as $revision) {
            $game = $games->get($revision->nhl_game_id);
            $payload = json_decode($revision->payload, true);
            if (! is_array($payload) || (int) data_get($payload, 'game.nhl_game_id') !== (int) $game->nhl_game_id) {
                continue;
            }
            $payload = NhlGamePredictionPayload::synchronizePredictionLineups($payload);
            foreach (['away', 'home'] as $side) {
                $lineup = $payload['anticipated_lineups'][$side] ?? null;
                $abbrev = (string) $game->{$side.'_team_abbrev'};
                if (! is_array($lineup) || ($lineup['team_abbrev'] ?? null) !== $abbrev
                    || (int) ($lineup['nhl_game_id'] ?? $game->nhl_game_id) !== (int) $game->nhl_game_id) {
                    continue;
                }
                $lineup = $this->withGoalies($lineup, $game);
                $players = collect($lineup['players'] ?? []);
                $skaters = $players->whereIn('lineup_role', ['forward', 'defense']);
                $ids = $skaters->pluck('nhl_player_id')->filter(fn ($id): bool => $id !== null);
                if ($skaters->where('lineup_role', 'forward')->count() !== 12
                    || $skaters->where('lineup_role', 'defense')->count() !== 6
                    || $ids->contains(fn ($id): bool => ! is_numeric($id) || (int) $id <= 0)
                    || $ids->unique()->count() !== $ids->count()
                    || $available->errors($game, $abbrev, $players->all()) !== []) {
                    continue;
                }
                $lineups->put($game->nhl_game_id.':'.$abbrev, [...$lineup,
                    'nhl_game_id' => (int) $game->nhl_game_id, 'team_id' => (int) $game->{$side.'_team_id'},
                    'prediction_revision_id' => (int) $revision->id,
                    'predicted_at' => Carbon::parse($revision->predicted_at)->toIso8601String()]);
            }
        }

        return $lineups;
    }

    /** @return array<string,mixed>|null */
    public function forGameTeam(int $nhlGameId, string $teamAbbrev, bool $requireCorroboration = true): ?array
    {
        return app(NhlPredictionInputContext::class)->remember(
            __METHOD__, [$nhlGameId, $teamAbbrev, $requireCorroboration],
            fn (): ?array => $this->loadGameTeam($nhlGameId, $teamAbbrev, $requireCorroboration)
        );
    }

    /** Resolve current lineup evidence without the prediction-local snapshot. */
    private function loadGameTeam(int $nhlGameId, string $teamAbbrev, bool $requireCorroboration): ?array
    {
        $row = NhlCurrentLineup::query()->with([
            'observation.players',
            'observation.source',
            'components.observation.players',
            'components.observation.source',
        ])
            ->where('nhl_game_id', $nhlGameId)->where('team_abbrev', mb_strtoupper($teamAbbrev))
            ->when($requireCorroboration, fn ($query) => $query->whereIn('evidence_status', ['official', 'corroborated', 'strongly_corroborated']))
            ->first();

        $gameDate = NhlGame::query()->where('nhl_game_id', $nhlGameId)->value('game_date');
        if ($row !== null && ($gameDate === null || ! $this->isEligible($row, (string) $gameDate))) {
            return null;
        }

        $game = NhlGame::query()->find($nhlGameId);
        $lineup = $row ? $this->lineup($row) : null;
        if ($lineup !== null && $game !== null) {
            $lineup = $this->withGoalies($lineup, $game);
        }
        if ($lineup !== null && $game !== null && app(NhlLineupAvailability::class)->errors($game, $teamAbbrev, $lineup['players'] ?? []) !== []) {
            return null;
        }

        return $lineup;
    }

    /** Align effective goalie slots on every current-lineup read; preserve source observations. */
    private function withGoalies(array $lineup, object $game): array
    {
        if (app(NhlLineupAvailability::class)->applies($game)) {
            $selector = app(NhlStartingGoalieSelector::class);
            $lineup['players'] = $selector->withGoaliePair($game, $lineup['team_abbrev'],
                collect($lineup['players'])->map(fn ($player): array => (array) $player)->all(),
                $selector->select((int) $game->nhl_game_id, $lineup['team_abbrev'], (string) $game->season_id));
        }

        return $lineup;
    }

    /** @return array<string,mixed> */
    private function lineup(NhlCurrentLineup $row): array
    {
        $observation = $row->observation;
        $componentObservations = $row->components->pluck('observation')->filter();
        $representativeComponents = $row->components->where('is_representative', true);
        if ($representativeComponents->isNotEmpty()) {
            $forwardObservation = $representativeComponents
                ->firstWhere('component_type', 'forwards')?->observation;
            $defenseObservation = $representativeComponents
                ->firstWhere('component_type', 'defense')?->observation;
            $supplementalObservation = collect([$forwardObservation, $defenseObservation])->filter()
                ->sortByDesc(fn (NhlLineupObservation $item): int =>
                    ($item->provider_published_at ?? $item->observed_at)?->timestamp ?? 0)
                ->first();
            $players = collect($forwardObservation?->players ?? [])->where('lineup_role', 'forward')
                ->concat(collect($defenseObservation?->players ?? [])->where('lineup_role', 'defense'))
                ->concat(collect($supplementalObservation?->players ?? [])->whereIn('lineup_role', ['goalie', 'scratch']));
            $sources = $componentObservations->unique('source_id');
        } else {
            $players = $observation->players;
            $sources = $this->legacySources($row, $observation);
        }

        return [
            'nhl_game_id' => $row->nhl_game_id,
            'team_id' => $row->team_id,
            'team_abbrev' => $row->team_abbrev,
            'evidence_status' => $row->evidence_status,
            'manual_override' => (bool) data_get($observation->raw_evidence, 'manual_override', false),
            'source_count' => $row->source_count,
            'first_observed_at' => $row->first_observed_at?->toIso8601String(),
            'last_observed_at' => $row->last_observed_at?->toIso8601String(),
            'players' => $players->sortBy(fn ($player): string => sprintf('%s:%02d', $player->line_key, $player->slot_index))
                ->map(fn ($player): array => [
                    'player_id' => $player->player_id,
                    'nhl_player_id' => $player->nhl_player_id,
                    'player_name' => $player->player_name,
                    'lineup_role' => $player->lineup_role,
                    'line_key' => $player->line_key,
                    'slot_index' => $player->slot_index,
                    'power_play_unit' => $player->power_play_unit,
                    'penalty_kill_unit' => $player->penalty_kill_unit,
                    'resolution_status' => $player->resolution_status,
                ])->values(),
            'sources' => $sources->map(fn (NhlLineupObservation $sourceObservation): array => [
                'source_id' => $sourceObservation->source_id,
                'name' => $sourceObservation->source->name,
                'handle' => $sourceObservation->source->handle,
                'platform' => $sourceObservation->source->platform,
                'post_url' => $sourceObservation->post_url,
                'published_at' => $sourceObservation->provider_published_at?->toIso8601String(),
                'observed_at' => $sourceObservation->observed_at?->toIso8601String(),
                'engagement' => [
                    'likes' => $sourceObservation->like_count,
                    'replies' => $sourceObservation->reply_count,
                    'reposts' => $sourceObservation->repost_count,
                    'views' => $sourceObservation->view_count,
                ],
            ])->values(),
        ];
    }

    private function isEligible(NhlCurrentLineup $row, string|Carbon $gameDate): bool
    {
        if (! $row->hasVerifiedPlayers(true)) {
            return false;
        }
        $representatives = $row->components->where('is_representative', true)->pluck('observation')->filter();
        if ($representatives->isEmpty()) {
            return $row->observation !== null && $row->observation->isEligibleForGameDate($gameDate);
        }

        return $representatives->count() === 2
            && $representatives->every(fn (NhlLineupObservation $observation): bool =>
                $observation->isEligibleForGameDate($gameDate));
    }

    /** @return Collection<int,NhlLineupObservation> */
    private function legacySources(NhlCurrentLineup $row, NhlLineupObservation $observation): Collection
    {
        $cutoff = ($observation->provider_published_at ?? $observation->observed_at)->copy()->subHours(6);
        $gameDate = NhlGame::query()->where('nhl_game_id', $row->nhl_game_id)->value('game_date');
        $eligibleFrom = NhlLineupObservation::evidenceCutoff((string) $gameDate);
        if ($cutoff->lt($eligibleFrom)) {
            $cutoff = $eligibleFrom;
        }

        return NhlLineupObservation::query()->with('source')
            ->where('nhl_game_id', $row->nhl_game_id)->where('team_id', $row->team_id)
            ->where('structure_hash', $row->structure_hash)
            ->where(fn ($query) => $query->where('raw_evidence->manual_override', true)
                ->orWhere(fn ($fresh) => $fresh->where('provider_published_at', '>=', $cutoff)
                    ->orWhere(fn ($fallback) => $fallback->whereNull('provider_published_at')
                        ->where('observed_at', '>=', $cutoff))))
            ->get()->unique('source_id');
    }

    /**
     * @param Collection<string,array<string,mixed>> $lineups
     * @return array<string,mixed>
     */
    private function game(
        NhlGame $game,
        Collection $lineups,
        bool $includeScore = false,
        ?array $live = null
    ): array
    {
        $pregame = in_array($live['state'] ?? null, ['FUT', 'PRE'], true);
        $state = $live['state'] ?? $game->game_state;
        if (filled($state) && ! in_array($state, ['FUT', 'PRE', 'FINAL'], true)) {
            $emptyTeam = ['team_id' => null, 'team_abbrev' => null, 'team_name' => null,
                'team_logo' => null, 'score' => null, 'sog' => null, 'goalies' => [],
                'starting_goalie' => null, 'lineup' => null];

            return ['nhl_game_id' => $game->nhl_game_id, ...($live['live_game'] ?? [
                'game_date' => null, 'start_time_utc' => null, 'game_type' => null,
                'game_state' => null, 'game_state_label' => null,
                'live_mode' => true, 'live_data_unavailable' => true,
                'away' => $emptyTeam, 'home' => $emptyTeam,
            ])];
        }
        $showGoalie = $pregame || ($state !== null && $state !== '' && ! in_array($state, ['FUT', 'PRE', 'FINAL'], true));

        return [
            'nhl_game_id' => $game->nhl_game_id,
            'game_date' => $game->game_date->toDateString(),
            'start_time_utc' => $game->start_time_utc?->toIso8601String(),
            'game_type' => $game->game_type,
            'game_state' => $live['state'] ?? $game->game_state,
            'game_state_label' => $live['label'] ?? null,
            'away' => [
                'team_id' => $game->away_team_id,
                'team_abbrev' => $game->away_team_abbrev,
                'team_name' => $game->away_team_common_name,
                'team_logo' => $game->away_team_logo,
                'score' => $includeScore ? $game->away_team_score : null,
                'sog' => $includeScore ? $game->away_team_sog : null,
                'starting_goalie' => $showGoalie ? ($live['away_goalie'] ?? null) : null,
                'lineup' => $lineups->get($game->nhl_game_id . ':' . $game->away_team_abbrev),
            ],
            'home' => [
                'team_id' => $game->home_team_id,
                'team_abbrev' => $game->home_team_abbrev,
                'team_name' => $game->home_team_common_name,
                'team_logo' => $game->home_team_logo,
                'score' => $includeScore ? $game->home_team_score : null,
                'sog' => $includeScore ? $game->home_team_sog : null,
                'starting_goalie' => $showGoalie ? ($live['home_goalie'] ?? null) : null,
                'lineup' => $lineups->get($game->nhl_game_id . ':' . $game->home_team_abbrev),
            ],
        ];
    }

    /**
     * Return games whose completed boxscore import contains rows for both teams and final scores.
     *
     * @param Collection<int,NhlGame> $games
     * @return Collection<int,int>
     */
    private function processedScoreGameIds(Collection $games): Collection
    {
        $gamesWithScores = $games
            ->filter(fn (NhlGame $game): bool =>
                $game->away_team_score !== null && $game->home_team_score !== null)
            ->pluck('nhl_game_id')
            ->map(fn (mixed $gameId): int => (int) $gameId)
            ->values();
        if ($gamesWithScores->isEmpty()) {
            return collect();
        }

        $completedGameIds = DB::table('nhl_import_progress')
            ->where('import_type', 'boxscore')
            ->where('status', 'completed')
            ->whereIn('game_id', $gamesWithScores->map(fn (int $gameId): string => (string) $gameId))
            ->pluck('game_id')
            ->map(fn (mixed $gameId): int => (int) $gameId)
            ->values();
        if ($completedGameIds->isEmpty()) {
            return collect();
        }

        return DB::table('nhl_boxscores')
            ->whereIn('nhl_game_id', $completedGameIds)
            ->select('nhl_game_id')
            ->groupBy('nhl_game_id')
            ->havingRaw('COUNT(DISTINCT nhl_team_id) >= 2')
            ->pluck('nhl_game_id')
            ->map(fn (mixed $gameId): int => (int) $gameId)
            ->values();
    }

    /** @return array<string,mixed>|null */
    private function recentGameContext(NhlGame $game, bool $compact = false): ?array
    {
        $today = Carbon::now('UTC')->startOfDay();
        if (! in_array($game->game_date->toDateString(), [
            $today->toDateString(), $today->copy()->subDay()->toDateString(),
        ], true)) {
            return null;
        }

        if ($game->game_state !== 'FINAL') {
            $context = $compact ? $this->liveContext->sharedForGame($game, true) : $this->liveContext->sharedForGame($game);
            if ($context !== null && filled($context['state'] ?? null)) {
                return $context;
            }
        }

        $state = mb_strtoupper((string) $game->game_state);
        return [
            'state' => $state,
            'label' => match ($state) {
                'FUT' => 'Pregame',
                'PRE' => 'Starting soon',
                'FINAL' => 'Final',
                default => $state === '' ? null : 'Live',
            },
            'show_score' => $state === 'FINAL'
                && $game->away_team_score !== null && $game->home_team_score !== null,
        ];
    }
}
