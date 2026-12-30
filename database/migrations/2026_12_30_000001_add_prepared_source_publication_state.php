<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Separate a repair notification from a verified change to statistical content. */
    public function up(): void
    {
        Schema::table('nhl_prepared_prediction_sources', function (Blueprint $table): void {
            $table->char('content_hash', 64)->nullable();
            $table->char('fit_hash', 64)->nullable();
            $table->uuid('pending_token')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->index('pending_token', 'nhl_prepared_source_pending');
        });
    }

    /** Existing revisions and prepared evidence remain owned by their original migration. */
    public function down(): void
    {
        Schema::table('nhl_prepared_prediction_sources', function (Blueprint $table): void {
            $table->dropIndex('nhl_prepared_source_pending');
            $table->dropColumn(['content_hash', 'fit_hash', 'pending_token', 'published_at']);
        });
    }
};
