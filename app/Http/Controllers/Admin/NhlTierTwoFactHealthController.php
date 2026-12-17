<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\NhlSatPregameWorkspace;
use App\Services\NhlTierTwoFactAudit;
use App\Services\NhlTierTwoFactHealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Existing super-admin middleware protects shared summarized-fact maintenance. */
class NhlTierTwoFactHealthController extends Controller
{
    /** Persisted repairs are independent of the selected drawer and health assessment generation. */
    public function gameRepairs(\App\Services\NhlPregameSourceRepairs $repairs): JsonResponse
    {
        return response()->json(['games' => $repairs->gameRepairRows()]);
    }

    /** Explicitly re-import a completed inventory game, then verify its Tier 1 and Tier 2 evidence. */
    public function reimport(Request $request, NhlSatPregameWorkspace $workspace): JsonResponse
    {
        return $this->admitGameRepair($request, $workspace, false);
    }

    /** One operator action delegates source checking and repair selection to workers. */
    public function automaticRepair(Request $request, NhlSatPregameWorkspace $workspace): JsonResponse
    {
        return $this->admitGameRepair($request, $workspace, true);
    }

    /** Confirm prepared upstream evidence and wake the existing game-scoped Pregame calculation. */
    public function recalculatePregame(Request $request, NhlSatPregameWorkspace $workspace): JsonResponse
    {
        $input = $request->validate(['season' => $this->rules()['season'], 'game_id' => ['required', 'integer', 'min:1'],
            'confirmed' => ['required', 'accepted'], 'evidence_token' => ['required', 'string', 'size:64']]);
        $gameId = (int) $input['game_id'];
        $inventory = $this->inventory($input['season']);
        abort_unless(in_array($gameId, array_map('intval', $inventory[$input['season']]), true),
            422, 'Choose a game in this shared season inventory.');
        abort_unless(DB::table('nhl_games')->where('nhl_game_id', $gameId)->where('season_id', $input['season'])
            ->where('game_type', 2)->whereIn('game_state', ['FINAL', 'OFF'])->exists(), 409, 'Choose a completed inventory game.');
        $pilot = $workspace->pilot();
        abort_if($pilot === null, 409, 'The historical Pregame source is unavailable.');
        $evidence = $workspace->prerequisiteEvidence($input['season'], $gameId);
        abort_unless(hash_equals($evidence['evidence_token'], $input['evidence_token']), 409, 'Saved checks changed. Refresh before recalculating.');
        abort_unless(count($evidence['checks']) === 10 && collect($evidence['checks'])->every('verified', true),
            409, 'Repair and verify Tier 1 and Tier 2 prerequisites first.');
        app(\App\Services\NhlPregameWorkstreams::class)->requestGameRepair($pilot, $gameId, (int) $request->user()->id);

        return response()->json(['message' => 'Pregame calculation accepted for this game.',
            ...$workspace->prerequisiteEvidence($input['season'], $gameId)], 202)->header('Cache-Control', 'no-store');
    }

