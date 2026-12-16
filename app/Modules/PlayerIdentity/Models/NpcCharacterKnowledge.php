<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Models;

use Illuminate\Database\Eloquent\Model;

final class NpcCharacterKnowledge extends Model
{
    protected $table = 'npc_character_knowledge';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'npc_id',
        'target_character_id',
        'fact_category',
        'fact_content',
        'source_type',
        'source_actor_id',
        'source_actor_name',
        'room_id',
        'learned_at',
    ];

    protected function casts(): array
    {
        return [
            'learned_at' => 'immutable_datetime',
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
     *     learned_at: string
     * }
     */
    public function toContractArray(): array
    {
        return [
            'id' => (string) $this->id,
            'npc_id' => (string) $this->npc_id,
            'target_character_id' => (string) $this->target_character_id,
            'fact_category' => (string) $this->fact_category,
            'fact_content' => (string) $this->fact_content,
            'source_type' => (string) $this->source_type,
            'source_actor_id' => $this->source_actor_id !== null ? (string) $this->source_actor_id : null,
            'source_actor_name' => (string) $this->source_actor_name,
            'room_id' => $this->room_id !== null ? (string) $this->room_id : null,
            'learned_at' => $this->learned_at->toIso8601String(),
        ];
    }
}
