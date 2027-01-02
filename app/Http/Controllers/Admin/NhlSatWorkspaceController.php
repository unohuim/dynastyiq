<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\NhlModelRun;
use App\Models\NhlPregameContextRun;
use App\Services\NhlPregameContextOrchestrator;
use App\Services\NhlSatPregameWorkspace;
use App\Services\NhlPregameWorkstreams;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Pilot-only controls for the shared Pregame workspace; prediction sources stay model-owned. */
class NhlSatWorkspaceController extends Controller
{
    /** Read only the last published summary, including an honest cold-cache state. */
    public function health(NhlSatPregameWorkspace $workspace): JsonResponse
    {
        return response()->json($workspace->payload());
    }

    /** Explicit, model-scoped preparation controls; reader cutover remains parity-gated. */
    public function preparedInputs(Request $request, NhlModelRun $model, \App\Services\NhlPreparedPredictionInputs $inputs): JsonResponse
    {
        abort_unless($model->model_family === NhlModelRun::FAMILY_SAT && $model->workflow_stage === NhlModelRun::STAGE_TRAINING, 404);
        $values = $request->validate(['build_enabled' => ['required', 'boolean'],
            'mode' => ['required', Rule::in(['legacy', 'shadow', 'prepared'])], 'retry' => ['sometimes', 'boolean'],
            'prepare_test' => ['sometimes', 'boolean']]);
        $inputs->configure($model, (bool) $values['build_enabled'], $values['mode'], $request->boolean('retry'), $request->boolean('prepare_test'));

        return response()->json(['message' => 'Prediction input settings updated.', 'prepared_inputs' => $inputs->summary($model->fresh())]);
    }

