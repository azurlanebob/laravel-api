<?php

declare(strict_types=1);

use App\Modules\World\Models\World;
use Database\Seeders\EconomySeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('currencies')) {
            Schema::create('currencies', function (Blueprint $table): void {
                $table->string('id', 64)->primary();
                $table->string('world_id', 64)->default(World::DEFAULT_WORLD_ID);
                $table->string('code', 64);
                $table->string('name', 120);
                $table->string('base_unit_name', 64)->default('copper');
                $table->json('denominations');
                $table->decimal('exchange_rate_to_base', 16, 6)->default(1.000000);
                $table->boolean('is_default')->default(false);
                $table->boolean('is_active')->default(true);
                $table->json('translations')->nullable();
                $table->timestamps();

                $table->unique(['world_id', 'code'], 'uq_currencies_world_code');
                $table->index(['world_id', 'is_default', 'is_active'], 'idx_currencies_world_default');
            });
        }

        if (! Schema::hasTable('wallets')) {
            Schema::create('wallets', function (Blueprint $table): void {
                $table->string('id', 26)->primary();
                $table->string('world_id', 64)->default(World::DEFAULT_WORLD_ID);
                $table->string('owner_type', 24);
                $table->string('owner_id', 64);
                $table->string('currency_id', 64);
                $table->bigInteger('balance')->default(0);
                $table->bigInteger('updated_star_timestamp')->default(0);
                $table->timestamps();

                $table->unique(['world_id', 'owner_type', 'owner_id', 'currency_id'], 'uq_wallets_world_owner_currency');
                $table->index(['world_id', 'owner_type', 'owner_id'], 'idx_wallets_world_owner');
            });
        }

        if (! Schema::hasTable('item_templates')) {
            Schema::create('item_templates', function (Blueprint $table): void {
                $table->string('id', 64)->primary();
                $table->string('world_id', 64)->default(World::DEFAULT_WORLD_ID);
                $table->string('code', 64);
                $table->string('category', 32);
                $table->string('canonical_name', 120);
                $table->json('translations')->nullable();
                $table->text('description')->nullable();
                $table->unsignedTinyInteger('rarity_tier')->default(1);
                $table->boolean('is_stackable')->default(false);
                $table->boolean('is_trackable')->default(true);
                $table->bigInteger('base_value')->default(0);
                $table->string('value_currency_id', 64)->nullable();
                $table->json('base_stats')->nullable();
                $table->timestamps();

                $table->unique(['world_id', 'code'], 'uq_item_templates_world_code');
                $table->index(['world_id', 'category'], 'idx_item_templates_world_cat');
            });
        }

        if (! Schema::hasTable('inventories')) {
            Schema::create('inventories', function (Blueprint $table): void {
                $table->string('id', 26)->primary();
                $table->string('world_id', 64)->default(World::DEFAULT_WORLD_ID);
                $table->string('owner_type', 24);
                $table->string('owner_id', 64);
                $table->string('template_id', 64)->nullable();
                $table->string('custom_name', 160)->nullable();
                $table->string('original_name', 160)->nullable();
                $table->string('source_locale', 16)->default('en');
                $table->json('translations')->nullable();
                $table->string('category', 32)->default('narrative');
                $table->integer('quantity')->default(1);
                $table->string('item_status', 24)->default('intact');
                $table->json('instance_stats')->nullable();
                $table->bigInteger('acquired_star_timestamp')->default(0);
                $table->bigInteger('updated_star_timestamp')->default(0);

                // Autonomous item fate fields pre-reserved for BOB-22
                $table->boolean('is_trackable')->default(false);
                $table->unsignedTinyInteger('condition_score')->default(100);
                $table->string('placement_state', 24)->nullable();
                $table->string('placement_note', 255)->nullable();
                $table->bigInteger('dropped_at_star_timestamp')->nullable();
                $table->bigInteger('last_evaluated_star_timestamp')->nullable();
                $table->bigInteger('terminated_star_timestamp')->nullable();

                $table->timestamps();

                $table->index(['world_id', 'owner_type', 'owner_id'], 'idx_inventories_world_owner');
                $table->index(['world_id', 'template_id'], 'idx_inventories_world_tpl');
                $table->index(['world_id', 'owner_type', 'is_trackable', 'terminated_star_timestamp'], 'idx_inventories_fate');
            });
        }

        if (Schema::hasTable('worlds')) {
            $medieval = DB::table('worlds')->where('id', World::DEFAULT_WORLD_ID)->first();
            if ($medieval !== null) {
                $policy = json_decode((string) ($medieval->starting_character_policy ?? '{}'), true);
                if (is_array($policy)) {
                    $dirty = false;
                    if (! isset($policy['default_currency_id'])) {
                        $policy['default_currency_id'] = 'orion_standard';
                        $dirty = true;
                    }
                    if (! isset($policy['default_starting_balance'])) {
                        $policy['default_starting_balance'] = 50;
                        $dirty = true;
                    }
                    if ($dirty) {
                        DB::table('worlds')->where('id', World::DEFAULT_WORLD_ID)->update([
                            'starting_character_policy' => json_encode($policy, JSON_UNESCAPED_UNICODE),
                            'updated_at' => now('UTC'),
                        ]);
                    }
                }
            }
        }

        (new EconomySeeder)->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('inventories');
        Schema::dropIfExists('item_templates');
        Schema::dropIfExists('wallets');
        Schema::dropIfExists('currencies');
    }
};
