<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Add empty, global NHL preparation storage; deployment performs no statistical backfill. */
    public function up(): void
    {
        Schema::create('nhl_prepared_prediction_sources', function (Blueprint $table): void {
            $table->unsignedBigInteger('nhl_game_id')->primary();
            $table->uuid('revision');
            $table->timestampTz('changed_at');
        });
        Schema::create('nhl_prepared_prediction_builds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('model_run_id')->nullable()->constrained('nhl_model_runs')->nullOnDelete();
            $table->unsignedBigInteger('nhl_game_id')->nullable();
            $table->foreignId('reference_id')->nullable()->constrained('nhl_prepared_prediction_builds')->restrictOnDelete();
            $table->string('kind', 20);
            $table->char('scope_key', 64);
            $table->char('definition_hash', 64);
            $table->char('source_signature', 64);
            $table->timestampTz('source_cutoff_at');
            $table->string('season_id', 8);
            $table->string('status', 20)->default('queued');
            $table->boolean('stale')->default(false);
            $table->string('phase', 30)->default('queued');
            $table->unsignedInteger('cursor')->default(0);
            $table->unsignedInteger('total')->nullable();
            $table->uuid('claim_token')->nullable();
            $table->timestampTz('lease_expires_at')->nullable();
            $table->json('checkpoint')->nullable();
            $table->json('metadata')->nullable();
            $table->text('last_error')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();
            $table->unique(['scope_key', 'source_signature'], 'nhl_prepared_build_identity');
            $table->index(['model_run_id', 'kind', 'status', 'stale'], 'nhl_prepared_build_readiness');
            $table->index(['nhl_game_id', 'model_run_id', 'kind'], 'nhl_prepared_game_builds');
        });
        Schema::create('nhl_prepared_prediction_components', function (Blueprint $table): void {
            $table->char('hash', 64)->primary();
            $table->text('payload');
            $table->unsignedInteger('bytes');
            $table->timestampTz('created_at');
        });
        Schema::create('nhl_prepared_prediction_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('build_id')->constrained('nhl_prepared_prediction_builds')->cascadeOnDelete();
            $table->string('role', 30);
            $table->char('slot', 64);
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->unsignedBigInteger('source_game_id')->nullable();
            $table->timestampTz('boundary')->nullable();
            $table->unsignedInteger('part');
            $table->boolean('verified')->default(false);
            $table->char('component_hash', 64);
            $table->foreign('component_hash')->references('hash')->on('nhl_prepared_prediction_components')->restrictOnDelete();
            $table->unique(['build_id', 'role', 'slot', 'part'], 'nhl_prepared_component_link');
            $table->index(['role', 'slot'], 'nhl_prepared_shared_fact');
            $table->index(['role', 'entity_id', 'boundary'], 'nhl_prepared_entity_boundary');
        });
    }

    /** Remove only this PR's additive preparation storage. */
    public function down(): void
    {
        Schema::dropIfExists('nhl_prepared_prediction_links');
        Schema::dropIfExists('nhl_prepared_prediction_components');
        Schema::dropIfExists('nhl_prepared_prediction_builds');
        Schema::dropIfExists('nhl_prepared_prediction_sources');
    }
};
