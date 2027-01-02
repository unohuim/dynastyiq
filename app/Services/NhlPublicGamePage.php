<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\NhlGame;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Cached public previews and recaps, separate from partner prediction assembly. */
final class NhlPublicGamePage
{
    /** Reuse existing lineup evidence and live provider readers. */
    public function __construct(
        private readonly NhlAnticipatedLineupPayload $lineups,
        private readonly NhlGameLiveContext $live,
    ) {
    }

    /** First paint reads only schedule facts, saved public odds and the shared live envelope.
     * @return array<string,mixed>
     */
    public function overview(int $gameId): array
    {
        $game = NhlGame::query()->select(['nhl_game_id', 'season_id', 'game_type', 'game_date', 'start_time_utc',
            'game_state', 'venue', 'game_outcome', 'period_type', 'home_team_id', 'away_team_id',
            'home_team_abbrev', 'away_team_abbrev', 'home_team_common_name', 'away_team_common_name',
            'home_team_logo', 'away_team_logo', 'home_team_score', 'away_team_score', 'home_team_sog', 'away_team_sog'])
            ->findOrFail($gameId);
        $feed = app(NhlLiveGameFeed::class);
        $snapshot = $feed->snapshot($gameId);
        $state = strtoupper((string) $game->game_state);
        $final = in_array($state, ['OFF', 'FINAL'], true);
        $live = ! in_array($state, ['', 'FUT', 'PRE', 'OFF', 'FINAL', 'PPD', 'CNCL'], true);
        if (! $final && $snapshot !== null && ($feed->fresh($snapshot) || ($snapshot['game']['mode'] ?? null) === 'recap')
            && ($snapshot['game']['mode'] ?? null) !== 'preview') {
            $compact = $feed->compact($snapshot)['game'];

            return ['game' => [...$compact, 'venue' => $snapshot['game']['venue'] ?? null, 'prediction' => null]];
        }
        $teams = [];
        foreach (['away', 'home'] as $side) {
            $teams[$side] = [
                'team_abbrev' => $live ? null : $game->{$side.'_team_abbrev'},
                'team_name' => $live ? null : $game->{$side.'_team_common_name'},
                'team_logo' => $live ? null : $game->{$side.'_team_logo'},
                'score' => $final ? $game->{$side.'_team_score'} : null,
                'sog' => $final ? $game->{$side.'_team_sog'} : null,
            ];
        }

        return ['game' => [
            'nhl_game_id' => $gameId, 'game_date' => $game->game_date->toDateString(),
            'start_time_utc' => $game->start_time_utc?->toIso8601String(), 'venue' => $live ? null : $game->venue,
            'game_state' => $state, 'mode' => $final ? 'recap' : ($live ? 'live' : 'preview'),
            'live_data_unavailable' => $live,
            'status' => $final ? $this->finalStatus($game)
                : ($live ? 'Live' : match ($state) { 'PRE' => 'Starting soon', 'PPD' => 'Postponed', 'CNCL' => 'Cancelled', default => 'Preview' }),
            ...$teams, 'prediction' => ! $final && ! $live ? $this->prediction($game) : null,
        ]];
    }

    /** Read one deferred section without rebuilding unrelated preview sections.
     * Capture-only background reads decline missing preparation instead of dispatching it.
     * @return array<string,mixed>|null Null means another builder already owns preparation.
     */
    public function panel(int $gameId, string $section, ?int $predictionRevisionId = null, bool $captureOnly = false, bool $observeOnly = false, bool $refreshSaved = false): ?array
    {
        $game = NhlGame::query()->findOrFail($gameId);
        $feed = app(NhlLiveGameFeed::class);
        $snapshot = $feed->snapshot($gameId);
        $current = $snapshot !== null && ($feed->fresh($snapshot) || ($snapshot['game']['mode'] ?? null) === 'recap')
            && ($snapshot['game']['mode'] ?? null) !== 'preview' ? $snapshot['game'] : null;
        if (in_array($section, ['matchup', 'lineups', 'meetings', 'factors'], true)
            && (! $this->pregameOpen($game) || $current !== null)) {
            $mode = $current['mode'] ?? (in_array(strtoupper((string) $game->game_state), ['OFF', 'FINAL'], true) ? 'recap'
                : (in_array(strtoupper((string) $game->game_state), ['', 'FUT', 'PRE', 'PPD', 'CNCL'], true) ? 'preview' : 'live'));

            return $this->archivedPregamePanel($game, $section, $mode, $predictionRevisionId);
        }
        if ($current === null && ! in_array(strtoupper((string) $game->game_state), ['', 'FUT', 'PRE', 'OFF', 'FINAL', 'PPD', 'CNCL'], true)) {
            abort(503, 'Live details temporarily unavailable.');
        }
        if ($current === null && $section === 'matchup') {
            $matchup = $this->matchup($game, queueMissing: ! $captureOnly);
            $current = ['mode' => 'preview', 'matchup_expected_pending' => $matchup['expected_pending'],
                'prediction_drivers' => $this->predictionDrivers($game, $predictionRevisionId)];
            foreach (['away', 'home'] as $side) {
                $current[$side] = ['form' => $matchup[$side]['form'],
                    'starting_goalie' => app(NhlStartingGoalieSelector::class)->select($gameId, (string) $game->{$side.'_team_abbrev'}, (string) $game->season_id)];
            }
        } elseif ($current === null && $section === 'factors') {
            $analysis = $this->previewAnalysis($game, $predictionRevisionId);
            $context = $captureOnly ? $this->preparePlayerContext($game)
                : ($game->public_pregame_snapshot['sections']['factors']['player_context'] ?? null);
            $preparation = $captureOnly ? null : $this->pregamePreparation($gameId);
            if (! $captureOnly && ($refreshSaved || ($context['version'] ?? null) !== NhlPublicGamePlayerContext::VERSION || ($preparation['status'] ?? null) === 'failed')) {
                if (! $observeOnly) {
                    $this->requestPlayerContext($gameId);
                    $preparation = $this->pregamePreparation($gameId);
                }
                if (! is_array($context)) {
                    $context = null;
                }
            }
            $current = ['mode' => 'preview', 'preview_analysis' => $this->withPlayerTrends($game, $analysis),
                'player_context' => $context, 'player_context_preparation' => $preparation];
        } elseif ($current === null && $section === 'meetings') {
            $current = ['mode' => 'preview', 'head_to_head' => $this->meetings($game)];
        } elseif ($current === null && $section === 'lineups'
            && in_array(strtoupper((string) $game->game_state), ['', 'FUT', 'PRE', 'PPD', 'CNCL'], true)
            && ($saved = $this->savedLineupPrediction($gameId, $predictionRevisionId)) !== null
            && app(NhlLineupAvailability::class)->predictionErrors($game, $saved) === []
            && isset($saved['anticipated_lineups']['away'], $saved['anticipated_lineups']['home'])) {
            $current = ['mode' => 'preview'];
            foreach (['away', 'home'] as $side) {
                $lineup = $saved['anticipated_lineups'][$side];
                $current[$side] = ['lineup' => $lineup, 'display_lineup' => $lineup,
                    'injuries' => app(NhlAvailabilityPayload::class)->injuries((string) $game->{$side.'_team_abbrev'})['injuries'],
                    'is_projected' => ($lineup['prediction_source'] ?? '') !== 'anticipated_lineup',
                    'predictions' => array_map(fn ($player): array => [...$player,
                        'game_projected_toi_seconds' => $player['toi_seconds'] ?? null], $saved['teams'][$side]['roster'] ?? [])];
            }
        } elseif ($current === null) {
            $prepared = Cache::get($this->cacheKey($game));
            if (! is_array($prepared)) {
                if (! $captureOnly) {
                    \App\Jobs\RefreshNhlPublicGamePageJob::dispatch($gameId)->afterCommit();
                }

                return null;
            }
            $current = $prepared['game'];
        }
        $keys = match ($section) {
            'matchup' => ['form', 'starting_goalie'],
            'lineups' => ['lineup', 'display_lineup', 'is_projected', 'predictions', 'injuries'],
            'summary' => ['pp_goals', 'pp_opportunities'],
            'boxscore' => ['boxscore'],
            default => [],
        };
        $data = [];
        foreach (['away', 'home'] as $side) {
            if ($keys !== []) {
                $data[$side] = Arr::only($current[$side] ?? [], $keys);
            }
        }
        $data = [...$data, ...Arr::only($current, match ($section) {
            'matchup' => ['matchup_expected_pending', 'prediction_drivers'], 'factors' => ['preview_analysis', 'player_context', 'player_context_preparation'],
            'meetings' => ['head_to_head'], 'summary' => ['recap', 'comparison', 'period_scores'],
            'play_by_play' => ['plays', 'shots', 'map_events', 'plays_available'],
            'goals' => ['events', 'events_available'], default => [],
        })];

        return ['nhl_game_id' => $gameId, 'mode' => $current['mode'], 'section' => $section, 'data' => app(NhlPublicGamePresentation::class)->game($data)];
    }

    /** Pin public lineup presentation to the same canonical revision displayed by the page. */
    private function savedLineupPrediction(int $gameId, ?int $revisionId): ?array
    {
        $revision = DB::table('nhl_game_prediction_revisions')->where('nhl_game_id', $gameId)
            ->where('is_canonical', true)->where('prediction_available', true)
            ->when($revisionId !== null, fn ($query) => $query->where('id', $revisionId))->orderByDesc('id')->first();

        return $revision === null ? null : app(NhlGamePredictionHistory::class)->payload($revision);
    }

    /** Share strictly prior-date Matchup statistics with the partner API in every game state.
     * @return array<string,mixed>
     */
    public function matchup(NhlGame $game, ?array $preparedExpected = null, bool $queueMissing = true): array
    {
        $expected = $preparedExpected ?? Cache::get($this->cacheKey($game).':matchup-expectations:v2');
        $pending = ! is_array($expected) && in_array(strtoupper((string) $game->game_state), ['', 'FUT', 'PRE', 'PPD', 'CNCL'], true);
        if ($pending && $queueMissing) {
            $this->queueMatchupExpectationPreparation($game);
        }
        $result = ['through_date' => $game->game_date->copy()->subDay()->toDateString(),
            'head_to_head_limit' => 10, 'expected_pending' => $pending];
        foreach (['away', 'home'] as $side) {
            $form = $this->form($game, (int) $game->{$side.'_team_id'});
            $cachedTrend = $expected[$side]['scoring_trend'] ?? [];
            $sameWindow = is_array($expected) && collect(['games', 'season_games', 'norm_games', 'norm_period'])
                ->every(fn (string $key): bool => ($cachedTrend[$key] ?? null) === $form['scoring_trend'][$key]);
            if (! $sameWindow && ! $pending && in_array(strtoupper((string) $game->game_state), ['', 'FUT', 'PRE', 'PPD', 'CNCL'], true)) {
                $result['expected_pending'] = true;
                if ($queueMissing) {
                    $this->queueMatchupExpectationPreparation($game);
                }
            }
            foreach (['xgf_gp', 'xga_gp'] as $key) {
                $form[$key] = $expected[$side][$key] ?? null;
                $form['scoring_trend'][$key] = $sameWindow ? $cachedTrend[$key] : ['value' => null, 'norm' => null, 'change_pct' => null];
            }
            $result[$side] = ['team_id' => (int) $game->{$side.'_team_id'}, 'team_abbrev' => (string) $game->{$side.'_team_abbrev'}, 'form' => $form];
        }

        return $result;
    }

    /** Require a ready, source-bound Matchup snapshot before publishing an operational prediction.
     * @return array<string,mixed>
     */
    public function predictionMatchup(int $gameId, string $sourceFingerprint): array
    {
        $key = $this->predictionMatchupKey($gameId, $sourceFingerprint);
        $prepared = Cache::get($key);
        if (is_array($prepared['matchup'] ?? null)) {
            return $prepared['matchup'];
        }
        if (is_string($prepared['error'] ?? null)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['matchup' => $prepared['error']]);
        }
        if (Cache::add($key.':queued', true, 90)) {
            try {
                \App\Jobs\RefreshNhlPublicGamePageJob::dispatch($gameId, $sourceFingerprint)->afterCommit();
            } catch (\Throwable $error) {
                Cache::forget($key.':queued');
                throw $error;
            }
        }

