<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\NhlPropHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Serve requested-line SOG history without preparing predictions or sources. */
class NhlPropHistoryController extends Controller
{
    /** Validate a bounded, single-game research batch using existing partner authorization. */
    public function __invoke(Request $request, NhlPropHistory $history): JsonResponse
    {
        $input = $request->validate([
            'nhl_game_id' => ['required', 'integer', 'min:1'],
            'as_of' => ['sometimes', 'required', 'date', 'regex:/(Z|[+-]\d{2}:\d{2})$/', 'before_or_equal:now'],
            'windows' => ['sometimes', 'required', 'array', 'min:1', 'max:3'],
            'windows.*' => ['required', 'integer', 'distinct', Rule::in([5, 10, 20])],
            'selections' => ['required', 'array', 'min:1', 'max:20'],
            'selections.*' => ['required', 'array:selection_id,subject_type,nhl_player_id,market_key,unit,selection_key,line,period_key,includes_overtime,includes_shootout,participation_rule'],
            'selections.*.selection_id' => ['required', 'string', 'max:64', 'distinct', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'selections.*.subject_type' => ['required', Rule::in(['player'])],
            'selections.*.nhl_player_id' => ['required', 'integer', 'min:1'],
            'selections.*.market_key' => ['required', Rule::in(['player_shots_on_goal'])],
            'selections.*.unit' => ['required', Rule::in(['shots_on_goal'])],
            'selections.*.selection_key' => ['required', Rule::in(['over', 'under'])],
            'selections.*.line' => ['required', 'numeric', 'min:0', 'max:1000', 'regex:/^\d{1,4}(\.\d{1,2})?$/'],
            'selections.*.period_key' => ['required', Rule::in(['full_game'])],
            'selections.*.includes_overtime' => ['required', 'boolean', 'accepted'],
            'selections.*.includes_shootout' => ['required', 'boolean', 'declined'],
            'selections.*.participation_rule' => ['required', Rule::in(['played'])],
        ]);

        return response()->json($history->build($input))->header('Cache-Control', 'private, no-store');
    }
}
