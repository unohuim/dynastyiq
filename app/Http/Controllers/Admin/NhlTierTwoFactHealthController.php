<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\NhlSatPregameWorkspace;
use App\Services\NhlTierTwoFactHealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Existing super-admin middleware protects shared summarized-fact maintenance. */
class NhlTierTwoFactHealthController extends Controller
{
    /** Read only published evidence within the displayed shared game inventory. */
    public function index(Request $request, NhlTierTwoFactHealth $health): JsonResponse
    {
        $input = $request->validate([...$this->rules(), 'filter' => ['sometimes', Rule::in(['all', 'issues', 'missing', 'partial', 'quality', 'unchecked'])],
            'page' => ['sometimes', 'integer', 'min:1'], 'game_id' => ['sometimes', 'integer', 'min:1']]);
        $inventory = $this->inventory($input['season']);
        $gameId = isset($input['game_id']) ? (int) $input['game_id'] : null;
        abort_if($gameId !== null && ! in_array($gameId, array_map('intval', $inventory[$input['season']]), true),
            422, 'Choose a game in this shared season inventory.');

        return response()->json($health->payload($input['season'], 2, $input['fact_type'], $input['filter'] ?? 'issues',
            (int) ($input['page'] ?? 1), $inventory[$input['season']], $gameId));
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
