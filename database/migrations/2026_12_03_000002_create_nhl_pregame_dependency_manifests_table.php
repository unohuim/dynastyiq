<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Store compact source lineage, not another copy of pregame statistics. */
    public function up(): void
    {
        Schema::create('nhl_pregame_dependency_manifests', function (Blueprint $table): void {
            $table->id();
            $table->string('manifest_key', 64)->unique();
            $table->unsignedBigInteger('model_run_id')->index();
            $table->unsignedBigInteger('run_id')->nullable();
            $table->string('entity_type', 24);
            $table->unsignedBigInteger('entity_id');
            $table->unsignedBigInteger('nhl_game_id')->index();
            $table->date('game_date');
            $table->timestamp('source_cutoff_at');
            $table->string('definition_hash', 64);
            $table->string('context_signature', 64);
            $table->jsonb('source_game_ids');
            $table->jsonb('windows');
            $table->jsonb('calculated_windows');
            $table->jsonb('entity_ids')->nullable();
            $table->timestamp('calculated_at')->nullable();
            $table->boolean('is_stale')->default(false);
            $table->timestamps();
            $table->index(['model_run_id', 'entity_type', 'source_cutoff_at'], 'nhl_pregame_dependency_population');
            $table->index(['model_run_id', 'is_stale', 'game_date', 'id'], 'nhl_pregame_dependency_waiting');
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX nhl_pregame_dependency_sources ON nhl_pregame_dependency_manifests USING GIN (source_game_ids jsonb_path_ops)');
        }
    }

    /** Remove only dependency evidence; canonical context and results remain. */
    public function down(): void
    {
        Schema::dropIfExists('nhl_pregame_dependency_manifests');
    }
};
