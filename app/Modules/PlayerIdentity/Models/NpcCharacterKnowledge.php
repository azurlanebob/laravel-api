<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Models;

use App\Modules\PlayerIdentity\Support\StarCalendar;
use Illuminate\Database\Eloquent\Model;

final class NpcCharacterKnowledge extends Model
{
    public const string VISIBILITY_CHARACTER = 'character';

    public const string VISIBILITY_WORLD = 'world';

    protected $table = 'npc_character_knowledge';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'world_id',
        'npc_id',
        'target_character_id',
        'visibility',
        'fact_category',
        'fact_content',
        'source_type',
        'source_actor_id',
        'source_actor_name',
        'room_id',
        'learned_at',
        'learned_star_time',
        'learned_star_timestamp',
        'is_suspected',
    ];

    protected function casts(): array
    {
        return [
            'learned_at' => 'immutable_datetime',
            'learned_star_time' => 'array',
            'learned_star_timestamp' => 'integer',
            'is_suspected' => 'boolean',
        ];
    }

    /**
     * @return array{
     *     id: string,
     *     npc_id: string,
     *     target_character_id: string,
     *     fact_category: string,
     *     fact_content: string,
     *     source_type: string,
     *     source_actor_id: ?string,
     *     source_actor_name: string,
     *     room_id: ?string,
     *     learned_at: string,
     *     learned_star_time: array{year: int, month: int, day: int, hour: int, minute: int},
     *     learned_star_timestamp: int,
     *     is_suspected: bool
     * }
     */
    public function toContractArray(): array
    {
        $starTime = is_array($this->learned_star_time)
            ? StarCalendar::normalize($this->learned_star_time)
            : StarCalendar::defaultStartTime();
        $starTs = $this->learned_star_timestamp
            ? (int) $this->learned_star_timestamp
            : StarCalendar::toTimestamp($starTime);

        return [
            'id' => (string) $this->id,
            'world_id' => (string) ($this->world_id ?: 'world_medieval'),
            'npc_id' => (string) $this->npc_id,
            'target_character_id' => (string) $this->target_character_id,
            'visibility' => (string) ($this->visibility ?: self::VISIBILITY_CHARACTER),
            'fact_category' => (string) $this->fact_category,
            'fact_content' => (string) $this->fact_content,
            'source_type' => (string) $this->source_type,
            'source_actor_id' => $this->source_actor_id !== null ? (string) $this->source_actor_id : null,
            'source_actor_name' => (string) $this->source_actor_name,
            'room_id' => $this->room_id !== null ? (string) $this->room_id : null,
            'learned_at' => $this->learned_at->toIso8601String(),
            'learned_star_time' => $starTime,
            'learned_star_timestamp' => $starTs,
            'is_suspected' => (bool) $this->is_suspected,
        ];
    }
}
