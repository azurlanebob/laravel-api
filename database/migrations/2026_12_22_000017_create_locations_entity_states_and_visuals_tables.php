<?php

declare(strict_types=1);

use App\Modules\World\Models\World;
use Database\Seeders\LocationTimelineSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('locations')) {
            Schema::create('locations', function (Blueprint $table): void {
                $table->string('id', 64)->primary();
                $table->string('world_id', 64)->default(World::DEFAULT_WORLD_ID);
                $table->string('region_id', 64)->nullable();
                $table->string('canonical_name', 160);
                $table->string('name', 160);
                $table->json('translations')->nullable();
                $table->json('aliases')->nullable();
                $table->string('security_level', 24)->default('normal');
                $table->string('traffic_level', 24)->default('medium');
                $table->string('environment_type', 24)->default('outdoor_mild');
                $table->string('default_status', 32)->default('intact');
                $table->bigInteger('visual_seed')->nullable();
                $table->text('visual_seed_prompt')->nullable();
                $table->boolean('is_dynamic')->default(false);
                $table->bigInteger('created_star_timestamp')->default(0);
                $table->timestamps();

                $table->unique(['world_id', 'name'], 'uq_locations_world_name');
                $table->index(['world_id', 'region_id'], 'idx_locations_world_region');
            });
        }

        if (! Schema::hasTable('world_entity_states')) {
            Schema::create('world_entity_states', function (Blueprint $table): void {
                $table->string('id', 26)->primary();
                $table->string('world_id', 64)->default(World::DEFAULT_WORLD_ID);
                $table->string('entity_type', 32);
                $table->string('entity_id', 64);
                $table->string('status', 48);
                $table->string('prerequisite_status', 48)->nullable();
                $table->json('state_payload')->nullable();
                $table->text('summary_en')->nullable();
                $table->text('summary_original')->nullable();
                $table->json('summary_translations')->nullable();
                $table->string('source_locale', 16)->default('en');
                $table->boolean('is_major_event')->default(false);
                $table->json('effective_star_time')->nullable();
                $table->bigInteger('effective_star_timestamp')->default(0);
                $table->string('causal_character_id', 32)->nullable();
                $table->string('source_message_id', 32)->nullable();
                $table->timestamp('created_at', 3)->useCurrent();

                $table->index(
                    ['world_id', 'entity_type', 'entity_id', 'effective_star_timestamp', 'id'],
                    'idx_world_entity_states_timeline'
                );
                $table->index(['world_id', 'is_major_event', 'effective_star_timestamp'], 'idx_world_entity_states_major');
            });
        }

        if (! Schema::hasTable('location_visuals')) {
            Schema::create('location_visuals', function (Blueprint $table): void {
                $table->string('id', 32)->primary();
                $table->string('world_id', 64)->default(World::DEFAULT_WORLD_ID);
                $table->string('location_id', 64);
                $table->string('entity_state_id', 26)->nullable();
                $table->string('status', 48)->default('intact');
                $table->bigInteger('visual_seed')->nullable();
                $table->string('image_url', 1024);
                $table->text('visual_prompt')->nullable();
                $table->json('effective_star_time')->nullable();
                $table->bigInteger('effective_star_timestamp')->default(0);
                $table->string('source_message_id', 32)->nullable();
                $table->timestamp('created_at', 3)->useCurrent();

                $table->index(
                    ['world_id', 'location_id', 'effective_star_timestamp', 'id'],
                    'idx_location_visuals_timeline'
                );
            });
        }

        (new LocationTimelineSeeder)->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('location_visuals');
        Schema::dropIfExists('world_entity_states');
        Schema::dropIfExists('locations');
    }
};
