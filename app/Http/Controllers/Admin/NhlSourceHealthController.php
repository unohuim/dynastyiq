<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\NhlTierOneHealth;
use App\Services\NhlTierOneMonitoring;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Super-admin Tier 1 inspection and explicitly confirmed source repair. */
class NhlSourceHealthController extends Controller
{
    /** Persist Play/Pause for one source in one season or the displayed shared inventory. */
    public function monitor(Request $request, NhlTierOneMonitoring $monitoring): JsonResponse
    {
        $input = $request->validate([...$this->scopeRules(), 'workspace' => ['sometimes', 'boolean'],
            'all_seasons' => ['sometimes', 'boolean'], 'source' => ['required', Rule::in(NhlTierOneHealth::SOURCES)],
            'enabled' => ['required', 'boolean']]);
        $seasons = [$input['season']];
        if ($request->boolean('workspace')) {
            $this->workspaceIds($input['season'], (int) $input['game_type']);
            if ($request->boolean('all_seasons')) {
                $seasons = array_map('strval', array_keys(app(\App\Services\NhlSatPregameWorkspace::class)->tierOneInventory()));
            }
        } else {
            abort_if($request->boolean('all_seasons'), 422, 'All-seasons controls require the shared workspace scope.');
        }
        $monitoring->setEnabled($input['source'], $seasons, (int) $input['game_type'], (bool) $input['enabled']);

        return response()->json(['message' => $input['enabled']
            ? 'Source monitoring enabled. Checks continue until paused.'
            : 'Source monitoring paused. Any claimed batch will finish first.',
            'monitors' => $monitoring->summary($seasons, (int) $input['game_type'])]);
    }

    /** Serve published evidence only, without auditing sources in the HTTP request. */
    public function index(Request $request, NhlTierOneHealth $health): JsonResponse
    {
        $input = $request->validate([...$this->scopeRules(),
            'workspace' => ['sometimes', 'boolean'],
            'source' => ['nullable', Rule::in(NhlTierOneHealth::SOURCES)],
            'filter' => ['sometimes', Rule::in(['all', 'issues', 'missing', 'partial', 'quality', 'unchecked'])],
            'page' => ['sometimes', 'integer', 'min:1'], 'game_id' => ['sometimes', 'integer', 'min:1']]);
        $ids = $request->boolean('workspace') ? $this->workspaceIds($input['season'], (int) $input['game_type']) : null;
        $gameId = isset($input['game_id']) ? (int) $input['game_id'] : null;
        if ($gameId !== null) {
            $inScope = $ids === null ? DB::table('nhl_games')->where('nhl_game_id', $gameId)
                ->where('season_id', $input['season'])->where('game_type', $input['game_type'])->whereIn('game_state', ['OFF', 'FINAL'])->exists()
                : in_array($gameId, array_map('intval', $ids), true);
            abort_unless($inScope, 422, 'Choose a completed game in this season inventory.');
        }

        return response()->json($health->payload($input['season'], (int) $input['game_type'],
            $input['source'] ?? null, $input['filter'] ?? 'issues', (int) ($input['page'] ?? 1),
            $ids, $gameId));
    }

    /** Start or resume the selected assessment; this does not import any source. */
    public function assess(Request $request, NhlTierOneHealth $health): JsonResponse
    {
        $input = $request->validate([...$this->scopeRules(), 'restart' => ['sometimes', 'boolean'], 'workspace' => ['sometimes', 'boolean']]);
        if ($request->boolean('workspace')) {
            $this->workspaceIds($input['season'], (int) $input['game_type']);
        }

        return response()->json(['message' => 'Source assessment queued. Existing figures remain visible.',
            'assessment' => $health->begin($input['season'], (int) $input['game_type'], (bool) ($input['restart'] ?? false))], 202);
    }

    /** Workspace inspection stays inside the displayed shared regular-season inventory. */
    private function workspaceIds(string $season, int $type): array
    {
        $inventory = app(\App\Services\NhlSatPregameWorkspace::class)->tierOneInventory();
        abort_unless($type === 2 && isset($inventory[$season]), 409, 'The shared game scope is unavailable or changed. Refresh Pregame health before inspecting Tier 1.');

        return $inventory[$season];
    }

    /** Require both explicit confirmation and matching published game/source evidence. */
    public function repair(Request $request, NhlTierOneHealth $health): JsonResponse
    {
        $input = $request->validate([...$this->scopeRules(), 'assessment_id' => ['required', 'uuid'],
            'game_id' => ['required', 'integer', 'min:1'], 'source' => ['required', Rule::in(NhlTierOneHealth::REPAIRABLE)],
            'confirmed' => ['required', 'accepted']]);

        return response()->json(['message' => 'Source repair queued. Its result will be rechecked here.',
            'repair' => $health->repair($input['season'], (int) $input['game_type'], $input['assessment_id'],
                (int) $input['game_id'], $input['source'])], 202);
    }

    /** A season and game type define a bounded, model-independent inventory. */
    private function scopeRules(): array
    {
        return ['season' => ['bail', 'required', 'string', 'regex:/^20\d{2}20\d{2}$/', function (string $attribute, string $value, \Closure $fail): void {
            if ((int) substr($value, 4) !== (int) substr($value, 0, 4) + 1) {
                $fail('Choose a consecutive NHL season, such as 20262027.');
            }
        }],
            'game_type' => ['required', 'integer', Rule::in([1, 2, 3])]];
    }
}
