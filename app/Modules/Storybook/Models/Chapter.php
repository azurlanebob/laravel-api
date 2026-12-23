<?php

declare(strict_types=1);

namespace App\Modules\Storybook\Models;

use Illuminate\Database\Eloquent\Model;

final class Chapter extends Model
{
    protected $table = 'chapters';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'world_id',
        'room_id',
        'character_id',
        'location_id',
        'location_name',
        'title_canonical',
        'title_custom',
        'title_translations',
        'title_status',
        'start_star_timestamp',
        'end_star_timestamp',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'title_translations' => 'array',
            'start_star_timestamp' => 'integer',
            'end_star_timestamp' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
