<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /** Add encrypted public aliases without changing existing long tokens or validity. */
    public function up(): void
    {
        Schema::table('platform_team_roster_share_links', function (Blueprint $table): void {
            $table->string('shortcode_hash', 64)->nullable()->unique('uq_roster_share_shortcode_hash');
            $table->text('encrypted_shortcode')->nullable();
        });

        DB::table('platform_team_roster_share_links')
            ->select('id')
            ->whereNull('shortcode_hash')
            ->orderBy('id')
            ->chunkById(100, function ($links): void {
                foreach ($links as $link) {
                    $shortcode = null;
                    for ($attempt = 0; $attempt < 8; $attempt++) {
                        $candidate = Str::random(12);
                        if (! DB::table('platform_team_roster_share_links')
                            ->where('shortcode_hash', hash('sha256', $candidate))->exists()) {
                            $shortcode = $candidate;
                            break;
                        }
                    }

                    if ($shortcode === null) {
                        throw new RuntimeException('Unable to allocate a unique roster shortcode.');
                    }

                    DB::table('platform_team_roster_share_links')->where('id', $link->id)->update([
                        'shortcode_hash' => hash('sha256', $shortcode),
                        'encrypted_shortcode' => Crypt::encryptString($shortcode),
                    ]);
                }
            });
    }

    /** Remove aliases while preserving every existing long URL and share record. */
    public function down(): void
    {
        Schema::table('platform_team_roster_share_links', function (Blueprint $table): void {
            $table->dropUnique('uq_roster_share_shortcode_hash');
            $table->dropColumn(['shortcode_hash', 'encrypted_shortcode']);
        });
    }
};
