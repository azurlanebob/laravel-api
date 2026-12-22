<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Models;

use App\Modules\World\Models\World;
use Illuminate\Database\Eloquent\Model;

/**
 * Per-(world, npc, character) relationship state and backend-only internal thought window.
 * Numerical affinity and recent_thoughts MUST NEVER be exposed to player sidebars or storybooks.
 */
final class NpcPlayerRelationship extends Model
{
    public const int MIN_AFFINITY = -100;

    public const int MAX_AFFINITY = 100;

    public const int MAX_DELTA_PER_TURN = 20;

    public const int MAX_RECENT_THOUGHTS = 3;

    protected $table = 'npc_player_relationships';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'world_id',
        'npc_id',
        'target_character_id',
        'acquaintance_status',
        'affinity',
        'impression_tags',
        'recent_thoughts',
        'last_interaction_star_timestamp',
    ];

    protected function casts(): array
    {
        return [
            'affinity' => 'integer',
            'impression_tags' => 'array',
            'recent_thoughts' => 'array',
            'last_interaction_star_timestamp' => 'integer',
        ];
    }

    public static function clampDelta(int $delta): int
    {
        return max(-self::MAX_DELTA_PER_TURN, min(self::MAX_DELTA_PER_TURN, $delta));
    }

    public static function clampAffinity(int $affinity): int
    {
        return max(self::MIN_AFFINITY, min(self::MAX_AFFINITY, $affinity));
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
            'acquaintance_status' => (string) ($this->acquaintance_status ?: 'stranger'),
            'affinity' => self::clampAffinity((int) $this->affinity),
            'impression_tags' => is_array($this->impression_tags) ? array_values($this->impression_tags) : [],
            'recent_thoughts' => is_array($this->recent_thoughts) ? array_slice(array_values($this->recent_thoughts), -self::MAX_RECENT_THOUGHTS) : [],
            'last_interaction_star_timestamp' => (int) $this->last_interaction_star_timestamp,
        ];
    }
}
