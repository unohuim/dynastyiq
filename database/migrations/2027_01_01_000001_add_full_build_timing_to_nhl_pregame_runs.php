<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Retain end-to-end timing separately from scalar context completion. */
    public function up(): void
    {
        Schema::table('nhl_pregame_context_runs', function (Blueprint $table): void {
            $table->string('pregame_timing_scope', 24)->nullable();
            $table->timestampTz('pregame_requested_at')->nullable();
            $table->timestampTz('pregame_completed_at')->nullable();
        });
        Schema::table('nhl_pregame_context_run_games', function (Blueprint $table): void {
            $table->timestampTz('pregame_requested_at')->nullable();
            $table->timestampTz('pregame_completed_at')->nullable();
            $table->foreignId('prepared_input_build_id')->nullable()
                ->constrained('nhl_prepared_prediction_builds')->nullOnDelete();
            $table->index('prepared_input_build_id', 'nhl_pregame_game_input_timing');
        });
    }

    /** Remove timing evidence without changing saved context or prepared inputs. */
    public function down(): void
    {
        Schema::table('nhl_pregame_context_run_games', function (Blueprint $table): void {
            $table->dropIndex('nhl_pregame_game_input_timing');
            $table->dropConstrainedForeignId('prepared_input_build_id');
            $table->dropColumn(['pregame_requested_at', 'pregame_completed_at']);
        });
        Schema::table('nhl_pregame_context_runs', function (Blueprint $table): void {
            $table->dropColumn(['pregame_timing_scope', 'pregame_requested_at', 'pregame_completed_at']);
        });
    }
};
