<?php

declare(strict_types=1);

namespace App\Modules\Observability\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Debug black-box log for LLM prompts, raw responses, parse status, and latency.
 * Intentionally never exposed via any player-facing API; pruned after 7 days.
 */
class LlmLog extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'llm_logs';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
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
    ];

    protected function casts(): array
    {
        return [
            'duration_ms' => 'integer',
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
