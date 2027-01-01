<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Persist verification independently of the season-wide presentation cache. */
    public function up(): void
    {
        Schema::create('nhl_game_verification_schedules', function (Blueprint $table): void {
            $table->unsignedBigInteger('nhl_game_id');
            $table->string('dataset', 24);
            $table->unsignedInteger('rule_version')->default(1);
            $table->timestamp('next_check_at')->nullable();
            $table->string('checked_at', 40)->nullable();
            $table->string('invalidated_at', 40)->nullable();
            $table->json('finding')->nullable();
            $table->timestamp('refresh_due_at')->nullable();
            $table->timestamp('refreshed_at')->nullable();
            $table->uuid('refresh_token')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->unsignedInteger('failures')->default(0);
            $table->string('last_error')->nullable();
            $table->primary(['nhl_game_id', 'dataset'], 'nhl_verification_pk');
            $table->foreign('nhl_game_id')->references('nhl_game_id')->on('nhl_games')->cascadeOnDelete();
            $table->index(['refresh_due_at', 'nhl_game_id'], 'nhl_verification_refresh');
            $table->index(['dataset', 'next_check_at'], 'nhl_verification_due');
        });
    }

    /** Preserve every source, derived record and existing monitor control on rollback. */
    public function down(): void
    {
        Schema::dropIfExists('nhl_game_verification_schedules');
    }
};
