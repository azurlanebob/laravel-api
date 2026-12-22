<?php

declare(strict_types=1);

namespace App\Modules\ChatHotPath\Models;

use Illuminate\Database\Eloquent\Model;

final class NpcAvatar extends Model
{
    protected $table = 'npc_avatars';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'id',
        'world_id',
        'npc_id',
        'effective_star_time',
        'effective_star_timestamp',
        'image_url',
        'visual_prompt',
        'appearance_delta',
        'trigger_reason',
        'source_message_id',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'effective_star_time' => 'array',
            'effective_star_timestamp' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return array{
     *     id: string,
     *     npc_id: string,
     *     effective_star_time: ?array<string, mixed>,
     *     effective_star_timestamp: int,
     *     image_url: string,
     *     appearance_delta: ?string,
     *     trigger_reason: string,
     *     source_message_id: ?string,
     *     created_at: ?string
     * }
     */
    public function toApiArray(): array
    {
        return [
            'id' => (string) $this->id,
            'npc_id' => (string) $this->npc_id,
            'effective_star_time' => is_array($this->effective_star_time) ? $this->effective_star_time : null,
            'effective_star_timestamp' => (int) ($this->effective_star_timestamp ?? 0),
            'image_url' => (string) $this->image_url,
            'appearance_delta' => $this->appearance_delta !== null ? (string) $this->appearance_delta : null,
            'trigger_reason' => (string) ($this->trigger_reason ?: 'initial_spawn'),
            'source_message_id' => $this->source_message_id !== null ? (string) $this->source_message_id : null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
