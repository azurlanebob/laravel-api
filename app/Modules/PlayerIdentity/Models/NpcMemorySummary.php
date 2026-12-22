<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Models;

use App\Modules\World\Models\World;
use Illuminate\Database\Eloquent\Model;

/**
 * Per-(world, npc, character) compressed short-term memory window (5-10 recent events + summary).
 */
final class NpcMemorySummary extends Model
{
    public const int MIN_WINDOW_SIZE = 5;

    public const int MAX_WINDOW_SIZE = 10;

    public const int DEFAULT_WINDOW_SIZE = 8;

    protected $table = 'npc_memory_summaries';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'world_id',
        'npc_id',
        'target_character_id',
        'summary',
        'recent_events',
        'recent_window_size',
        'summarized_up_to_message_id',
        'summarized_up_to_star_timestamp',
    ];

    protected function casts(): array
    {
        return [
            'recent_events' => 'array',
            'recent_window_size' => 'integer',
            'summarized_up_to_star_timestamp' => 'integer',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toInternalArray(): array
    {
        return [
            'id' => (string) $this->id,
            'world_id' => (string) ($this->world_id ?: World::DEFAULT_WORLD_ID),
            'npc_id' => (string) $this->npc_id,
            'target_character_id' => (string) $this->target_character_id,
            'summary' => (string) ($this->summary ?? ''),
            'recent_events' => is_array($this->recent_events) ? array_values($this->recent_events) : [],
            'recent_window_size' => max(
                self::MIN_WINDOW_SIZE,
                min(self::MAX_WINDOW_SIZE, (int) ($this->recent_window_size ?: self::DEFAULT_WINDOW_SIZE)),
            ),
            'summarized_up_to_message_id' => $this->summarized_up_to_message_id !== null ? (string) $this->summarized_up_to_message_id : null,
            'summarized_up_to_star_timestamp' => (int) $this->summarized_up_to_star_timestamp,
        ];
    }
}
