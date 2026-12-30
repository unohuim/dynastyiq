<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\NhlModelRun;
use App\Models\NhlSatEngine;
use App\Models\NhlSatEngineStack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Builds partner game payloads through the shared default pregame EV/PP/PK calculator.
 */
class NhlGamePredictionPayload
{

    private const PRESEASON_GAME_TYPE = 1;
    private const GOALIE_GSAX_WEIGHT = 0.70;
    private const GOALIE_MATCHUP_WEIGHT = 0.30;
    private const MONEYLINE_SCORE_DISTRIBUTION_MAX_GOALS = 15;
    private const DEFAULT_PUCKLINE_SPREAD = 1.5;
    private const DEFAULT_TOTAL_LINE = 6.0;
    private const SKATER_CONFIDENCE_COVERAGE_TARGET = 0.99;
    private const INPUT_CONFIDENCE_SKATER_WEIGHT = 0.70;
    private const INPUT_CONFIDENCE_GOALIE_WEIGHT = 0.30;
    // Temporary qualification window pending the next engine revision.
    private const PICK_CONFIDENCE_MIN = 67;
    private const PICK_CONFIDENCE_MAX = 70;

    public function __construct(
        private readonly NhlProjectedTeamMatchupSimulator $simulator,
        private readonly NhlAnticipatedLineupPayload $anticipatedLineups,
        private readonly NhlGameLineupProjectionBuilder $lineupProjections,
        private readonly NhlAnticipatedLineupImporter $lineupImporter,
        private readonly NhlStartingGoalieSelector $startingGoalies,
    ) {
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public function build(int $nhlGameId, array $overrides = []): array
    {
        return app(NhlPredictionInputContext::class)->run(
            fn (): array => $this->buildCustomPrediction($nhlGameId, $overrides)
        );
    }

    /** Evaluate one explicit Engine without stack delegation or the partner response cache.
     * @return array<string,mixed>
     */
    public function previewEngine(int $gameId, NhlSatEngine $engine, ?int $productionModelId): array
    {
        $result = $this->build($gameId, ['sat_model_run_id' => $productionModelId ?? $engine->model_run_id]);
        $internal = data_get($result, 'prediction.confidence_score');

        return [
            'prediction_available' => $result['prediction_available'] ?? false,
            'pick_qualified' => $result['pick_qualified'] ?? null,
            'internal_confidence' => $internal,
            'skater_confidence' => data_get($result, '_confidence_components.skater'),
            'goalie_confidence' => data_get($result, '_confidence_components.goalie'),
            'model_run_id' => data_get($result, 'inputs.sat_model_run_id'),
            'qualification_model_run_id' => data_get($result, 'inputs.qualification_model_run_id'),
            'qualification_spread' => $result['_qualification_spread'] ?? null,
            'prediction' => $result['prediction'] ?? null,
            'reason' => $result['reason'] ?? null,
        ];
    }

    /** Preview the shared calculator using an explicitly selected stack's model override.
     * @return array<string,mixed>
     */
    public function previewStack(int $gameId, NhlSatEngineStack $stack): array
    {
        $stack->load('members.engine');
        $model = $stack->production_model_run_id;
        $result = $this->build($gameId, $model === null ? [] : ['sat_model_run_id' => $model]);

        return [
            'prediction_available' => $result['prediction_available'] ?? false,
            'pick_qualified' => $result['pick_qualified'] ?? false,
            'engine_id' => data_get($result, 'inputs.engine_id'),
            'result_engine_id' => $result['_result_engine_id'] ?? data_get($result, 'inputs.engine_id'),
            'attempts' => $result['_engine_attempts'] ?? [],
            'internal_confidence' => $result['_internal_confidence'] ?? null,
            'skater_confidence' => data_get($result, '_confidence_components.skater'),
            'goalie_confidence' => data_get($result, '_confidence_components.goalie'),
            'qualification_spread' => $result['_qualification_spread'] ?? null,
            'model_run_id' => data_get($result, 'inputs.sat_model_run_id'),
            'prediction' => $result['prediction'] ?? null,
            'reason' => $result['reason'] ?? null,
        ];
    }

    /** Assemble the existing API envelope exclusively from the shared EV/PP/PK calculation. */
    private function buildCustomPrediction(int $gameId, array $overrides): array
    {
        $service = app(NhlCustomGameForecast::class);
        $forecast = $service->predict($gameId, isset($overrides['sat_model_run_id']) ? (int) $overrides['sat_model_run_id'] : null,
            (bool) ($overrides['use_stored_boxscore'] ?? false));
        $game = $forecast['game'];
        $pregameMatchup = isset($forecast['input']['prepared_population_id'])
            ? app(NhlPreparedPredictionInputs::class)->matchup((int) $forecast['input']['prepared_population_id'], $forecast['game'])
            : app(NhlPublicGamePage::class)->predictionMatchup($gameId, $forecast['source_fingerprint']);
        $custom = $forecast['prediction'];
        $model = $forecast['model'];
        $matchup = $service->matchup($forecast);
        $goalieVersion = 'sat-model-'.$model->id.'-goalie-per60-v1';
        $goalies = $teams = $lineups = $reasons = [];
        foreach (['away' => 'home', 'home' => 'away'] as $venue => $opponent) {
            $abbrev = $game->{$venue.'_team_abbrev'};
            $starterId = $custom['teams'][$venue]['starting_goalie_id'] ?? null;
            $goalie = app(NhlGoalieProjectionRefresh::class)->goalie($model, $starterId === null ? null : (int) $starterId,
                $abbrev, $forecast['input']['retained_bucket_keys'] ?? []);
            $goalie['matchup_sog_against_per_game'] = $custom['teams'][$opponent]['sog'];
            $goalie['matchup_predicted_ga_per_game'] = $custom['teams'][$opponent]['goals'];
            $goalie['matchup_value_per_game'] = null;
            $goalie['goal_adjustment_applied'] = false;
            $goalie['confidence_score'] = $custom['teams'][$venue]['goalie_input_confidence_score'] ?? $goalie['confidence_score'] ?? 50;
            $goalies[$venue] = $goalie;
            $side = $matchup['sides'][$venue === 'away' ? 0 : 1];
            $lineups[$venue] = $forecast['input']['teams'][$venue]['lineup'] ?? self::calculatedLineup(
                $gameId, $abbrev, $side['roster'] ?? [], $goalie, $custom['teams'][$venue]['lineup_source']
            );
            $teams[$venue] = $this->withDressedRoster($this->teamPayload($side), $lineups[$venue], $goalie);
            $reasons[$venue] = $this->reasonPayload($side);
        }
        $away = $custom['teams']['away']['goals'];
        $home = $custom['teams']['home']['goals'];
        $winnerSide = $custom['recommendation'] === 'OT' ? 'pickem'
            : ($custom['recommendation'] === $game->home_team_abbrev ? 'home' : 'away');
        $edge = $this->goalieEdge($game->away_team_abbrev, $game->home_team_abbrev, $goalies['away'], $goalies['home']);
        $edge['available'] = isset($goalies['away']['projected_gsax_per_game'], $goalies['home']['projected_gsax_per_game'])
            && ($goalies['away']['projection_source'] ?? null) === 'goalie_model'
            && ($goalies['home']['projection_source'] ?? null) === 'goalie_model';
        $edge['matchup_fit_available'] = false;
        $edge['sat_model_run_id'] = (int) $model->id;
        $edge['comparison_minutes'] = 60;
        $prediction = ['winner' => ['side' => $winnerSide, 'team_abbrev' => $winnerSide === 'pickem' ? null : $custom['recommendation']],
            'predicted_score' => ['away' => round($away, 2), 'home' => round($home, 2)],
            'selection_score' => ['away' => $away, 'home' => $home],
            'predicted_total_goals' => round($custom['total_goals'], 2), 'goal_differential' => round($home - $away, 4),
            'confidence_score' => $custom['confidence_score'], 'confidence_inputs' => $custom['confidence_inputs'],
            'days_away' => $this->predictionDaysAway((string) $game->game_date, null, $gameId, (int) $model->id, $forecast['input']['source_cutoff_at'] ?? null),
            'public_confidence_score' => null,
            'home_win_probability' => $custom['home_win_probability'], 'away_win_probability' => $custom['away_win_probability'],
            'goalie_edge' => $edge, 'algorithm_version' => config('nhl-custom-prediction.algorithm_version')];
        $prediction['public_confidence_score'] = $this->publicConfidenceScore($prediction, $prediction['days_away']);
        $markets = $this->marketProbabilities($game->away_team_abbrev, $game->home_team_abbrev, $away, $home, $prediction, $overrides);
        foreach ($markets as &$market) {
            $market['confidence_score'] = $custom['confidence_score'];
            $market['model']['algorithm_version'] = config('nhl-custom-prediction.algorithm_version');
            if ($market['market_key'] === 'moneyline') {
                $probability = $custom[$market['selection_key'].'_win_probability'];
                $market['probability'] = $market['win_probability'] = round($probability, 6);
                $market['loss_probability'] = round(1 - $probability, 6);
                $market['fair_odds_american'] = $this->americanOdds($probability);
                $market['fair_odds_decimal'] = $this->decimalOdds($probability);
                $market['model']['tie_resolution'] = 'equal_overtime_split';
            }
        }
        unset($market);

        return ['prediction_available' => true, 'pick_qualified' => $winnerSide !== 'pickem',
            'matchup' => $pregameMatchup,
            'game' => $this->gamePayload($game), 'inputs' => [
                'engine_id' => null, 'stack_id' => null, 'sat_model_run_id' => $model->id,
                'engine_name' => 'Pregame EV/PP/PK', 'legacy_engine_settings_applied' => false,
                'qualification_model_run_id' => $model->id, 'algorithm_version' => config('nhl-custom-prediction.algorithm_version'),
                'training_season_ids' => $model->train_season_ids, 'source_season_id' => max($model->train_season_ids),
                'target_season_id' => (string) $game->season_id, 'goalie_projection_version' => $goalieVersion,
                'projection_version' => null, 'toi_projection_version' => null,
                'away_goalie_id' => $goalies['away']['nhl_player_id'] ?? null, 'home_goalie_id' => $goalies['home']['nhl_player_id'] ?? null,
                'away_lineup_source' => $custom['teams']['away']['lineup_source'], 'home_lineup_source' => $custom['teams']['home']['lineup_source'],
                'context' => array_intersect_key($forecast['metadata'], array_flip([
                    'context_version', 'context_run_id', 'context_mode', 'as_of', 'coefficient_reference_train_seasons', 'coefficients_transferred'])) + [
                        'source_date' => $forecast['input']['context_source_date'] ?? null,
                        'refresh_needed' => $forecast['input']['context_refresh_needed'] ?? false],
                'algorithm_definition' => app(NhlCustomGamePredictionEngine::class)->definition()],
            'prediction' => $prediction, 'market_probabilities' => $markets, 'goalies' => $goalies,
            'anticipated_lineups' => $lineups, 'teams' => $teams, 'reasons' => $reasons,
            'meta' => ['source_system' => 'dynastyiq', 'source_fetched_at' => now()->toIso8601String(),
                'algorithm_version' => config('nhl-custom-prediction.algorithm_version')],
            '_custom_prediction_evidence' => ['metadata' => $forecast['metadata'], 'input' => $forecast['input'],
                'team_form_adjustment' => $custom['team_form_adjustment'] ?? null]];
    }

    /** Shared priority delegation for both ordinary predictions and admin stack previews.
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>|null
     */
    private function evaluateStack(int $gameId, NhlSatEngineStack $stack, array $overrides): ?array
    {
        $fallback = null;
        $fallbackEngine = null;
        $captureAttempts = ($overrides['_include_stack_attempts'] ?? false) === true;
        $attempts = [];
        foreach ($stack->members->values() as $member) {
            $engine = $member->engine;
            $candidate = $this->evaluateEngine($gameId, $engine, $stack->production_model_run_id, $overrides);
            if ($captureAttempts) {
                $attempts[] = $this->stackAttempt($candidate, $engine);
            }
            $fallback ??= $candidate;
            $fallbackEngine ??= $engine;
            if (! $candidate['pick_qualified']) {
                continue;
            }
            $candidate = $this->withPresentationConfidence($candidate, $engine, true);
            $candidate['inputs']['stack_id'] = $stack->id;
            if ($captureAttempts) {
                $candidate['_engine_attempts'] = $attempts;
            }

            return $candidate;
        }
        if ($fallback === null) {
            return null;
        }
        $fallback['pick_qualified'] = false;
        $fallback['inputs']['engine_id'] = null;
        $fallback['inputs']['stack_id'] = $stack->id;
        $fallback = $this->withPresentationConfidence($fallback, $fallbackEngine, false);
        if ($captureAttempts) {
            // Only a whole-stack rejection applies the outward penalty, once per displayed result.
            $fallback['_engine_attempts'] = array_map(fn (array $attempt): array => $attempt['prediction_available']
                ? $this->withUnqualifiedPresentationPenalty($attempt) : $attempt, $attempts);
        }

        return $this->withUnqualifiedPresentationPenalty($fallback);
    }

    /** Capture only admin diagnostic fields from an actual attempt, never simulate it again.
     * @param array<string,mixed> $candidate
     * @return array<string,mixed>
     */
    private function stackAttempt(array $candidate, NhlSatEngine $engine): array
    {
        $available = (bool) ($candidate['prediction_available'] ?? false);
        $prediction = $candidate['prediction'] ?? null;
        $internal = data_get($candidate, 'prediction.confidence_score');
        if ($available && $prediction !== null) {
            $prediction['confidence_score'] = $this->presentationConfidence(
                (float) $internal, $engine, (bool) $candidate['pick_qualified']);
        }

        return [
            'engine_id' => $engine->id, 'engine_name' => $engine->name,
            'model_run_id' => data_get($candidate, 'inputs.sat_model_run_id'),
            'prediction_available' => $available,
            'pick_qualified' => $available ? (bool) $candidate['pick_qualified'] : null,
            'internal_confidence' => $internal,
            'skater_confidence' => data_get($candidate, '_confidence_components.skater'),
            'goalie_confidence' => data_get($candidate, '_confidence_components.goalie'),
            'qualification_spread' => $candidate['_qualification_spread'] ?? null,
            'prediction' => $prediction, 'reason' => $candidate['reason'] ?? null,
        ];
    }

    /**
     * Use the selected model for both qualification and outcome with unchanged Engine thresholds.
     *
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function evaluateEngine(int $gameId, NhlSatEngine $engine, ?int $productionModelId, array $overrides = []): array
    {
        $modelId = (int) ($productionModelId ?? $engine->model_run_id);
        $forecast = $this->build($gameId, [
            ...$overrides,
            '_stack_engine_id' => $engine->id,
            'engine_weights' => $engine->settings,
            'sat_model_run_id' => $modelId,
        ]);
        $forecast['inputs']['qualification_model_run_id'] = $modelId;

        return $forecast;
    }

    /** Retired formatter retained for historical helper compatibility; public predictions use buildCustomPrediction().
     * @param array<string,mixed> $overrides @return array<string,mixed>
     */
    private function buildPrediction(int $nhlGameId, array $overrides): array
    {
        $game = $this->game($nhlGameId);
        $awayTeam = mb_strtoupper((string) $game->away_team_abbrev);
        $homeTeam = mb_strtoupper((string) $game->home_team_abbrev);

        if ($awayTeam === '' || $homeTeam === '') {
            throw ValidationException::withMessages([
                'nhl_game_id' => 'The NHL game is missing team abbreviations.',
            ]);
        }

        if (! isset($overrides['_stack_engine_id']) && ! array_key_exists('sat_model_run_id', $overrides) && Schema::hasTable('nhl_sat_engine_stacks')) {
            $stack = NhlSatEngineStack::query()->where('is_default', true)->with('members.engine')->first();
            if ($stack !== null) {
                $result = $this->evaluateStack($nhlGameId, $stack, $overrides);
                if ($result !== null) {
                    return $result;
                }
            }
        }

        $defaultEngine = isset($overrides['_stack_engine_id']) ? NhlSatEngine::query()->find($overrides['_stack_engine_id']) : null;
        // Explicit historical evaluations own their model and weights independently of the default.
        $pinnedRun = null;
        if (array_key_exists('sat_model_run_id', $overrides)) {
            $pinnedRun = NhlModelRun::query()->find((int) $overrides['sat_model_run_id']);
            $metrics = $pinnedRun?->metrics ?? [];
            $completed = $metrics['rate_projections_completed_at'] ?? null;
            $started = $metrics['rate_projections_started_at'] ?? null;
            $training = collect($pinnedRun?->train_season_ids ?? [])->sort()->values();
            if ($pinnedRun === null || $pinnedRun->model_family !== 'sat' || $pinnedRun->status !== 'complete'
                || ! $completed || ($started && strtotime($completed) < strtotime($started))
                || (int) ($metrics['rate_projection_entities_queued'] ?? 0) < 1
                || (int) ($metrics['rate_projection_entities_completed'] ?? 0) !== (int) $metrics['rate_projection_entities_queued']
                || $training->isEmpty() || (string) $training->last() >= (string) $game->season_id
                || ! DB::table('nhl_expected_goals_models')->where('model_run_id', $pinnedRun->id)->where('prediction_target', 'goal')->exists()
                || ! DB::table('nhl_sat_model_entity_rate_projection_buckets')->where('model_run_id', $pinnedRun->id)
                    ->where('profile_type', 'skater_offense')->where('game_type', 2)->exists()) {
                throw ValidationException::withMessages(['sat_model_run_id' => 'Select a complete SAT run trained strictly before the game season.']);
            }
        }
        $storedBoxscore = (bool) ($overrides['use_stored_boxscore'] ?? false);
        if ($storedBoxscore && $pinnedRun === null) {
            throw ValidationException::withMessages(['sat_model_run_id' => 'Stored-boxscore evaluation requires an explicit SAT run.']);
        }
        if (isset($overrides['engine_weights']) && $defaultEngine === null && ($pinnedRun === null || ! $storedBoxscore)) {
            throw ValidationException::withMessages(['engine_weights' => 'Engine evaluation requires a pinned model and stored boxscores.']);
        }
        if ($pinnedRun !== null) {
            // The Engine run owns rates and qualification. Current target-season versions
            // supply only roster identities, projected-starter identity, and evidence fields.
            $targetSeasonId = (string) $game->season_id;
            $sourceSeasonId = (string) collect($pinnedRun->train_season_ids)->sort()->last();
            // Historical evaluation gets identities from stored boxscores and rates from
            // the pinned SAT run; unrelated season projections are not prerequisites.
            $projectionVersion = $storedBoxscore ? '' : (string) $this->latestProjectionVersion($targetSeasonId);
            $toiProjectionVersion = $storedBoxscore ? '' : (string) $this->latestToiProjectionVersion($targetSeasonId);
            $goalieProjectionVersion = $storedBoxscore ? '' : (string) $this->latestGoalieProjectionVersion($targetSeasonId);
            if (! $storedBoxscore) {
                $this->assertSimulationInputs($sourceSeasonId, $targetSeasonId, $projectionVersion, $toiProjectionVersion, $goalieProjectionVersion);
            }
        } else {
            $targetSeasonId = (string) ($overrides['target_season_id'] ?? $this->latestTargetSeasonId());
            $sourceSeasonId = (string) ($overrides['source_season_id'] ?? $this->latestSourceSeasonId($targetSeasonId));
            $projectionVersion = (string) ($overrides['projection_version'] ?? $this->latestProjectionVersion($targetSeasonId));
            $toiProjectionVersion = (string) ($overrides['toi_projection_version'] ?? $this->latestToiProjectionVersion($targetSeasonId));
            $goalieProjectionVersion = (string) ($overrides['goalie_projection_version'] ?? $this->latestGoalieProjectionVersion($targetSeasonId));
            $this->assertSimulationInputs($sourceSeasonId, $targetSeasonId, $projectionVersion, $toiProjectionVersion, $goalieProjectionVersion);
        }
        $satModelId = $pinnedRun !== null ? (int) $pinnedRun->id : $this->lineupProjections->latestUsableSatModelId($targetSeasonId);

        $awayLineup = $storedBoxscore ? null : $this->anticipatedLineups->forGameTeam($nhlGameId, $awayTeam, false);
        $homeLineup = $storedBoxscore ? null : $this->anticipatedLineups->forGameTeam($nhlGameId, $homeTeam, false);
        $awayOfficialRosterIds = ($awayLineup['manual_override'] ?? false)
            ? null : $this->officialSkaterIds($nhlGameId, $awayTeam);
        $homeOfficialRosterIds = ($homeLineup['manual_override'] ?? false)
            ? null : $this->officialSkaterIds($nhlGameId, $homeTeam);
        $awayRosterIds = $awayOfficialRosterIds ?? $this->resolvedSkaterIds($awayLineup, (int) $game->game_type);
        $homeRosterIds = $homeOfficialRosterIds ?? $this->resolvedSkaterIds($homeLineup, (int) $game->game_type);

        if ($storedBoxscore && ($awayRosterIds === null || $homeRosterIds === null)) {
            throw ValidationException::withMessages(['lineup' => 'Stored-boxscore evaluation requires both complete skater rosters.']);
        }
        if (! $storedBoxscore && (int) $game->game_type === self::PRESEASON_GAME_TYPE
            && ($awayRosterIds === null || $homeRosterIds === null)) {
            $this->importMissingOfficialLineups(
                $game,
                $awayTeam,
                $homeTeam,
                $awayRosterIds === null,
                $homeRosterIds === null
            );
            $awayLineup = $this->anticipatedLineups->forGameTeam($nhlGameId, $awayTeam, false);
            $homeLineup = $this->anticipatedLineups->forGameTeam($nhlGameId, $homeTeam, false);
            $awayRosterIds = $awayOfficialRosterIds ?? $this->resolvedSkaterIds($awayLineup, (int) $game->game_type);
            $homeRosterIds = $homeOfficialRosterIds ?? $this->resolvedSkaterIds($homeLineup, (int) $game->game_type);
        }

        $awayOfficial = $awayOfficialRosterIds !== null || $this->isOfficialLineup($awayLineup);
        $homeOfficial = $homeOfficialRosterIds !== null || $this->isOfficialLineup($homeLineup);
        $awayGamePlayers = $storedBoxscore
            ? $this->lineupProjections->boxscoreRoster($nhlGameId, (int) $game->away_team_id)
            : $this->gamePlayerProjections(
                $awayLineup,
                $awayRosterIds,
                $sourceSeasonId,
                $targetSeasonId,
                $projectionVersion,
                $toiProjectionVersion,
                (int) $game->game_type
            );
        $homeGamePlayers = $storedBoxscore
            ? $this->lineupProjections->boxscoreRoster($nhlGameId, (int) $game->home_team_id)
            : $this->gamePlayerProjections(
                $homeLineup,
                $homeRosterIds,
                $sourceSeasonId,
                $targetSeasonId,
                $projectionVersion,
                $toiProjectionVersion,
                (int) $game->game_type
            );

        if ((int) $game->game_type === self::PRESEASON_GAME_TYPE
            && ($awayRosterIds === null || $homeRosterIds === null)) {
            return $this->unpredictablePreseasonPayload(
                $game,
                $awayTeam,
                $homeTeam,
                $nhlGameId,
                $sourceSeasonId,
                $targetSeasonId,
                $projectionVersion,
                $toiProjectionVersion,
                $goalieProjectionVersion,
                $awayLineup,
                $homeLineup,
                $awayRosterIds,
                $homeRosterIds,
                $awayGamePlayers,
                $homeGamePlayers,
                $awayOfficialRosterIds,
                $homeOfficialRosterIds,
                $awayOfficial,
                $homeOfficial,
                $overrides
            );
        }

        $awayGoalie = $this->resolveGoalie(
            $targetSeasonId,
            $goalieProjectionVersion,
            $awayTeam,
            $overrides['away_goalie_id'] ?? null,
            $nhlGameId,
            $storedBoxscore
        );
        $homeGoalie = $this->resolveGoalie(
            $targetSeasonId,
            $goalieProjectionVersion,
            $homeTeam,
            $overrides['home_goalie_id'] ?? null,
            $nhlGameId,
            $storedBoxscore
        );

        $simulationArguments = [
            $sourceSeasonId,
            $targetSeasonId,
            $projectionVersion,
            $toiProjectionVersion,
            $goalieProjectionVersion,
            $awayTeam,
            $homeTeam,
            (int) $awayGoalie['nhl_player_id'],
            (int) $homeGoalie['nhl_player_id'],
        ];
        if ($awayGamePlayers !== null) {
            $awayGamePlayers = $this->lineupProjections->applySatModel($awayGamePlayers, $satModelId, $targetSeasonId, (int) $game->game_type);
        }
        if ($homeGamePlayers !== null) {
            $homeGamePlayers = $this->lineupProjections->applySatModel($homeGamePlayers, $satModelId, $targetSeasonId, (int) $game->game_type);
        }
        $simulator = $this->simulator;
        if (isset($overrides['engine_weights'])) {
            $simulator = $simulator->forEngine(
                (float) $overrides['engine_weights']['offense'],
                (float) $overrides['engine_weights']['defense']
            );
        }
        $result = $satModelId === null && $awayRosterIds === null && $homeRosterIds === null
            ? $simulator->simulate(...$simulationArguments)
            : $simulator->simulateWithRosters(...[
                ...$simulationArguments,
                $awayRosterIds,
                $homeRosterIds,
                $satModelId,
                $awayGamePlayers,
                $homeGamePlayers,
            ]);

        if (($result['is_available'] ?? false) !== true) {
            throw ValidationException::withMessages([
                'nhl_game_id' => (string) ($result['error'] ?? 'The projected matchup simulator is unavailable.'),
            ]);
        }

        $awaySide = $result['sides'][0] ?? [];
        $homeSide = $result['sides'][1] ?? [];
        if ($satModelId === null) {
            $awaySide = $this->applyGameLineupProjection($awaySide, $awayGamePlayers);
            $homeSide = $this->applyGameLineupProjection($homeSide, $homeGamePlayers);
        } else {
            $awayGoalie['projection_source'] = $homeGoalie['projection_source'] = 'sat_model';
            $awayGoalie['projection_fallback_reason'] = $homeGoalie['projection_fallback_reason'] = null;
            foreach (['away' => $homeSide, 'home' => $awaySide] as $teamSide => $opponentSide) {
                if ($teamSide === 'away') {
                    $awayGoalie['confidence_score'] = round(100 * (float) ($opponentSide['goalie_input_confidence'] ?? 0));
                } else {
                    $homeGoalie['confidence_score'] = round(100 * (float) ($opponentSide['goalie_input_confidence'] ?? 0));
                }
                $gsax = data_get($opponentSide, 'goalie.sat_model_gsax_per_game');
                if ($gsax !== null) {
                    if ($teamSide === 'away') {
                        $awayGoalie['projected_gsax_per_game'] = round((float) $gsax, 4);
                        $awayGoalie['projected_xga_per_game'] = round((float) data_get($opponentSide, 'goalie.sat_model_xga_per_game'), 4);
                        $awayGoalie['projected_ga_per_game'] = round((float) data_get($opponentSide, 'goalie.sat_model_ga_per_game'), 4);
                        $awayGoalie['sat_model_run_id'] = $satModelId;
                        $awayGoalie['projection_volume_basis'] = 'all';
                    } else {
                        $homeGoalie['projected_gsax_per_game'] = round((float) $gsax, 4);
                        $homeGoalie['projected_xga_per_game'] = round((float) data_get($opponentSide, 'goalie.sat_model_xga_per_game'), 4);
                        $homeGoalie['projected_ga_per_game'] = round((float) data_get($opponentSide, 'goalie.sat_model_ga_per_game'), 4);
                        $homeGoalie['sat_model_run_id'] = $satModelId;
                        $homeGoalie['projection_volume_basis'] = 'all';
                    }
                }
            }
            foreach (['projected_ev_xga_per_game', 'projected_ev_ga_per_game', 'projected_pk_xga_per_game', 'projected_pk_ga_per_game'] as $field) {
                $awayGoalie[$field] = null;
                $homeGoalie[$field] = null;
            }
            $awayGoalie['confidence_bucket'] = $awayGoalie['confidence_score'] >= 80 ? 'high'
                : ($awayGoalie['confidence_score'] >= 50 ? 'medium' : 'low');
            $homeGoalie['confidence_bucket'] = $homeGoalie['confidence_score'] >= 80 ? 'high'
                : ($homeGoalie['confidence_score'] >= 50 ? 'medium' : 'low');
        }
        $awaySide['input_confidence_score'] = round(100 * $this->teamInputConfidence($awaySide, $awayGoalie), 4);
        $homeSide['input_confidence_score'] = round(100 * $this->teamInputConfidence($homeSide, $homeGoalie), 4);
        $awayGoals = (float) data_get($awaySide, 'summary.total_goalie_adjusted_xgf_per_game', 0);
        $homeGoals = (float) data_get($homeSide, 'summary.total_goalie_adjusted_xgf_per_game', 0);
        $awayGoalieAdjustment = (float) data_get($homeSide, 'summary.total_goalie_adjustment_per_game', 0);
        $homeGoalieAdjustment = (float) data_get($awaySide, 'summary.total_goalie_adjustment_per_game', 0);

        $awayGoalie = $this->withMatchupGoalieValues($awayGoalie, $awayGoalieAdjustment);
        $homeGoalie = $this->withMatchupGoalieValues($homeGoalie, $homeGoalieAdjustment);

        $prediction = $this->predictionPayload(
            $awayTeam,
            $homeTeam,
            $awayGoals,
            $homeGoals,
            $awayGoalie,
            $homeGoalie,
            $awaySide,
            $homeSide
        );
        $weights = data_get($result, 'inputs.goal_weights')
            ?? ($overrides['engine_weights'] ?? ($satModelId === null
                ? ['offense' => 85, 'defense' => 15] : ['offense' => 88, 'defense' => 2]));
        $prediction = $this->normalizeGoalTotals($prediction, $awayGoals, $homeGoals, $weights,
            $awaySide['goal_totals_normalization'] ?? null, $homeSide['goal_totals_normalization'] ?? null);
        $engineSettings = app(NhlSatEngineSettings::class);
        $qualificationSpread = $engineSettings->scoreGap($awayGoals, $homeGoals, $defaultEngine?->settings['gap_unit'] ?? 'goals');
        $gapQualified = $defaultEngine === null
            ? $engineSettings->gapQualifies($qualificationSpread, ['gap' => 0])
            : $engineSettings->runtimeGapQualifies($qualificationSpread, $defaultEngine->settings);

        $response = [
            'prediction_available' => true,
            'pick_qualified' => $prediction['confidence_score'] >= ($defaultEngine?->settings['confidence_min'] ?? self::PICK_CONFIDENCE_MIN)
                && $prediction['confidence_score'] <= ($defaultEngine === null
                    ? self::PICK_CONFIDENCE_MAX
                    : min(100, (float) ($defaultEngine->settings['confidence_max'] ?? self::PICK_CONFIDENCE_MAX) + 1))
                && abs($homeGoals - $awayGoals) > 0
                && $gapQualified,
            'game' => $this->gamePayload($game),
            'inputs' => [
                'engine_id' => $defaultEngine?->id,
                'sat_model_run_id' => $satModelId,
                'training_season_ids' => $satModelId === null ? [] : (NhlModelRun::query()->find($satModelId)?->train_season_ids ?? []),
                'source_season_id' => $sourceSeasonId,
                'target_season_id' => $targetSeasonId,
                'projection_version' => $projectionVersion,
                'toi_projection_version' => $toiProjectionVersion,
                'goalie_projection_version' => $goalieProjectionVersion,
                'away_goalie_id' => $awayGoalie['nhl_player_id'],
                'home_goalie_id' => $homeGoalie['nhl_player_id'],
                'away_lineup_source' => $awayOfficial
                    ? 'nhl_boxscore'
                    : ($awayRosterIds === null ? 'projected_roster' : 'anticipated_lineup'),
                'home_lineup_source' => $homeOfficial
                    ? 'nhl_boxscore'
                    : ($homeRosterIds === null ? 'projected_roster' : 'anticipated_lineup'),
            ],
            'prediction' => $prediction,
            'market_probabilities' => $this->marketProbabilities(
                $awayTeam,
                $homeTeam,
                $awayGoals,
                $homeGoals,
                $prediction,
                $overrides
            ),
            'goalies' => [
                'away' => $awayGoalie,
                'home' => $homeGoalie,
            ],
            'anticipated_lineups' => [
                'away' => $awayLineup,
                'home' => $homeLineup,
            ],
            'teams' => [
                'away' => $this->withDressedRoster($this->teamPayload($awaySide), $awayLineup, $awayGoalie),
                'home' => $this->withDressedRoster($this->teamPayload($homeSide), $homeLineup, $homeGoalie),
            ],
            'reasons' => [
                'away' => $this->reasonPayload($awaySide),
                'home' => $this->reasonPayload($homeSide),
            ],
            'meta' => [
                'source_system' => 'dynastyiq',
                'source_fetched_at' => now()->toIso8601String(),
            ],
        ];

        if (($overrides['_include_confidence_components'] ?? false) === true) {
            $response['_qualification_spread'] = $qualificationSpread;
            $resultSkaterConfidence = ($this->weightedSkaterConfidence($awaySide)
                + $this->weightedSkaterConfidence($homeSide)) / 2 * 100;
            $resultGoalieConfidence = (max(0.0, min(100.0, (float) ($awayGoalie['confidence_score'] ?? 50)))
                + max(0.0, min(100.0, (float) ($homeGoalie['confidence_score'] ?? 50)))) / 2;
            $response['_confidence_components'] = [
                'skater' => round($resultSkaterConfidence, 4),
                'goalie' => round($resultGoalieConfidence, 4),
            ];
        }

        if (! isset($overrides['_stack_engine_id']) && ! array_key_exists('sat_model_run_id', $overrides)
            && ! $response['pick_qualified']) {
            return $this->withUnqualifiedPresentationPenalty($response);
        }

        return $response;
    }

    /** Normalize final goals without changing the raw scores used to select or qualify the winner.
     * @param array<string,mixed> $prediction
     * @param array{offense:float|int,defense:float|int} $weights
     * @param array<string,mixed>|null $awayNormalization
     * @param array<string,mixed>|null $homeNormalization
     * @return array<string,mixed>
     */
    private function normalizeGoalTotals(
        array $prediction,
        float $awayGoals,
        float $homeGoals,
        array $weights,
        ?array $awayNormalization = null,
        ?array $homeNormalization = null
    ): array
    {
        $divisor = ((float) $weights['offense'] + (float) $weights['defense']) / 100;
        $awayNormalization ??= ['goals_per_game' => $divisor > 0 ? $awayGoals / $divisor : null,
            'divisor' => $divisor];
        $homeNormalization ??= ['goals_per_game' => $divisor > 0 ? $homeGoals / $divisor : null,
            'divisor' => $divisor];
        $awayNormalized = $awayNormalization['goals_per_game'];
        $homeNormalized = $homeNormalization['goals_per_game'];
        $available = $awayNormalized !== null && $homeNormalized !== null;
        $prediction['selection_score'] = ['away' => $awayGoals, 'home' => $homeGoals];
        $prediction['selection_goal_differential'] = $prediction['goal_differential'];
        $prediction['totals_normalization'] = [
            'offense_percent' => (float) $weights['offense'],
            'defense_percent' => (float) $weights['defense'],
            'configured_divisor' => $divisor,
            'divisor' => $awayNormalization['divisor'] === $homeNormalization['divisor']
                ? $awayNormalization['divisor'] : null,
            'away' => $awayNormalization,
            'home' => $homeNormalization,
            'applied' => $available,
        ];
        $prediction['predicted_score'] = [
            'away' => $awayNormalized === null ? null : round($awayNormalized, 2),
            'home' => $homeNormalized === null ? null : round($homeNormalized, 2),
        ];
        $prediction['predicted_total_goals'] = $available ? round($awayNormalized + $homeNormalized, 2) : null;
        $prediction['goal_differential'] = $available ? round($homeNormalized - $awayNormalized, 4) : null;

        return $prediction;
    }

    private function presentationConfidence(float $internalConfidence, NhlSatEngine $engine, bool $qualified): float
    {
        if (! $qualified) {
            if ($engine->discovery_win_pct === null || $engine->discovery_coverage_pct === null) {
                return round($internalConfidence, 4);
            }
            $weight = pow(max(0.0, min(100.0, (float) $engine->discovery_coverage_pct)) / 100, 1 / 5);

            return round($internalConfidence * (1 - $weight) + (float) $engine->discovery_win_pct * $weight, 4);
        }

        $adjustedInternalConfidence = min(100.0, $internalConfidence + 3.0);

        if ($engine->discovery_win_pct === null || $engine->discovery_coverage_pct === null) {
            return round(min(95.0, max(70.0, $adjustedInternalConfidence) + 3.0), 4);
        }
        $weight = pow(max(0.0, min(100.0, (float) $engine->discovery_coverage_pct)) / 100, 1 / 5);
        $blendedConfidence = $adjustedInternalConfidence * (1 - $weight)
            + (float) $engine->discovery_win_pct * $weight;

        return round(min(95.0, max(70.0, $blendedConfidence) + 3.0), 4);
    }

    /**
     * Replace only partner-facing prediction confidence values after internal qualification.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function withPresentationConfidence(array $payload, NhlSatEngine $engine, bool $qualified): array
    {
        if (isset($payload['_confidence_components'])) {
            $payload['_internal_confidence'] = data_get($payload, 'prediction.confidence_score');
            $payload['_result_engine_id'] = $engine->id;
        }
        $confidence = $this->presentationConfidence((float) data_get($payload, 'prediction.confidence_score', 0), $engine, $qualified);
        data_set($payload, 'prediction.confidence_score', $confidence);

        foreach ($payload['market_probabilities'] ?? [] as $key => $market) {
            $payload['market_probabilities'][$key]['confidence_score'] = $confidence;
        }

        return $payload;
    }

    /**
     * Lower only the outward confidence of a normal prediction that is not a pick.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function withUnqualifiedPresentationPenalty(array $payload): array
    {
        $confidence = max(0.0, (float) data_get($payload, 'prediction.confidence_score', 0) - 20.0);
        data_set($payload, 'prediction.confidence_score', round($confidence, 4));

        foreach ($payload['market_probabilities'] ?? [] as $key => $market) {
            $payload['market_probabilities'][$key]['confidence_score'] = round($confidence, 4);
        }

        return $payload;
    }

    /**
     * Return evidence and roster previews without publishing a preseason prediction.
     *
     * @param array<string, mixed>|null $awayLineup
     * @param array<string, mixed>|null $homeLineup
     * @param array<int, int>|null $awayRosterIds
     * @param array<int, int>|null $homeRosterIds
     * @param array<int, array<string, mixed>>|null $awayGamePlayers
     * @param array<int, array<string, mixed>>|null $homeGamePlayers
     * @param array<int, int>|null $awayOfficialRosterIds
     * @param array<int, int>|null $homeOfficialRosterIds
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function unpredictablePreseasonPayload(
        object $game,
        string $awayTeam,
        string $homeTeam,
        int $nhlGameId,
        string $sourceSeasonId,
        string $targetSeasonId,
        string $projectionVersion,
        string $toiProjectionVersion,
        string $goalieProjectionVersion,
        ?array $awayLineup,
        ?array $homeLineup,
        ?array $awayRosterIds,
        ?array $homeRosterIds,
        ?array $awayGamePlayers,
        ?array $homeGamePlayers,
        ?array $awayOfficialRosterIds,
        ?array $homeOfficialRosterIds,
        bool $awayOfficial,
        bool $homeOfficial,
        array $overrides
    ): array {
        $awaySource = $this->lineupSource($awayOfficialRosterIds, $awayRosterIds, $awayOfficial);
        $homeSource = $this->lineupSource($homeOfficialRosterIds, $homeRosterIds, $homeOfficial);
        $awayRoster = $awayGamePlayers ?? $this->projectedRosterPreview(
            $targetSeasonId,
            $toiProjectionVersion,
            $awayTeam,
            $awayRosterIds
        );
        $homeRoster = $homeGamePlayers ?? $this->projectedRosterPreview(
            $targetSeasonId,
            $toiProjectionVersion,
            $homeTeam,
            $homeRosterIds
        );
        $awayGoalie = $this->tryResolveGoalie($targetSeasonId, $goalieProjectionVersion, $awayTeam, $overrides['away_goalie_id'] ?? null, $nhlGameId);
        $homeGoalie = $this->tryResolveGoalie($targetSeasonId, $goalieProjectionVersion, $homeTeam, $overrides['home_goalie_id'] ?? null, $nhlGameId);

        return [
            'prediction_available' => false,
            'pick_qualified' => false,
            'reason' => 'preseason_lineup_unresolved',
            'missing_lineups' => collect([
                $awayRosterIds === null ? $awayTeam : null,
                $homeRosterIds === null ? $homeTeam : null,
            ])->filter()->values()->all(),
            'game' => $this->gamePayload($game),
            'inputs' => [
                'source_season_id' => $sourceSeasonId,
                'target_season_id' => $targetSeasonId,
                'projection_version' => $projectionVersion,
                'toi_projection_version' => $toiProjectionVersion,
                'goalie_projection_version' => $goalieProjectionVersion,
                'away_lineup_source' => $awaySource,
                'home_lineup_source' => $homeSource,
            ],
            'prediction' => null,
            'market_probabilities' => [],
            'goalies' => [
                'away' => $awayGoalie,
                'home' => $homeGoalie,
            ],
            'anticipated_lineups' => ['away' => $awayLineup, 'home' => $homeLineup],
            'teams' => [
                'away' => $this->withDressedRoster([
                    'team_abbrev' => $awayTeam,
                    'opponent_team_abbrev' => $homeTeam,
                    'lineup_source' => $awaySource,
                    'roster' => $awayRoster,
                ], $awayLineup, $awayGoalie),
                'home' => $this->withDressedRoster([
                    'team_abbrev' => $homeTeam,
                    'opponent_team_abbrev' => $awayTeam,
                    'lineup_source' => $homeSource,
                    'roster' => $homeRoster,
                ], $homeLineup, $homeGoalie),
            ],
            'reasons' => [],
            'meta' => [
                'source_system' => 'dynastyiq',
                'source_fetched_at' => now()->toIso8601String(),
            ],
        ];
    }

    /** Derive legacy saved lineup presentation only from that revision's calculated participants. */
    public static function synchronizePredictionLineups(array $payload): array
    {
        foreach (['away', 'home'] as $side) {
            if (! isset($payload['teams'][$side]['roster'])) {
                continue;
            }
            $team = $payload['teams'][$side];
            $lineup = $payload['anticipated_lineups'][$side] ?? [];
            $actualIds = collect($team['roster'])->pluck('nhl_player_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
            $displayIds = collect($lineup['players'] ?? [])->whereIn('lineup_role', ['forward', 'defense'])
                ->pluck('nhl_player_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
            $starter = $payload['goalies'][$side] ?? null;
            $starterId = $payload['inputs'][$side.'_goalie_id'] ?? $starter['nhl_player_id'] ?? null;
            if ($starterId !== null) {
                $starter = [...($starter ?? []), 'nhl_player_id' => $starterId];
            }
            $displayStarter = collect($lineup['players'] ?? [])->where('lineup_role', 'goalie')->firstWhere('slot_index', 1);
            if ($actualIds !== $displayIds || (int) ($displayStarter['nhl_player_id'] ?? 0) !== (int) $starterId) {
                $payload['anticipated_lineups'][$side] = self::calculatedLineup((int) ($payload['game']['nhl_game_id'] ?? 0),
                    $team['team_abbrev'] ?? '', $team['roster'], $starter, $payload['inputs'][$side.'_lineup_source'] ?? 'projected_roster');
            }
        }

        return $payload;
    }

    /** Preserve exactly calculated identities when older prepared inputs lack a dedicated lineup snapshot. */
    private static function calculatedLineup(int $gameId, string $team, array $roster, ?array $starter, string $source): array
    {
        $slots = [];
        $counts = ['forward' => 0, 'defense' => 0];
        $players = [];
        foreach ($roster as $row) {
            $role = ($row['position'] ?? '') === 'D' ? 'defense' : 'forward';
            $offset = $counts[$role]++;
            $size = $role === 'defense' ? 2 : 3;
            $line = $row['line_key'] ?? (($role === 'defense' ? 'D' : 'F').(intdiv($offset, $size) + 1));
            $slots[$line] = ($slots[$line] ?? 0) + 1;
            $players[] = ['nhl_player_id' => $row['nhl_player_id'], 'player_name' => $row['player_name'] ?? (string) $row['nhl_player_id'],
                'lineup_role' => $role, 'line_key' => $line, 'slot_index' => $slots[$line], 'position' => $row['position'] ?? 'F'];
        }
        if (isset($starter['nhl_player_id'])) {
            $players[] = ['nhl_player_id' => $starter['nhl_player_id'], 'player_name' => $starter['name'] ?? $starter['player_name'] ?? (string) $starter['nhl_player_id'],
                'lineup_role' => 'goalie', 'line_key' => 'G', 'slot_index' => 1, 'position' => 'G', 'is_starter' => true];
        }

        return ['nhl_game_id' => $gameId, 'team_abbrev' => $team, 'prediction_source' => $source,
            'evidence_status' => $source === 'historical_participants' ? 'official' : 'projected',
            'players' => $players, 'sources' => [], 'source_count' => 0];
    }

    /**
     * Expose dressed identities separately from the existing skater projections.
     * A listed backup needs no performance projection and never enters simulation.
     *
     * @param array<string,mixed> $team
     * @param array<string,mixed>|null $lineup
     * @param array<string,mixed>|null $starter
     * @return array<string,mixed>
     */
    private function withDressedRoster(array $team, ?array $lineup, ?array $starter): array
    {
        $team['roster'] = $this->predictionRoster($team['roster'] ?? []);
        $game = empty($lineup['nhl_game_id']) ? null : DB::table('nhl_games')->where('nhl_game_id', $lineup['nhl_game_id'])->first();
        if ($game !== null && app(NhlLineupAvailability::class)->applies($game)) {
            $lineup['players'] = app(NhlStartingGoalieSelector::class)->withGoaliePair(
                $game, $lineup['team_abbrev'] ?? $team['team_abbrev'], $lineup['players'] ?? [], $starter
            );
        }
        $goalies = collect($lineup['players'] ?? [])->where('lineup_role', 'goalie')
            ->where('line_key', 'G')->whereIn('slot_index', [1, 2])->sortBy('slot_index')->values();
        if (in_array($starter['selection_source'] ?? null, ['manual_starter_override', 'nhl_boxscore', 'starting_goalie_observation'], true)) {
            $listedStarter = $goalies->firstWhere('slot_index', 1);
            $backup = $goalies->firstWhere('slot_index', 2);
            if (($backup['nhl_player_id'] ?? null) === $starter['nhl_player_id']) {
                $backup = $listedStarter;
            }
            $goalies = collect([[
                'nhl_player_id' => $starter['nhl_player_id'], 'player_name' => $starter['name'],
                'lineup_role' => 'goalie', 'line_key' => 'G', 'slot_index' => 1,
            ]]);
            if ($backup !== null && ($backup['nhl_player_id'] ?? null) !== $starter['nhl_player_id']) {
                $goalies->push([...$backup, 'slot_index' => 2]);
            }
        }
        if ($goalies->isEmpty() && $starter !== null) {
            $goalies->push([
                'nhl_player_id' => $starter['nhl_player_id'], 'player_name' => $starter['name'],
                'lineup_role' => 'goalie', 'line_key' => 'G', 'slot_index' => 1,
            ]);
        }
        $goalies = $goalies->map(fn (array $goalie): array => [
            ...$goalie,
            'position' => 'G',
            'is_starter' => $starter !== null
                ? ! empty($goalie['nhl_player_id']) && (int) $goalie['nhl_player_id'] === (int) $starter['nhl_player_id']
                : (int) $goalie['slot_index'] === 1,
        ]);
        $team['dressed_roster'] = $this->predictionRoster(collect($team['roster'])->concat($goalies)->values()->all());

        return $team;
    }

    /** @param array<int, int>|null $officialIds @param array<int, int>|null $rosterIds */
    private function lineupSource(?array $officialIds, ?array $rosterIds, bool $official = false): string
    {
        return $officialIds !== null || $official
            ? 'nhl_boxscore'
            : ($rosterIds === null ? 'projected_roster' : 'anticipated_lineup');
    }

    private function isOfficialLineup(?array $lineup): bool
    {
        return ($lineup['evidence_status'] ?? null) === 'official';
    }

    /**
     * Persist complete live NHL rosters for missing preseason sides before prediction refusal.
     */
    private function importMissingOfficialLineups(
        object $game,
        string $awayTeam,
        string $homeTeam,
        bool $awayMissing,
        bool $homeMissing
    ): void {
        foreach ([[$awayTeam, $awayMissing], [$homeTeam, $homeMissing]] as [$teamAbbrev, $missing]) {
            if (! $missing) {
                continue;
            }
            $teamId = DB::table('nhl_teams')->where('abbrev', $teamAbbrev)->value('nhl_id');
            if ($teamId !== null) {
                $this->lineupImporter->importOfficial($game, $teamAbbrev, (int) $teamId);
                app(NhlPredictionInputContext::class)->forget(NhlAnticipatedLineupPayload::class . '::forGameTeam');
            }
        }
    }

    /**
     * @param array<int, int>|null $rosterIds
     * @return array<int, array<string, mixed>>
     */
    private function projectedRosterPreview(
        string $targetSeasonId,
        string $toiProjectionVersion,
        string $team,
        ?array $rosterIds
    ): array {
        return $this->lineupProjections->projectedRosterPreview($targetSeasonId, $toiProjectionVersion, $team, $rosterIds);
    }

    /** @return array<string, mixed>|null */
    private function tryResolveGoalie(
        string $targetSeasonId,
        string $goalieProjectionVersion,
        string $team,
        mixed $providedGoalieId,
        int $nhlGameId
    ): ?array {
        try {
            return $this->resolveGoalie($targetSeasonId, $goalieProjectionVersion, $team, $providedGoalieId, $nhlGameId);
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * Use anticipated evidence only when all eighteen skaters resolve canonically.
     *
     * @param array<string,mixed>|null $lineup
     * @return array<int,int>|null
     */
    private function resolvedSkaterIds(?array $lineup, int $gameType = 2): ?array
    {
        if ($lineup === null) {
            return null;
        }

        return app(NhlLineupPlayerResolver::class)->verifiedLineupIds(
            collect($lineup['players'] ?? [])->values()->all(), null, $gameType
        );
    }

    /**
     * Apply the same NHL, NHLe, and replacement-level projection ladder to every resolved lineup source.
     *
     * @param array<string,mixed>|null $lineup
     * @param array<int,int>|null $rosterIds
     * @return array<int,array<string,mixed>>|null
     */
    private function gamePlayerProjections(
        ?array $lineup,
        ?array $rosterIds,
        string $sourceSeasonId,
        string $targetSeasonId,
        string $projectionVersion,
        string $toiProjectionVersion,
        int $gameType = 2
    ): ?array {
        if ($rosterIds === null) {
            return null;
        }

        return $lineup !== null
            ? $this->lineupProjections->build(
                $lineup,
                $sourceSeasonId,
                $targetSeasonId,
                $projectionVersion,
                $toiProjectionVersion,
                $gameType
            )
            : $this->lineupProjections->buildFromRosterIds(
                $rosterIds,
                $sourceSeasonId,
                $targetSeasonId,
                $projectionVersion,
                $toiProjectionVersion
            );
    }

    /**
     * @param array<string,mixed> $side
     * @param array<int,array<string,mixed>>|null $players
     * @return array<string,mixed>
     */
    private function applyGameLineupProjection(array $side, ?array $players): array
    {
        if ($players === null) {
            return $side;
        }

        $projectedGoals = (float) collect($players)->sum('projected_goals');
        $projectedSog = (float) collect($players)->sum('projected_sog');
        $goalieAdjustment = (float) data_get($side, 'summary.total_goalie_adjustment_per_game', 0);
        data_set($side, 'summary.baseline_xsog_per_game', round($projectedSog, 2));
        data_set($side, 'summary.adjusted_xsog_per_game', round($projectedSog, 2));
        data_set($side, 'summary.baseline_xgf_per_game', round($projectedGoals, 4));
        data_set($side, 'summary.adjusted_xgf_per_game', round($projectedGoals, 4));
        data_set($side, 'summary.total_goalie_adjusted_xgf_per_game', round(max(0.01, $projectedGoals + $goalieAdjustment), 4));
        $side['roster'] = $players;

        return $side;
    }

    /** @return array<int,int>|null */
    private function officialSkaterIds(int $nhlGameId, string $teamAbbrev): ?array
    {
        if (! Schema::hasTable('nhl_boxscores')) {
            return null;
        }

        $teamId = DB::table('nhl_teams')->where('abbrev', $teamAbbrev)->value('nhl_id');
        if ($teamId === null) {
            return null;
        }
        $ids = DB::table('nhl_boxscores')->where('nhl_game_id', $nhlGameId)
            ->where('nhl_team_id', $teamId)->whereNotNull('nhl_player_id')
            ->whereRaw("UPPER(COALESCE(position, '')) <> 'G'")
            ->pluck('nhl_player_id')->map(fn (mixed $id): int => (int) $id)->unique()->values();

        return $ids->count() >= 18 ? $ids->all() : null;
    }

    private function game(int $nhlGameId): object
    {
        $game = DB::table('nhl_games')
            ->where('nhl_game_id', $nhlGameId)
            ->first();

        if ($game === null) {
            throw ValidationException::withMessages([
                'nhl_game_id' => 'The NHL game id was not found.',
            ]);
        }

        return $game;
    }

    private function latestTargetSeasonId(): ?string
    {
        if (! Schema::hasTable('nhl_player_season_projections')) {
            return null;
        }

        return DB::table('nhl_player_season_projections')
            ->max('target_season_id');
    }

    private function latestSourceSeasonId(string $targetSeasonId): ?string
    {
        if (! Schema::hasTable('nhl_player_season_projections')) {
            return null;
        }

        return DB::table('nhl_player_season_projections')
            ->where('target_season_id', $targetSeasonId)
            ->max('source_season_id');
    }

    private function latestProjectionVersion(string $targetSeasonId): ?string
    {
        if (! Schema::hasTable('nhl_player_season_projections')) {
            return null;
        }

        return DB::table('nhl_player_season_projections')
            ->where('target_season_id', $targetSeasonId)
            ->orderByDesc('projected_at')
            ->orderByDesc('projection_version')
            ->value('projection_version');
    }

    private function latestToiProjectionVersion(string $targetSeasonId): ?string
    {
        if (! Schema::hasTable('nhl_player_toi_projections')) {
            return null;
        }

        return DB::table('nhl_player_toi_projections')
            ->where('target_season_id', $targetSeasonId)
            ->orderByDesc('projected_at')
            ->orderByDesc('projection_version')
            ->value('projection_version');
    }

    private function latestGoalieProjectionVersion(string $targetSeasonId): ?string
    {
        if (! $this->goalieProjectionTablesExist()) {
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

    private function assertSimulationInputs(?string ...$inputs): void
    {
        if (collect($inputs)->contains(fn (?string $input): bool => $input === null || $input === '')) {
            throw ValidationException::withMessages([
                'projection' => 'Game prediction requires built skater, TOI, and goalie projection versions.',
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveGoalie(
        string $targetSeasonId,
        string $goalieProjectionVersion,
        string $team,
        mixed $providedGoalieId,
        int $nhlGameId,
        bool $storedBoxscore = false
    ): array
    {
        return app(NhlPredictionInputContext::class)->remember(
            __METHOD__, [$targetSeasonId, $goalieProjectionVersion, $team, $providedGoalieId, $nhlGameId, $storedBoxscore], fn (): array => $this->loadResolveGoalie($targetSeasonId, $goalieProjectionVersion, $team, $providedGoalieId, $nhlGameId, $storedBoxscore)
        );
    }

    /** Resolve an uncached input snapshot; see resolveGoalie() for its input contract. */
    private function loadResolveGoalie(
        string $targetSeasonId,
        string $goalieProjectionVersion,
        string $team,
        mixed $providedGoalieId,
        int $nhlGameId,
        bool $storedBoxscore = false
    ): array
    {
        $selection = $storedBoxscore ? $this->storedBoxscoreStarter($nhlGameId, $team) : $this->startingGoalies->selectForPrediction(
            $nhlGameId,
            $team,
            $targetSeasonId,
            $goalieProjectionVersion,
            $providedGoalieId
        );
        if ($selection === null) {
            throw ValidationException::withMessages([
                'goalie' => "No projected starting goalie could be resolved for {$team}.",
            ]);
        }

        $goalieId = (int) $selection['nhl_player_id'];
        $goalie = $this->goalieProjection($targetSeasonId, $goalieProjectionVersion, $team, $goalieId);
        if (($goalie['projection_source'] ?? null) === 'league_average') {
            $goalie['name'] = $selection['name'];
            $goalie['nhl_player_id'] = $goalieId > 0 ? $goalieId : null;
        }

        $goalie['selection_source'] = $selection['selection_source'];
        $goalie['locked_at'] = $selection['locked_at'] ?? null;

        return $goalie;
    }

    /**
     * Read the recorded starting identity without fetching, importing, or locking live state.
     *
     * @return array<string,mixed>|null
     */
    private function storedBoxscoreStarter(int $gameId, string $team): ?array
    {
        $game = $this->game($gameId);
        $teamId = $game->away_team_abbrev === $team ? $game->away_team_id : $game->home_team_id;
        $rows = DB::table('nhl_game_summaries as summary')
            ->join('nhl_boxscores as box', function ($join): void {
                $join->on('box.nhl_game_id', '=', 'summary.nhl_game_id')
                    ->on('box.nhl_player_id', '=', 'summary.nhl_player_id');
            })->where('box.nhl_game_id', $gameId)->where('box.nhl_team_id', $teamId)
            ->where('box.position', 'G')->where('summary.goalie_started', true)
            ->get(['box.nhl_player_id', 'box.player_name']);
        if ($rows->count() !== 1) {
            return null;
        }

        return ['nhl_player_id' => (int) $rows->first()->nhl_player_id,
            'name' => $rows->first()->player_name, 'selection_source' => 'nhl_boxscore'];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function goalieProjection(string $targetSeasonId, string $goalieProjectionVersion, string $team, int $goalieId): ?array
    {
        $goalieNameFallback = DB::connection()->getDriverName() === 'pgsql'
            ? 'projections.goalie_player_id::text'
            : 'CAST(projections.goalie_player_id AS TEXT)';

        $row = NhlGoalieProjectionRefresh::usable(DB::table('nhl_goalie_season_projections as projections'))
            ->leftJoin('players', 'players.nhl_id', '=', 'projections.goalie_player_id')
            ->where('projections.target_season_id', $targetSeasonId)
            ->where('projections.projection_version', $goalieProjectionVersion)
            ->where('projections.target_team_abbrev', $team)
            ->where('projections.goalie_player_id', $goalieId)
            ->select([
                'projections.goalie_player_id',
                'projections.target_team_abbrev',
                'projections.projected_games',
                'projections.projected_starts',
                'projections.projected_toi_hours',
                'projections.projected_xga',
                'projections.projected_ga',
                'projections.projected_gsax',
                'projections.projected_ev_xga',
                'projections.projected_ev_ga',
                'projections.projected_pk_xga',
                'projections.projected_pk_ga',
                'projections.confidence_score',
                'projections.confidence_bucket',
            ])
            ->selectRaw("COALESCE(players.full_name, {$goalieNameFallback}) as name")
            ->first();

        $fallback = $row === null;
        if ($fallback) {
            $row = $this->simulator->leagueAverageGoalieProjection($targetSeasonId, $goalieProjectionVersion);
            $row->goalie_player_id = $goalieId;
            $row->name = (string) $goalieId;
            $row->target_team_abbrev = $team;
        }

        $projectedGames = (float) ($row->projected_games ?? 0);

        return [
            'nhl_player_id' => (int) $row->goalie_player_id,
            'name' => (string) $row->name,
            'team_abbrev' => $row->target_team_abbrev,
            'projection_source' => $fallback ? 'league_average' : 'goalie_model',
            'projection_fallback_reason' => $fallback ? 'missing_goalie_projection' : null,
            'projected_games' => $fallback || $row->projected_games === null ? null : round((float) $row->projected_games, 2),
            'projected_starts' => $row->projected_starts === null ? null : round((float) $row->projected_starts, 2),
            'projected_toi_hours' => $row->projected_toi_hours === null ? null : round((float) $row->projected_toi_hours, 2),
            'projected_xga_per_game' => $projectedGames > 0 && $row->projected_xga !== null ? round((float) $row->projected_xga / $projectedGames, 4) : null,
            'projected_ga_per_game' => $projectedGames > 0 && $row->projected_ga !== null ? round((float) $row->projected_ga / $projectedGames, 4) : null,
            'projected_gsax_per_game' => $projectedGames > 0 && $row->projected_gsax !== null ? round((float) $row->projected_gsax / $projectedGames, 4) : null,
            'projected_ev_xga_per_game' => $projectedGames > 0 && $row->projected_ev_xga !== null ? round((float) $row->projected_ev_xga / $projectedGames, 4) : null,
            'projected_ev_ga_per_game' => $projectedGames > 0 && $row->projected_ev_ga !== null ? round((float) $row->projected_ev_ga / $projectedGames, 4) : null,
            'projected_pk_xga_per_game' => $projectedGames > 0 && $row->projected_pk_xga !== null ? round((float) $row->projected_pk_xga / $projectedGames, 4) : null,
            'projected_pk_ga_per_game' => $projectedGames > 0 && $row->projected_pk_ga !== null ? round((float) $row->projected_pk_ga / $projectedGames, 4) : null,
            'confidence_score' => $row->confidence_score === null ? null : round(((float) $row->confidence_score) * 100),
            'confidence_bucket' => $row->confidence_bucket,
        ];
    }

    /**
     * @param array<string, mixed> $goalie
     * @return array<string, mixed>
     */
    private function withMatchupGoalieValues(array $goalie, float $adjustmentPerGame): array
    {
        $goalie['matchup_adjustment_per_game'] = round($adjustmentPerGame, 4);
        $goalie['matchup_value_per_game'] = round(-1 * $adjustmentPerGame, 4);

        return $goalie;
    }

    /**
     * @param array<string, mixed> $awayGoalie
     * @param array<string, mixed> $homeGoalie
     * @return array<string, mixed>
     */
    private function predictionPayload(
        string $awayTeam,
        string $homeTeam,
        float $awayGoals,
        float $homeGoals,
        array $awayGoalie,
        array $homeGoalie,
        array $awaySide,
        array $homeSide
    ): array {
        $goalDifferential = round($homeGoals - $awayGoals, 4);
        $winnerSide = $goalDifferential > 0 ? 'home' : ($goalDifferential < 0 ? 'away' : 'pickem');
        $winnerTeam = $winnerSide === 'home' ? $homeTeam : ($winnerSide === 'away' ? $awayTeam : null);

        return [
            'winner' => [
                'side' => $winnerSide,
                'team_abbrev' => $winnerTeam,
            ],
            'predicted_score' => [
                'away' => (float) round($awayGoals, 2),
                'home' => (float) round($homeGoals, 2),
            ],
            'goal_differential' => $goalDifferential,
            'confidence_score' => $this->confidenceScore($awaySide, $homeSide, $awayGoalie, $homeGoalie),
            'goalie_edge' => $this->goalieEdge($awayTeam, $homeTeam, $awayGoalie, $homeGoalie),
        ];
    }

    /**
     * Count uncovered completed games, using shared same-model context rather than personal record age.
     * The legacy date arguments remain accepted; dates alone cannot establish completed-game coverage.
     */
    public function predictionDaysAway(
        string $gameDate,
        ?string $contextDate = null,
        ?int $gameId = null,
        ?int $modelId = null,
        ?string $cutoffAt = null,
    ): ?int {
        if ($gameId === null || $modelId === null) {
            return null;
        }
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first([
            'nhl_game_id', 'season_id', 'start_time_utc', 'home_team_id', 'away_team_id',
        ]);
        if ($game === null) {
            return null;
        }
        $cutoff = \Carbon\CarbonImmutable::now('UTC');
        if ($cutoffAt !== null) {
            $cutoff = $cutoff->min(\Carbon\CarbonImmutable::parse($cutoffAt, 'UTC'));
        }
        if ($game->start_time_utc !== null) {
            $cutoff = $cutoff->min(\Carbon\CarbonImmutable::parse($game->start_time_utc, 'UTC'));
        }
        $lag = 0;
        foreach ([(int) $game->away_team_id, (int) $game->home_team_id] as $teamId) {
            $coveredThrough = null;
            foreach (['nhl_team_game_pregame_contexts', 'nhl_player_game_pregame_contexts'] as $table) {
                $candidate = DB::table($table.' as c')->join('nhl_games as source', 'source.nhl_game_id', '=', 'c.nhl_game_id')
                    ->where('c.model_run_id', $modelId)->where('c.context_version', NhlPregameContextBuilder::VERSION)
                    ->where('c.nhl_team_id', $teamId)->where('source.season_id', $game->season_id)
                    ->where('c.source_cutoff_at', '<=', $cutoff->format('Y-m-d H:i:s'))
                    ->max('c.source_cutoff_at');
                if ($candidate !== null && ($coveredThrough === null || $candidate > $coveredThrough)) {
                    $coveredThrough = $candidate;
                }
            }
            $missing = DB::table('nhl_games')->where('season_id', $game->season_id)->where('game_type', 2)
                ->whereIn('game_state', ['OFF', 'FINAL'])->where('nhl_game_id', '<>', $gameId)
                ->where('start_time_utc', '<', $cutoff->format('Y-m-d H:i:s'))
                ->where(fn ($q) => $q->where('home_team_id', $teamId)->orWhere('away_team_id', $teamId))
                ->when($coveredThrough !== null, fn ($q) => $q->where('start_time_utc', '>=', $coveredThrough))
                ->count();
            $lag = max($lag, $missing);
        }
        return $lag;
    }

    /** Calculate the separately published confidence rating without changing outcome probabilities.
     * @param array<string,mixed> $prediction
     */
    public function publicConfidenceScore(array $prediction, ?int $daysAway): ?float
    {
        $side = data_get($prediction, 'winner.side');
        $probability = match ($side) {
            'home' => $prediction['home_win_probability'] ?? null,
            'away' => $prediction['away_win_probability'] ?? null,
            'pickem' => 0.5,
            default => null,
        };
        $internal = $prediction['confidence_score'] ?? null;
        if ($daysAway === null || ! is_numeric($probability) || ! is_numeric($internal)
            || ! is_finite((float) $probability) || ! is_finite((float) $internal)) {
            return null;
        }

        // Legacy negative values do not earn a timing bonus. No score ceiling or floor is applied.
        return round(50 + 1.1 * (100 * (float) $probability - 50)
            + 0.2 * ((float) $internal - 55) - 2 * max(0, $daysAway), 2);
    }

    /**
     * Reuse the payload's existing input confidence for live predictions and reports.
     *
     * @param array<string, mixed> $awaySide
     * @param array<string, mixed> $homeSide
     * @param array<string, mixed> $awayGoalie
     * @param array<string, mixed> $homeGoalie
     */
    public function confidenceScore(array $awaySide, array $homeSide, array $awayGoalie, array $homeGoalie): int
    {
        $awayConfidence = $this->teamInputConfidence($awaySide, $awayGoalie);
        $homeConfidence = $this->teamInputConfidence($homeSide, $homeGoalie);
        $score = (($awayConfidence + $homeConfidence) / 2) * 100;

        return max(1, min(100, (int) round($score)));
    }

    /**
     * Combine skater and goalie input confidence; this is not a win probability.
     *
     * @param array<string, mixed> $side
     * @param array<string, mixed> $goalie
     */
    public function teamInputConfidence(array $side, array $goalie): float
    {
        $skaterConfidence = $this->weightedSkaterConfidence($side);
        $goalieConfidence = max(0.0, min(1.0, ((float) ($goalie['confidence_score'] ?? 50)) / 100));

        return (self::INPUT_CONFIDENCE_SKATER_WEIGHT * $skaterConfidence)
            + (self::INPUT_CONFIDENCE_GOALIE_WEIGHT * $goalieConfidence);
    }

    /**
     * @param array<string, mixed> $side
     */
    private function weightedSkaterConfidence(array $side): float
    {
        $roster = collect($side['roster'] ?? [])
            ->map(static function (mixed $row): array {
                $row = (array) $row;

                return [
                    'xgf_per_game' => (float) ($row['adjusted_xgf_per_game'] ?? $row['baseline_xgf_per_game'] ?? 0),
                    'confidence_score' => $row['confidence_score'] ?? null,
                ];
            })
            ->filter(static fn (array $row): bool => $row['xgf_per_game'] > 0)
            ->sortByDesc('xgf_per_game')
            ->values();

        $teamXgfPerGame = (float) $roster->sum('xgf_per_game');

        if ($teamXgfPerGame <= 0) {
            return 0.5;
        }

        $includedXgfPerGame = 0.0;
        $weightedConfidence = 0.0;

        foreach ($roster as $row) {
            $xgfPerGame = (float) $row['xgf_per_game'];
            $confidence = max(0.0, min(1.0, (float) ($row['confidence_score'] ?? 0.5)));

            $includedXgfPerGame += $xgfPerGame;
            $weightedConfidence += $confidence * $xgfPerGame;

            if (($includedXgfPerGame / $teamXgfPerGame) >= self::SKATER_CONFIDENCE_COVERAGE_TARGET) {
                break;
            }
        }

        if ($includedXgfPerGame <= 0) {
            return 0.5;
        }

        return max(0.0, min(1.0, $weightedConfidence / $includedXgfPerGame));
    }

    /**
     * @param array<string, mixed> $awayGoalie
     * @param array<string, mixed> $homeGoalie
     * @return array<string, mixed>
     */
    private function goalieEdge(string $awayTeam, string $homeTeam, array $awayGoalie, array $homeGoalie): array
    {
        $projectedGsaxEdge = ((float) ($homeGoalie['projected_gsax_per_game'] ?? 0)) - ((float) ($awayGoalie['projected_gsax_per_game'] ?? 0));
        $matchupFitEdge = ((float) ($homeGoalie['matchup_value_per_game'] ?? 0)) - ((float) ($awayGoalie['matchup_value_per_game'] ?? 0));
        $score = round((self::GOALIE_GSAX_WEIGHT * $projectedGsaxEdge) + (self::GOALIE_MATCHUP_WEIGHT * $matchupFitEdge), 4);
        $side = $score > 0 ? 'home' : ($score < 0 ? 'away' : 'even');

        return [
            'side' => $side,
            'team_abbrev' => $side === 'home' ? $homeTeam : ($side === 'away' ? $awayTeam : null),
            'score' => $score,
            'unit' => 'goals_saved_per_game_edge',
            'label' => $this->goalieEdgeLabel(abs($score)),
            'scale' => [
                'normal_range' => [-0.40, 0.40],
                'display_clamp' => [-0.75, 0.75],
                'labels' => [
                    ['label' => 'even', 'min_abs' => 0.00, 'max_abs' => 0.05],
                    ['label' => 'slight', 'min_abs' => 0.05, 'max_abs' => 0.15],
                    ['label' => 'clear', 'min_abs' => 0.15, 'max_abs' => 0.30],
                    ['label' => 'strong', 'min_abs' => 0.30, 'max_abs' => 0.50],
                    ['label' => 'extreme', 'min_abs' => 0.50, 'max_abs' => 0.75],
                ],
            ],
            'components' => [
                'away_value_per_game' => round(
                    self::GOALIE_GSAX_WEIGHT * (float) ($awayGoalie['projected_gsax_per_game'] ?? 0)
                    + self::GOALIE_MATCHUP_WEIGHT * (float) ($awayGoalie['matchup_value_per_game'] ?? 0),
                    4
                ),
                'home_value_per_game' => round(
                    self::GOALIE_GSAX_WEIGHT * (float) ($homeGoalie['projected_gsax_per_game'] ?? 0)
                    + self::GOALIE_MATCHUP_WEIGHT * (float) ($homeGoalie['matchup_value_per_game'] ?? 0),
                    4
                ),
                'projected_gsax_edge' => round($projectedGsaxEdge, 4),
                'matchup_fit_edge' => round($matchupFitEdge, 4),
                'weights' => [
                    'projected_gsax_per_game' => self::GOALIE_GSAX_WEIGHT,
                    'matchup_fit' => self::GOALIE_MATCHUP_WEIGHT,
                ],
            ],
        ];
    }

    private function goalieEdgeLabel(float $absoluteScore): string
    {
        return match (true) {
            $absoluteScore < 0.05 => 'even',
            $absoluteScore < 0.15 => 'slight',
            $absoluteScore < 0.30 => 'clear',
            $absoluteScore < 0.50 => 'strong',
            default => 'extreme',
        };
    }

    /**
     * Price requested markets from an existing forecast without publishing a new calculation.
     *
     * @param array<string,mixed> $payload Saved or cached prediction, copied for this response only.
     * @param array<string,mixed> $request Validated market selectors and lines only.
     * @return array<string,mixed>
     */
    public function withRequestedMarkets(array $payload, array $request): array
    {
        if (($payload['prediction_available'] ?? false) !== true || ! is_array($payload['prediction'] ?? null)) {
            return $payload;
        }

        $prediction = $payload['prediction'];
        $requested = $this->requestedMarkets($request);
        $moneyline = collect($payload['market_probabilities'] ?? [])
            ->filter(fn (array $row): bool => ($row['market_key'] ?? null) === 'moneyline')
            ->keyBy('selection_key');
        if ($requested === [] || ($requested === ['moneyline'] && $moneyline->has(['away', 'home']))) {
            $payload['market_probabilities'] = $requested === [] ? [] : $moneyline->values()->all();

            return $payload;
        }

        $awayGoals = $prediction['selection_score']['away'] ?? $prediction['predicted_score']['away'] ?? null;
        $homeGoals = $prediction['selection_score']['home'] ?? $prediction['predicted_score']['home'] ?? null;
        $awayTeam = $payload['game']['away_team_abbrev'] ?? $payload['teams']['away']['team_abbrev'] ?? null;
        $homeTeam = $payload['game']['home_team_abbrev'] ?? $payload['teams']['home']['team_abbrev'] ?? null;
        $goalEstimates = [$awayGoals, $homeGoals];
        if (in_array('total', $requested, true)) {
            $goalEstimates[] = data_get($prediction, 'totals_normalization.away.goals_per_game', $awayGoals);
            $goalEstimates[] = data_get($prediction, 'totals_normalization.home.goals_per_game', $homeGoals);
        }
        foreach ($goalEstimates as $goals) {
            if (! is_numeric($goals) || ! is_finite((float) $goals) || (float) $goals < 0) {
                throw ValidationException::withMessages(['markets' => 'The saved prediction lacks usable goal estimates for the requested markets.']);
            }
        }
        if (! is_string($awayTeam) || $awayTeam === '' || ! is_string($homeTeam) || $homeTeam === '') {
            throw ValidationException::withMessages(['markets' => 'The saved prediction lacks team identities for the requested markets.']);
        }

        $rows = $this->marketProbabilities($awayTeam, $homeTeam, (float) $awayGoals, (float) $homeGoals, $prediction, $request);
        $algorithm = $payload['inputs']['algorithm_version'] ?? $prediction['algorithm_version'] ?? null;
        foreach ($rows as &$row) {
            if ($row['market_key'] === 'moneyline' && $moneyline->has($row['selection_key'])) {
                // The published moneyline already includes its adopted tie and schedule treatment.
                $row = $moneyline->get($row['selection_key']);
                continue;
            }
            if ($row['market_key'] === 'moneyline') {
                $probability = $prediction[$row['selection_key'].'_win_probability'] ?? null;
                if (is_numeric($probability) && is_finite((float) $probability) && $probability >= 0 && $probability <= 1) {
                    $row['probability'] = $row['win_probability'] = round((float) $probability, 6);
                    $row['loss_probability'] = round(1 - (float) $probability, 6);
                    $row['fair_odds_american'] = $this->americanOdds((float) $probability);
                    $row['fair_odds_decimal'] = $this->decimalOdds((float) $probability);
                    if ($algorithm !== null) {
                        $row['model']['tie_resolution'] = 'equal_overtime_split';
                    }
                }
            }
            if ($algorithm !== null) {
                $row['model']['algorithm_version'] = $algorithm;
            }
        }
        unset($row);
        $payload['market_probabilities'] = $rows;

        return $payload;
    }

    /**
     * @param array<string, mixed> $prediction
     * @param array<string, mixed> $overrides
     * @return array<int, array<string, mixed>>
     */
    private function marketProbabilities(
        string $awayTeam,
        string $homeTeam,
        float $awayGoals,
        float $homeGoals,
        array $prediction,
        array $overrides
    ): array {
        $distribution = $this->scoreDistribution($awayGoals, $homeGoals);
        $markets = $this->requestedMarkets($overrides);
        $confidenceScore = (int) ($prediction['confidence_score'] ?? 0);
        $probabilities = [];

        if (in_array('moneyline', $markets, true)) {
            $moneylineProbabilities = $this->moneylineProbabilitiesFromDistribution($distribution, $awayGoals, $homeGoals);
            $probabilities[] = $this->moneylineMarketProbability(
                'away',
                $awayTeam,
                $moneylineProbabilities['away'],
                $confidenceScore
            );
            $probabilities[] = $this->moneylineMarketProbability(
                'home',
                $homeTeam,
                $moneylineProbabilities['home'],
                $confidenceScore
            );
        }

        if (in_array('puckline', $markets, true)) {
            foreach ($this->requestedPucklineSpreads($overrides) as $spread) {
                array_push(
                    $probabilities,
                    ...$this->pucklineMarketProbabilities(
                        $awayTeam,
                        $homeTeam,
                        $awayGoals,
                        $homeGoals,
                        $distribution,
                        $spread,
                        $confidenceScore
                    )
                );
            }
        }

        if (in_array('total', $markets, true)) {
            $awayTotalGoals = data_get($prediction, 'totals_normalization.away.goals_per_game', $awayGoals);
            $homeTotalGoals = data_get($prediction, 'totals_normalization.home.goals_per_game', $homeGoals);
            if ($awayTotalGoals === null || $homeTotalGoals === null) {
                return $probabilities;
            }
            $totalDistribution = $this->scoreDistribution((float) $awayTotalGoals, (float) $homeTotalGoals);
            foreach ($this->requestedTotalLines($overrides) as $line) {
                array_push(
                    $probabilities,
                    ...$this->totalMarketProbabilities($totalDistribution, $line, $confidenceScore)
                );
            }
        }

        return $probabilities;
    }

    /**
     * @return array{away:float,home:float}
     */
    private function moneylineProbabilities(float $awayGoals, float $homeGoals): array
    {
        return $this->moneylineProbabilitiesFromDistribution(
            $this->scoreDistribution($awayGoals, $homeGoals),
            $awayGoals,
            $homeGoals
        );
    }

    /**
     * @param array<int,array<int,float>> $distribution
     * @return array{away:float,home:float}
     */
    private function moneylineProbabilitiesFromDistribution(array $distribution, float $awayGoals, float $homeGoals): array
    {
        $awayLambda = max(0.01, $awayGoals);
        $homeLambda = max(0.01, $homeGoals);
        $awayWinProbability = 0.0;
        $homeWinProbability = 0.0;
        $tieProbability = 0.0;
        $coveredProbability = 0.0;

        for ($awayScore = 0; $awayScore <= self::MONEYLINE_SCORE_DISTRIBUTION_MAX_GOALS; $awayScore++) {
            for ($homeScore = 0; $homeScore <= self::MONEYLINE_SCORE_DISTRIBUTION_MAX_GOALS; $homeScore++) {
                $scoreProbability = $distribution[$awayScore][$homeScore] ?? 0.0;
                $coveredProbability += $scoreProbability;

                if ($awayScore > $homeScore) {
                    $awayWinProbability += $scoreProbability;
                } elseif ($homeScore > $awayScore) {
                    $homeWinProbability += $scoreProbability;
                } else {
                    $tieProbability += $scoreProbability;
                }
            }
        }

        $awayStrength = $awayLambda / max(0.01, $awayLambda + $homeLambda);
        $homeStrength = $homeLambda / max(0.01, $awayLambda + $homeLambda);
        $awayWinProbability += $tieProbability * $awayStrength;
        $homeWinProbability += $tieProbability * $homeStrength;
        $awayWinProbability = $awayWinProbability / max(0.01, $coveredProbability);
        $homeWinProbability = $homeWinProbability / max(0.01, $coveredProbability);
        $total = max(0.01, $awayWinProbability + $homeWinProbability);

        return [
            'away' => round($awayWinProbability / $total, 6),
            'home' => round($homeWinProbability / $total, 6),
        ];
    }

    /**
     * @return array<int,array<int,float>>
     */
    private function scoreDistribution(float $awayGoals, float $homeGoals): array
    {
        $awayLambda = max(0.0, $awayGoals);
        $homeLambda = max(0.0, $homeGoals);
        $distribution = [];

        for ($awayScore = 0; $awayScore <= self::MONEYLINE_SCORE_DISTRIBUTION_MAX_GOALS; $awayScore++) {
            $awayScoreProbability = $this->poissonProbability($awayScore, $awayLambda);

            for ($homeScore = 0; $homeScore <= self::MONEYLINE_SCORE_DISTRIBUTION_MAX_GOALS; $homeScore++) {
                $distribution[$awayScore][$homeScore] = $awayScoreProbability * $this->poissonProbability($homeScore, $homeLambda);
            }
        }

        return $distribution;
    }

    private function poissonProbability(int $goals, float $lambda): float
    {
        return exp(-1 * $lambda) * ($lambda ** $goals) / $this->factorial($goals);
    }

    private function factorial(int $value): int
    {
        $factorial = 1;

        for ($i = 2; $i <= $value; $i++) {
            $factorial *= $i;
        }

        return $factorial;
    }

    /**
     * @return array<string, mixed>
     */
    private function moneylineMarketProbability(string $selectionKey, string $teamAbbrev, float $probability, int $confidenceScore): array
    {
        return [
            'market_key' => 'moneyline',
            'period_key' => 'full_game',
            'selection_key' => $selectionKey,
            'team_abbrev' => $teamAbbrev,
            'probability' => round($probability, 6),
            'win_probability' => round($probability, 6),
            'push_probability' => 0.0,
            'loss_probability' => round(1 - $probability, 6),
            'fair_odds_american' => $this->americanOdds($probability),
            'fair_odds_decimal' => $this->decimalOdds($probability),
            'confidence_score' => $confidenceScore,
            'model' => [
                'method' => 'poisson_projected_score_moneyline',
                'source' => 'prediction.selection_score',
                'includes_overtime' => true,
                'tie_resolution' => 'projected_goal_share',
                'max_score' => self::MONEYLINE_SCORE_DISTRIBUTION_MAX_GOALS,
            ],
        ];
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<int,string>
     */
    private function requestedMarkets(array $overrides): array
    {
        $markets = array_values(array_unique(array_map(
            fn (mixed $market): string => (string) $market,
            is_array($overrides['markets'] ?? null) ? $overrides['markets'] : ['moneyline']
        )));

        if (! is_array($overrides['markets'] ?? null)) {
            if (array_key_exists('puckline', $overrides) || array_key_exists('puckline_spreads', $overrides)) {
                $markets[] = 'puckline';
            }

            if (array_key_exists('total', $overrides) || array_key_exists('total_lines', $overrides)) {
                $markets[] = 'total';
            }
        }

        return array_values(array_intersect(
            ['moneyline', 'puckline', 'total'],
            array_unique($markets)
        ));
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<int,float>
     */
    private function requestedPucklineSpreads(array $overrides): array
    {
        $spreads = [];

        if (array_key_exists('puckline', $overrides)) {
            $spreads[] = (float) $overrides['puckline'];
        }

        if (is_array($overrides['puckline_spreads'] ?? null)) {
            foreach ($overrides['puckline_spreads'] as $spread) {
                $spreads[] = (float) $spread;
            }
        }

        $spreads = array_values(array_filter(
            array_map(fn (float $spread): float => round(abs($spread), 3), $spreads),
            fn (float $spread): bool => $spread > 0
        ));

        if ($spreads === []) {
            return [self::DEFAULT_PUCKLINE_SPREAD];
        }

        return array_values(array_unique($spreads));
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<int,float>
     */
    private function requestedTotalLines(array $overrides): array
    {
        $lines = [];

        if (array_key_exists('total', $overrides)) {
            $lines[] = (float) $overrides['total'];
        }

        if (is_array($overrides['total_lines'] ?? null)) {
            foreach ($overrides['total_lines'] as $line) {
                $lines[] = (float) $line;
            }
        }

        $lines = array_values(array_filter(
            array_map(fn (float $line): float => round($line, 3), $lines),
            fn (float $line): bool => $line > 0
        ));

        if ($lines === []) {
            return [self::DEFAULT_TOTAL_LINE];
        }

        return array_values(array_unique($lines));
    }

    /**
     * @param array<int,array<int,float>> $distribution
     * @return array<int,array<string,mixed>>
     */
    private function pucklineMarketProbabilities(
        string $awayTeam,
        string $homeTeam,
        float $awayGoals,
        float $homeGoals,
        array $distribution,
        float $spread,
        int $confidenceScore
    ): array {
        $awayLine = $awayGoals >= $homeGoals ? -1 * $spread : $spread;
        $homeLine = -1 * $awayLine;

        return [
            $this->pucklineMarketProbability('away', $awayTeam, $awayLine, $distribution, $confidenceScore),
            $this->pucklineMarketProbability('home', $homeTeam, $homeLine, $distribution, $confidenceScore),
        ];
    }

    /**
     * @param array<int,array<int,float>> $distribution
     * @return array<string,mixed>
     */
    private function pucklineMarketProbability(
        string $selectionKey,
        string $teamAbbrev,
        float $line,
        array $distribution,
        int $confidenceScore
    ): array {
        $result = $this->lineResultProbabilities(
            $distribution,
            function (int $awayScore, int $homeScore) use ($selectionKey, $line): float {
                $scoreDifferential = $selectionKey === 'away'
                    ? $awayScore - $homeScore
                    : $homeScore - $awayScore;

                return $scoreDifferential + $line;
            }
        );

        return $this->lineMarketProbability(
            'puckline',
            $selectionKey,
            $teamAbbrev,
            $line,
            $result,
            $confidenceScore,
            'projected_margin_distribution'
        );
    }

    /**
     * @param array<int,array<int,float>> $distribution
     * @return array<int,array<string,mixed>>
     */
    private function totalMarketProbabilities(array $distribution, float $line, int $confidenceScore): array
    {
        return [
            $this->totalMarketProbability('over', $line, $distribution, $confidenceScore),
            $this->totalMarketProbability('under', $line, $distribution, $confidenceScore),
        ];
    }

    /**
     * @param array<int,array<int,float>> $distribution
     * @return array<string,mixed>
     */
    private function totalMarketProbability(
        string $selectionKey,
        float $line,
        array $distribution,
        int $confidenceScore
    ): array {
        $result = $this->lineResultProbabilities(
            $distribution,
            function (int $awayScore, int $homeScore) use ($selectionKey, $line): float {
                $totalGoals = $awayScore + $homeScore;

                return $selectionKey === 'over'
                    ? $totalGoals - $line
                    : $line - $totalGoals;
            }
        );

        return $this->lineMarketProbability(
            'total',
            $selectionKey,
            null,
            $line,
            $result,
            $confidenceScore,
            'projected_total_distribution'
        );
    }

    /**
     * @param array<int,array<int,float>> $distribution
     * @param callable(int,int):float $marginResolver
     * @return array{win:float,push:float,loss:float}
     */
    private function lineResultProbabilities(array $distribution, callable $marginResolver): array
    {
        $winProbability = 0.0;
        $pushProbability = 0.0;
        $lossProbability = 0.0;
        $coveredProbability = 0.0;

        foreach ($distribution as $awayScore => $homeScores) {
            foreach ($homeScores as $homeScore => $scoreProbability) {
                $coveredProbability += $scoreProbability;
                $margin = $marginResolver((int) $awayScore, (int) $homeScore);

                if ($margin > 0) {
                    $winProbability += $scoreProbability;
                } elseif ($margin < 0) {
                    $lossProbability += $scoreProbability;
                } else {
                    $pushProbability += $scoreProbability;
                }
            }
        }

        $coveredProbability = max(0.01, $coveredProbability);

        return [
            'win' => round($winProbability / $coveredProbability, 6),
            'push' => round($pushProbability / $coveredProbability, 6),
            'loss' => round($lossProbability / $coveredProbability, 6),
        ];
    }

    /**
     * @param array{win:float,push:float,loss:float} $result
     * @return array<string,mixed>
     */
    private function lineMarketProbability(
        string $marketKey,
        string $selectionKey,
        ?string $teamAbbrev,
        float $line,
        array $result,
        int $confidenceScore,
        string $method
    ): array {
        $probability = $result['win'];
        $payload = [
            'market_key' => $marketKey,
            'period_key' => 'full_game',
            'selection_key' => $selectionKey,
            'line' => $line,
            'line_unit' => 'goals',
            'probability' => $probability,
            'win_probability' => $result['win'],
            'push_probability' => $result['push'],
            'loss_probability' => $result['loss'],
            'fair_odds_american' => $this->americanOdds($probability),
            'fair_odds_decimal' => $this->decimalOdds($probability),
            'confidence_score' => $confidenceScore,
            'model' => [
                'method' => $method,
                'source' => $marketKey === 'total' ? 'prediction.predicted_score' : 'prediction.selection_score',
                'includes_overtime' => true,
                'max_score' => self::MONEYLINE_SCORE_DISTRIBUTION_MAX_GOALS,
            ],
        ];

        if ($teamAbbrev !== null) {
            $payload['team_abbrev'] = $teamAbbrev;
        }

        return $payload;
    }

    private function americanOdds(float $probability): ?int
    {
        if ($probability <= 0 || $probability >= 1) {
            return null;
        }

        if ($probability >= 0.5) {
            return (int) round(-100 * $probability / (1 - $probability));
        }

        return (int) round(100 * (1 - $probability) / $probability);
    }

    private function decimalOdds(float $probability): ?float
    {
        return $probability <= 0 || $probability >= 1 ? null : round(1 / $probability, 3);
    }

    /**
     * @return array<string, mixed>
     */
    private function gamePayload(object $game): array
    {
        return [
            'nhl_game_id' => (int) $game->nhl_game_id,
            'season_id' => (string) $game->season_id,
            'game_type' => (int) $game->game_type,
            'game_date' => $game->game_date,
            'start_time_utc' => $game->start_time_utc,
            'game_state' => $game->game_state,
            'game_schedule_state' => $game->game_schedule_state,
            'away_team_abbrev' => $game->away_team_abbrev,
            'home_team_abbrev' => $game->home_team_abbrev,
        ];
    }

    /**
     * @param array<string, mixed> $side
     * @return array<string, mixed>
     */
    private function teamPayload(array $side): array
    {
        return [
            'team_abbrev' => $side['offense_team'] ?? null,
            'opponent_team_abbrev' => $side['defense_team'] ?? null,
            'summary' => $side['summary'] ?? [],
            'input_confidence_score' => $side['input_confidence_score'] ?? null,
            'defense_roster' => $side['defense_roster'] ?? [],
            'defense_summary' => $side['defense_summary'] ?? [],
            'goalie_bucket_coverage' => $side['goalie_bucket_coverage'] ?? [],
            'roster' => $this->predictionRoster($side['roster'] ?? [], true),
        ];
    }

    /**
     * Emit the partner NHL identity without replacing an explicit unresolved null.
     * Only legacy simulator rows use player_id as an NHL id; lineup rows use an internal id.
     *
     * @param iterable<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    private function predictionRoster(iterable $rows, bool $legacySimulator = false): array
    {
        return collect($rows)->map(function (array $row) use ($legacySimulator): array {
            $nhlId = array_key_exists('nhl_player_id', $row)
                ? $row['nhl_player_id'] : ($legacySimulator ? ($row['player_id'] ?? null) : null);

            return [...$row, 'nhl_player_id' => $nhlId !== null && (int) $nhlId > 0 ? (int) $nhlId : null];
        })->values()->all();
    }

    /**
     * @param array<string, mixed> $side
     * @return array<string, mixed>
     */
    private function reasonPayload(array $side): array
    {
        return [
            'offense_profile' => $side['offense_profile'] ?? [],
            'defense_profile' => $side['defense_profile'] ?? [],
            'goalie_environment_profile' => $side['goalie_environment_profile'] ?? [],
            'goalie_reasons' => $side['goalie_reasons'] ?? [],
            'goalie_reason_summary' => $side['goalie_reason_summary'] ?? [],
        ];
    }

    private function goalieProjectionTablesExist(): bool
    {
        return Schema::hasTable('nhl_goalie_season_projections')
            && Schema::hasTable('nhl_goalie_projection_chance_buckets')
            && Schema::hasColumn('nhl_goalie_season_projections', 'projected_starts')
            && Schema::hasColumn('nhl_goalie_projection_chance_buckets', 'projection_strength');
    }
}
