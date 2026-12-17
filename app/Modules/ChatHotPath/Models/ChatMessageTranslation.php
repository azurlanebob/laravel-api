<?php

declare(strict_types=1);

namespace App\Modules\ChatHotPath\Models;

use Illuminate\Database\Eloquent\Model;

final class ChatMessageTranslation extends Model
{
    protected $table = 'chat_message_translations';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'message_id',
        'locale',
        'translated_content',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
        ];
    }
}
