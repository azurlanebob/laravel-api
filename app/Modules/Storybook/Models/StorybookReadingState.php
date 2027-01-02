<?php

declare(strict_types=1);

namespace App\Modules\Storybook\Models;

use Illuminate\Database\Eloquent\Model;

final class StorybookReadingState extends Model
{
    protected $table = 'storybook_reading_states';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'user_sub',
        'world_id',
        'entity_type',
        'entity_id',
        'is_favorited',
        'favorited_updated_at_ms',
        'last_read_message_id',
        'last_read_star_timestamp',
        'last_read_chapter_id',
        'progress_updated_at_ms',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'is_favorited' => 'boolean',
            'favorited_updated_at_ms' => 'integer',
            'last_read_star_timestamp' => 'integer',
            'progress_updated_at_ms' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
