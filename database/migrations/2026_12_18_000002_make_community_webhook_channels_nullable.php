<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Webhook destinations do not require a Discord channel; bot validation remains mandatory. */
    public function up(): void
    {
        foreach (['community_webhook_destinations', 'community_notification_configs'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->string('channel_id', 25)->nullable()->change();
                $table->string('channel_name', 100)->nullable()->change();
            });
        }
    }

    /** Never discard configurations or invent channel values to satisfy an older schema. */
    public function down(): void
    {
        foreach (['community_webhook_destinations', 'community_notification_configs'] as $name) {
            if (DB::table($name)->whereNull('channel_id')->orWhereNull('channel_name')->exists()) {
                throw new RuntimeException('Cannot restore required channels while channel-free webhook configurations exist.');
            }
        }
        foreach (['community_webhook_destinations', 'community_notification_configs'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->string('channel_id', 25)->nullable(false)->change();
                $table->string('channel_name', 100)->nullable(false)->change();
            });
        }
    }
};
