<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Persist independent source controls, resumable scans and execution leases. */
    public function up(): void
    {
        Schema::create('nhl_tier_one_source_monitors', function (Blueprint $table): void {
            $table->id();
            $table->string('source', 20);
            $table->string('season_id', 8);
            $table->unsignedTinyInteger('game_type');
            $table->boolean('is_enabled')->default(false);
            $table->string('status', 20)->default('paused');
            $table->unsignedBigInteger('cursor')->default(0);
            $table->unsignedBigInteger('scan_through_id')->default(0);
            $table->unsignedInteger('processed')->default(0);
            $table->unsignedInteger('total')->default(0);
            $table->json('pending_games')->nullable();
            $table->timestamp('last_full_checked_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('next_check_at')->nullable();
            $table->uuid('lease_token')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->string('worker_host')->nullable();
            $table->unsignedInteger('worker_pid')->nullable();
            $table->unsignedBigInteger('current_game_id')->nullable();
            $table->date('current_game_date')->nullable();
            $table->timestamp('heartbeat_at')->nullable();
            $table->text('last_error')->nullable();
            $table->unsignedInteger('failure_count')->default(0);
            $table->timestamps();
            $table->unique(['source', 'season_id', 'game_type'], 'nhl_tier_one_monitor_scope_unique');
            $table->index(['is_enabled', 'next_check_at'], 'nhl_tier_one_monitor_due');
            $table->index(['source', 'lease_expires_at'], 'nhl_tier_one_monitor_lease');
        });
    }

    /** Remove only source monitoring controls and checkpoints. */
    public function down(): void
    {
        Schema::dropIfExists('nhl_tier_one_source_monitors');
    }
};
