<?php

declare(strict_types=1);

namespace App\Modules\ChatHotPath\Models;

use Illuminate\Database\Eloquent\Model;

final class ChatMessage extends Model
{
    protected $table = 'chat_messages';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'id',
        'room_id',
        'sender_id',
        'content',
        'attachment_url',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * Serialize to the exact OpenAPI 3.1 Message schema.
     *
     * @return array{id: string, room_id: string, sender_id: string, content: string, attachment_url: ?string, created_at: string}
     */
    public function toContractArray(): array
    {
        return [
            'id' => (string) $this->id,
            'room_id' => (string) $this->room_id,
            'sender_id' => (string) $this->sender_id,
            'content' => (string) $this->content,
            'attachment_url' => $this->attachment_url !== null ? (string) $this->attachment_url : null,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
