<?php

declare(strict_types=1);

use Database\Seeders\WorldPackSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('npcs')) {
            Schema::table('npcs', function (Blueprint $table): void {
                if (! Schema::hasColumn('npcs', 'entity_kind')) {
                    $table->string('entity_kind', 24)->default('sentient')->after('race');
                }
                if (! Schema::hasColumn('npcs', 'can_speak')) {
                    $table->boolean('can_speak')->default(true)->after('entity_kind');
                }
                if (! Schema::hasColumn('npcs', 'active_time_slots')) {
                    $table->json('active_time_slots')->nullable()->after('mobility');
                }
                if (! Schema::hasColumn('npcs', 'active_until_star_timestamp')) {
                    $table->bigInteger('active_until_star_timestamp')->nullable()->after('active_time_slots');
                }

                $table->index(['entity_kind', 'mobility'], 'idx_npcs_entity_kind_mobility');
            });
        }

        if (Schema::hasTable('worlds')) {
            (new WorldPackSeeder)->run();
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('npcs')) {
            Schema::table('npcs', function (Blueprint $table): void {
                $table->dropIndex('idx_npcs_entity_kind_mobility');
                $cols = [];
                foreach (['entity_kind', 'can_speak', 'active_time_slots', 'active_until_star_timestamp'] as $col) {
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
