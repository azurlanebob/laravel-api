<?php

declare(strict_types=1);

use Database\Seeders\EconomySeeder;
use Database\Seeders\LocationTimelineSeeder;
use Database\Seeders\WorldPackSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('locations')) {
            Schema::table('locations', function (Blueprint $table): void {
                try {
                    $table->dropUnique('uq_locations_world_name');
                } catch (\Throwable) {
                    // Already dropped on recreated or migrated DBs.
                }

                if (! Schema::hasColumn('locations', 'subtitle')) {
                    $table->string('subtitle', 160)->nullable()->after('name');
                }
                if (! Schema::hasColumn('locations', 'subtitle_translations')) {
                    $table->json('subtitle_translations')->nullable()->after('subtitle');
                }
                if (! Schema::hasColumn('locations', 'location_kind')) {
                    $table->string('location_kind', 32)->default('landmark')->after('environment_type');
                }
                if (! Schema::hasColumn('locations', 'building_size')) {
                    $table->string('building_size', 24)->nullable()->after('location_kind');
                }
                if (! Schema::hasColumn('locations', 'construction_start_star_timestamp')) {
                    $table->bigInteger('construction_start_star_timestamp')->default(0)->after('building_size');
                }
                if (! Schema::hasColumn('locations', 'built_at_star_timestamp')) {
                    $table->bigInteger('built_at_star_timestamp')->default(0)->after('construction_start_star_timestamp');
                }
                if (! Schema::hasColumn('locations', 'map_icon')) {
                    $table->string('map_icon', 32)->nullable()->after('built_at_star_timestamp');
                }
                if (! Schema::hasColumn('locations', 'center_x')) {
                    $table->bigInteger('center_x')->default(0)->after('map_icon');
                }
                if (! Schema::hasColumn('locations', 'center_y')) {
                    $table->bigInteger('center_y')->default(0)->after('center_x');
                }
                if (! Schema::hasColumn('locations', 'center_z')) {
                    $table->bigInteger('center_z')->default(0)->after('center_y');
                }
                if (! Schema::hasColumn('locations', 'min_x')) {
                    $table->bigInteger('min_x')->default(-500)->after('center_z');
                }
                if (! Schema::hasColumn('locations', 'max_x')) {
                    $table->bigInteger('max_x')->default(500)->after('min_x');
                }
                if (! Schema::hasColumn('locations', 'min_y')) {
                    $table->bigInteger('min_y')->default(-500)->after('max_x');
                }
                if (! Schema::hasColumn('locations', 'max_y')) {
                    $table->bigInteger('max_y')->default(500)->after('min_y');
                }
                if (! Schema::hasColumn('locations', 'min_z')) {
                    $table->bigInteger('min_z')->default(-10)->after('max_y');
                }
                if (! Schema::hasColumn('locations', 'max_z')) {
                    $table->bigInteger('max_z')->default(30)->after('min_z');
                }
                if (! Schema::hasColumn('locations', 'chunk_x')) {
                    $table->integer('chunk_x')->default(0)->after('max_z');
                }
                if (! Schema::hasColumn('locations', 'chunk_y')) {
                    $table->integer('chunk_y')->default(0)->after('chunk_x');
                }
            });

            Schema::table('locations', function (Blueprint $table): void {
                try {
                    $table->index(['world_id', 'chunk_x', 'chunk_y'], 'idx_locations_world_chunk');
                } catch (\Throwable) {
                }
                try {
                    $table->index(['world_id', 'created_star_timestamp'], 'idx_locations_world_created');
                } catch (\Throwable) {
                }
            });
        }

        if (Schema::hasTable('player_characters')) {
            Schema::table('player_characters', function (Blueprint $table): void {
                if (! Schema::hasColumn('player_characters', 'pos_x')) {
                    $table->bigInteger('pos_x')->default(0)->after('starting_location');
                }
                if (! Schema::hasColumn('player_characters', 'pos_y')) {
                    $table->bigInteger('pos_y')->default(0)->after('pos_x');
                }
                if (! Schema::hasColumn('player_characters', 'pos_z')) {
                    $table->bigInteger('pos_z')->default(0)->after('pos_y');
                }
                if (! Schema::hasColumn('player_characters', 'last_heading')) {
                    $table->string('last_heading', 32)->default('north')->after('pos_z');
                }
                if (! Schema::hasColumn('player_characters', 'travel_mode')) {
                    $table->string('travel_mode', 32)->default('walk')->after('last_heading');
                }
            });
        }

        if (Schema::hasTable('npcs')) {
            Schema::table('npcs', function (Blueprint $table): void {
                if (! Schema::hasColumn('npcs', 'mobility_profile')) {
                    $table->json('mobility_profile')->nullable()->after('mobility');
                }
            });
        }

        if (Schema::hasTable('worlds')) {
            (new WorldPackSeeder)->run();
        }
        if (Schema::hasTable('locations')) {
            (new LocationTimelineSeeder)->run();
        }
        if (Schema::hasTable('item_templates')) {
            (new EconomySeeder)->run();
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('npcs') && Schema::hasColumn('npcs', 'mobility_profile')) {
            Schema::table('npcs', function (Blueprint $table): void {
                $table->dropColumn('mobility_profile');
            });
        }

        if (Schema::hasTable('player_characters')) {
            Schema::table('player_characters', function (Blueprint $table): void {
                $cols = [];
                foreach (['pos_x', 'pos_y', 'pos_z', 'last_heading', 'travel_mode'] as $col) {
                    if (Schema::hasColumn('player_characters', $col)) {
                        $cols[] = $col;
                    }
                }
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('locations')) {
            Schema::table('locations', function (Blueprint $table): void {
                try {
                    $table->dropIndex('idx_locations_world_chunk');
                } catch (\Throwable) {
                }
                try {
                    $table->dropIndex('idx_locations_world_created');
                } catch (\Throwable) {
                }
                $cols = [];
                foreach ([
                    'subtitle', 'subtitle_translations', 'location_kind', 'building_size',
                    'construction_start_star_timestamp', 'built_at_star_timestamp', 'map_icon',
                    'center_x', 'center_y', 'center_z',
                    'min_x', 'max_x', 'min_y', 'max_y', 'min_z', 'max_z',
                    'chunk_x', 'chunk_y',
                ] as $col) {
                    if (Schema::hasColumn('locations', $col)) {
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