    /** Read worker and task activity independently of the historical health audit. */
    public function activity(Request $request, NhlSatPregameWorkspace $workspace): JsonResponse
    {
        $values = $request->validate(['timing_run_id' => ['sometimes', 'integer', 'min:1'], 'timing_page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);

        return response()->json($workspace->activity(
            isset($values['timing_run_id']) ? (int) $values['timing_run_id'] : null,
            (int) ($values['timing_page'] ?? 1)
        ));
    }

    /** Explicitly request a coalesced summary audit without rebuilding context or blocking this response. */
    public function refreshHealth(NhlSatPregameWorkspace $workspace): JsonResponse
    {
        $pilot = $workspace->pilot();
        abort_if($pilot === null, 409, 'Sep2026 pilot source is unavailable.');
        $queued = $workspace->queueHealthRefresh($pilot, true);

        return response()->json(['message' => $queued ? 'Pregame health refresh queued.' : 'Pregame health refresh is already queued or running.'], 202);
    }

    /** Replace a specifically confirmed older pilot repair through the existing Stop and repair pathways. */
    public function replace(Request $request, NhlSatPregameWorkspace $workspace, NhlPregameWorkstreams $workstreams): JsonResponse
    {
        $input = $request->validate(['run_id' => ['required', 'integer', 'min:1'], 'confirmed' => ['required', 'accepted']]);
        $pilot = $workspace->pilot();
        abort_if($pilot === null, 409, 'Sep2026 pilot source is unavailable.');
        $run = $workstreams->replaceOutdated($pilot, (int) $input['run_id'], (int) $request->user()->id);

        return response()->json(['message' => 'Replacement repair queued. Committed context is retained.',
            'progress' => $workspace->progress($run)], 202);
    }

    /** Queue only missing Train/Test context for the uniquely selected historical pilot. */
    public function repair(Request $request, NhlSatPregameWorkspace $workspace, NhlPregameContextOrchestrator $orchestrator): JsonResponse
    {
        $pilot = $workspace->pilot();
        abort_if($pilot === null, 409, 'Sep2026 pilot source is unavailable.');
        $input = $request->validate(['area' => ['nullable', Rule::in(array_keys(NhlPregameWorkstreams::AREAS))],
            'game_id' => ['nullable', 'integer', 'min:1'],
            'data_game_id' => ['nullable', 'integer', 'min:1', 'required_with:data_source_id,health_checked_at,data_layer'],
            'data_source_id' => ['nullable', 'integer', 'min:1', 'required_with:data_game_id'],
            'data_layer' => ['nullable', Rule::in(['sources', 'inputs', 'calculated', 'stored'])],
            'health_checked_at' => ['nullable', 'string', 'max:80', 'required_with:data_game_id'],
            'issue_code' => ['nullable', Rule::in(array_keys(\App\Services\NhlPregameSourceRepairs::definitions()))],
            'hygiene_game_id' => ['nullable', 'integer', 'min:1', 'required_with:hygiene_checked_at'],
            'hygiene_checked_at' => ['nullable', 'string', 'max:80', 'required_with:hygiene_game_id'],
            'run_id' => ['required_with:issue_code', 'integer', 'min:1']]);
        if (isset($input['hygiene_game_id'])) {
            abort_if(isset($input['data_game_id']) || isset($input['issue_code']) || isset($input['run_id'])
                || isset($input['area']) || isset($input['game_id']), 422, 'Choose one repair scope.');
            $saved = $workspace->healthCache()->get($workspace->healthKey($pilot), []);
            $partial = $workspace->healthCache()->get($workspace->healthKey($pilot).':hygiene');
            $evidence = is_array($partial) && ($partial['checked_at'] ?? '') > ($saved['counts_checked_at'] ?? '')
                ? $partial : data_get($saved, 'data_health.hygiene', []);
            abort_unless(($evidence['checked_at'] ?? $saved['counts_checked_at'] ?? null) === $input['hygiene_checked_at'], 409, 'The hygiene assessment changed. Refresh before confirming.');
            $candidate = collect($evidence['repairs'] ?? [])->first(fn ($row): bool =>
                (int) $row['game_id'] === (int) $input['hygiene_game_id'] && (int) $row['source_model_id'] === (int) $pilot->id);
            abort_if($candidate === null, 409, 'No supported pilot repair is recorded for this game. Repair source blockers first.');
            $run = app(NhlPregameWorkstreams::class)->repair(
                $pilot,
                $request->user()?->id,
                [(int) $input['hygiene_game_id']],
                hygiene: true
            );

            return response()->json(['message' => 'Pregame values repair queued for this game. Existing inputs and source ownership are retained.',
                'progress' => $workspace->progress($run)], 202);
        }
        if (isset($input['data_game_id'])) {
            abort_if(isset($input['area']) || isset($input['game_id']) || isset($input['issue_code']) || isset($input['run_id']), 422, 'Choose one repair scope.');
            $layer = $input['data_layer'] ?? 'stored';
            $source = $workspace->completenessRepairSource((int) $input['data_game_id'], (int) $input['data_source_id'], $input['health_checked_at'], $layer);
            $game = DB::table('nhl_games')->where('nhl_game_id', $input['data_game_id'])->where('game_type', 2)
                ->whereIn('game_state', ['OFF', 'FINAL'])->first();
            abort_if($game === null, 409, 'This game is no longer eligible for historical context repair.');
            if ($layer === 'sources') {
                $import = $workspace->queueSourceRepair((int) $game->nhl_game_id, (int) $source->id, $request->user()?->id);

                return response()->json(['message' => 'Full source import queued for this game. Progress stays in Source data.',
                    'source_import_id' => (int) $import->id], 202);
            }
            $run = $orchestrator->queueBackfill([(string) $game->season_id], (int) $source->id, $request->user()?->id, [
                'game_ids' => [(int) $game->nhl_game_id], 'only_missing' => false, 'source_preflight' => true,
                'trigger' => 'manual_completeness_repair', 'train_season_ids' => array_map('strval', $source->train_season_ids ?? []),
                'context_version' => \App\Services\NhlPregameContextBuilder::VERSION,
                'pipeline_version' => NhlPregameContextOrchestrator::CHECKPOINT_PIPELINE,
            ]);

            return response()->json(['message' => 'Context rebuild queued for this game only. Source blockers remain visible if imports need repair.',
                'progress' => $workspace->progress($run)], 202);
        }
        if (isset($input['issue_code'])) {
            abort_if(isset($input['area']) || isset($input['game_id']), 422, 'Choose one repair scope.');
            $latest = NhlPregameContextRun::latestForModel((int) $pilot->id);
            abort_unless($latest !== null && (int) $latest->id === (int) $input['run_id'], 409, 'The current run changed. Refresh the diagnoses before repairing.');
            abort_if(
                in_array($latest->status, ['queued', 'running', 'pausing', 'paused'], true),
                409,
                'Finish or stop the current run before starting this repair. Replace an outdated repair using its confirmation control.'
            );
            $diagnosis = collect(app(\App\Services\NhlPregameSourceRepairs::class)->diagnoses($latest))->firstWhere('code', $input['issue_code']);
            abort_if($diagnosis === null, 409, 'This issue is no longer recorded. Refresh the health check.');
            $run = app(NhlPregameWorkstreams::class)->repair($pilot, $request->user()?->id, $diagnosis['game_ids'], expectedRunId: (int) $latest->id);

            return response()->json(['message' => 'Targeted source repair queued. Source verification and context rebuilding follow the import.',
                'progress' => $workspace->progress($run)], 202);
        }
        if (isset($input['game_id'])) {
            $latest = NhlPregameContextRun::latestForModel((int) $pilot->id);
            $failed = $latest === null ? null : DB::table('nhl_pregame_context_run_games')->where('run_id', $latest->id)
                ->where('nhl_game_id', $input['game_id'])->whereIn('state', ['blocked', 'failed'])->first();
            abort_if($failed === null, 422, 'Choose a failed game from this pilot repair.');
            if (in_array($latest->status, ['queued', 'running', 'pausing', 'paused'], true)) {
                abort(422, 'Retry this game after the current repair settles.');
            }
        }
        $run = isset($input['game_id']) ? app(NhlPregameWorkstreams::class)->repair($pilot, $request->user()?->id, [(int) $input['game_id']])
            : (isset($input['area']) ? app(NhlPregameWorkstreams::class)->repairArea($pilot, $input['area'], $request->user()?->id)
            : app(NhlPregameWorkstreams::class)->repair($pilot, $request->user()?->id));

        return response()->json(['message' => 'Queued missing Train and Test context repair. Source blockers will be listed by game.',
            'progress' => $workspace->progress($run)], 202);
    }

    /** Assign six independently schedulable area limits without changing Horizon process counts. */
    public function goals(Request $request, NhlSatPregameWorkspace $workspace, NhlPregameWorkstreams $workstreams): JsonResponse
    {
        $rules = ['areas' => ['required', 'array:'.implode(',', array_keys(NhlPregameWorkstreams::AREAS))],
            'hygiene' => ['sometimes', 'boolean'], 'hygiene_start' => ['sometimes', 'boolean']];
        foreach (NhlPregameWorkstreams::AREAS as $area => $name) {
            $rules['areas.'.$area] = ['required', 'integer', 'between:0,25'];
        }
        $input = $request->validate($rules);
        $pilot = $workspace->pilot();
        abort_if($pilot === null, 409, 'Sep2026 pilot source is unavailable.');
        $limits = array_map('intval', $input['areas']);
        if ($request->boolean('hygiene')) {
            $workstreams->configureHygiene($pilot, $limits, $request->boolean('hygiene_start'));
        } else {
            $workstreams->allocate($pilot, $limits);
        }

        return response()->json(['message' => 'Area allocations updated. Claimed tasks finish their current page; new assignments use these limits.', 'areas' => $limits]);
    }

    /** Change claim concurrency for the pilot without provisioning or stopping Horizon workers. */
    public function workers(Request $request, NhlSatPregameWorkspace $workspace): JsonResponse
    {
        $input = $request->validate(['league' => ['required', 'integer', 'between:1,25'],
            'context' => ['required', 'integer', 'between:1,25']]);
        if ($input['league'] + $input['context'] > 25) {
            throw ValidationException::withMessages(['league' => 'Use at most 25 combined concurrent claims.']);
        }
        $pilot = $workspace->pilot();
        abort_if($pilot === null, 409, 'Sep2026 pilot source is unavailable.');
        DB::transaction(function () use ($pilot, $input): void {
            $model = NhlModelRun::query()->lockForUpdate()->findOrFail($pilot->id);
            abort_unless(NhlSatPregameWorkspace::isPilot($model), 409, 'Pilot source changed. Reload before saving.');
            $config = $model->run_config ?? [];
            $config['pregame_workspace'] = ['league' => (int) $input['league'], 'context' => (int) $input['context']];
            $model->update(['run_config' => $config]);
            $run = NhlPregameContextRun::query()->where('model_run_id', $model->id)
                ->whereIn('status', ['queued', 'running', 'pausing', 'paused'])->orderByDesc('id')->lockForUpdate()->first();
            if ($run !== null) {
                $options = $run->options ?? [];
                $options['workspace_concurrency'] = $config['pregame_workspace'];
                $run->update(['options' => $options]);
            }
        });

        return response()->json(['message' => 'Sep2026 claim limits updated. Existing claims will finish normally.', 'limits' => $input]);
    }

    /** Inspect persisted pilot metrics only; a read never runs calculations or creates context. */
    public function inspect(Request $request, NhlSatPregameWorkspace $workspace): JsonResponse
    {
        $input = $request->validate(['game_id' => ['required', 'integer', 'min:1'],
            'entity' => ['required', Rule::in(['team', 'player'])],
            'metric' => ['nullable', 'string', Rule::in(['sog', 'sog_per_game', 'sog_per_60', 'trends'])]]);

        if (($input['metric'] ?? null) === 'trends') {
            return response()->json(['contexts' => [], 'metrics' => [], 'truncated' => false, 'source_models' => [],
                'player_trends' => app(\App\Services\NhlPlayerPregameTrends::class)->inspect((int) $input['game_id'])])->header('Cache-Control', 'no-store');
        }

        return response()->json($workspace->inspect((int) $input['game_id'], $input['entity'], $input['metric'] ?? null))
            ->header('Cache-Control', 'no-store');
    }

    /** Retry this optional game only; core inputs and historical snapshots are never rebuilt. */
    public function repairTrends(Request $request): JsonResponse
    {
        $values = $request->validate(['game_id' => ['required', 'integer', 'exists:nhl_games,nhl_game_id'],
            'version' => ['sometimes', 'required', 'string', \Illuminate\Validation\Rule::in(\App\Services\NhlPlayerPregameTrends::VERSIONS)]]);
        abort_unless(app(\App\Services\NhlPlayerPregameTrends::class)->available(), 409, 'Install the optional player-trend migration first.');
        abort_unless(DB::table('nhl_games')->where('nhl_game_id', $values['game_id'])->where('game_type', 2)->exists(), 422, 'Choose a regular-season game.');
        $cutoff = DB::table(\App\Services\NhlPlayerPregameTrends::TABLE)->where('nhl_game_id', $values['game_id'])
            ->where('version', $values['version'] ?? \App\Services\NhlPlayerPregameTrends::VERSION)->max('source_cutoff_at');
        \App\Jobs\QueueNhlPlayerPregameTrendsJob::dispatch((int) $values['game_id'], $cutoff ?? now('UTC')->toIso8601String(), true, $values['version'] ?? null);

        return response()->json(['message' => 'Optional player trends queued for this game. Prediction inputs are unchanged.'], 202);
    }
}
