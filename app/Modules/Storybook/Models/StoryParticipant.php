<?php

declare(strict_types=1);

namespace App\Modules\Storybook\Models;

use Illuminate\Database\Eloquent\Model;

final class StoryParticipant extends Model
{
    protected $table = 'story_participants';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'message_id',
        'entity_type',
        'entity_id',
        'world_id',
        'participant_role',
        'star_timestamp',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'star_timestamp' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }
}