    /** Preserve legacy explicit import admission while sharing its authorization and identity validation. */
    private function admitGameRepair(Request $request, NhlSatPregameWorkspace $workspace, bool $automatic): JsonResponse
    {
        $input = $request->validate([...$this->rules(), 'game_id' => ['required', 'integer', 'min:1'],
            'confirmed' => ['required', 'accepted'], 'player_id' => ['nullable', 'integer', 'min:1'],
            'event_id' => ['nullable', 'integer', 'min:0'], 'reason' => ['nullable', 'string', 'max:500']]);
        $gameId = (int) $input['game_id'];
        $inventory = $this->inventory($input['season']);
        abort_unless(in_array($gameId, array_map('intval', $inventory[$input['season']]), true), 422, 'Choose a game in this shared season inventory.');
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->where('game_type', 2)
            ->whereIn('game_state', ['FINAL', 'OFF'])->first();
        abort_unless($game && (string) $game->season_id === $input['season'], 409, 'The completed game scope changed. Refresh its findings.');
        $player = empty($input['player_id']) ? null : DB::table('players')->where('nhl_id', $input['player_id'])
            ->first(['nhl_id', 'first_name', 'last_name']);
        abort_if(! empty($input['player_id']) && ! $player, 422, 'Choose a known player.');
        if (isset($input['event_id'])) {
            abort_unless(DB::table('play_by_plays')->where('nhl_game_id', $gameId)->where('nhl_event_id', $input['event_id'])->exists(),
                422, 'Choose an event in this game.');
        }
        $pilot = $workspace->pilot();
        abort_if($pilot === null, 409, 'The shared Pregame source is unavailable.');
        $finding = ['fact_type' => $input['fact_type'], 'player_id' => $player ? (int) $player->nhl_id : null,
            'player_name' => $player ? trim($player->first_name.' '.$player->last_name) : null,
            'event_id' => isset($input['event_id']) ? (int) $input['event_id'] : null,
            'reason' => $input['reason'] ?? null];
        $run = $automatic
            ? app(\App\Services\NhlPregameSourceRepairs::class)->admitAutomaticRepair($gameId, (int) $pilot->id, (int) $request->user()->id, $finding)
            : $workspace->queueSourceRepair($gameId, (int) $pilot->id, (int) $request->user()->id, $finding);

        return response()->json(['message' => 'Game repair accepted. Follow its import and checks in Game Repairs.', 'import_run_id' => $run->id], 202);
    }

    /** Inspect stored event evidence on demand without auditing or repairing the game. */
    public function event(Request $request, NhlTierTwoFactAudit $audit): JsonResponse
    {
        $input = $request->validate([...$this->rules(), 'game_id' => ['required', 'integer', 'min:1'],
            'event_id' => ['required', 'integer', 'min:0'], 'player_id' => ['sometimes', 'integer', 'min:1']]);
        $inventory = $this->inventory($input['season']);
        abort_unless(in_array((int) $input['game_id'], array_map('intval', $inventory[$input['season']]), true),
            422, 'Choose a game in this shared season inventory.');

        return response()->json($audit->eventEvidence((int) $input['game_id'], (int) $input['event_id'],
            isset($input['player_id']) ? (int) $input['player_id'] : null));
    }

