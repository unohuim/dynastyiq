<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Separate community recruiting, team availability and bounded Discord delivery attempts. */
    public function up(): void
    {
        Schema::table('platform_team_roster_share_links', function (Blueprint $table): void {
            $table->foreignId('organization_id')->nullable()->constrained()->nullOnDelete();
        });
        Schema::create('community_waitlist_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->text('encrypted_token');
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });
        Schema::create('community_waitlist_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('discord_user_id', 32);
            $table->string('display_name');
            $table->text('avatar')->nullable();
            $table->string('status', 24)->default('requested');
            $table->text('notes')->nullable();
            $table->timestamp('joined_at');
            $table->timestamp('left_at')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'discord_user_id'], 'uq_community_waitlist_person');
            $table->index(['organization_id', 'left_at', 'joined_at'], 'ix_community_waitlist_inventory');
        });
        Schema::create('community_team_vacancies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('league_id')->constrained()->cascadeOnDelete();
            $table->foreignId('platform_team_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_vacant')->default(false);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['organization_id', 'league_id', 'platform_team_id'], 'uq_community_team_vacancy');
        });
        Schema::create('community_recruiting_actions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('request_id')->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('entry_id')->nullable()->constrained('community_waitlist_entries')->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('discord_user_id', 32);
            $table->string('kind', 24);
            $table->string('status', 24)->default('queued');
            $table->json('payload');
            $table->json('result')->nullable();
            $table->string('error')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'entry_id', 'id'], 'ix_recruiting_action_status');
        });
        // Only unambiguous historical ownership is backfilled; never guess a community.
        DB::table('platform_team_roster_share_links')->orderBy('id')->chunkById(100, function ($links): void {
            foreach ($links as $link) {
                $ids = DB::table('organization_leagues')->where('league_id', $link->league_id)->pluck('organization_id')->unique();
                if ($ids->count() === 1) {
                    DB::table('platform_team_roster_share_links')->where('id', $link->id)->update(['organization_id' => $ids->first()]);
                }
            }
        });
        DB::table('league_gm_interests')->whereNull('withdrawn_at')->orderBy('id')->chunkById(100, function ($rows): void {
            foreach ($rows as $row) {
                $org = DB::table('platform_team_roster_share_links')->where('id', $row->share_link_id)->value('organization_id');
                $social = DB::table('social_accounts')->where('provider', 'discord')->where('user_id', $row->user_id)->first();
                if ($org && $social) {
                    DB::table('community_waitlist_entries')->insertOrIgnore([
                        'organization_id' => $org, 'user_id' => $row->user_id, 'discord_user_id' => $social->provider_user_id,
                        'display_name' => $social->nickname ?: ($social->name ?: 'Discord member'), 'avatar' => $social->avatar,
                        'status' => $row->status, 'notes' => $row->notes, 'joined_at' => $row->requested_at,
                        'created_at' => $row->created_at, 'updated_at' => $row->updated_at,
                    ]);
                }
            }
        });
    }

    /** Roll back recruiting additions without changing memberships or historical team requests. */
    public function down(): void
    {
        Schema::dropIfExists('community_recruiting_actions');
        Schema::dropIfExists('community_team_vacancies');
        Schema::dropIfExists('community_waitlist_entries');
        Schema::dropIfExists('community_waitlist_links');
        Schema::table('platform_team_roster_share_links', fn (Blueprint $table) => $table->dropConstrainedForeignId('organization_id'));
    }
};
