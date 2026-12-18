<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Persist community report configuration independently of every delivery pathway. */
    public function up(): void
    {
        Schema::create('community_webhook_destinations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->text('receiving_url');
            $table->foreignId('discord_server_id')->nullable()->constrained()->nullOnDelete();
            $table->string('channel_id', 25);
            $table->string('channel_name', 100);
            $table->timestamps();
            $table->index(['organization_id', 'name']);
        });

        Schema::create('community_notification_configs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('report_key', 80);
            $table->string('time_window', 30);
            $table->unsignedSmallInteger('rolling_days')->nullable();
            $table->string('aggregation', 20);
            $table->string('entity', 20);
            $table->string('rookie_status', 20)->default('all');
            $table->string('position', 20)->default('all');
            $table->string('frequency', 20);
            $table->json('weekdays');
            $table->string('delivery_time', 5);
            $table->string('timezone', 80);
            $table->string('delivery_method', 20);
            $table->foreignId('discord_server_id')->nullable()->constrained()->nullOnDelete();
            $table->string('channel_id', 25);
            $table->string('channel_name', 100);
            $table->foreignId('webhook_destination_id')->nullable()
                ->constrained('community_webhook_destinations')->restrictOnDelete();
            $table->timestamps();
            $table->index(['organization_id', 'name']);
        });
    }

    /** Remove configuration only, in foreign-key order. */
    public function down(): void
    {
        Schema::dropIfExists('community_notification_configs');
        Schema::dropIfExists('community_webhook_destinations');
    }
};
