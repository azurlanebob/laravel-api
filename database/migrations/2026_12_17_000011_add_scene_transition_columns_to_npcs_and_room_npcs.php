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
        if (Schema::hasTable('npcs')) {
            Schema::table('npcs', function (Blueprint $table): void {
                if (! Schema::hasColumn('npcs', 'mobility')) {
                    $table->string('mobility', 32)->default('anchored')->after('speaking_style');
                }
                if (! Schema::hasColumn('npcs', 'home_location')) {
                    $table->string('home_location', 120)->nullable()->after('mobility');
                }
                if (! Schema::hasColumn('npcs', 'appearance_summary')) {
                    $table->string('appearance_summary', 255)->nullable()->after('home_location');
                }
                if (! Schema::hasColumn('npcs', 'is_dynamic')) {
                    $table->boolean('is_dynamic')->default(false)->after('appearance_summary');
                }
                if (! Schema::hasColumn('npcs', 'spawned_room_id')) {
                    $table->string('spawned_room_id', 64)->nullable()->after('is_dynamic');
                }

                $table->index(['home_location', 'mobility'], 'idx_npcs_home_location_mobility');
            });

            $now = now('UTC');
            DB::table('npcs')->where('id', 'npc-innkeeper')->update([
                'mobility' => 'anchored',
                'home_location' => '港邊酒館',
                'appearance_summary' => '繫著亞麻圍裙、神色溫暖幹練的酒館女主人',
                'updated_at' => $now,
            ]);
            DB::table('npcs')->where('id', 'npc-knight')->update([
                'mobility' => 'companion',
                'home_location' => '港邊酒館',
                'appearance_summary' => '身披深藍旅袍、腰佩微光符文長劍的半精靈劍士',
                'updated_at' => $now,
            ]);
        }

        if (Schema::hasTable('room_npcs')) {
            Schema::table('room_npcs', function (Blueprint $table): void {
                if (! Schema::hasColumn('room_npcs', 'location')) {
                    $table->string('location', 120)->default('港邊酒館')->after('npc_id');
                }
                if (! Schema::hasColumn('room_npcs', 'is_engaged')) {
                    $table->boolean('is_engaged')->default(false)->after('is_active');
                }
                if (! Schema::hasColumn('room_npcs', 'discovered_star_timestamp')) {
                    $table->bigInteger('discovered_star_timestamp')->default(0)->after('mood');
                }

                $table->index(['room_id', 'location', 'is_active'], 'idx_room_npcs_room_loc_active');
            });

            $now = now('UTC');
            DB::table('room_npcs')->insertOrIgnore([
                [
                    'room_id' => 'tavern-1',
                    'npc_id' => 'npc-innkeeper',
                    'location' => '港邊酒館',
                    'is_active' => true,
                    'is_engaged' => true,
                    'mood' => '熱情',
                    'discovered_star_timestamp' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'room_id' => 'tavern-1',
                    'npc_id' => 'npc-knight',
                    'location' => '港邊酒館',
                    'is_active' => true,
                    'is_engaged' => true,
                    'mood' => '警覺',
                    'discovered_star_timestamp' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('room_npcs')) {
            Schema::table('room_npcs', function (Blueprint $table): void {
                $table->dropIndex('idx_room_npcs_room_loc_active');
                $cols = [];
                foreach (['location', 'is_engaged', 'discovered_star_timestamp'] as $col) {
                    if (Schema::hasColumn('room_npcs', $col)) {
                        $cols[] = $col;
                    }
                }
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('npcs')) {
            Schema::table('npcs', function (Blueprint $table): void {
                $table->dropIndex('idx_npcs_home_location_mobility');
                $cols = [];
                foreach (['mobility', 'home_location', 'appearance_summary', 'is_dynamic', 'spawned_room_id'] as $col) {
                    if (Schema::hasColumn('npcs', $col)) {
                        $cols[] = $col;
                    }
                }
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