    /** Read published findings; resolve current focused identities only when explicitly requested. */
    public function index(Request $request, NhlTierTwoFactHealth $health): JsonResponse
    {
        $request->validate(['resolve_prerequisite' => ['sometimes', 'boolean']]);
        if ($request->boolean('resolve_prerequisite')) {
            $input = $request->validate(['season' => $this->rules()['season'], 'game_id' => ['required', 'integer', 'min:1']]);
            $inventory = $this->inventory($input['season']);
            $gameId = (int) $input['game_id'];
            abort_unless(in_array($gameId, array_map('intval', $inventory[$input['season']]), true),
                422, 'Choose a game in this shared season inventory.');

            return response()->json(app(NhlSatPregameWorkspace::class)->prerequisiteEvidence($input['season'], $gameId))
                ->header('Cache-Control', 'no-store');
        }
        $input = $request->validate([...$this->rules(), 'filter' => ['sometimes', Rule::in(['all', 'issues', 'missing', 'partial', 'quality', 'unchecked'])],
            'page' => ['sometimes', 'integer', 'min:1'], 'game_id' => ['sometimes', 'integer', 'min:1'],
            'player_id' => ['sometimes', 'integer', 'min:1'], 'include_exposure_players' => ['sometimes', 'boolean'],
            'event_id' => ['sometimes', 'integer', 'min:0'], 'play_by_play_id' => ['sometimes', 'integer', 'min:1'],
            'exposure_strength' => ['sometimes', Rule::in(['EV', 'PP', 'PK'])]]);
        $inventory = $this->inventory($input['season']);
        $gameId = isset($input['game_id']) ? (int) $input['game_id'] : null;
        abort_if($request->boolean('include_exposure_players') && $gameId === null, 422, 'Choose a focused game before resolving affected players.');
        abort_if($gameId !== null && ! in_array($gameId, array_map('intval', $inventory[$input['season']]), true),
            422, 'Choose a game in this shared season inventory.');

        $payload = $health->payload($input['season'], 2, $input['fact_type'], $input['filter'] ?? 'issues',
            (int) ($input['page'] ?? 1), $inventory[$input['season']], $gameId);
        if ($gameId !== null) {
            $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
            $player = isset($input['player_id']) ? DB::table('players')->where('nhl_id', $input['player_id'])->first(['nhl_id', 'first_name', 'last_name']) : null;
            $payload['focus'] = ['game_id' => $gameId, 'date' => $game?->game_date,
                'away' => $game?->away_team_abbrev, 'home' => $game?->home_team_abbrev,
                'player_id' => isset($input['player_id']) ? (int) $input['player_id'] : null,
                'player_name' => $player ? trim($player->first_name.' '.$player->last_name) : null];
            if ($request->boolean('include_exposure_players')) {
                $scope = ['player_id' => isset($input['player_id']) ? (int) $input['player_id'] : null,
                    'event_id' => isset($input['event_id']) ? (int) $input['event_id'] : null,
                    'play_by_play_id' => isset($input['play_by_play_id']) ? (int) $input['play_by_play_id'] : null,
                    'strength' => $input['exposure_strength'] ?? null];
                $payload['focus']['exposure_scope'] = $scope;
                $payload['focus']['affected_players'] = app(NhlTierTwoFactAudit::class)->exposurePlayers($gameId,
                    $scope['player_id'], $scope['event_id'], $scope['play_by_play_id'], $scope['strength']);
            }
        }

        return response()->json($payload);
    }

    /** Play/Pause controls the chosen dataset across exactly the displayed inventory seasons. */
    public function monitor(Request $request, NhlTierTwoFactHealth $health): JsonResponse
    {
        $input = $request->validate([...$this->rules(), 'enabled' => ['required', 'boolean']]);
        $inventory = $this->inventory($input['season']);
        $health->setEnabled($input['fact_type'], array_map('strval', array_keys($inventory)), 2, (bool) $input['enabled']);

        return response()->json(['message' => $input['enabled'] ? 'Fact monitoring enabled. Checks and supported repairs continue until paused.'
            : 'Fact monitoring paused. Claimed work will finish first.', 'tier_two' => $health->inventorySummary($inventory)]);
    }

    /** An explicit repair needs a current finding, game scope and confirmation. */
    public function repair(Request $request, NhlTierTwoFactHealth $health): JsonResponse
    {
        $input = $request->validate([...$this->rules(), 'game_id' => ['required', 'integer', 'min:1'],
            'checked_at' => ['required', 'date'], 'confirmed' => ['required', 'accepted']]);
        $inventory = $this->inventory($input['season']);
        abort_unless(in_array((int) $input['game_id'], array_map('intval', $inventory[$input['season']]), true), 422, 'Choose a game in this shared season inventory.');
        $repair = $health->admitRepair($input['season'], 2, $input['fact_type'], (int) $input['game_id'], $input['checked_at']);

        return response()->json(['message' => 'Fact repair accepted. Its result will be checked here.', 'repair' => $repair], 202);
    }

    /** The server owns season scope; clients cannot widen it to unrelated models. */
    private function inventory(string $season): array
    {
        $inventory = app(NhlSatPregameWorkspace::class)->tierOneInventory();
        abort_unless($inventory !== null && array_key_exists($season, $inventory), 409, 'The shared game inventory is unavailable or changed. Refresh Pregame health.');

        return $inventory;
    }

    /** Scope and dataset identifiers never come from free-form SQL or table names. */
    private function rules(): array
    {
        return ['season' => ['required', 'string', 'regex:/^20\d{2}20\d{2}$/'],
            'fact_type' => ['required', Rule::in(NhlTierTwoFactHealth::TYPES)]];
    }
}
