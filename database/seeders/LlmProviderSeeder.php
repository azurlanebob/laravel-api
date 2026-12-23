<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class LlmProviderSeeder extends Seeder
{
    public function run(): void
    {
        $now = now('UTC');

        $defaults = [
            [
                'id' => '01JFLLMPROVIDER00000000001',
                'provider_key' => 'groq_primary',
                'display_name' => 'groq',
                'tier' => 'cloud_free',
                'driver' => 'openai_compatible',
                'base_url' => 'https://api.groq.com/openai/v1',
                'base_url_env' => null,
                'api_key_env' => 'GROQ_API_KEY',
                'model' => 'qwen/qwen3.8-27b',
                'sort_order' => 10,
                'is_enabled' => true,
                'timeout_sec' => 90,
                'cooldown_sec' => 300,
                'options' => null,
            ],
            [
                'id' => '01JFLLMPROVIDER00000000002',
                'provider_key' => 'openrouter_free',
                'display_name' => 'openrouter',
                'tier' => 'cloud_free',
                'driver' => 'openai_compatible',
                'base_url' => 'https://openrouter.ai/api/v1',
                'base_url_env' => null,
                'api_key_env' => 'OPENROUTER_API_KEY',
                'model' => 'google/gemma-4-31b-it:free',
                'sort_order' => 20,
                'is_enabled' => true,
                'timeout_sec' => 90,
                'cooldown_sec' => 300,
                'options' => null,
            ],
            [
                'id' => '01JFLLMPROVIDER00000000003',
                'provider_key' => 'win11_ollama',
                'display_name' => 'ollama',
                'tier' => 'local',
                'driver' => 'ollama',
                'base_url' => null,
                'base_url_env' => 'OLLAMA_BASE_URL',
                'api_key_env' => null,
                'model' => 'huihui_ai/qwen3-abliterated:8b',
                'sort_order' => 30,
                'is_enabled' => true,
                'timeout_sec' => 150,
                'cooldown_sec' => 300,
                'options' => json_encode(['default_think' => false], JSON_UNESCAPED_UNICODE),
            ],
        ];

        foreach ($defaults as $row) {
            if (DB::table('llm_providers')->where('provider_key', $row['provider_key'])->exists()) {
                continue;
            }
            DB::table('llm_providers')->insert(array_merge($row, [
                'created_at' => $now,
                'updated_at' => $now,
            ]));
        }
    }
}
