<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AutomationCommand;
use App\Models\AutomationExecution;
use App\Models\AutomationCommandVersion;
use App\Models\AutomationBinding;
use App\Services\AutomationControlCentre;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Global admin command catalogue. Every endpoint enforces its own domain ability. */
class AutomationCommandController extends Controller
{
    /** Availability is feature-local while a deployment awaits its migration. */
    private function authorize(string $action, AutomationControlCentre $centre): void
    {
        Gate::authorize('automation-commands-'.$action);
        abort_unless($centre->available(), 503, 'Run the automation control centre migration first.');
    }

    /** Read saved catalogue summaries, runner observations and a bounded history page. */
    public function index(Request $request, AutomationControlCentre $centre): JsonResponse
    {
        $this->authorize('view', $centre);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1'], 'command_id' => ['nullable', 'integer']]);
        $commands = AutomationCommand::orderBy('name')->limit(100)->get()->map(function ($command) use ($centre): array {
            $definition = $centre->version($command)->definition;

            return [...$command->only(['id', 'name', 'enabled', 'version']),
                'discord' => AutomationBinding::where('command_id', $command->id)->whereNull('retired_at')->first()?->only(['slash_name', 'enabled', 'registered_id', 'registration_error']),
                ...collect($definition)->only(['description', 'runner', 'target', 'requires_approval', 'parameters', 'safe_retry', 'cancellable'])->all()];
        });
        $history = AutomationExecution::when($request->filled('command_id'), fn ($query) => $query->where('command_id', $request->integer('command_id')))
            ->orderByDesc('id')->paginate(25)->through(fn ($row) => $centre->executionPayload($row));

        return response()->json(['commands' => $commands, 'runners' => $centre->runners(), 'executions' => $history,
            'permissions' => collect(['view', 'edit', 'run', 'approve', 'cancel', 'output'])->mapWithKeys(fn ($action) => [$action => Gate::allows('automation-commands-'.$action)])])
            ->header('Cache-Control', 'private, no-store');
    }

    /** Only editors may fetch terminal text, without exposing it in general history. */
    public function show(AutomationCommand $command, AutomationControlCentre $centre): JsonResponse
    {
        $this->authorize('edit', $centre);

        return response()->json(['id' => $command->id, 'version' => $command->version, 'definition' => $centre->version($command)->definition])->header('Cache-Control', 'private, no-store');
    }

    /** Creating a command never registers Discord commands or starts a process. */
    public function store(Request $request, AutomationControlCentre $centre): JsonResponse
    {
        $this->authorize('edit', $centre);
        $command = $centre->save($centre->definition($request->all()), $request->user());

        return response()->json(['id' => $command->id, 'version' => $command->version], 201);
    }

    /** Optimistic version admission avoids overwriting another administrator's editor. */
    public function update(Request $request, AutomationCommand $command, AutomationControlCentre $centre): JsonResponse
    {
        $this->authorize('edit', $centre);
        $request->validate(['version' => ['required', 'integer']]);
        abort_unless($request->integer('version') === $command->version, 409, 'This command changed. Reload it before saving.');
        $command = $centre->save($centre->definition($request->all(), $command->id), $request->user(), $command);

        return response()->json(['id' => $command->id, 'version' => $command->version]);
    }

    /** Queue an immutable invocation; no terminal code is accepted by this endpoint. */
    public function run(Request $request, AutomationCommand $command, AutomationControlCentre $centre): JsonResponse
    {
        $this->authorize('run', $centre);
        $data = $request->validate(['inputs' => ['present', 'array'], 'request_id' => ['required', 'uuid'],
            'version' => ['required', 'integer'], 'confirmation' => ['required', Rule::in(['RUN'])]]);
        abort_unless($data['version'] === $command->version, 409, 'The command changed. Preview the current version before running.');
        $row = $centre->admit($command, $request->user(), $data['inputs'], $data['request_id']);

        return response()->json($centre->executionPayload($row), 202);
    }

    /** Output inspection includes immutable configuration metadata but never terminal text. */
    public function execution(AutomationExecution $execution, AutomationControlCentre $centre): JsonResponse
    {
        $this->authorize('output', $centre);

        $payload = $centre->executionPayload($execution, true);
        if (Gate::allows('automation-commands-approve') || Gate::allows('automation-commands-edit')) {
            $payload['terminal_preview'] = AutomationCommandVersion::findOrFail($execution->version_id)->definition['terminal'];
        }

        return response()->json($payload)->header('Cache-Control', 'private, no-store');
    }

    /** Explicit approval/cancellation/retry/reconciliation, each with separate authority. */
    public function control(Request $request, AutomationExecution $execution, AutomationControlCentre $centre): JsonResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['approve', 'cancel', 'retry', 'reconcile', 'resolve'])],
            'request_id' => ['required_if:action,retry', 'uuid'], 'confirmation' => ['required', Rule::in(['CONFIRM'])],
            'resolved_status' => ['required_if:action,resolve', Rule::in(['succeeded', 'failed', 'cancelled'])],
            'inspection_note' => ['required_if:action,resolve', 'string', 'min:10', 'max:500']]);
        $ability = match ($data['action']) {
            'approve' => 'approve', 'cancel' => 'cancel', 'retry' => 'run', default => 'approve'
        };
        $this->authorize($ability, $centre);
        $row = $centre->control(
            $execution,
            $data['action'],
            $request->user(),
            $data['request_id'] ?? null,
            ['status' => $data['resolved_status'] ?? null, 'note' => $data['inspection_note'] ?? null]
        );

        return response()->json($centre->executionPayload($row), $data['action'] === 'retry' ? 202 : 200);
    }
}
