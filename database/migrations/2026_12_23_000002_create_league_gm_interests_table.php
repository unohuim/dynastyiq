<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Store team-interest requests separately from team ownership and memberships. */
    public function up(): void
    {
        Schema::create('league_gm_interests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('league_id')->constrained()->cascadeOnDelete();
            $table->foreignId('platform_team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('share_link_id')->nullable()->constrained('platform_team_roster_share_links')->nullOnDelete();
            $table->string('status', 24)->default('requested');
            $table->text('notes')->nullable();
            $table->foreignId('managed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('requested_at');
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();
            $table->unique(['league_id', 'platform_team_id', 'user_id'], 'uq_league_team_gm_interest');
            $table->index(['league_id', 'withdrawn_at', 'requested_at'], 'ix_league_gm_interest_inventory');
        });
    }

    /** Remove interest records without changing ownership or roster memberships. */
    public function down(): void
    {
        Schema::dropIfExists('league_gm_interests');
    }
};
