<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Store optional shared sports facts without extending prediction readiness. */
    public function up(): void
    {
        Schema::create('nhl_player_game_pregame_trends', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('nhl_game_id');
            $table->unsignedBigInteger('nhl_player_id');
            $table->unsignedBigInteger('team_id');
            $table->string('player_name');
            $table->timestampTz('source_cutoff_at');
            $table->string('version', 40);
            $table->char('cohort_hash', 64);
            $table->unsignedSmallInteger('cohort_size')->default(0);
            $table->timestampTz('admitted_at');
            $table->unsignedInteger('generation')->default(1);
            $table->unsignedSmallInteger('recoveries')->default(0);
            $table->timestampTz('queued_at');
            $table->timestampTz('dispatched_at')->nullable();
            $table->string('status', 20)->default('queued');
            $table->json('payload')->nullable();
            $table->char('source_hash', 64)->nullable();
            $table->uuid('lease_token')->nullable();
            $table->timestampTz('lease_expires_at')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->string('worker_host')->nullable();
            $table->unsignedInteger('worker_pid')->nullable();
            $table->text('last_error')->nullable();
            $table->timestampsTz();
            $table->unique(['nhl_game_id', 'nhl_player_id', 'source_cutoff_at', 'version'], 'nhl_player_trend_identity');
            $table->index(['nhl_game_id', 'version', 'source_cutoff_at', 'admitted_at'], 'nhl_player_trend_read');
            $table->index(['status', 'lease_expires_at'], 'nhl_player_trend_work');
            $table->foreign('nhl_game_id')->references('nhl_game_id')->on('nhl_games')->cascadeOnDelete();
        });
    }

    /** Remove only the optional extension. */
    public function down(): void
    {
        Schema::dropIfExists('nhl_player_game_pregame_trends');
    }
};
