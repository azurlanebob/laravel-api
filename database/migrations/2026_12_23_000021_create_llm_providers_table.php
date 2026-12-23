<?php

declare(strict_types=1);

use Database\Seeders\LlmProviderSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('llm_providers')) {
            Schema::create('llm_providers', function (Blueprint $table): void {
                $table->char('id', 26)->primary();
                $table->string('provider_key', 64)->unique('uq_llm_providers_key');
                $table->string('display_name', 64);
                $table->string('tier', 32)->default('cloud_free');
                $table->string('driver', 32)->default('openai_compatible');
                $table->string('base_url', 255)->nullable();
                $table->string('base_url_env', 64)->nullable();
                $table->string('api_key_env', 64)->nullable();
                $table->string('model', 128);
                $table->unsignedInteger('sort_order')->default(100);
                $table->boolean('is_enabled')->default(true);
                $table->unsignedInteger('timeout_sec')->nullable();
                $table->unsignedInteger('cooldown_sec')->nullable();
                $table->json('options')->nullable();
                $table->timestamps();

                $table->index(['is_enabled', 'sort_order'], 'idx_llm_providers_enabled_sort');
            });
        }

        (new LlmProviderSeeder)->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('llm_providers');
    }
};
