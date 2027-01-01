<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Retain the public pregame view separately from live statistics and prediction evidence. */
    public function up(): void
    {
        Schema::table('nhl_games', function (Blueprint $table): void {
            $table->json('public_pregame_snapshot')->nullable();
        });
    }

    /** Remove only the public archive; canonical Pregame facts and predictions remain untouched. */
    public function down(): void
    {
        Schema::table('nhl_games', function (Blueprint $table): void {
            $table->dropColumn('public_pregame_snapshot');
        });
    }
};
