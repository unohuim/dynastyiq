<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\NhlDashboardPayload;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Serve the same public hockey dashboard for guests and signed-in users. */
class NhlDashboardController extends Controller
{
    /** Render news and local performance facts without invoking game predictions. */
    public function index(Request $request, NhlDashboardPayload $payload): Response
    {
        $input = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'top_games' => ['nullable', 'integer', 'in:5,10,20'],
            'top_start' => ['nullable', 'date_format:Y-m-d', 'required_with:top_end',
                'after_or_equal:'.now('America/Toronto')->subDays(120)->toDateString()],
            'top_end' => ['nullable', 'date_format:Y-m-d', 'required_with:top_start',
                'after_or_equal:top_start', 'before_or_equal:'.now('America/Toronto')->toDateString()],
        ]);

        return Inertia::render('Dashboard/Index', ['dashboard' => $payload->build(trim((string) ($input['q'] ?? '')), $input)]);
    }
}
