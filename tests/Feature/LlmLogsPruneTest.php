<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Observability\Models\LlmLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class LlmLogsPruneTest extends TestCase
{
    use RefreshDatabase;

    public function test_llm_logs_table_has_expected_columns(): void
    {
        $this->assertTrue(Schema::hasTable('llm_logs'));
        $this->assertTrue(Schema::hasColumns('llm_logs', [
            'id',
            'world_id',
            'room_id',
            'role_type',
            'entity_id',
            'provider',
            'model',
            'prompt_text',
            'raw_response',
            'parse_status',
            'error_message',
            'duration_ms',
            'meta',
            'created_at',
        ]));
    }

    public function test_prune_command_deletes_only_logs_older_than_seven_days_in_batches(): void
    {
        $expiredIds = [];
        for ($i = 0; $i < 5; $i++) {
            $id = (string) Str::ulid();
            $expiredIds[] = $id;
            LlmLog::create([
                'id' => $id,
                'world_id' => 'world_medieval',
                'room_id' => 'tavern-1',
                'role_type' => 'npc',
                'entity_id' => 'npc-innkeeper',
                'provider' => 'ollama',
                'model' => 'qwen3:14b',
                'prompt_text' => 'System prompt',
                'raw_response' => 'Hello traveler',
                'parse_status' => 'ok',
                'duration_ms' => 1450,
                'meta' => ['eval_count' => 32],
                'created_at' => now()->subDays(8 + $i),
            ]);
        }

        $recentId = (string) Str::ulid();
        LlmLog::create([
            'id' => $recentId,
            'world_id' => 'world_medieval',
            'room_id' => 'tavern-1',
            'role_type' => 'gm_choreography',
            'entity_id' => null,
            'provider' => 'groq',
            'model' => 'llama-3.3-70b-versatile',
            'prompt_text' => 'Choreography prompt',
            'raw_response' => '{"round_mode":"npc_beats"}',
            'parse_status' => 'ok',
            'duration_ms' => 410,
            'created_at' => now()->subDays(6),
        ]);

        $freshId = (string) Str::ulid();
        LlmLog::create([
            'id' => $freshId,
            'world_id' => 'world_medieval',
            'room_id' => 'tavern-1',
            'role_type' => 'narrator',
            'provider' => 'openrouter',
            'model' => 'meta-llama/llama-3.3-70b-instruct:free',
            'parse_status' => 'ok',
            'duration_ms' => 520,
            'created_at' => now()->subMinutes(10),
        ]);

        $this->artisan('llm-logs:prune', ['--days' => 7, '--chunk' => 2])
            ->expectsOutputToContain('Pruned 5 llm_logs rows older than 7 days.')
            ->assertExitCode(0);

        foreach ($expiredIds as $id) {
            $this->assertDatabaseMissing('llm_logs', ['id' => $id]);
        }
        $this->assertDatabaseHas('llm_logs', ['id' => $recentId]);
        $this->assertDatabaseHas('llm_logs', ['id' => $freshId]);
    }

    public function test_prune_command_rejects_invalid_options(): void
    {
        $this->artisan('llm-logs:prune', ['--days' => 0])
            ->assertExitCode(1);

        $this->artisan('llm-logs:prune', ['--chunk' => 0])
            ->assertExitCode(1);
    }
}