        throw new \App\Exceptions\NhlGamePredictionPreparing($gameId);
    }

    /** Calculate historical xG in a worker and freeze the completed descriptive Matchup snapshot. */
    public function preparePredictionMatchup(int $gameId, string $sourceFingerprint): void
    {
        $key = $this->predictionMatchupKey($gameId, $sourceFingerprint);
        $lock = Cache::lock($key.':lock', 65);
        if (! $lock->get()) {
            return;
        }
        try {
            if (is_array(Cache::get($key)['matchup'] ?? null)) {
                return;
            }
            $game = NhlGame::query()->findOrFail($gameId);
            $matchup = $this->matchup($game, $this->prepareMatchupExpectations($game));
            $missing = [];
            foreach (['away', 'home'] as $side) {
                foreach (['xgf_gp', 'xga_gp'] as $metric) {
                    foreach (['season' => $matchup[$side]['form'][$metric],
                        'last five' => $matchup[$side]['form']['scoring_trend'][$metric]['value']] as $period => $value) {
                        if (! is_numeric($value) || ! is_finite((float) $value)) {
                            $missing[] = $matchup[$side]['team_abbrev'].' '.$period.' '.$metric;
                        }
                    }
                }
            }
            if ($missing !== []) {
                $this->predictionMatchupFailed($gameId, $sourceFingerprint,
                    'Matchup expected goals are unavailable for '.implode(', ', $missing)
                    .'. Complete the historical shot import and SAT scoring, then retry the prediction.');

                return;
            }
            $matchup['expected_pending'] = false;
            if (! Cache::put($key, ['matchup' => $matchup], 21600)) {
                throw new \RuntimeException('Unable to publish prepared prediction Matchup.');
            }
        } finally {
            Cache::forget($key.':queued');
            $lock->release();
        }
    }

    /** Expose exhausted preparation failures without publishing an incomplete prediction. */
    public function predictionMatchupFailed(int $gameId, string $sourceFingerprint, string $error): void
    {
        $key = $this->predictionMatchupKey($gameId, $sourceFingerprint);
        Cache::forget($key.':queued');
        if (! is_array(Cache::get($key)['matchup'] ?? null)) {
            Cache::put($key, ['error' => $error], 300);
        }
    }

    /** Source-bound preparation is independent of public-page invalidation and its five-minute TTL. */
    private function predictionMatchupKey(int $gameId, string $sourceFingerprint): string
    {
        return 'nhl:prediction-matchup:v3:'.$gameId.':'.$sourceFingerprint;
    }

    /** Coalesce optional expected-stat preparation without calculating it in a public request. */
    private function queueMatchupExpectationPreparation(NhlGame $game): void
    {
        $key = $this->cacheKey($game).':matchup-expectations:queued';
        if (Cache::add($key, true, 90)) {
            try {
                \App\Jobs\RefreshNhlPublicGamePageJob::dispatch((int) $game->nhl_game_id)->afterCommit();
            } catch (\Throwable $error) {
                Cache::forget($key);
                throw $error;
            }
        }
    }

    /** Serialize cold detail builds across queue workers and deferred browser requests.
     * @return array<string,mixed>|null
     */
    public function prepare(int $gameId, bool $refresh = false): ?array
    {
        $lock = Cache::lock('nhl:public-game:prepare:'.$gameId, 65);
        if (! $lock->get()) {
            return null;
        }
        try {
            $game = NhlGame::query()->findOrFail($gameId);
            // Publish normal player/recap detail before optional expected-stat work.
            $result = $this->payload($gameId, $refresh);
            if (($result['game']['mode'] ?? null) === 'preview'
                && in_array(strtoupper((string) $game->game_state), ['', 'FUT', 'PRE', 'PPD', 'CNCL'], true)) {
                $this->prepareMatchupExpectations($game);
                $this->capturePregame($gameId);
            }

            return $result;
        } finally {
            if (isset($game)) {
                Cache::forget($this->cacheKey($game).':matchup-expectations:queued');
            }
            $lock->release();
        }
    }

    /** The public archive can only advance before the scheduled start and before a live state. */
    private function pregameOpen(NhlGame $game): bool
    {
        return in_array(strtoupper((string) $game->game_state), ['', 'FUT', 'PRE', 'PPD', 'CNCL'], true)
            && $game->start_time_utc !== null && $game->start_time_utc->isFuture();
    }

    /** Persist curated public sections in the existing preparation worker; never called by a GET. */
    public function capturePregame(int $gameId): void
    {
        if (! Schema::hasColumn('nhl_games', 'public_pregame_snapshot')) {
            $this->deferPlayerContext($gameId, $this->pregameFailureKey($gameId), 'Public saved-view storage is unavailable. An administrator must check the deployed schema.');
            return;
        }
        $game = NhlGame::query()->findOrFail($gameId);
        if (! $this->pregameOpen($game)) {
            $this->deferPlayerContext($gameId, $this->pregameFailureKey($gameId), 'Pregame capture is closed for this game; historical saved details are preserved.');
            return;
        }
        $observedAt = now('UTC')->toISOString();
        $sourceVersion = Cache::get('nhl:public-game:version:'.$gameId, 'initial');
        $playerContextVersion = Cache::get('nhl:public-game:player-context-version:'.$gameId, 'initial');
        $failureKey = $this->pregameFailureKey($gameId);
        try {
            $prediction = $this->prediction($game);
            $sections = [];
            foreach (['matchup', 'lineups', 'meetings', 'factors'] as $section) {
                $panel = $this->panel($gameId, $section, $prediction['revision_id'] ?? null, captureOnly: true);
                if ($panel === null && $section === 'lineups') {
                    $panel = $this->savedLineupPanel($game);
                }
                if ($panel === null || $panel['mode'] !== 'preview' || isset($panel['data']['pregame_snapshot'])) {
                    $this->deferPlayerContext($gameId, $failureKey, 'Waiting for the saved '.$section.' section before the public view can be captured.');
                    return;
                }
                if ($section === 'factors' && ($panel['data']['player_context'] ?? null) === null
                    && isset($game->public_pregame_snapshot['sections']['factors']['player_context'])) {
                    // An optional display failure cannot erase the previously saved player evidence.
                    return;
                }
                $sections[$section] = app(NhlPublicGamePresentation::class)->game($panel['data']);
                if ($section === 'matchup') {
                    $sections[$section]['matchup_expected_pending'] = false;
                }
                foreach (['away', 'home'] as $side) {
                    if (isset($sections[$section][$side])) {
                        $sections[$section][$side] += ['team_abbrev' => $game->{$side.'_team_abbrev'},
                            'team_name' => $game->{$side.'_team_common_name'}, 'team_logo' => $game->{$side.'_team_logo'}];
                    }
                }
            }
            $snapshot = ['version' => 'public_pregame_v1', 'captured_at' => $observedAt,
                'revision_id' => $prediction['revision_id'] ?? null, 'prediction' => $prediction,
                'start_time_utc' => $game->start_time_utc->toIso8601String(), 'sections' => $sections];
            $sectionBytes = array_map(fn ($section): int => strlen(json_encode($section, JSON_THROW_ON_ERROR)), $sections);
            $encoded = json_encode($snapshot, JSON_THROW_ON_ERROR);
            if (strlen($encoded) > 524288) {
                throw new \DomainException('Public pregame snapshot exceeds its bounded display size.');
            }
            // Claim only this game's row at commit; crossing puck drop cannot replace a saved pregame view.
            $stored = DB::transaction(function () use ($gameId, $game, $encoded, $sourceVersion, $playerContextVersion, $observedAt): bool {
                $current = NhlGame::query()->whereKey($gameId)->lockForUpdate()->first();
                $live = app(NhlLiveGameFeed::class)->snapshot($gameId);
                if ($current === null || ! $this->pregameOpen($current)
                    || Cache::get('nhl:public-game:version:'.$gameId, 'initial') !== $sourceVersion
                    || Cache::get('nhl:public-game:player-context-version:'.$gameId, 'initial') !== $playerContextVersion
                    || ! $current->start_time_utc->equalTo($game->start_time_utc)
                    || ($live !== null && ($live['game']['mode'] ?? 'preview') !== 'preview')) {
                    return false;
                }
                $previous = $current->public_pregame_snapshot;
                if (isset($previous['captured_at']) && \Carbon\CarbonImmutable::parse($previous['captured_at'])->gt(\Carbon\CarbonImmutable::parse($observedAt))) {
                    return false;
                }
                DB::table('nhl_games')->where('nhl_game_id', $gameId)->update(['public_pregame_snapshot' => $encoded]);
                return true;
            });
            if ($stored && isset($sections['factors']['player_context'])) {
                $failure = Cache::get('nhl:public-game:pregame-failure:'.$gameId);
                if (($failure['source_key'] ?? null) === $failureKey) {
                    Cache::forget('nhl:public-game:pregame-failure:'.$gameId);
                }
            }
        } catch (\Throwable $error) {
            $this->recordPregameFailure($gameId, $failureKey, $error, $sectionBytes ?? []);
            throw $error;
        }
    }

    /** Cold presentation can use validated saved lineups without requiring a forecast or projected-roster build. */
    private function savedLineupPanel(NhlGame $game): ?array
    {
        $lineups = collect($this->lineups->build($game->game_date, (int) $game->nhl_game_id, true)['anticipated_lineups']);
        $data = [];
        foreach (['away', 'home'] as $side) {
            $lineup = $lineups->first(fn ($row): bool => (int) ($row['nhl_game_id'] ?? 0) === (int) $game->nhl_game_id
                && (int) ($row['team_id'] ?? 0) === (int) $game->{$side.'_team_id'}
                && ($row['team_abbrev'] ?? null) === $game->{$side.'_team_abbrev'});
            if ($lineup === null) {
                return null;
            }
            $data[$side] = ['lineup' => $lineup, 'display_lineup' => $lineup,
                'is_projected' => ($lineup['evidence_status'] ?? '') === 'projected',
                'predictions' => [], 'injuries' => [], 'injuries_available' => false];
        }
        return ['mode' => 'preview', 'data' => app(NhlPublicGamePresentation::class)->game($data)];
    }

    /** Prefer the page archive; compatibility reads use only independently saved pregame evidence. */
    private function archivedPregamePanel(NhlGame $game, string $section, string $mode, ?int $revisionId): array
    {
        $saved = $game->public_pregame_snapshot;
        $available = ($saved['version'] ?? null) === 'public_pregame_v1'
            && isset($saved['sections'][$section]) && ($revisionId === null || (int) ($saved['revision_id'] ?? 0) === $revisionId);
        if (! $available && ($records = $this->savedPregameRecords($game, $section, $mode, $revisionId)) !== null) {
            return $records;
        }
        $emptyTeam = ['form' => null, 'starting_goalie' => null, 'lineup' => null, 'display_lineup' => null,
            'is_projected' => false, 'predictions' => [], 'injuries' => [], 'injuries_available' => false];
        $empty = match ($section) {
            'factors' => ['preview_analysis' => ['teams' => [], 'insights' => []]],
            'meetings' => ['head_to_head' => []],
            default => ['away' => $emptyTeam, 'home' => $emptyTeam, 'prediction_drivers' => null, 'matchup_expected_pending' => false],
        };
        $data = $available ? $saved['sections'][$section] : $empty;
        if ($section === 'factors') {
            $data['player_context_preparation'] = null;
        }
        $data['pregame_snapshot'] = ['available' => $available, 'frozen' => true,
            'captured_at' => $available ? $saved['captured_at'] : null,
            'revision_id' => $available ? $saved['revision_id'] : null,
            'prediction' => $available ? ($saved['prediction'] ?? null) : null,
            'source' => $available ? 'public_snapshot' : null,
            'message' => $available ? null : 'No matching pregame snapshot was saved before puck drop.'];

        return ['nhl_game_id' => (int) $game->nhl_game_id, 'mode' => $mode, 'section' => $section, 'data' => app(NhlPublicGamePresentation::class)->game($data)];
    }

    /** Read an existing successful pre-start revision without creating history or consulting current context. */
    private function savedPregameRecords(NhlGame $game, string $section, string $mode, ?int $revisionId): ?array
    {
        if ($game->start_time_utc === null) {
            return null;
        }
        $revision = DB::table('nhl_game_prediction_revisions')->where('nhl_game_id', $game->nhl_game_id)
            ->where('is_canonical', true)->where('prediction_available', true)
            ->where('predicted_at', '<', $game->start_time_utc)->where('predicted_at', '<=', now('UTC'))
            ->when($revisionId !== null, fn ($query) => $query->where('id', $revisionId))
            ->orderByDesc('predicted_at')->orderByDesc('id')->first(['id', 'predicted_at',
                'payload->matchup as matchup', 'payload->anticipated_lineups as lineups',
                'payload->teams as teams', 'payload->goalies as goalies',
                'payload->inputs->away_goalie_id as away_goalie_id', 'payload->inputs->home_goalie_id as home_goalie_id',
                'payload->inputs->away_lineup_source as away_lineup_source', 'payload->inputs->home_lineup_source as home_lineup_source']);
        if ($revision === null) {
            return null;
        }
        $data = [];
        $available = false;
        if ($section === 'factors') {
            $analysis = $this->savedPlayerAnalysis((int) $revision->id);
            $data['preview_analysis'] = $this->withPlayerTrends($game, $analysis, beforeStartOnly: true);
            $data['player_context_preparation'] = null;
            $available = ! empty($analysis['teams']);
        } elseif ($section === 'matchup') {
            $matchup = json_decode($revision->matchup ?? '{}', true) ?? [];
            $goalies = json_decode($revision->goalies ?? '{}', true) ?? [];
            foreach (['away', 'home'] as $side) {
                $goalie = $matchup[$side]['starting_goalie'] ?? $goalies[$side] ?? null;
                $data[$side] = ['form' => $matchup[$side]['form'] ?? null, 'starting_goalie' => is_array($goalie)
                    ? Arr::only($goalie, ['name', 'nhl_player_id', 'status', 'selection_source', 'avatar_url']) : null];
                $available = $available || is_array($data[$side]['form']);
            }
            $data['matchup_expected_pending'] = false;
            $data['prediction_drivers'] = $this->predictionDrivers($game, (int) $revision->id, historical: true);
            $available = $available || $data['prediction_drivers'] !== null;
        } elseif ($section === 'lineups') {
            $payload = NhlGamePredictionPayload::synchronizePredictionLineups([
                'game' => ['nhl_game_id' => (int) $game->nhl_game_id],
                'inputs' => ['away_goalie_id' => $revision->away_goalie_id, 'home_goalie_id' => $revision->home_goalie_id,
                    'away_lineup_source' => $revision->away_lineup_source ?? 'projected_roster',
                    'home_lineup_source' => $revision->home_lineup_source ?? 'projected_roster'],
                'anticipated_lineups' => json_decode($revision->lineups ?? '{}', true) ?? [],
                'teams' => json_decode($revision->teams ?? '{}', true) ?? [],
                'goalies' => json_decode($revision->goalies ?? '{}', true) ?? [],
            ]);
            foreach (['away', 'home'] as $side) {
                $team = $payload['teams'][$side] ?? [];
                if (($team['team_abbrev'] ?? null) !== $game->{$side.'_team_abbrev'}) {
                    $data[$side] = ['lineup' => null, 'display_lineup' => null, 'predictions' => [], 'injuries' => [], 'injuries_available' => false];
                    continue;
                }
                $lineup = $payload['anticipated_lineups'][$side] ?? null;
                $data[$side] = ['lineup' => $lineup, 'display_lineup' => $lineup,
                    'is_projected' => ($lineup['prediction_source'] ?? '') !== 'anticipated_lineup', 'injuries' => [], 'injuries_available' => false,
                    'predictions' => array_map(fn ($player): array => [...$player,
                        'game_projected_toi_seconds' => $player['toi_seconds'] ?? null], $team['roster'] ?? [])];
                $available = $available || $lineup !== null || $data[$side]['predictions'] !== [];
            }
        } elseif ($section === 'meetings') {
            $matchup = json_decode($revision->matchup ?? '{}', true) ?? [];
            $data['head_to_head'] = is_array($matchup['head_to_head'] ?? null) ? $matchup['head_to_head'] : [];
            $available = array_key_exists('head_to_head', $matchup) && is_array($matchup['head_to_head']);
        }
        $data['pregame_snapshot'] = ['available' => $available, 'frozen' => true, 'source' => 'saved_pregame_records',
            'captured_at' => \Carbon\CarbonImmutable::parse($revision->predicted_at, 'UTC')->toIso8601String(),
            'revision_id' => (int) $revision->id, 'prediction' => $this->prediction($game, (int) $revision->id, historical: true),
            'message' => $available ? null : 'The prediction was saved; these section details were not saved with it.'];

        return ['nhl_game_id' => (int) $game->nhl_game_id, 'mode' => $mode, 'section' => $section, 'data' => app(NhlPublicGamePresentation::class)->game($data)];
    }

    /** Attach only saved, source-confirmed, same-game/player/team trend evidence to displayed contributors. */
    private function withPlayerTrends(NhlGame $game, array $analysis, bool $beforeStartOnly = false): array
    {
        $ids = collect($analysis['teams'] ?? [])->flatMap(fn ($team) => array_column($team['contributors'] ?? [], 'id'))->unique()->take(100)->all();
        $rows = collect();
        try {
            if ($ids !== [] && app(NhlPlayerPregameTrends::class)->available()) {
                $latest = DB::table(NhlPlayerPregameTrends::TABLE)->where('nhl_game_id', $game->nhl_game_id)
                    ->where('version', NhlPlayerPregameTrends::VERSION)->whereIn('nhl_player_id', $ids)
                    ->whereIn('status', ['complete', 'partial'])->where('source_cutoff_at', '<=', now('UTC'))
                    ->where('source_cutoff_at', '<', $game->start_time_utc)
                    ->when($beforeStartOnly, fn ($query) => $query->whereNotNull('completed_at')->where('completed_at', '<', $game->start_time_utc)
                        ->whereNotNull('updated_at')->where('updated_at', '<', $game->start_time_utc))
                    ->select(['id', 'nhl_player_id', 'team_id', 'source_cutoff_at', 'payload'])
                    ->selectRaw('ROW_NUMBER() OVER (PARTITION BY nhl_player_id, team_id ORDER BY source_cutoff_at DESC, admitted_at DESC, id DESC) as preference');
                $rows = DB::query()->fromSub($latest, 'latest')->where('preference', 1)->limit(100)->get()->groupBy('nhl_player_id');
            }
        } catch (\Throwable $error) {
            report($error);
        }
        foreach (['away', 'home'] as $side) {
            foreach ($analysis['teams'][$side]['contributors'] ?? [] as $index => $player) {
                $row = $rows->get($player['id'], collect())->firstWhere('team_id', $game->{$side.'_team_id'});
                $saved = $row === null ? [] : json_decode($row->payload ?? '{}', true);
                $saved = is_array($saved) ? $saved : [];
                $public = ['available' => false, 'cutoff_at' => $row === null ? null : \Carbon\CarbonImmutable::parse($row->source_cutoff_at, 'UTC')->toIso8601String(), 'comparisons' => [], 'findings' => [], 'deployment' => []];
                foreach (['usage', 'shots', 'deployment'] as $family) {
                    if (($saved['proof'][$family] ?? false) !== true) {
                        continue;
                    }
                    $public['available'] = true;
                    $public['baseline'] = Arr::only($saved['baseline'] ?? [], ['quarter', 'historical_weight', 'season_weight', 'season_through_gp', 'historical_season_ids']);
                    $public['findings'][$family] = $saved['findings'][$family] ?? [];
                    if ($family === 'deployment') {
                        $public['deployment'] = $saved['deployment'] ?? [];
                    } else {
                        foreach ($saved['comparisons'] ?? [] as $comparison) {
                            if (($family === 'shots') === str_ends_with($comparison['metric'], '_per_60')) {
                                $public['comparisons'][] = Arr::only($comparison, ['window', 'metric', 'unit', 'recent', 'baseline', 'signed_change',
                                    'percentage_change', 'percentage_point_change', 'sample', 'historical_sample', 'season_sample', 'unavailable_reason']);
                            }
                        }
                    }
                }
                $analysis['teams'][$side]['contributors'][$index]['opportunity_trends'] = $public;
            }
        }

        return $analysis;
    }

    /** Optional presentation cannot prevent the existing forecast or archive from being served. */
    private function preparePlayerContext(NhlGame $game): ?array
    {
        $failureKey = $this->pregameFailureKey((int) $game->nhl_game_id);
        try {
            return app(NhlPublicGamePlayerContext::class)->prepare($game);
        } catch (\Throwable $error) {
            $this->recordPregameFailure((int) $game->nhl_game_id, $failureKey, $error);
            report($error);
            return null;
        }
    }

    /** A source-bound error cannot label a newer roster/context revision as failed. */
    private function pregameFailureKey(int $gameId): string
    {
        return 'nhl:public-game:pregame-error:v1:'.$gameId.':'.sha1(json_encode([
            Cache::get('nhl:public-game:version:'.$gameId, 'initial'),
            Cache::get('nhl:public-game:player-context-version:'.$gameId, 'initial'),
        ], JSON_THROW_ON_ERROR));
    }

    /** Return only safe presentation error metadata; never private exception text or source payloads. */
    public function pregamePreparation(int $gameId): ?array
    {
        $failure = Cache::get('nhl:public-game:pregame-failure:'.$gameId);
        $work = Cache::get('nhl:public-game:pregame-work:'.$gameId);
        if (is_array($work) && ($work['source_key'] ?? null) === $this->pregameFailureKey($gameId)) {
            if (($failure['source_key'] ?? null) === $work['source_key']
                && \Carbon\CarbonImmutable::parse($failure['failed_at'])->gt(\Carbon\CarbonImmutable::parse($work['updated_at']))) {
                return Arr::only($failure, ['status', 'code', 'message', 'failed_at']);
            }
            $snapshot = NhlGame::query()->find($gameId)?->public_pregame_snapshot;
            if (in_array($work['status'], ['queued', 'running'], true) && isset($snapshot['sections']['factors']['player_context'], $snapshot['captured_at'])
                && ($snapshot['sections']['factors']['player_context']['version'] ?? null) === NhlPublicGamePlayerContext::VERSION
                && \Carbon\CarbonImmutable::parse($snapshot['captured_at'])->gt(\Carbon\CarbonImmutable::parse($work['requested_at']))) {
                return ['status' => 'saved', 'message' => 'The saved public view has been updated.'];
            }
            if (in_array($work['status'], ['queued', 'running'], true)
                && \Carbon\CarbonImmutable::parse($work['updated_at'])->lt(now('UTC')->subSeconds(120))) {
                return ['status' => 'deferred', 'message' => 'No recent preparation activity was recorded. Refresh the saved view to check again.'];
            }
            return Arr::only($work, ['status', 'message', 'requested_at', 'updated_at', 'code', 'failed_at']);
        }
        return is_array($failure) && ($failure['source_key'] ?? null) === $this->pregameFailureKey($gameId) ? Arr::only($failure, ['status', 'code', 'message', 'failed_at']) : null;
    }

    /** Keep per-section byte diagnostics server-side without losing the original worker exception. */
    private function recordPregameFailure(int $gameId, string $key, \Throwable $error, array $sectionBytes = []): void
    {
        try {
            $oversize = $error instanceof \DomainException && str_starts_with($error->getMessage(), 'Public pregame snapshot exceeds');
            if ($this->pregameFailureKey($gameId) !== $key) {
                return;
            }
            Cache::forever('nhl:public-game:pregame-failure:'.$gameId, ['source_key' => $key, 'status' => 'failed', 'code' => $oversize ? 'snapshot_too_large' : 'preparation_failed',
                'message' => $oversize ? 'Saved game details exceeded the display size limit.' : 'Saved game details could not be prepared.',
                'failed_at' => now('UTC')->toIso8601String(), 'section_bytes' => $sectionBytes]);
        } catch (\Throwable $cacheError) {
            report($cacheError);
        }
    }

    /** Coalesce presentation refreshes; never calculate Pregame inputs or prediction expectations. */
    public function requestPlayerContext(int $gameId, bool $invalidate = false): void
    {
        try {
            $game = NhlGame::query()->find($gameId);
            if ($game !== null && $this->pregameOpen($game)) {
                Cache::lock('nhl:public-game:pregame-admission:'.$gameId, 5)->block(2, function () use ($gameId, $invalidate): void {
                    if ($invalidate) {
                        Cache::forever('nhl:public-game:player-context-version:'.$gameId, (string) Str::uuid());
                    }
                    $state = $this->pregamePreparation($gameId);
                    if (in_array($state['status'] ?? null, ['queued', 'running'], true)) {
                        return;
                    }
                    $id = (string) Str::uuid();
                    $work = [
                        'source_key' => $this->pregameFailureKey($gameId), 'request_id' => $id,
                        'status' => 'queued', 'message' => 'Saved-view preparation is queued.',
                        'requested_at' => now('UTC')->toIso8601String(), 'updated_at' => now('UTC')->toIso8601String(),
                    ];
                    Cache::forever('nhl:public-game:pregame-work:'.$gameId, $work);
                    try {
                        \App\Jobs\RefreshNhlPublicGamePageJob::dispatch($gameId, pregameOnly: true, preparationId: $id)->afterCommit();
                    } catch (\Throwable $error) {
                        Cache::forever('nhl:public-game:pregame-work:'.$gameId, [...$work, 'status' => 'failed',
                            'message' => 'Saved-view preparation could not be queued.', 'updated_at' => now('UTC')->toIso8601String()]);
                        throw $error;
                    }
                });
            }
        } catch (\Throwable $error) {
            report($error);
        }
    }

    /** A recorded queue claim is the only authority for an executing presentation request. */
    public function startPlayerContextPreparation(int $gameId, string $requestId): bool
    {
        return $this->updatePlayerContextRequest($gameId, $requestId, function (array $state): array {
            $state['status'] = 'running';
            unset($state['code'], $state['failed_at']);
            $state['message'] = 'Preparing the saved public view.';
            $state['updated_at'] = now('UTC')->toIso8601String();
            return $state;
        });
    }

    /** Serialize request admission and status writes; obsolete deliveries cannot replace newer requests. */
    private function updatePlayerContextRequest(int $gameId, string $requestId, \Closure $update): bool
    {
        return (bool) Cache::lock('nhl:public-game:pregame-admission:'.$gameId, 5)->block(2, function () use ($gameId, $requestId, $update): bool {
            $state = Cache::get('nhl:public-game:pregame-work:'.$gameId);
            if (($state['request_id'] ?? null) !== $requestId || ($state['source_key'] ?? null) !== $this->pregameFailureKey($gameId)) {
                return false;
            }
            Cache::forever('nhl:public-game:pregame-work:'.$gameId, $update($state));
            return true;
        });
    }

    /** An unavailable section is a deferral, not an invented worker failure or successful assessment. */
    private function deferPlayerContext(int $gameId, string $sourceKey, string $message): void
    {
        $state = Cache::get('nhl:public-game:pregame-work:'.$gameId);
        if (($state['source_key'] ?? null) === $sourceKey && isset($state['request_id'])) {
            $this->updatePlayerContextRequest($gameId, $state['request_id'], function (array $current) use ($message): array {
                $current['message'] = $message;
                return $current;
            });
        }
    }

    /** Preserve request/source fences and distinguish a stored view from a deferred or failed attempt. */
    public function finishPlayerContextPreparation(int $gameId, string $requestId, ?\Throwable $error = null): void
    {
        $this->updatePlayerContextRequest($gameId, $requestId, function (array $state) use ($gameId, $error): array {
            $snapshot = NhlGame::query()->find($gameId)?->public_pregame_snapshot;
            $saved = isset($snapshot['sections']['factors']['player_context'], $snapshot['captured_at'])
                && ($snapshot['sections']['factors']['player_context']['version'] ?? null) === NhlPublicGamePlayerContext::VERSION
                && \Carbon\CarbonImmutable::parse($snapshot['captured_at'])->gt(\Carbon\CarbonImmutable::parse($state['requested_at']));
            $failure = Cache::get('nhl:public-game:pregame-failure:'.$gameId);
            $failed = $error !== null || (($failure['source_key'] ?? null) === $state['source_key']
                && \Carbon\CarbonImmutable::parse($failure['failed_at'])->gte(\Carbon\CarbonImmutable::parse($state['requested_at'])));
            $state['status'] = $failed ? 'failed' : ($saved ? 'saved' : 'deferred');
            $state['message'] = $failed ? 'Saved game details could not be prepared.'
                : ($saved ? 'The saved public view has been updated.' : ($state['message'] === 'Preparing the saved public view.'
                    ? 'The public view was not saved. The game or its source records changed during preparation.' : $state['message']));
            if ($failed && ($failure['source_key'] ?? null) === $state['source_key']) {
                $state = [...$state, ...Arr::only($failure, ['code', 'message', 'failed_at'])];
            }
            $state['updated_at'] = now('UTC')->toIso8601String();
            return $state;
        });
    }

    /** Read a prepared game, refreshing only recent unfinished provider evidence.
     * @return array<string,mixed>
     */
    public function payload(int $gameId, bool $refresh = false): array
    {
        $game = NhlGame::query()->findOrFail($gameId);
        $state = strtoupper((string) $game->game_state);
        $final = in_array($state, ['FINAL', 'OFF'], true);
        $recent = in_array($game->game_date->toDateString(), [now('UTC')->toDateString(), now('UTC')->subDay()->toDateString()], true);
        if (! $final && $recent) {
            $provider = $this->live->publicDetail($game);
            if ($provider !== null) {
                $result = $this->livePayload($gameId, $provider);
                if ($result['game']['mode'] === 'recap') {
                    Cache::put($this->cacheKey($game), $result, 300);
                }

                return $result;
            }
            if (! in_array($state, ['', 'FUT', 'PRE', 'PPD', 'CNCL'], true)) {
                return ['game' => ['nhl_game_id' => $gameId, 'mode' => 'live', 'live_data_unavailable' => true,
                    'away' => [], 'home' => [], 'events' => [], 'comparison' => [], 'head_to_head' => []]];
            }
        }

        $key = $this->cacheKey($game);
        if ($refresh) {
            Cache::forget($key);
        }

        $saved = Cache::remember($key, $final ? 21600 : 300, function () use ($game): array {
            $built = $this->build($game);
            $built['game'] = app(NhlPublicGamePresentation::class)->game($built['game']);
            return $built;
        });
        $saved['game'] = app(NhlPublicGamePresentation::class)->game($saved['game']);
        return $saved;
    }

    /** Invalidate one prepared public snapshot after its source writes commit. */
    public function forget(int $gameId): void
    {
        Cache::forever('nhl:public-game:version:'.$gameId, (string) Str::uuid());
    }

    /** Invalidate and prepare one game only after the surrounding writes commit. */
    public function refreshAfterCommit(int $gameId): void
    {
        DB::afterCommit(function () use ($gameId): void {
            $this->forget($gameId);
            \App\Jobs\RefreshNhlPublicGamePageJob::dispatch($gameId)->afterCommit();
        });
    }

    /** Fence in-flight builders when schedule or public source facts change. */
    private function cacheKey(NhlGame $game): string
    {
        $version = Cache::get('nhl:public-game:version:'.$game->nhl_game_id, 'initial');

        $availability = app(NhlLineupAvailability::class)->evidence($game);

        return 'nhl:public-game:v5:'.$game->nhl_game_id.':'.sha1($game->game_state.':'.(string) $game->updated_at.':'.$version.':'.json_encode($availability, JSON_THROW_ON_ERROR));
    }

    /** Read the actual ending, not schedule flags describing which rules are enabled. */
    private function finalPeriodType(NhlGame $game): string
    {
        foreach ([data_get($game->game_outcome, 'lastPeriodType'), data_get($game->game_outcome, 'periodType'), $game->period_type] as $value) {
            $period = strtoupper(trim((string) $value));
            if (in_array($period, ['REG', 'OT', 'SO'], true)) {
                return $period;
            }
        }

        return 'REG';
    }

    /** Keep first-paint and prepared final labels consistent with the recorded ending. */
    private function finalStatus(NhlGame $game): string
    {
        return match ($this->finalPeriodType($game)) {
            'OT' => 'Final / OT',
            'SO' => 'Final / SO',
            default => 'Final',
        };
    }

    /** Build only the requested game's public facts; never run a prediction engine.
     * @return array<string,mixed>
     */
    private function build(NhlGame $game): array
    {
        $final = in_array(strtoupper((string) $game->game_state), ['FINAL', 'OFF'], true);
        $teams = [];
        $preview = $final ? [] : $this->lineups->gamePage((int) $game->nhl_game_id)['game'];
        $boxes = $final ? DB::table('nhl_boxscores')->where('nhl_game_id', $game->nhl_game_id)
            ->orderByDesc('points')->orderByDesc('sog')->orderBy('nhl_player_id')->get() : collect();
        if ($final && $boxes->isEmpty()) {
            $snapshot = app(NhlLiveGameFeed::class)->snapshot((int) $game->nhl_game_id);
            if (($snapshot['game']['mode'] ?? null) === 'recap') {
                return ['game' => $snapshot['game']];
            }
        }
        $summary = $final ? DB::table('nhl_game_summaries')->where('nhl_game_id', $game->nhl_game_id)->get() : collect();
        $prediction = $this->prediction($game);
        foreach (['away', 'home'] as $side) {
            $teamId = (int) $game->{$side.'_team_id'};
            $team = (string) $game->{$side.'_team_abbrev'};
            $rows = $boxes->where('nhl_team_id', $teamId)->values();
            $skaters = $rows->reject(fn ($row): bool => $row->position === 'G');
            $teams[$side] = [
                ...($preview[$side] ?? []),
                'team_id' => $teamId, 'team_abbrev' => $team, 'team_name' => $game->{$side.'_team_common_name'},
                'team_logo' => $game->{$side.'_team_logo'}, 'score' => $final ? $game->{$side.'_team_score'} : null,
                'sog' => $final ? ($game->{$side.'_team_sog'} ?? ($skaters->isEmpty() ? null : (int) $skaters->sum('sog'))) : null,
                'lineup' => $preview[$side]['lineup'] ?? null,
                'starting_goalie' => $final ? null : app(NhlStartingGoalieSelector::class)->select((int) $game->nhl_game_id, $team, (string) $game->season_id),
                'form' => $this->form($game, $teamId),
                'pp_goals' => $final ? $game->{$side.'_pp_goals'} : null,
                'pp_opportunities' => $final ? $game->{$side.'_pp_opportunities'} : null,
                'sat' => $summary->where('nhl_team_id', $teamId)->isEmpty() ? null : (int) $summary->where('nhl_team_id', $teamId)->sum('sat'),
                'hits' => $skaters->isEmpty() ? null : (int) $skaters->sum('hits'),
                'blocks' => $skaters->isEmpty() ? null : (int) $skaters->sum('blocks'),
                'pim' => $rows->isEmpty() ? null : (int) $rows->sum('penalty_minutes'),
                'boxscore' => $rows->map(fn ($row): array => [
                    'id' => $row->nhl_player_id, 'name' => $row->player_name, 'position' => $row->position,
                    'goals' => $row->goals, 'assists' => $row->assists, 'points' => $row->points,
                    'sog' => $row->sog, 'toi' => $row->toi, 'saves' => $row->saves, 'goals_against' => $row->goals_against,
                ])->all(),
            ];
        }
        $timeline = $final ? $this->storedTimeline((int) $game->nhl_game_id, $teams) : [];
        $events = $timeline['events'] ?? [];

        return ['game' => [
            'nhl_game_id' => (int) $game->nhl_game_id, 'game_date' => $game->game_date->toDateString(),
            'start_time_utc' => $game->start_time_utc?->toIso8601String(), 'venue' => $game->venue,
            'game_state' => $game->game_state, 'mode' => $final ? 'recap' : 'preview',
            'status' => match (strtoupper((string) $game->game_state)) {
                'OFF', 'FINAL' => $this->finalStatus($game),
                'PPD' => 'Postponed', 'CNCL' => 'Cancelled', default => 'Preview',
            },
            ...$teams, ...$timeline, 'prediction' => $prediction, 'events' => $events,
            'comparison' => $final ? $this->comparison($teams) : [],
            'head_to_head' => $this->meetings($game),
            'recap' => $final ? $this->recap($teams) : null,
        ]];
    }

    /** Read only public prediction outputs from the latest successful canonical revision.
     * @return array<string,mixed>|null
     */
    private function prediction(NhlGame $game, ?int $revisionId = null, bool $historical = false): ?array
    {
        $row = DB::table('nhl_game_prediction_revisions')->where('nhl_game_id', $game->nhl_game_id)
            ->where('is_canonical', true)->where('prediction_available', true)
            ->when($revisionId !== null, fn ($query) => $query->where('id', $revisionId))
            ->when($historical, fn ($query) => $query->where('predicted_at', '<', $game->start_time_utc)->where('predicted_at', '<=', now('UTC')))
            ->orderByDesc('id')
            ->first(['id', 'payload->market_probabilities as markets', 'payload->prediction->predicted_score as score',
                'payload->prediction->predicted_total_goals as total_goals', 'predicted_at']);
        if ($row === null || (! $historical && app(NhlLineupAvailability::class)->revisionErrors($game, (int) $row->id) !== [])) {
            return null;
        }
        $markets = is_string($row->markets) ? json_decode($row->markets, true, 512, JSON_THROW_ON_ERROR) : $row->markets;
        $score = is_string($row->score) ? json_decode($row->score, true, 512, JSON_THROW_ON_ERROR) : $row->score;
        $probabilities = [];
        foreach ($markets ?? [] as $market) {
            if (($market['market_key'] ?? null) !== 'moneyline' || ($market['period_key'] ?? null) !== 'full_game'
                || ! in_array($market['selection_key'] ?? null, ['away', 'home'], true)
                || ($market['team_abbrev'] ?? null) !== $game->{$market['selection_key'].'_team_abbrev'}) {
                continue;
            }
            $value = $market['probability'] ?? null;
            if (is_numeric($value) && is_finite((float) $value) && $value >= 0 && $value <= 1) {
                $probabilities[$market['selection_key']] = (float) $value;
            }
        }

        return ['revision_id' => (int) $row->id, 'probabilities' => $probabilities, 'score' => $score,
            'total_goals' => is_numeric($row->total_goals) ? (float) $row->total_goals : null,
            'predicted_at' => $row->predicted_at];
    }

    /** Curate actual saved scoring inputs/effects for Matchup without recalculating forecasts.
     * @return array<string,mixed>|null
     */
    private function predictionDrivers(NhlGame $game, ?int $revisionId, bool $historical = false): ?array
    {
        $fields = ['id', 'predicted_at', 'payload->inputs->algorithm_definition as definition',
            'payload->inputs->algorithm_version as algorithm_version',
            'payload->prediction->confidence_inputs->schedule_enabled as schedule_enabled',
            'payload->prediction->home_win_probability as home_probability',
            'evidence->custom_prediction->input->league_pk_probability as league_pk'];
        foreach (['away', 'home'] as $side) {
            $fields[] = 'payload->teams->'.$side.'->team_abbrev as '.$side.'_abbrev';
            $fields[] = 'payload->teams->'.$side.'->summary as '.$side.'_summary';
            foreach (['games', 'wins', 'win_pct'] as $metric) {
                $fields[] = 'evidence->custom_prediction->input->teams->'.$side.'->team_metrics->last_5->'.$metric.' as '.$side.'_l5_'.$metric;
            }
            foreach (['pp_offense_l20', 'pp_allowed_l5', 'pk_probability'] as $metric) {
                $fields[] = 'evidence->custom_prediction->input->teams->'.$side.'->'.$metric.' as '.$side.'_'.$metric;
            }
            foreach (['back_to_back', 'games_including_target_last_7_days'] as $metric) {
                $fields[] = 'evidence->custom_prediction->input->teams->'.$side.'->schedule->'.$metric.' as '.$side.'_'.$metric;
            }
        }
        $row = DB::table('nhl_game_prediction_revisions')->where('nhl_game_id', $game->nhl_game_id)
            ->where('is_canonical', true)->where('prediction_available', true)
            ->when($revisionId !== null, fn ($query) => $query->where('id', $revisionId))
            ->orderByDesc('id')->first($fields);
        if ($row === null || (! $historical && app(NhlLineupAvailability::class)->revisionErrors($game, (int) $row->id) !== [])
            || ! str_starts_with((string) $row->algorithm_version, 'custom_ev_pp_')
            || $row->away_abbrev !== $game->away_team_abbrev || $row->home_abbrev !== $game->home_team_abbrev) {
            return null;
        }
        $definition = json_decode($row->definition ?? '{}', true, 512, JSON_THROW_ON_ERROR) ?? [];
        $weight = $this->publicNumber($definition['team_l5_win_pct_weight'] ?? null);
        $home = $this->publicNumber($row->home_l5_win_pct);
        $away = $this->publicNumber($row->away_l5_win_pct);
        $formKnown = $weight !== null && $weight >= 0 && $weight <= 1 && $home !== null && $away !== null
            && $home >= 0 && $home <= 100 && $away >= 0 && $away <= 100
            && ($this->publicNumber($row->home_l5_games) ?? 0) > 0 && ($this->publicNumber($row->away_l5_games) ?? 0) > 0
            && floor((float) $row->home_l5_games) === (float) $row->home_l5_games
            && floor((float) $row->away_l5_games) === (float) $row->away_l5_games;
        $result = ['revision_id' => (int) $row->id, 'predicted_at' => $row->predicted_at, 'teams' => []];
        foreach (['away' => 'home', 'home' => 'away'] as $side => $opponent) {
            $summary = json_decode($row->{$side.'_summary'} ?? '{}', true, 512, JSON_THROW_ON_ERROR) ?? [];
            $change = $formKnown ? $weight * ($side === 'home' ? $home - $away : $away - $home) : null;
            $ev = $this->publicNumber($summary['ev_xgf_per_game'] ?? null);
            $pk = $this->publicNumber($row->{$opponent.'_pk_probability'});
            $leaguePk = $this->publicNumber($row->league_pk);
            $qualifies = in_array($row->schedule_enabled, [true, 1, 'true', '1'], true)
                && in_array($row->{$side.'_back_to_back'}, [true, 1, 'true', '1'], true)
                && $this->publicNumber($row->{$side.'_games_including_target_last_7_days'}) === 4.0;
            $result['teams'][$side] = ['abbrev' => $row->{$side.'_abbrev'},
                'l5_wins' => $this->publicNumber($row->{$side.'_l5_wins'}),
                'l5_games' => $this->publicNumber($row->{$side.'_l5_games'}),
                'ev_form_change_pct' => $change,
                'ev_goals_before_form' => $change !== null && 1 + $change / 100 > 0 && $ev !== null ? $ev / (1 + $change / 100) : null,
                'ev_goals' => $ev, 'pp_goals' => $this->publicNumber($summary['pp_xgf_per_game'] ?? null),
                'total_goals' => $this->publicNumber($summary['adjusted_xgf_per_game'] ?? null),
                'sog' => $this->publicNumber($summary['adjusted_xsog_per_game'] ?? null),
                'pp_offense_l20' => $this->publicNumber($row->{$side.'_pp_offense_l20'}),
                'pp_allowed_l5' => $this->publicNumber($row->{$side.'_pp_allowed_l5'}),
                'pp_source' => $pk !== null && $leaguePk !== null
                    ? ($pk > $leaguePk ? $row->{$opponent.'_abbrev'}.' goals allowed · Last 5' : 'Lineup goals · Last 20') : null,
                'schedule_applied' => $qualifies,
                'forward_sat_change_pct' => $qualifies && is_numeric($definition['schedule']['forward_sat_multiplier'] ?? null)
                    ? 100 * ($definition['schedule']['forward_sat_multiplier'] - 1) : null,
                'defense_sat_change_pct' => $qualifies && is_numeric($definition['schedule']['defense_sat_multiplier'] ?? null)
                    ? 100 * ($definition['schedule']['defense_sat_multiplier'] - 1) : null,
            ];
        }
        $homeProbability = $this->publicNumber($row->home_probability);
        $result['home_probability_schedule_change_points'] = $result['teams']['away']['schedule_applied']
            && $homeProbability !== null && $homeProbability > 0 && $homeProbability < 1
            ? $this->publicNumber($definition['schedule']['away_fourth_b2b_home_probability_delta'] ?? null) : null;
        if ($result['home_probability_schedule_change_points'] !== null) {
            $result['home_probability_schedule_change_points'] *= 100;
        }

        return $result;
    }

    /** Project a small public explanation from saved forecasts/context, never from raw results.
     * @return array<string,mixed>
     */
    private function previewAnalysis(NhlGame $game, ?int $predictionRevisionId = null): array
    {
        $empty = ['revision_id' => null, 'predicted_at' => null, 'context_at' => null, 'teams' => [], 'insights' => []];
        if (! in_array(strtoupper((string) $game->game_state), ['', 'FUT', 'PRE', 'PPD', 'CNCL'], true)) {
            return $empty;
        }
        $revision = DB::table('nhl_game_prediction_revisions')->where('nhl_game_id', $game->nhl_game_id)
            ->where('is_canonical', true)->where('prediction_available', true)
            ->when($predictionRevisionId !== null, fn ($query) => $query->where('id', $predictionRevisionId))->orderByDesc('id')
            ->first(['id']);
        if ($revision === null || app(NhlLineupAvailability::class)->revisionErrors($game, (int) $revision->id) !== []) {
            return $empty;
        }

        return $this->savedPlayerAnalysis((int) $revision->id);
    }

    /** Read only this revision's explanation; legacy rows use archived inputs without joining current context.
     * @return array<string,mixed>
     */
    public function savedPlayerAnalysis(int $revisionId): array
    {
        $revision = DB::table('nhl_game_prediction_revisions')->where('id', $revisionId)->first([
            'id', 'nhl_game_id', 'predicted_at', 'evidence->player_pregame_analysis as analysis',
            'payload->inputs as metadata', 'evidence->custom_prediction->input->source_cutoff_at as cutoff',
        ]);
        $analysis = json_decode($revision->analysis ?? 'null', true, 512, JSON_THROW_ON_ERROR);
        if (is_array($analysis)) {
            $analysis['revision_id'] = $revisionId;
            $analysis['predicted_at'] = \Carbon\CarbonImmutable::parse($revision->predicted_at)->toIso8601String();

            return $analysis;
        }
        if ($revision === null) {
            return [];
        }
        $saved = $this->previewProjection($revisionId);
        $payload = ['teams' => json_decode($saved->teams ?? '{}', true, 512, JSON_THROW_ON_ERROR) ?? [],
            'inputs' => json_decode($revision->metadata ?? '{}', true, 512, JSON_THROW_ON_ERROR) ?? []];
        $sourceCutoff = $revision->cutoff ?? null;
        if (is_string($sourceCutoff)) {
            $decoded = json_decode($sourceCutoff, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $sourceCutoff = $decoded;
            }
        }
        $input = ['teams' => json_decode($saved->inputs ?? '{}', true, 512, JSON_THROW_ON_ERROR) ?? [],
            'source_cutoff_at' => is_string($sourceCutoff) && trim($sourceCutoff) !== '' ? $sourceCutoff : null];

        return $this->capturePlayerAnalysis((int) $revision->nhl_game_id, $payload, ['input' => $input],
            (string) $revision->predicted_at, $revisionId, false);
    }

    /** Freeze the page's curated facts when publishing; comparisons never query future results.
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $evidence Custom prediction evidence, not the whole revision evidence.
     * @return array<string,mixed>
     */
    public function capturePlayerAnalysis(
        int $gameId,
        array $payload,
        array $evidence,
        string $predictedAt,
        ?int $revisionId = null,
        bool $captureContext = true,
    ): array {
        $empty = ['revision_id' => $revisionId, 'predicted_at' => $predictedAt, 'context_at' => null, 'teams' => [], 'insights' => []];
        $game = NhlGame::query()->find($gameId);
        if ($game === null) {
            return $empty;
        }
        $teams = $payload['teams'] ?? [];
        $inputs = $evidence['input']['teams'] ?? [];
        $training = $payload['inputs']['training_season_ids'] ?? [];
        $modelId = $payload['inputs']['sat_model_run_id'] ?? null;
        $publishedAt = \Carbon\CarbonImmutable::parse($predictedAt);
        $cutoff = $publishedAt;
        if ($captureContext && $game->start_time_utc !== null) {
            $cutoff = $cutoff->min($game->start_time_utc);
        }
        if (is_string($evidence['input']['source_cutoff_at'] ?? null)) {
            $cutoff = $cutoff->min(\Carbon\CarbonImmutable::parse($evidence['input']['source_cutoff_at']));
        }
        $contexts = fn (string $entity) => DB::table('nhl_'.$entity.'_game_pregame_contexts as context')
            ->where('context.model_run_id', $modelId)->where('context.nhl_game_id', $gameId)
            ->where('context.context_version', NhlPregameContextBuilder::VERSION)
            ->where('context.source_cutoff_at', '<=', $cutoff)->where('context.updated_at', '<=', $publishedAt)
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('nhl_pregame_context_run_games as work')
                ->whereColumn('work.run_id', 'context.run_id')->where('work.nhl_game_id', $gameId)
                ->where('work.state', 'complete')->where('work.comparisons_completed_at', '<=', $publishedAt));
        // Old revisions cannot prove that today's upserted contexts supplied their original explanation.
        $modelId = $captureContext ? $modelId : null;
        $baselineLabel = count($training) > 0 ? 'Last '.count($training).' Season'.(count($training) === 1 ? '' : 's') : 'Historical seasons';
        $ids = collect($teams)->flatMap(fn (array $team): array => array_column($team['roster'] ?? [], 'nhl_player_id'))->filter()->unique()->values();
        $teamContexts = $modelId === null ? collect() : $contexts('team')
            ->get(['context.id', 'context.nhl_team_id', 'context.opponent_team_id', 'context.source_cutoff_at', 'context.metrics', 'context.opponent_metrics'])->keyBy('nhl_team_id');
        $playerContexts = $modelId === null ? collect() : $contexts('player')->whereIn('context.nhl_player_id', $ids)
            ->get(['context.nhl_player_id', 'context.nhl_team_id', 'context.team_context_id', 'context.opponent_team_id',
                'context.source_cutoff_at', 'context.id', 'context.metrics->all as all_metrics', 'context.metrics->strength->EV as ev_metrics',
                'context.metrics->strength->PP as pp_metrics'])->keyBy('nhl_player_id');
        $result = [...$empty, 'revision_id' => $revisionId, 'predicted_at' => $predictedAt, 'baseline_label' => $baselineLabel, 'baseline_season_ids' => $training,
            'prediction_cutoff_at' => $captureContext || is_string($evidence['input']['source_cutoff_at'] ?? null)
                ? $cutoff->toIso8601String() : null];
        $matchesSource = static function (object $context, array $source) use ($gameId): bool {
            if (isset($source['game_id']) && (int) $source['game_id'] !== $gameId) {
                return false;
            }
            if (isset($source['source_cutoff_at']) && strtotime((string) $source['source_cutoff_at']) !== strtotime((string) $context->source_cutoff_at)) {
                return false;
            }

            return ! isset($source['team_context_id'])
                || (int) $source['team_context_id'] === (int) ($context->team_context_id ?? $context->id);
        };
        $candidates = [];
        foreach (['away', 'home'] as $side) {
            $abbrev = (string) $game->{$side.'_team_abbrev'};
            $teamId = (int) $game->{$side.'_team_id'};
            $opponent = (int) $game->{($side === 'away' ? 'home' : 'away').'_team_id'};
            $predicted = $teams[$side] ?? [];
            if (($predicted['team_abbrev'] ?? null) !== $abbrev) {
                continue;
            }
            $roster = collect($predicted['roster'] ?? [])->filter(fn (array $p): bool => is_numeric($p['nhl_player_id'] ?? null)
                && (int) $p['nhl_player_id'] > 0)->unique('nhl_player_id');
            $summary = $predicted['summary'] ?? [];
            $total = $this->publicNumber($summary['adjusted_xgf_per_game'] ?? null);
            $parent = $teamContexts->get($teamId);
            $expectedParent = data_get($inputs, $side.'.context_id');
            if ($parent !== null && (($expectedParent !== null && (int) $parent->id !== (int) $expectedParent)
                || ! $matchesSource($parent, $inputs[$side]['context_provenance'] ?? []))) {
                $parent = null;
            }
            $eligible = $playerContexts->filter(fn ($context): bool => $parent !== null
                && (int) $parent->opponent_team_id === $opponent && (int) $context->team_context_id === (int) $parent->id
                && (int) $context->nhl_team_id === $teamId && (int) $context->opponent_team_id === $opponent
                && $matchesSource($context, $inputs[$side]['players'][$context->nhl_player_id]['context_provenance'] ?? [])
                && $context->source_cutoff_at === $parent->source_cutoff_at
                && (data_get($inputs, $side.'.players.'.$context->nhl_player_id.'.context_id') === null
                    || (int) data_get($inputs, $side.'.players.'.$context->nhl_player_id.'.context_id') === (int) $context->id));
            $players = $roster->map(function (array $p) use ($eligible, $inputs, $side, $baselineLabel): array {
                $id = (int) $p['nhl_player_id'];
                $context = $eligible->get($id);
                $history = $inputs[$side]['players'][$id]['history'] ?? [];
                $all = $context === null ? [] : json_decode($context->all_metrics ?? '{}', true, 512, JSON_THROW_ON_ERROR);
                foreach (['EV' => 'ev_metrics', 'PP' => 'pp_metrics'] as $lane => $field) {
                    if ($context !== null) {
                        $windows = json_decode($context->{$field} ?? '{}', true, 512, JSON_THROW_ON_ERROR) ?? [];
                        if ($windows !== []) {
                            $history[$lane] = $windows;
                        }
                    }
                }
                $p['comparisons'] = $this->contributorComparisons($history, $baselineLabel);
                $games = $this->publicNumber($all['last_10']['games'] ?? null);
                $points = $this->publicNumber($all['last_10']['points'] ?? null);
                $recent = ['games' => $games];
                foreach (['g' => 'goals', 'a' => 'assists', 'pts' => 'points', 'sog' => 'sog'] as $key => $field) {
                    $n = $this->publicNumber($all['last_10'][$field] ?? null);
                    $recent[$key.'_per_game'] = $games !== null && $games > 0 && $n !== null && $n >= 0 ? $n / $games : null;
                }
                $pp = $history['PP']['last_10'] ?? [];
                $seconds = $this->publicNumber($pp['seconds'] ?? $pp['toi_seconds'] ?? null);
                $ppGames = $this->publicNumber($pp['games'] ?? null);
                $recent['pp_seconds_per_game'] = $seconds !== null && $seconds >= 0 && $ppGames !== null && $ppGames > 0 ? $seconds / $ppGames : null;
                $recent['pp_games'] = $ppGames;
                $p['recent_stats'] = $recent;
                $p['last_10_games_played'] = $games;
                $p['points_per_game'] = $games !== null && $games > 0 && $points !== null && $points >= 0 ? $points / $games : null;

                return $p;
            });
            $leaders = $players->whereNotNull('points_per_game')->sortBy([['points_per_game', 'desc'], ['nhl_player_id', 'asc']])->take(3);
            $contributors = $leaders->concat($players->filter(fn (array $p): bool => ($this->publicNumber($p['projected_goals'] ?? null) ?? 0) > 0)
                ->sortByDesc('projected_goals')->take(3))->unique('nhl_player_id')
                ->map(function (array $p) use ($total): array {
                    $id = (int) $p['nhl_player_id'];
                    $goals = $this->publicNumber($p['projected_goals'] ?? null);

                    return ['id' => $id, 'name' => (string) ($p['player_name'] ?? 'Player'),
                        'last_10_games_played' => $p['last_10_games_played'],
                        'goals' => $goals, 'points_per_game' => $p['points_per_game'],
                        'ev_goals' => $this->publicNumber(data_get($p, 'strengths.EV.goals')),
                        'pp_goals' => $this->publicNumber(data_get($p, 'strengths.PP.goals')),
                        'share_pct' => $total !== null && $total > 0 && $goals !== null ? 100 * $goals / $total : null,
                        'comparisons' => $p['comparisons'], 'recent_stats' => $p['recent_stats']];
                })->values()->all();
            $result['teams'][$side] = ['abbrev' => $abbrev, 'goals' => $total,
                'ev_goals' => $this->publicNumber($summary['ev_xgf_per_game'] ?? null),
                'pp_goals' => $this->publicNumber($summary['pp_xgf_per_game'] ?? null),
                'sog' => $this->publicNumber($summary['adjusted_xsog_per_game'] ?? null), 'contributors' => $contributors];
            if ($parent === null || (int) $parent->opponent_team_id !== $opponent) {
                continue;
            }
            $result['context_at'] = max($result['context_at'] ?? '', (string) $parent->source_cutoff_at);
            $windows = json_decode($parent->metrics ?? '{}', true, 512, JSON_THROW_ON_ERROR) ?? [];
            foreach (json_decode($parent->opponent_metrics ?? '{}', true, 512, JSON_THROW_ON_ERROR) ?? [] as $window => $values) {
                $windows['opponent_'.$window] = $values;
            }
            $candidates = [...$candidates, ...$this->contextInsights($side, $abbrev, 'team:'.$teamId, $abbrev, $windows, false)];
            foreach ($roster as $p) {
                $context = $eligible->get((int) $p['nhl_player_id']);
                if ($context === null || (int) $context->team_context_id !== (int) $parent->id
                    || (int) $context->nhl_team_id !== $teamId || (int) $context->opponent_team_id !== $opponent
                    || $context->source_cutoff_at !== $parent->source_cutoff_at) {
                    continue;
                }
                $candidates = [...$candidates, ...$this->contextInsights($side, $abbrev, 'player:'.$p['nhl_player_id'],
                    (string) ($p['player_name'] ?? 'Player'), json_decode($context->all_metrics ?? '{}', true, 512, JSON_THROW_ON_ERROR) ?? [], true),
                    ...$this->contextInsights($side, $abbrev, 'player:'.$p['nhl_player_id'],
                        (string) ($p['player_name'] ?? 'Player'), json_decode($context->pp_metrics ?? '{}', true, 512, JSON_THROW_ON_ERROR) ?? [], true, true)];
            }
        }
        // Rank relative departures, deduplicate windows, then balance the two teams.
        $ranked = collect($candidates)->sortBy([['delta_pct', 'desc'], ['games', 'desc'], ['key', 'asc']])->unique('key');
        $selected = ['away' => [], 'home' => []];
        $entities = [];
        foreach ($ranked as $fact) {
            $limit = str_starts_with($fact['entity'], 'team:') ? 2 : 1;
            if (count($selected[$fact['side']]) >= 3 || ($entities[$fact['entity']] ?? 0) >= $limit) {
                continue;
            }
            $fact['period'] = str_replace('opponent', (string) $game->{($fact['side'] === 'away' ? 'home' : 'away').'_team_abbrev'}, $fact['period']);
            $fact['period'] = str_replace('Historical seasons', $baselineLabel, $fact['period']);
            $fact['baseline_label'] = $baselineLabel;
            $selected[$fact['side']][] = Arr::except($fact, ['key', 'entity']);
            $entities[$fact['entity']] = ($entities[$fact['entity']] ?? 0) + 1;
        }
        for ($i = 0; $i < 3; $i++) {
            foreach (['away', 'home'] as $side) {
                if (isset($selected[$side][$i])) {
                    $result['insights'][] = $selected[$side][$i];
                }
            }
        }

        return $result;
    }

    /** Expose only public numeric comparisons and the same selected player insights as the page.
     * @param array<string,mixed> $analysis
     * @return array<string,mixed>
     */
    public function playerPregamePayload(int $gameId, array $analysis): array
    {
        $teams = [];
        foreach (['away', 'home'] as $side) {
            $team = $analysis['teams'][$side] ?? [];
            $teams[$side] = ['team_abbrev' => $team['abbrev'] ?? null, 'contributors' => []];
            foreach ($team['contributors'] ?? [] as $player) {
                $comparisons = [];
                $available = collect($player['comparisons'] ?? [])->keyBy('metric_key');
                foreach (['ev_sat_per_60' => 'attempts_per_60', 'ev_sat_per_game' => 'attempts_per_game',
                    'ev_shooting_pct' => 'percent', 'pp_goals_per_game' => 'goals_per_game'] as $key => $unit) {
                    $value = $available->get($key, []);
                    $comparisons[] = ['metric_key' => $key, 'unit' => $unit, 'recent_window' => 'last_10', 'baseline_window' => 'train',
                        'recent_value' => $value['recent'] ?? null, 'baseline_value' => $value['baseline'] ?? null,
                        'recent_games' => $value['recent_games'] ?? null, 'baseline_games' => $value['baseline_games'] ?? null,
                        'delta_pct' => $value['delta_pct'] ?? null];
                }
                $teams[$side]['contributors'][] = ['nhl_player_id' => $player['id'], 'display_name' => $player['name'],
                    'last_10_games_played' => $player['last_10_games_played'] ?? null,
                    'last_10_points_per_game' => $player['points_per_game'] ?? null,
                    'projected_goals' => $player['goals'], 'projected_ev_goals' => $player['ev_goals'],
                    'projected_pp_goals' => $player['pp_goals'], 'comparisons' => $comparisons];
            }
        }
        $insights = [];
        foreach ($analysis['insights'] ?? [] as $fact) {
            if (($fact['nhl_player_id'] ?? null) === null) {
                continue;
            }
            $insights[] = ['team_abbrev' => $fact['team'], 'nhl_player_id' => $fact['nhl_player_id'],
                'display_name' => $fact['name'], 'metric_key' => $fact['metric_key'], 'metric_label' => $fact['metric'],
                'strength' => $fact['strength'], 'unit' => $fact['unit'],
                'recent_window' => $fact['recent_window'], 'baseline_window' => $fact['baseline_window'],
                'recent_value' => $fact['value'], 'baseline_value' => $fact['baseline'],
                'recent_games' => $fact['games'], 'baseline_games' => $fact['baseline_games'],
                'delta_pct' => ($fact['direction'] === 'lower' ? -1 : 1) * $fact['delta_pct']];
        }

        return ['nhl_game_id' => $gameId, 'prediction_revision_id' => $analysis['revision_id'] ?? null,
            'predicted_at' => $analysis['predicted_at'] ?? null, 'context_cutoff_at' => isset($analysis['context_at'])
                ? \Carbon\CarbonImmutable::parse($analysis['context_at'])->toIso8601String() : null,
            'prediction_cutoff_at' => $analysis['prediction_cutoff_at'] ?? null,
            'baseline' => ['window' => 'train', 'label' => $analysis['baseline_label'] ?? 'Historical seasons',
                'season_ids' => $analysis['baseline_season_ids'] ?? []], 'teams' => $teams, 'matchup_insights' => $insights];
    }

    /** Missing and invalid values remain unknown rather than becoming synthetic zero facts. */
    private function publicNumber(mixed $value): ?float
    {
        return is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
    }

    /** Project roster totals and compact historical totals without loading private bucket trees. */
    private function previewProjection(int $revisionId): object
    {
        if (DB::getDriverName() !== 'pgsql') {
            return DB::table('nhl_game_prediction_revisions')->where('id', $revisionId)->first([
                'payload->teams as teams', 'evidence->custom_prediction->input->teams as inputs',
            ]);
        }
        $rows = DB::select(<<<'SQL'
            WITH saved AS MATERIALIZED (
                SELECT payload::jsonb AS p, evidence::jsonb AS e
                FROM nhl_game_prediction_revisions WHERE id = ?
            ) SELECT side,
                jsonb_build_object(
                    'team_abbrev', p #> ARRAY['teams',side,'team_abbrev'],
                    'summary', p #> ARRAY['teams',side,'summary'],
                    'roster', COALESCE((SELECT jsonb_agg(jsonb_build_object(
                        'nhl_player_id', r->'nhl_player_id', 'player_name', r->'player_name',
                        'projected_goals', r->'projected_goals',
                        'strengths', jsonb_build_object('EV', jsonb_build_object('goals', r #> '{strengths,EV,goals}'),
                            'PP', jsonb_build_object('goals', r #> '{strengths,PP,goals}'))
                    )) FROM jsonb_array_elements(CASE WHEN jsonb_typeof(p #> ARRAY['teams',side,'roster']) = 'array'
                        THEN p #> ARRAY['teams',side,'roster'] ELSE '[]'::jsonb END) r), '[]'::jsonb)
                ) AS team,
                jsonb_build_object(
                    'players', COALESCE((SELECT jsonb_object_agg(player.key, jsonb_build_object('history', player.value->'history'))
                    FROM jsonb_each(CASE WHEN jsonb_typeof(e #> ARRAY['custom_prediction','input','teams',side,'players']) = 'object'
                        THEN e #> ARRAY['custom_prediction','input','teams',side,'players'] ELSE '{}'::jsonb END) player), '{}'::jsonb)
                ) AS inputs
            FROM saved CROSS JOIN (VALUES ('away'), ('home')) AS sides(side)
            SQL, [$revisionId]);
        $teams = $inputs = [];
        foreach ($rows as $row) {
            $teams[$row->side] = json_decode($row->team, true, 512, JSON_THROW_ON_ERROR);
            $inputs[$row->side] = json_decode($row->inputs, true, 512, JSON_THROW_ON_ERROR);
        }

        return (object) ['teams' => json_encode($teams, JSON_THROW_ON_ERROR),
            'inputs' => json_encode($inputs, JSON_THROW_ON_ERROR)];
    }

    /** Show actual saved historical rates rather than model formulas or fallback terminology. */
    private function contributorComparisons(array $history, string $baselineLabel): array
    {
        $comparisons = [];
        foreach ([['EV SAT/60', 'ev_sat_per_60', 'attempts_per_60', 'EV', 'sat', 'seconds', 3600],
            ['EV SAT/GP', 'ev_sat_per_game', 'attempts_per_game', 'EV', 'sat', 'games', 1],
            ['EV SH%', 'ev_shooting_pct', 'percent', 'EV', 'goals', 'sog', 100],
            ['PP G/GP', 'pp_goals_per_game', 'goals_per_game', 'PP', 'goals', 'games', 1]] as [$metric, $metricKey, $unit, $lane, $numerator, $denominator, $scale]) {
            $rates = [];
            foreach (['baseline' => 'train', 'recent' => 'last_10'] as $key => $period) {
                $sample = $history[$lane][$period] ?? [];
                $n = $this->publicNumber($sample[$numerator] ?? null);
                $d = $this->publicNumber($sample[$denominator] ?? ($denominator === 'seconds' ? ($sample['toi_seconds'] ?? null) : null));
                if ($denominator === 'seconds' && $d === null && ($sample['sat_per_60'] ?? null) !== null) {
                    $rates[$key] = $this->publicNumber($sample['sat_per_60']);
                    continue;
                }
                $rates[$key] = $n !== null && $n >= 0 && $d !== null && $d > 0 ? $scale * $n / $d : null;
            }
            if ($rates['baseline'] === null && $rates['recent'] === null) {
                continue;
            }
            $comparisons[] = ['metric_key' => $metricKey, 'unit' => $unit, 'baseline' => $rates['baseline'],
                'recent_games' => $this->publicNumber($history[$lane]['last_10']['games'] ?? null),
                'baseline_games' => $this->publicNumber($history[$lane]['train']['games'] ?? null), 'recent' => $rates['recent'], 'metric' => $metric, 'baseline_label' => $baselineLabel,
                'delta_pct' => $rates['baseline'] !== null && $rates['baseline'] > 0 && $rates['recent'] !== null
                    ? 100 * ($rates['recent'] - $rates['baseline']) / $rates['baseline'] : null,
                'recent_label' => 'Last 10 Games', 'is_percentage' => $scale === 100];
        }

        return $comparisons;
    }

    /** Compare saved windows with Train, requiring five appearances and a 25% relative departure. */
    private function contextInsights(string $side, string $team, string $entity, string $name, array $windows, bool $player, bool $pp = false): array
    {
        $baseline = $windows['train'] ?? [];
        if (($baseline['games'] ?? 0) < 5) {
            return [];
        }
        $metrics = $player
            ? ['sat' => 'SAT/GP', 'sog' => 'SOG/GP', 'goals' => 'G/GP', 'points' => 'PTS/GP', 'sat_per_60' => 'SAT/60', 'shooting_pct' => 'SH%']
            : ['goals_for_per_game' => 'GF/GP', 'goals_against_per_game' => 'GA/GP', 'sat_for_per_game' => 'SAT/GP',
                'corsi_pct' => 'Corsi%', 'shooting_pct' => 'SH%'];
        if ($pp) {
            $metrics = Arr::only($metrics, ['goals', 'sog']);
        }
        $periods = ['last_5' => 'Last 5 Games', 'last_10' => 'Last 10 Games', 'last_20' => 'Last 20 Games', 'last_season' => 'Last Season',
            'opponent_train' => 'Historical seasons vs opponent', 'opponent_last_5' => 'Last 5 vs opponent',
            'opponent_last_10' => 'Last 10 vs opponent', 'opponent_last_20' => 'Last 20 vs opponent', 'opponent_last_season' => 'Last Season vs opponent'];
        $facts = [];
        foreach ($periods as $window => $label) {
            $sample = $windows[$window] ?? [];
            if (($sample['games'] ?? 0) < 5) {
                continue;
            }
            foreach ($metrics as $key => $metric) {
                $base = $this->publicNumber($baseline[$key] ?? null);
                $value = $this->publicNumber($sample[$key] ?? null);
                if ($player && in_array($key, ['sat', 'sog', 'goals', 'points'], true)) {
                    $base = $base === null ? null : $base / $baseline['games'];
                    $value = $value === null ? null : $value / $sample['games'];
                }
                if ($base === null || $value === null || $base <= 0 || $value < 0) {
                    continue;
                }
                $delta = 100 * abs($value - $base) / $base;
                if ($delta < 25) {
                    continue;
                }
                $facts[] = ['key' => $entity.':'.($pp ? 'PP:' : '').$metric, 'entity' => $entity, 'side' => $side,
                    'nhl_player_id' => $player ? (int) substr($entity, 7) : null,
                    'recent_window' => $window, 'baseline_window' => 'train',
                    'metric_key' => ($pp ? 'pp_' : '').(['sat' => 'sat_per_game', 'sog' => 'sog_per_game',
                        'goals' => 'goals_per_game', 'points' => 'points_per_game'][$key] ?? $key),
                    'strength' => $pp ? 'PP' : 'all',
                    'unit' => str_ends_with($metric, '%') ? 'percent' : ($key === 'sat_per_60' ? 'attempts_per_60' : 'per_game'),
                    'team' => $team, 'name' => $name, 'metric' => ($pp ? 'PP ' : '').$metric,
                    'period' => $label, 'value' => $value, 'baseline' => $base, 'games' => (int) $sample['games'],
                    'baseline_games' => (int) $baseline['games'], 'delta_pct' => $delta,
                    'direction' => $value > $base ? 'higher' : 'lower', 'is_percentage' => str_ends_with($metric, '%')];
            }
        }

        return $facts;
    }

    /** Summarize this season's completed games strictly before the selected matchup.
     * @return array<string,mixed>
     */
    private function form(NhlGame $game, int $teamId, ?array $allowedGames = null): array
    {
        $rows = NhlGame::query()->where('season_id', $game->season_id)->where('game_type', $game->game_type)
            ->when($allowedGames !== null, fn ($query) => $query->whereIn('nhl_game_id', $allowedGames))
            ->where('game_date', '<', $game->game_date->toDateString())->whereIn('game_state', ['OFF', 'FINAL'])
            ->whereNotNull('home_team_score')->whereNotNull('away_team_score')
            ->where(fn ($q) => $q->where('home_team_id', $teamId)->orWhere('away_team_id', $teamId))
            ->orderByDesc('game_date')->orderByDesc('nhl_game_id')->get();
        $records = $rows->map(function ($row) use ($teamId, $game): array {
            $home = (int) $row->home_team_id === $teamId;
            $gf = (int) ($home ? $row->home_team_score : $row->away_team_score);
            $ga = (int) ($home ? $row->away_team_score : $row->home_team_score);

            $side = $home ? 'home' : 'away';
            $other = $home ? 'away' : 'home';

            return ['venue' => $side, 'gf' => $gf, 'ga' => $ga, 'win' => $gf > $ga, 'otl' => $gf < $ga && in_array($this->finalPeriodType($row), ['OT', 'SO'], true),
                'pp_goals' => $row->{$side.'_pp_goals'}, 'pp_opps' => $row->{$side.'_pp_opportunities'},
                'pk_ga' => $row->{$other.'_pp_goals'}, 'pk_opps' => $row->{$other.'_pp_opportunities'},
                'against_matchup' => ((int) $row->home_team_id === (int) $game->home_team_id
                    && (int) $row->away_team_id === (int) $game->away_team_id)
                    || ((int) $row->home_team_id === (int) $game->away_team_id && (int) $row->away_team_id === (int) $game->home_team_id)];
        });
        $wins = $records->where('win', true)->count();
        $otl = $records->where('otl', true)->count();
        $last = $records->take(10);
        $lastFive = $records->take(5);
        $venue = (int) $game->home_team_id === $teamId ? 'home' : 'away';
        $venueHistory = $records->where('venue', $venue)->values();
        $venueRecord = static fn (Collection $window): array => [
            'gp' => $window->count(), 'wins' => $window->where('win', true)->count(),
            'losses' => $window->where('win', false)->where('otl', false)->count(),
            'otl' => $window->where('otl', true)->count(),
        ];
        $h2h = NhlGame::query()->where('game_type', $game->game_type)
            ->when($allowedGames !== null, fn ($query) => $query->whereIn('nhl_game_id', $allowedGames))
            ->where('game_date', '<', $game->game_date->toDateString())->whereIn('game_state', ['OFF', 'FINAL'])
            ->whereNotNull('home_team_score')->whereNotNull('away_team_score')
            ->whereIn('home_team_id', [$game->home_team_id, $game->away_team_id])
            ->whereIn('away_team_id', [$game->home_team_id, $game->away_team_id])
            ->orderByDesc('game_date')->orderByDesc('nhl_game_id')->limit(10)->get()
            ->map(function (NhlGame $row) use ($teamId): array {
                $home = (int) $row->home_team_id === $teamId;
                $won = ($home ? $row->home_team_score : $row->away_team_score) > ($home ? $row->away_team_score : $row->home_team_score);

                return ['win' => $won, 'otl' => !$won && in_array($this->finalPeriodType($row), ['OT', 'SO'], true)];
            });
        $ppComplete = $records->isNotEmpty() && $records->every(fn (array $row): bool => $row['pp_goals'] !== null && $row['pp_opps'] !== null);
        $oppsComplete = $records->isNotEmpty() && $records->every(fn (array $row): bool => $row['pp_opps'] !== null);
        $pkComplete = $records->isNotEmpty() && $records->every(fn (array $row): bool => $row['pk_ga'] !== null && $row['pk_opps'] !== null);

        return [...$this->recentSpecialTeams($game, $teamId, $rows, $allowedGames),
            'venue_records' => ['venue' => $venue, 'season_to_date' => $venueRecord($venueHistory),
                'last_10' => $venueRecord($venueHistory->take(10)), 'last_5' => $venueRecord($venueHistory->take(5))],
            'scoring_trend' => $this->scoringTrend($game, $teamId, $rows, $allowedGames), 'gp' => $records->count(), 'wins' => $wins, 'losses' => $records->count() - $wins - $otl, 'otl' => $otl,
            'gf_gp' => $records->isEmpty() ? null : $records->sum('gf') / $records->count(),
            'ga_gp' => $records->isEmpty() ? null : $records->sum('ga') / $records->count(),
            'pp_pct' => $ppComplete && $records->sum('pp_opps') > 0 ? 100 * $records->sum('pp_goals') / $records->sum('pp_opps') : null,
            'pk_pct' => $pkComplete && $records->sum('pk_opps') > 0 ? 100 * (1 - $records->sum('pk_ga') / $records->sum('pk_opps')) : null,
            'pp_opps_gp' => $oppsComplete ? $records->sum('pp_opps') / $records->count() : null,
            'pp_opps_allowed_gp' => $records->isNotEmpty() && $records->every(fn (array $row): bool => $row['pk_opps'] !== null)
                ? $records->sum('pk_opps') / $records->count() : null,
            'h2h_gp' => $h2h->count(), 'h2h_wins' => $h2h->where('win', true)->count(),
            'h2h_losses' => $h2h->where('win', false)->where('otl', false)->count(), 'h2h_otl' => $h2h->where('otl', true)->count(),
            'l5_gp' => $lastFive->count(), 'l5_wins' => $lastFive->where('win', true)->count(),
            'l5_losses' => $lastFive->where('win', false)->where('otl', false)->count(), 'l5_otl' => $lastFive->where('otl', true)->count(),
            'l10_gp' => $last->count(), 'l10_wins' => $last->where('win', true)->count(),
            'l10_losses' => $last->where('win', false)->where('otl', false)->count(), 'l10_otl' => $last->where('otl', true)->count()];
    }

    /** Pool special-team goals and opportunities over exact prior L5/L10 team games, crossing one season if needed.
     * @return array<string,float|null>
     */
    private function recentSpecialTeams(NhlGame $game, int $teamId, Collection $season, ?array $allowedGames = null): array
    {
        $history = $season->take(10)->values();
        if ($history->count() < 10) {
            $previous = NhlGame::query()->where('season_id', (string) ((int) $game->season_id - 10001))
                ->when($allowedGames !== null, fn ($query) => $query->whereIn('nhl_game_id', $allowedGames))
                ->where('game_type', $game->game_type)->whereDate('game_date', '<', $game->game_date->toDateString())
                ->whereIn('game_state', ['OFF', 'FINAL'])->whereNotNull('home_team_score')->whereNotNull('away_team_score')
                ->where(fn ($query) => $query->where('home_team_id', $teamId)->orWhere('away_team_id', $teamId))
                ->orderByDesc('game_date')->orderByDesc('nhl_game_id')->limit(10 - $history->count())
                ->get(['nhl_game_id', 'home_team_id', 'home_pp_goals', 'away_pp_goals',
                    'home_pp_opportunities', 'away_pp_opportunities']);
            $history = $history->concat($previous)->values();
        }
        $rate = function (Collection $games, bool $penaltyKill) use ($teamId): ?float {
            if ($games->isEmpty()) {
                return null;
            }
            $goals = $opportunities = 0;
            foreach ($games as $row) {
                $side = (int) $row->home_team_id === $teamId ? 'home' : 'away';
                if ($penaltyKill) {
                    $side = $side === 'home' ? 'away' : 'home';
                }
                if ($row->{$side.'_pp_goals'} === null || $row->{$side.'_pp_opportunities'} === null) {
                    return null;
                }
                $goals += $row->{$side.'_pp_goals'};
                $opportunities += $row->{$side.'_pp_opportunities'};
            }

            return $opportunities > 0 ? 100 * ($penaltyKill ? 1 - $goals / $opportunities : $goals / $opportunities) : null;
        };

        return ['l5_pp_pct' => $rate($history->take(5), false), 'l5_pk_pct' => $rate($history->take(5), true),
            'l10_pp_pct' => $rate($history, false), 'l10_pk_pct' => $rate($history, true)];
    }

    /** Keep L5 and its ten-game season/last-season norm on the same prior-date result boundary.
     * @return array<string,mixed>
     */
    private function scoringWindows(NhlGame $game, int $teamId, ?Collection $season = null, ?array $allowedGames = null): array
    {
        $query = fn (string $seasonId) => NhlGame::query()->where('season_id', $seasonId)->where('game_type', $game->game_type)
            ->when($allowedGames !== null, fn ($query) => $query->whereIn('nhl_game_id', $allowedGames))
            ->whereDate('game_date', '<', $game->game_date->toDateString())->whereIn('game_state', ['OFF', 'FINAL'])
            ->whereNotNull('home_team_score')->whereNotNull('away_team_score')
            ->where(fn ($q) => $q->where('home_team_id', $teamId)->orWhere('away_team_id', $teamId))
            ->orderByDesc('game_date')->orderByDesc('nhl_game_id')->get();
        $season ??= $query((string) $game->season_id);
        $previous = $season->count() < 10 ? $query((string) ((int) $game->season_id - 10001)) : collect();

        return ['season' => $season, 'recent' => $season->concat($previous)->take(5)->values(),
            'norm' => $season->count() >= 10 ? $season : $previous,
            'norm_period' => $season->count() >= 10 ? 'season_to_date' : 'last_season'];
    }

    /** Read personal model-owned team context when present, with lightweight stored-result compatibility.
     * @return array<string,mixed>
     */
    private function scoringTrend(NhlGame $game, int $teamId, Collection $season, ?array $allowedGames = null): array
    {
        $windows = $this->scoringWindows($game, $teamId, $season, $allowedGames);
        $trend = ['games' => $windows['recent']->count(), 'season_games' => $season->count(),
            'norm_period' => $windows['norm_period'], 'norm_games' => $windows['norm']->count()];
        $modelId = DB::table('nhl_game_prediction_revisions')->where('nhl_game_id', $game->nhl_game_id)
            ->where('is_canonical', true)->where('prediction_available', true)->orderByDesc('id')->value('payload->inputs->sat_model_run_id');
        if ($modelId === null) {
            try {
                $modelId = app(NhlCustomGameForecast::class)->model(null, (string) $game->season_id)->id;
            } catch (\Illuminate\Validation\ValidationException) {
                $modelId = null;
            }
        }
        $opponent = (int) $game->home_team_id === $teamId ? $game->away_team_id : $game->home_team_id;
        $context = $modelId === null ? null : DB::table('nhl_team_game_pregame_contexts as c')
            ->where('c.model_run_id', $modelId)->where('c.nhl_game_id', $game->nhl_game_id)->where('c.nhl_team_id', $teamId)
            ->where('c.opponent_team_id', $opponent)->where('c.context_version', NhlPregameContextBuilder::VERSION)
            ->where('c.source_cutoff_at', '<=', $game->start_time_utc?->min(now('UTC')) ?? now('UTC'))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('nhl_pregame_context_run_games as w')->whereColumn('w.run_id', 'c.run_id')
                ->where('w.nhl_game_id', $game->nhl_game_id)->where('w.state', 'complete')->whereNotNull('w.comparisons_completed_at'))
            ->first(['c.metrics->last_5 as recent', 'c.metrics->'.$windows['norm_period'].' as norm']);
        foreach (['gf_gp' => 'goals_for_per_game', 'ga_gp' => 'goals_against_per_game'] as $metric => $contextKey) {
            $rates = [];
            foreach (['value' => 'recent', 'norm' => 'norm'] as $key => $period) {
                $rows = $windows[$period];
                $saved = $context === null ? [] : json_decode($context->{$period} ?? '{}', true, 512, JSON_THROW_ON_ERROR) ?? [];
                $rate = ($saved['games'] ?? null) === $rows->count() ? $this->publicNumber($saved[$contextKey] ?? null) : null;
                if ($rate === null && $rows->isNotEmpty()) {
                    $total = $rows->sum(fn (NhlGame $row): int => (int) ($metric === 'gf_gp'
                        ? ((int) $row->home_team_id === $teamId ? $row->home_team_score : $row->away_team_score)
                        : ((int) $row->home_team_id === $teamId ? $row->away_team_score : $row->home_team_score)));
                    $rate = $total / $rows->count();
                }
                $rates[$key] = $rate;
            }
            $trend[$metric] = [...$rates, 'change_pct' => $this->relativeChange($rates['value'], $rates['norm'])];
        }

        return $trend;
    }

    /** Relative change is unknown for an absent or zero baseline; recent zero remains valid. */
    private function relativeChange(?float $value, ?float $norm): ?float
    {
        return $value !== null && $norm !== null && $norm > 0 ? 100 * ($value - $norm) / $norm : null;
    }

    /** Cache per-game xG once per season, then aggregate exact L5/norm memberships without public shot scans.
     * @return array<string,array<string,mixed>>
     */
    private function prepareMatchupExpectations(NhlGame $game, bool $publishCache = true, ?array $allowedGames = null): array
    {
        $sources = [];
        foreach (['away', 'home'] as $side) {
            $sources[$side] = $this->scoringWindows($game, (int) $game->{$side.'_team_id'}, null, $allowedGames);
        }
        $games = collect($sources)->flatMap(fn (array $windows) => $windows['season']->concat($windows['recent'])->concat($windows['norm']))
            ->unique('nhl_game_id');
        $for = $against = collect();
        foreach ($games->groupBy('season_id') as $season => $rows) {
            [$f, $a] = app(NhlStatsDashboardPayload::class)->teamExpectationsForGames((string) $season, $rows->pluck('nhl_game_id')->all(),
                $game->game_date->copy()->subDay()->toDateString(), (int) $game->game_type, true);
            $for = $for->merge($f);
            $against = $against->merge($a);
        }
        $result = [];
        foreach (['away', 'home'] as $side) {
            $id = (int) $game->{$side.'_team_id'};
            $windows = $sources[$side];
            $trend = ['games' => $windows['recent']->count(), 'season_games' => $windows['season']->count(),
                'norm_games' => $windows['norm']->count(), 'norm_period' => $windows['norm_period']];
            foreach (['xgf_gp' => $for, 'xga_gp' => $against] as $key => $totals) {
                $rates = [];
                foreach (['value' => 'recent', 'norm' => 'norm', 'season' => 'season'] as $name => $window) {
                    $rows = $windows[$window];
                    $rated = $rows->map(fn (NhlGame $row) => $totals->get($row->nhl_game_id.':'.$id))->filter();
                    $sum = $rated->whereNotNull('xg')->sum('xg');
                    $rates[$name] = $rows->isNotEmpty() && $rated->sum('scored') > 0 ? $sum / $rows->count() : null;
                }
                $result[$side][$key] = $rates['season'];
                $trend[$key] = ['value' => $rates['value'], 'norm' => $rates['norm'],
                    'change_pct' => $this->relativeChange($rates['value'], $rates['norm'])];
            }
            $result[$side]['scoring_trend'] = $trend;
        }
        if ($publishCache) {
            Cache::put($this->cacheKey($game).':matchup-expectations:v2', $result, 300);
        }

        return $result;
    }

    /** Prepare reusable team views with the existing descriptive rules, without changing the public-game cache. */
    public function prepareTeamForms(NhlGame $reference, int $teamId, string $cutoff): array
    {
        $game = clone $reference;
        $allowedGames = NhlGame::query()->whereIn('game_state', ['OFF', 'FINAL'])
            ->where('start_time_utc', '<', $cutoff)->pluck('nhl_game_id')->all();
        $other = DB::table('nhl_games')->where('season_id', $reference->season_id)->where('home_team_id', '<>', $teamId)
            ->orderBy('nhl_game_id')->value('home_team_id');
        if ($other === null) {
            throw new \DomainException('A second scheduled team is required for prepared Matchup facts.');
        }
        $game->home_team_id = $teamId;
        $game->away_team_id = (int) $other;
        $expected = $this->prepareMatchupExpectations($game, false, $allowedGames);
        $home = $this->form($game, $teamId, $allowedGames);
        foreach (['xgf_gp', 'xga_gp'] as $key) {
            $home[$key] = $expected['home'][$key] ?? null;
            $home['scoring_trend'][$key] = $expected['home']['scoring_trend'][$key] ?? null;
        }
        $game->home_team_id = (int) $other;
        $game->away_team_id = $teamId;
        $away = $home;
        $away['venue_records'] = $this->form($game, $teamId, $allowedGames)['venue_records'];
        $meetings = [];
        foreach (NhlGame::query()->where('game_type', $reference->game_type)
            ->whereIn('nhl_game_id', $allowedGames)
            ->whereDate('game_date', '<', $reference->game_date)->whereIn('game_state', ['OFF', 'FINAL'])
            ->whereNotNull('home_team_score')->whereNotNull('away_team_score')
            ->where(fn ($query) => $query->where('home_team_id', $teamId)->orWhere('away_team_id', $teamId))
            ->orderByDesc('game_date')->orderByDesc('nhl_game_id')->get() as $past) {
            $atHome = (int) $past->home_team_id === $teamId;
            $opponent = (int) ($atHome ? $past->away_team_id : $past->home_team_id);
            if (count($meetings[$opponent] ?? []) >= 10) {
                continue;
            }
            $won = ($atHome ? $past->home_team_score : $past->away_team_score) > ($atHome ? $past->away_team_score : $past->home_team_score);
            $meetings[$opponent][] = ['win' => $won, 'otl' => ! $won && in_array($this->finalPeriodType($past), ['OT', 'SO'], true)];
        }

        return ['home' => $home, 'away' => $away, 'meetings' => $meetings];
    }

    /** Read the five previous completed meetings without leaking the selected result.
     * @return array<int,array<string,mixed>>
     */
    private function meetings(NhlGame $game): array
    {
        return NhlGame::query()->where('game_date', '<', $game->game_date->toDateString())->whereIn('game_state', ['FINAL', 'OFF'])
            ->whereNotNull('away_team_score')->whereNotNull('home_team_score')
            ->whereIn('home_team_id', [$game->home_team_id, $game->away_team_id])
            ->whereIn('away_team_id', [$game->home_team_id, $game->away_team_id])
            ->orderByDesc('game_date')->orderByDesc('nhl_game_id')->limit(5)->get()
            ->map(fn ($row): array => ['id' => (int) $row->nhl_game_id, 'date' => $row->game_date->toDateString(),
                'away' => $row->away_team_abbrev, 'home' => $row->home_team_abbrev,
                'away_score' => $row->away_team_score, 'home_score' => $row->home_team_score])->all();
    }

    /** Read imported plays once and resolve all participant names in one batch.
     * @param array<string,array<string,mixed>> $teams
     * @return array<string,mixed>
     */
    private function storedTimeline(int $gameId, array $teams): array
    {
        $rows = DB::table('play_by_plays')->whereNull('withdrawn_at')->where('nhl_game_id', $gameId)
            ->orderBy('period')->orderBy('sort_order')->orderBy('id')->get();
        $fields = ['scoringPlayerId' => 'scoring_player_id', 'shootingPlayerId' => 'shooting_player_id',
            'assist1PlayerId' => 'assist1_player_id', 'assist2PlayerId' => 'assist2_player_id',
            'hittingPlayerId' => 'hitting_player_id', 'hitteePlayerId' => 'hittee_player_id',
            'committedByPlayerId' => 'committed_by_player_id', 'drawnByPlayerId' => 'drawn_by_player_id',
            'winningPlayerId' => 'fo_winning_player_id', 'losingPlayerId' => 'fo_losing_player_id',
            'blockingPlayerId' => 'blocking_player_id'];
        $ids = $rows->flatMap(fn ($row): array => array_values(array_map(fn ($field) => $row->{$field}, $fields)))->filter()->unique();
        $names = DB::table('players')->whereIn('nhl_id', $ids)->pluck('full_name', 'nhl_id');
        $plays = $rows->map(function ($row) use ($fields): array {
            $details = ['eventOwnerTeamId' => $row->event_owner_team_id,
                'awayScore' => $row->away_score, 'homeScore' => $row->home_score,
                'xCoord' => $row->x_coord, 'yCoord' => $row->y_coord, 'shotType' => $row->shot_type,
                'descKey' => $row->desc_key, 'duration' => $row->duration];
            foreach ($fields as $key => $field) {
                $details[$key] = $row->{$field};
            }

            return ['eventId' => $row->nhl_event_id ?? $row->id, 'typeDescKey' => $row->type_desc_key,
                'periodDescriptor' => ['number' => $row->period, 'periodType' => $row->period_type],
                'homeTeamDefendingSide' => $row->home_team_defending_side, 'situationCode' => $row->situation_code,
                'timeInPeriod' => $row->time_in_period, 'details' => $details];
        })->all();

        return $this->timeline($plays, $teams, $names, $rows->isNotEmpty());
    }

    /** Build bounded public event, rink and period projections from already loaded source facts.
     * @param array<int,array<string,mixed>> $source
     * @param array<string,array<string,mixed>> $teams
     * @param \Illuminate\Support\Collection<int,string> $names
     * @return array<string,mixed>
     */
    private function timeline(
        array $source,
        array $teams,
        \Illuminate\Support\Collection $names,
        bool $available,
        ?int $currentPeriod = null,
        ?string $currentPeriodType = null
    ): array
    {
        $plays = [];
        $shots = [];
        $mapEvents = [];
        $events = [];
        $periodTypes = [];
        foreach ($source as $index => $row) {
            $type = (string) ($row['typeDescKey'] ?? 'unknown');
            $period = (int) data_get($row, 'periodDescriptor.number', 0);
            if ($period < 1 || ! isset($row['eventId'])) {
                continue;
            }
            $periodTypes[$period] = data_get($row, 'periodDescriptor.periodType');
            $teamId = data_get($row, 'details.eventOwnerTeamId');
            $side = null;
            foreach (['away', 'home'] as $candidate) {
                if ($teamId !== null && isset($teams[$candidate]['team_id']) && (int) $teamId === (int) $teams[$candidate]['team_id']) {
                    $side = $candidate;
                }
            }
            $playerId = data_get($row, 'details.scoringPlayerId') ?? data_get($row, 'details.shootingPlayerId')
                ?? data_get($row, 'details.committedByPlayerId') ?? data_get($row, 'details.hittingPlayerId')
                ?? data_get($row, 'details.winningPlayerId') ?? data_get($row, 'details.playerId');
            $play = ['id' => $row['eventId'], 'order' => $index, 'type' => $type,
                'label' => ucfirst(str_replace('-', ' ', $type)), 'period' => $period,
                'period_type' => $periodTypes[$period], 'time' => $row['timeInPeriod'] ?? null,
                'side' => $side, 'team_id' => $teamId,
                'player' => $playerId === null ? null : $names->get($playerId, 'Player #'.$playerId),
                'detail' => str_replace('-', ' ', (string) (data_get($row, 'details.descKey') ?? data_get($row, 'details.shotType') ?? '')),
                'duration' => data_get($row, 'details.duration'),
                'away_score' => data_get($row, 'details.awayScore'), 'home_score' => data_get($row, 'details.homeScore')];
            $play['goal_strength'] = null;
            $situation = (string) ($row['situationCode'] ?? '');
            if ($type === 'goal' && $play['period_type'] !== 'SO' && $side !== null && preg_match('/^\d{4}$/', $situation)) {
                $strength = app(ImportNHLPlayByPlay::class)->determineStrength($situation, (int) $teamId,
                    (int) $teams['home']['team_id'], (int) $teams['away']['team_id']);
                $opponentGoalie = $side === 'home' ? $situation[0] : $situation[3];
                $play['goal_strength'] = $opponentGoalie === '0' ? 'ENG' : match ($strength) {
                    'PP' => 'PPG', 'PK' => 'SHG', default => 'EVG',
                };
            }
            $plays[] = $play;
            if ($type === 'goal' && $play['period_type'] !== 'SO') {
                $events[] = [...$play, 'scorer' => $play['player'] ?? 'Scorer unavailable',
                    'assists' => collect([data_get($row, 'details.assist1PlayerId'), data_get($row, 'details.assist2PlayerId')])
                        ->filter()->map(fn ($id) => $names->get($id, 'Player #'.$id))->values()->all()];
            }
            $x = data_get($row, 'details.xCoord');
            $y = data_get($row, 'details.yCoord');
            if (in_array($type, ['goal', 'shot-on-goal', 'missed-shot', 'blocked-shot', 'hit'], true)
                && $play['period_type'] !== 'SO' && $side !== null && is_numeric($x) && is_numeric($y)
                && abs((float) $x) <= 100 && abs((float) $y) <= 42.5) {
                $geometry = app(ShotGeometryService::class)->computeFromContext(
                    (int) $x, (int) $y, (int) $teamId, $row['homeTeamDefendingSide'] ?? null, $period,
                    (int) $teams['home']['team_id'], (int) $teams['away']['team_id'],
                );
                $homeDefending = strtolower((string) ($row['homeTeamDefendingSide'] ?? ''));
                $homeDefending = str_starts_with($homeDefending, 'l') ? 'left'
                    : (str_starts_with($homeDefending, 'r') ? 'right' : ($period % 2 === 0 ? 'right' : 'left'));
                $attackingSide = $side === 'away' ? $homeDefending : ($homeDefending === 'left' ? 'right' : 'left');
                $rawAngle = $geometry['angle'] ?? null;
                $angle = $rawAngle === null ? null : min(abs($rawAngle), abs(180.0 - abs($rawAngle)));
                $marker = [...$play, 'x' => (float) $x, 'y' => (float) $y,
                    'distance' => $type === 'hit' ? null : ($geometry['distance'] ?? null),
                    'angle' => $type === 'hit' ? null : $angle, 'attacking_net_side' => $attackingSide,
                    'blocking_player' => ($blocker = data_get($row, 'details.blockingPlayerId')) === null ? null : $names->get($blocker, 'Player #'.$blocker)];
                $mapEvents[] = $marker;
                if ($type !== 'hit') {
                    $shots[] = $marker;
                }
            }
        }
        if ($currentPeriod !== null && $currentPeriodType !== null) {
            $periodTypes[$currentPeriod] = $currentPeriodType;
        }
        $lastPeriod = $currentPeriod ?? (empty($periodTypes) ? 0 : max(array_keys($periodTypes)));
        $periods = [];
        for ($period = 1; $period <= max(3, $lastPeriod); $period++) {
            $line = ['period' => $period, 'label' => ($periodTypes[$period] ?? null) === 'SO' ? 'SO'
                : ($period <= 3 ? ['1st', '2nd', '3rd'][$period - 1] : ($period === 4 ? 'OT' : ($period - 3).'OT'))];
            foreach (['away', 'home'] as $side) {
                $goals = collect($events)->where('side', $side);
                $score = $teams[$side]['score'] ?? null;
                $shootout = in_array('SO', $periodTypes, true);
                $difference = $score === null ? null : (int) $score - $goals->count();
                $consistent = $difference === 0 || ($shootout && $difference === 1);
                $line[$side] = ! $available || ! $consistent || $period > $lastPeriod ? null
                    : ($line['label'] === 'SO' ? $difference : $goals->where('period', $period)->count());
            }
            $periods[] = $line;
        }

        return ['plays' => $plays, 'shots' => $shots, 'map_events' => $mapEvents, 'events' => $events,
            'plays_available' => $available, 'events_available' => $available, 'period_scores' => $periods];
    }

    /** @param array<string,array<string,mixed>> $teams @return array<int,array<string,mixed>> */
    private function comparison(array $teams): array
    {
        return collect(['sog' => 'Shots on goal', 'sat' => 'Shot attempts', 'hits' => 'Hits', 'blocks' => 'Blocks', 'pim' => 'PIM'])
            ->map(fn ($label, $key): array => ['label' => $label, 'away' => $teams['away'][$key] ?? null, 'home' => $teams['home'][$key] ?? null])->values()->all();
    }

    /** @param array<string,array<string,mixed>> $teams */
    private function recap(array $teams): ?string
    {
        if ($teams['away']['score'] === null || $teams['home']['score'] === null || $teams['away']['score'] === $teams['home']['score']) {
            return null;
        }
        $winner = $teams['away']['score'] > $teams['home']['score'] ? 'away' : 'home';
        $loser = $winner === 'away' ? 'home' : 'away';

        return $teams[$winner]['team_abbrev'].' defeated '.$teams[$loser]['team_abbrev'].' '.$teams[$winner]['score'].'–'.$teams[$loser]['score'].'.';
    }

    /** Present live facts exclusively from cached provider JSON.
     * @param array<string,mixed> $provider @return array<string,mixed>
     */
    public function livePayload(int $gameId, array $provider): array
    {
        $game = $provider['game'];
        $box = $provider['boxscore'];
        $state = strtoupper((string) $game['game_state']);
        $final = in_array($state, ['OFF', 'FINAL'], true);
        $pregame = in_array($state, ['', 'FUT', 'PRE', 'PPD', 'CNCL'], true);
        $teams = [];
        foreach (['away', 'home'] as $side) {
            $rows = collect();
            foreach (['forwards', 'defense', 'goalies'] as $group) {
                foreach (data_get($box, 'playerByGameStats.'.$side.'Team.'.$group, []) as $row) {
                    $rows->push(['id' => $row['playerId'] ?? null, 'name' => data_get($row, 'name.default'),
                        'position' => $group === 'goalies' ? 'G' : ($row['position'] ?? null),
                        'goals' => $row['goals'] ?? null, 'assists' => $row['assists'] ?? null, 'points' => $row['points'] ?? null,
                        'sog' => $row['sog'] ?? null, 'toi' => $row['toi'] ?? null,
                        'saves' => $row['saves'] ?? (isset($row['shotsAgainst'], $row['goalsAgainst'])
                            ? max(0, (int) $row['shotsAgainst'] - (int) $row['goalsAgainst']) : null),
                        'shots_against' => $row['shotsAgainst'] ?? null,
                        'hits' => $row['hits'] ?? null, 'blocks' => $row['blockedShots'] ?? null, 'pim' => $row['pim'] ?? null,
                        'goals_against' => $row['goalsAgainst'] ?? null]);
                }
            }
            $teams[$side] = [...$game[$side], 'form' => null, 'boxscore' => $rows->all()];
            foreach (['hits', 'blocks', 'pim'] as $metric) {
                $known = $rows->filter(fn ($row): bool => $row[$metric] !== null);
                $teams[$side][$metric] = $known->isEmpty() ? null : $known->sum($metric);
            }
        }
        $names = collect($provider['roster'] ?? [])->mapWithKeys(fn ($row): array => [
            $row['playerId'] => trim(data_get($row, 'firstName.default', '').' '.data_get($row, 'lastName.default', '')),
        ]);
        $timeline = $this->timeline($provider['plays'] ?? [], $teams, $names,
            (bool) ($provider['events_available'] ?? false), data_get($box, 'periodDescriptor.number'), data_get($box, 'periodDescriptor.periodType'));
        foreach (['away', 'home'] as $side) {
            // Count every attempt, including unlocated shots; shootouts are not SAT.
            $teams[$side]['sat'] = ! $timeline['plays_available'] ? null : collect($timeline['plays'])
                ->where('side', $side)->where('period_type', '!=', 'SO')
                ->whereIn('type', ['goal', 'shot-on-goal', 'missed-shot', 'blocked-shot'])->count();
        }

        return ['game' => [...$game, ...$teams, ...$timeline, 'nhl_game_id' => $gameId, 'mode' => $final ? 'recap' : ($pregame ? 'preview' : 'live'),
            'status' => $final ? 'Final' : ($pregame ? ($state === 'PRE' ? 'Starting soon' : 'Preview') : 'Live'), 'venue' => data_get($box, 'venue.default'),
            'time_remaining' => data_get($box, 'clock.timeRemaining'), 'in_intermission' => data_get($box, 'clock.inIntermission'),
            'period_number' => data_get($box, 'periodDescriptor.number'), 'period_type' => data_get($box, 'periodDescriptor.periodType'),
            'prediction' => null, 'head_to_head' => [], 'comparison' => $this->comparison($teams),
            'recap' => $final ? $this->recap($teams) : null]];
    }
}
