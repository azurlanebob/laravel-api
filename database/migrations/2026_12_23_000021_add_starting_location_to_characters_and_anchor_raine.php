<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('player_characters') && ! Schema::hasColumn('player_characters', 'starting_location')) {
            Schema::table('player_characters', function (Blueprint $table): void {
                $table->string('starting_location', 120)->nullable()->after('world_id');
            });
        }

        if (Schema::hasTable('npcs') && Schema::hasColumn('npcs', 'mobility')) {
            DB::table('npcs')
                ->where('id', 'npc-knight')
                ->update(['mobility' => 'anchored']);
        }

        if (Schema::hasTable('worlds')) {
            $row = DB::table('worlds')->where('id', 'world_medieval')->first();
            if ($row !== null && isset($row->genre_rules)) {
                $rules = is_string($row->genre_rules)
                    ? json_decode($row->genre_rules, true)
                    : (is_array($row->genre_rules) ? $row->genre_rules : null);

                if (is_array($rules) && isset($rules['default_npcs']) && is_array($rules['default_npcs'])) {
                    $changed = false;
                    foreach ($rules['default_npcs'] as &$npc) {
                        if (is_array($npc) && ($npc['id'] ?? '') === 'npc-knight' && ($npc['mobility'] ?? '') !== 'anchored') {
                            $npc['mobility'] = 'anchored';
                            $changed = true;
                        }
                    }
                    unset($npc);

                    if ($changed) {
                        DB::table('worlds')
                            ->where('id', 'world_medieval')
                            ->update([
                                'genre_rules' => json_encode($rules, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                            ]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('player_characters') && Schema::hasColumn('player_characters', 'starting_location')) {
            Schema::table('player_characters', function (Blueprint $table): void {
                $table->dropColumn('starting_location');
            });
        }
    }
};
