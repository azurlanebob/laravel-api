<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Observability\Models\LlmProvider;
use Database\Seeders\LlmProviderSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LlmProvidersTableTest extends TestCase
{
    use RefreshDatabase;

    public function test_llm_providers_table_has_expected_columns_and_default_rows(): void
    {
        $this->assertTrue(Schema::hasTable('llm_providers'));
        $this->assertTrue(Schema::hasColumns('llm_providers', [
            'id',
            'provider_key',
            'display_name',
            'tier',
            'driver',
            'base_url',
            'base_url_env',
            'api_key_env',
            'model',
            'sort_order',
            'is_enabled',
            'timeout_sec',
            'cooldown_sec',
            'options',
            'created_at',
            'updated_at',
        ]));

        $providers = LlmProvider::query()
            ->where('is_enabled', true)
            ->orderBy('sort_order')
            ->get();

        $this->assertCount(3, $providers);
        $this->assertSame(['groq_primary', 'openrouter_free', 'win11_ollama'], $providers->pluck('provider_key')->all());
        $this->assertSame(['groq', 'openrouter', 'ollama'], $providers->pluck('display_name')->all());
        $this->assertSame(['cloud_free', 'cloud_free', 'local'], $providers->pluck('tier')->all());
        $this->assertSame(['openai_compatible', 'openai_compatible', 'ollama'], $providers->pluck('driver')->all());

        // Ensure gptproto is completely absent
        $this->assertDatabaseMissing('llm_providers', ['display_name' => 'gptproto']);
        $this->assertDatabaseMissing('llm_providers', ['provider_key' => 'gptproto']);

        // Ensure env key names are stored, never plaintext secrets
        $this->assertSame('GROQ_API_KEY', $providers[0]->api_key_env);
        $this->assertSame('OPENROUTER_API_KEY', $providers[1]->api_key_env);
        $this->assertSame('OLLAMA_BASE_URL', $providers[2]->base_url_env);
        $this->assertSame(['default_think' => false], $providers[2]->options);
    }

    public function test_llm_provider_seeder_is_idempotent_and_preserves_custom_order(): void
    {
        LlmProvider::query()
            ->where('provider_key', 'openrouter_free')
            ->update([
                'sort_order' => 5,
                'is_enabled' => false,
            ]);

        (new LlmProviderSeeder)->run();

        $this->assertSame(3, LlmProvider::query()->count());
        $openRouter = LlmProvider::query()->where('provider_key', 'openrouter_free')->firstOrFail();
        $this->assertSame(5, $openRouter->sort_order);
        $this->assertFalse($openRouter->is_enabled);
    }
}
