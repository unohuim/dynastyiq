<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    /** Index reverse content ownership without blocking ongoing PostgreSQL preparation writes. */
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            if (! Schema::hasIndex('nhl_prepared_prediction_links', 'nhl_prepared_component_hash_lookup')) {
                Schema::table('nhl_prepared_prediction_links', fn (Blueprint $table) => $table
                    ->index('component_hash', 'nhl_prepared_component_hash_lookup'));
            }

            return;
        }
        // App and queue hosts deploy against the same database. Serialize this nontransactional DDL.
        DB::select('SELECT pg_advisory_lock(183615, 1)');
        try {
            $index = DB::selectOne("SELECT CASE WHEN indisvalid THEN 1 ELSE 0 END AS valid FROM pg_index
                WHERE indexrelid = to_regclass('nhl_prepared_component_hash_lookup')");
            if ($index !== null && (int) $index->valid === 0) {
                DB::statement('DROP INDEX CONCURRENTLY IF EXISTS nhl_prepared_component_hash_lookup');
            }
            DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS nhl_prepared_component_hash_lookup ON nhl_prepared_prediction_links (component_hash)');
        } finally {
            DB::select('SELECT pg_advisory_unlock(183615, 1)');
        }
    }

    /** Remove only this migration’s reverse ownership lookup. */
    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            if (Schema::hasIndex('nhl_prepared_prediction_links', 'nhl_prepared_component_hash_lookup')) {
                Schema::table('nhl_prepared_prediction_links', fn (Blueprint $table) => $table
                    ->dropIndex('nhl_prepared_component_hash_lookup'));
            }

            return;
        }
        DB::select('SELECT pg_advisory_lock(183615, 1)');
        try {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS nhl_prepared_component_hash_lookup');
        } finally {
            DB::select('SELECT pg_advisory_unlock(183615, 1)');
        }
    }
};
