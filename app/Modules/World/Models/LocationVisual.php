<?php

declare(strict_types=1);

namespace App\Modules\World\Models;

use Illuminate\Database\Eloquent\Model;

final class LocationVisual extends Model
{
    protected $table = 'location_visuals';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'id',
        'world_id',
        'location_id',
        'entity_state_id',
        'status',
        'visual_seed',
        'image_url',
        'visual_prompt',
        'effective_star_time',
        'effective_star_timestamp',
        'source_message_id',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'visual_seed' => 'integer',
            'effective_star_time' => 'array',
            'effective_star_timestamp' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * Public API projection strips visual_prompt engineering details.
     *
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'id' => (string) $this->id,
            'world_id' => (string) $this->world_id,
            'location_id' => (string) $this->location_id,
            'entity_state_id' => $this->entity_state_id !== null ? (string) $this->entity_state_id : null,
            'status' => (string) ($this->status ?: 'intact'),
            'image_url' => (string) $this->image_url,
            'effective_star_time' => is_array($this->effective_star_time) ? $this->effective_star_time : null,
            'effective_star_timestamp' => (int) ($this->effective_star_timestamp ?? 0),
            'source_message_id' => $this->source_message_id !== null ? (string) $this->source_message_id : null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
