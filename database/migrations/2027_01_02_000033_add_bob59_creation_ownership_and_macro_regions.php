<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('npcs')) {
            Schema::table('npcs', function (Blueprint $table): void {
                if (! Schema::hasColumn('npcs', 'aliases')) {
                    $table->json('aliases')->nullable()->after('translations');
                }
                if (! Schema::hasColumn('npcs', 'created_by_user_sub')) {
                    $table->string('created_by_user_sub', 128)->nullable()->after('spawned_room_id');
                }
                if (! Schema::hasColumn('npcs', 'created_by_character_id')) {
                    $table->string('created_by_character_id', 32)->nullable()->after('created_by_user_sub');
                }
            });

            Schema::table('npcs', function (Blueprint $table): void {
                try {
                    $table->index(['world_id', 'created_by_user_sub'], 'idx_npcs_world_creator');
                } catch (\Throwable) {
                }
            });
        }

        if (Schema::hasTable('locations')) {
            Schema::table('locations', function (Blueprint $table): void {
                if (! Schema::hasColumn('locations', 'description')) {
                    $table->text('description')->nullable()->after('aliases');
                }
                if (! Schema::hasColumn('locations', 'created_by_user_sub')) {
                    $table->string('created_by_user_sub', 128)->nullable()->after('is_dynamic');
                }
                if (! Schema::hasColumn('locations', 'created_by_character_id')) {
                    $table->string('created_by_character_id', 32)->nullable()->after('created_by_user_sub');
                }
            });

            Schema::table('locations', function (Blueprint $table): void {
                try {
                    $table->index(['world_id', 'created_by_user_sub'], 'idx_locations_world_creator');
                } catch (\Throwable) {
                }
            });
        }

        if (Schema::hasTable('regions')) {
            Schema::table('regions', function (Blueprint $table): void {
                if (! Schema::hasColumn('regions', 'translations')) {
                    $table->json('translations')->nullable()->after('name');
                }
                if (! Schema::hasColumn('regions', 'macro_terrain')) {
                    $table->string('macro_terrain', 32)->nullable()->after('climate_profile');
                }
                if (! Schema::hasColumn('regions', 'min_x')) {
                    $table->bigInteger('min_x')->nullable()->after('macro_terrain');
                }
                if (! Schema::hasColumn('regions', 'max_x')) {
                    $table->bigInteger('max_x')->nullable()->after('min_x');
                }
                if (! Schema::hasColumn('regions', 'min_y')) {
                    $table->bigInteger('min_y')->nullable()->after('max_x');
                }
                if (! Schema::hasColumn('regions', 'max_y')) {
                    $table->bigInteger('max_y')->nullable()->after('min_y');
                }
                if (! Schema::hasColumn('regions', 'created_by_user_sub')) {
                    $table->string('created_by_user_sub', 128)->nullable()->after('max_y');
                }
                if (! Schema::hasColumn('regions', 'created_star_timestamp')) {
                    $table->bigInteger('created_star_timestamp')->default(0)->after('created_by_user_sub');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('regions')) {
            Schema::table('regions', function (Blueprint $table): void {
                $cols = [];
                foreach ([
                    'translations',
                    'macro_terrain',
                    'min_x',
                    'max_x',
                    'min_y',
                    'max_y',
                    'created_by_user_sub',
                    'created_star_timestamp',
                ] as $col) {
                    if (Schema::hasColumn('regions', $col)) {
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
                    $table->dropIndex('idx_locations_world_creator');
                } catch (\Throwable) {
                }
                $cols = [];
                foreach (['description', 'created_by_user_sub', 'created_by_character_id'] as $col) {
                    if (Schema::hasColumn('locations', $col)) {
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
                try {
                    $table->dropIndex('idx_npcs_world_creator');
                } catch (\Throwable) {
                }
                $cols = [];
                foreach (['aliases', 'created_by_user_sub', 'created_by_character_id'] as $col) {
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
