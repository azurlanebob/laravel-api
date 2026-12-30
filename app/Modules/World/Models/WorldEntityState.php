<?php

declare(strict_types=1);

namespace App\Modules\World\Models;

use Illuminate\Database\Eloquent\Model;

final class WorldEntityState extends Model
{
    public const string ENTITY_LOCATION = 'location';
    public const string ENTITY_LOCATION_WEATHER = 'location_weather';
    public const string ENTITY_LOCATION_TENANCY = 'location_tenancy';
    public const string ENTITY_OBJECT = 'object';
    public const string ENTITY_ITEM = 'item';
    public const string ENTITY_NPC = 'npc';
    public const string ENTITY_NPC_IDENTITY = 'npc_identity';
    public const string ENTITY_NPC_APPEARANCE = 'npc_appearance';
    public const string ENTITY_NPC_RELATION = 'npc_relation';
    public const string ENTITY_ACTOR_TRAINING = 'actor_training';
    public const string ENTITY_ACTOR_EXTERNAL_BONUS = 'actor_external_bonus';
    public const string ENTITY_ACTOR_APPEARANCE_STATE = 'actor_appearance_state';
    public const string ENTITY_MOUNT_COOLDOWN = 'mount_cooldown';
    public const string ENTITY_FACTION = 'faction';

    protected $table = 'world_entity_states';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'id',
        'world_id',
        'entity_type',
        'entity_id',
        'status',
        'prerequisite_status',
        'state_payload',
        'summary_en',
        'summary_original',
        'summary_translations',
        'source_locale',
        'is_major_event',
        'effective_star_time',
        'effective_star_timestamp',
        'causal_character_id',
        'source_message_id',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'state_payload' => 'array',
            'summary_translations' => 'array',
            'is_major_event' => 'boolean',
            'effective_star_time' => 'array',
            'effective_star_timestamp' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function resolveSummaryForLocale(string $locale): string
    {
        $translations = is_array($this->summary_translations) ? $this->summary_translations : [];
        if (isset($translations[$locale]) && trim((string) $translations[$locale]) !== '') {
            return trim((string) $translations[$locale]);
        }
        if ($locale === (string) ($this->source_locale ?: 'en') && trim((string) $this->summary_original) !== '') {
            return trim((string) $this->summary_original);
        }
        if (trim((string) $this->summary_en) !== '') {
            return trim((string) $this->summary_en);
        }

        return trim((string) $this->summary_original);
    }

    /**
     * Public-safe projection without leaking hidden NPC internal goals or system fields.
     *
     * @return array<string, mixed>
     */
    public function toPublicArray(string $locale = 'en'): array
    {
        return [
            'id' => (string) $this->id,
            'world_id' => (string) $this->world_id,
            'entity_type' => (string) $this->entity_type,
            'entity_id' => (string) $this->entity_id,
            'status' => (string) $this->status,
            'summary' => $this->resolveSummaryForLocale($locale),
            'is_major_event' => (bool) $this->is_major_event,
            'effective_star_time' => is_array($this->effective_star_time) ? $this->effective_star_time : null,
            'effective_star_timestamp' => (int) ($this->effective_star_timestamp ?? 0),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
