<?php

declare(strict_types=1);

namespace App\Modules\ChatHotPath\Models;

use Illuminate\Database\Eloquent\Model;

final class ActorAvatar extends Model
{
    public const string ACTOR_TYPE_NPC = 'npc';

    public const string ACTOR_TYPE_CHARACTER = 'character';

    protected $table = 'actor_avatars';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'id',
        'world_id',
        'actor_type',
        'actor_id',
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
     * Resolve the causally safe avatar URL at `asOfStarTimestamp` from an avatar timeline.
     *
     * @param  iterable<int, ActorAvatar>  $avatars
     */
    public static function resolveUrlAt(iterable $avatars, int $asOfStarTimestamp): ?string
    {
        $bestTs = -1;
        $bestId = '';
        $bestUrl = null;

        foreach ($avatars as $entry) {
            $effTs = (int) ($entry->effective_star_timestamp ?? 0);
            if ($asOfStarTimestamp >= 0 && $effTs > $asOfStarTimestamp) {
                continue;
            }
            $url = trim((string) ($entry->image_url ?? ''));
            if ($url === '') {
                continue;
            }
            $entryId = (string) $entry->id;
            if ($bestUrl === null || $effTs > $bestTs || ($effTs === $bestTs && strcmp($entryId, $bestId) > 0)) {
                $bestTs = $effTs;
                $bestId = $entryId;
                $bestUrl = $url;
            }
        }

        return $bestUrl;
    }

    /**
     * @return array{
     *     id: string,
     *     world_id: string,
     *     actor_type: string,
     *     actor_id: string,
     *     npc_id?: string,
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
        $actorType = (string) ($this->actor_type ?: self::ACTOR_TYPE_NPC);
        $actorId = (string) $this->actor_id;

        $payload = [
            'id' => (string) $this->id,
            'world_id' => (string) ($this->world_id ?: 'world_medieval'),
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'effective_star_time' => is_array($this->effective_star_time) ? $this->effective_star_time : null,
            'effective_star_timestamp' => (int) ($this->effective_star_timestamp ?? 0),
            'image_url' => (string) $this->image_url,
            'appearance_delta' => $this->appearance_delta !== null ? (string) $this->appearance_delta : null,
            'trigger_reason' => (string) ($this->trigger_reason ?: 'initial_spawn'),
            'source_message_id' => $this->source_message_id !== null ? (string) $this->source_message_id : null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];

        if ($actorType === self::ACTOR_TYPE_NPC) {
            $payload['npc_id'] = $actorId;
        }

        return $payload;
    }
}
