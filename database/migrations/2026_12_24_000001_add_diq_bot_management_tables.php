<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Global operational records: these do not grant community membership or access. */
    public function up(): void
    {
        Schema::create('diq_bots', function (Blueprint $table): void {
            $table->id();
            $table->string('key')->unique();
            $table->string('name');
            $table->string('type')->default('discord');
            $table->timestamp('heartbeat_at')->nullable();
            $table->timestamp('worker_checked_at')->nullable();
            $table->json('runtime')->nullable();
            $table->json('worker_health')->nullable();
            $table->timestamps();
        });
        Schema::create('diq_bot_connections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bot_id')->constrained('diq_bots')->cascadeOnDelete();
            $table->string('guild_id', 32);
            $table->string('name');
            $table->string('state', 24)->default('active');
            $table->boolean('installed')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->json('permissions')->nullable();
            $table->json('features')->nullable();
            $table->timestamps();
            $table->unique(['bot_id', 'guild_id']);
        });
        Schema::create('diq_bot_exchanges', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bot_id')->constrained('diq_bots')->cascadeOnDelete();
            $table->string('event_id', 160)->unique();
            $table->string('conversation_key', 64)->index();
            $table->string('guild_id', 32)->nullable()->index();
            $table->string('channel_id', 32)->nullable();
            $table->string('actor_id', 32)->nullable()->index();
            $table->string('actor_name', 128)->nullable();
            $table->string('kind', 32);
            $table->string('direction', 16);
            $table->string('status', 24);
            $table->text('content');
            $table->string('command', 120)->nullable()->index();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('source', 48)->nullable();
            $table->timestamps();
            $table->index(['bot_id', 'created_at']);
        });
        Schema::create('diq_bot_controls', function (Blueprint $table): void {
            $table->id();
            $table->uuid('request_id')->unique();
            $table->foreignId('bot_id')->constrained('diq_bots')->cascadeOnDelete();
            $table->foreignId('connection_id')->nullable()->constrained('diq_bot_connections')->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 32);
            $table->string('parameters_hash', 64)->nullable();
            $table->string('status', 24)->default('running');
            $table->string('error')->nullable();
            $table->json('result')->nullable();
            $table->timestamps();
        });
        $id = DB::table('diq_bots')->insertGetId(['key' => 'diq', 'name' => 'DIQ', 'type' => 'discord', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('discord_servers')->orderBy('id')->chunkById(100, function ($servers) use ($id): void {
            foreach ($servers as $server) {
                DB::table('diq_bot_connections')->insertOrIgnore(['bot_id' => $id, 'guild_id' => $server->discord_guild_id,
                    'name' => $server->discord_guild_name ?: 'Discord server', 'state' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            }
        });
    }

    /** Remove only the new global operational records. */
    public function down(): void
    {
        Schema::dropIfExists('diq_bot_controls');
        Schema::dropIfExists('diq_bot_exchanges');
        Schema::dropIfExists('diq_bot_connections');
        Schema::dropIfExists('diq_bots');
    }
};
