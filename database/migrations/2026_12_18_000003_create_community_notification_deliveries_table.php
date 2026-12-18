<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Persist manual send intent and safe progress independently of notification configuration. */
    public function up(): void
    {
        Schema::create('community_notification_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('notification_id')->nullable()->constrained('community_notification_configs')->nullOnDelete();
            $table->uuid('request_id')->unique();
            $table->string('status', 20)->default('queued');
            $table->json('configuration');
            $table->text('destination');
            $table->json('report')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('remote_message_id')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['notification_id', 'id']);
        });
    }

    /** Remove only manual notification delivery tracking. */
    public function down(): void
    {
        Schema::dropIfExists('community_notification_deliveries');
    }
};
