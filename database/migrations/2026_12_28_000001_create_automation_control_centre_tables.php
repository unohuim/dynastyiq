<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /** Create an independent operational catalogue without changing existing Discord commands. */
    public function up(): void
    {
        Schema::create('automation_runners', function (Blueprint $table): void {
            $table->string('key', 32)->primary();
            $table->string('host')->nullable();
            $table->timestamp('heartbeat_at')->nullable();
            $table->timestamps();
        });
        Schema::create('automation_commands', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users');
            $table->string('name', 100);
            $table->boolean('enabled')->default(false);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });
        Schema::create('automation_command_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('command_id')->constrained('automation_commands');
            $table->unsignedInteger('version');
            $table->text('definition');
            $table->foreignId('actor_id')->constrained('users');
            $table->timestamps();
            $table->unique(['command_id', 'version']);
        });
        Schema::create('automation_bindings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('command_id')->constrained('automation_commands');
            $table->string('slash_name', 32)->unique();
            $table->json('guild_ids');
            $table->json('channel_ids');
            $table->json('role_ids');
            $table->boolean('enabled')->default(false);
            $table->string('registered_id', 25)->nullable();
            $table->string('registration_error', 200)->nullable();
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();
        });
        Schema::create('automation_executions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('request_id')->unique();
            $table->foreignId('command_id')->constrained('automation_commands');
            $table->foreignId('version_id')->constrained('automation_command_versions');
            $table->foreignId('actor_id')->constrained('users');
            $table->foreignId('approved_by')->nullable()->constrained('users');
            $table->string('runner', 32);
            $table->string('target', 16);
            $table->string('entrypoint', 16);
            $table->json('identity')->nullable();
            $table->json('inputs');
            $table->json('controls')->nullable();
            $table->string('scope_key', 64);
            $table->string('status', 24)->index();
            $table->boolean('cancel_requested')->default(false);
            $table->text('output')->nullable();
            $table->text('error')->nullable();
            $table->integer('exit_code')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('heartbeat_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['command_id', 'status']);
            $table->index(['runner', 'status']);
        });
    }

    /** Remove operational records only on an explicit migration rollback. */
    public function down(): void
    {
        foreach (['automation_executions', 'automation_bindings', 'automation_command_versions', 'automation_commands', 'automation_runners'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
