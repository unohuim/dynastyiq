<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Store global sports facts independently of predictions and partner deliveries. */
    public function up(): void
    {
        Schema::create('nhl_research_fact_scopes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('nhl_game_id');
            $table->string('producer', 64);
            $table->unsignedBigInteger('generation')->default(0);
            $table->unsignedBigInteger('change_sequence')->default(0);
            $table->string('assessment_status', 16)->default('unassessed');
            $table->char('assessment_hash', 64)->nullable();
            $table->timestamp('last_assessed_at')->nullable();
            $table->timestamp('last_complete_at')->nullable();
            $table->timestamp('data_cutoff_at')->nullable();
            $table->string('source_version', 128)->nullable();
            $table->string('rule_version', 64)->nullable();
            $table->string('error_code', 80)->nullable();
            $table->timestamps();
            $table->unique(['nhl_game_id', 'producer'], 'nhl_research_scope_identity');
            $table->foreign('nhl_game_id')->references('nhl_game_id')->on('nhl_games')->restrictOnDelete();
        });

        Schema::create('nhl_research_facts', function (Blueprint $table): void {
            $table->id();
            $table->string('fact_id', 67)->unique();
            $table->foreignId('scope_id')->constrained('nhl_research_fact_scopes')->restrictOnDelete();
            $table->string('fact_key', 160);
            $table->string('kind', 64);
            $table->string('subject_type', 16);
            $table->unsignedBigInteger('nhl_subject_id');
            $table->unsignedBigInteger('revision')->default(0);
            $table->timestamps();
            $table->unique(['scope_id', 'fact_key'], 'nhl_research_fact_identity');
        });

        Schema::create('nhl_research_fact_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('scope_id')->constrained('nhl_research_fact_scopes')->restrictOnDelete();
            $table->foreignId('fact_record_id')->constrained('nhl_research_facts')->restrictOnDelete();
            $table->unsignedBigInteger('revision');
            $table->unsignedBigInteger('change_sequence');
            $table->string('state', 16);
            $table->string('change_type', 16);
            $table->string('reason', 80)->nullable();
            $table->json('data');
            $table->char('content_hash', 64);
            $table->timestamp('data_cutoff_at');
            $table->string('source_version', 128);
            $table->string('rule_version', 64);
            $table->timestamp('recorded_at');
            $table->unique(['fact_record_id', 'revision'], 'nhl_research_revision_identity');
            $table->unique(['scope_id', 'change_sequence'], 'nhl_research_change_order');
        });
    }

    /** Remove only the new research registry, in dependency order. */
    public function down(): void
    {
        Schema::dropIfExists('nhl_research_fact_revisions');
        Schema::dropIfExists('nhl_research_facts');
        Schema::dropIfExists('nhl_research_fact_scopes');
    }
};
