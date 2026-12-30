<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\NhlResearchFacts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Expose published global sports facts; partner reads never run detectors. */
class NhlResearchFactsController extends Controller
{
    /** Read a stable-watermark current-facts page. */
    public function index(Request $request, NhlResearchFacts $facts): JsonResponse
    {
        return $this->respond($request, $facts, false);
    }

    /** Read immutable changes and return a resumable scope-bound cursor. */
    public function changes(Request $request, NhlResearchFacts $facts): JsonResponse
    {
        return $this->respond($request, $facts, true);
    }

    /** Validate both read surfaces under their shared statistics scope. */
    private function respond(Request $request, NhlResearchFacts $facts, bool $changes): JsonResponse
    {
        $input = $request->validate([
            'nhl_game_id' => ['required', 'integer', 'min:1'],
            'producer' => ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_.-]*$/'],
            'limit' => ['sometimes', 'required', 'integer', 'min:1', 'max:200'],
            'cursor' => ['sometimes', 'required', 'string', 'max:2048'],
        ]);

        return response()->json($facts->read($input, $changes))->header('Cache-Control', 'private, no-store');
    }
}
