<?php

declare(strict_types=1);

namespace App\Modules\Storybook\Models;

use Illuminate\Database\Eloquent\Model;

final class StorybookBookmark extends Model
{
    protected $table = 'storybook_bookmarks';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'user_sub',
        'world_id',
        'entity_type',
        'entity_id',
        'message_id',
        'chapter_id',
        'star_timestamp',
        'note',
        'excerpt',
        'is_deleted',
        'client_updated_at_ms',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'star_timestamp' => 'integer',
            'is_deleted' => 'boolean',
            'client_updated_at_ms' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
