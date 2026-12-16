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
        'sender_type',
        'sender_id',
        'sender_name',
        'character_id',
        'content',
        'attachment_url',
        'scene_snapshot',
        'star_timestamp',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'scene_snapshot' => 'array',
            'star_timestamp' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * Serialize to the exact OpenAPI 3.1 Message schema (aligned with go-chat).
     *
     * @return array{
     *     id: string,
     *     room_id: string,
     *     sender_type: string,
     *     sender_id: string,
     *     sender_name: ?string,
     *     content: string,
     *     attachment_url: ?string,
     *     scene_snapshot: ?array<string, mixed>,
     *     created_at: string
     * }
     */
    public function toContractArray(): array
    {
        return [
            'id' => (string) $this->id,
            'room_id' => (string) $this->room_id,
            'sender_type' => (string) ($this->sender_type ?: 'user'),
            'sender_id' => (string) $this->sender_id,
            'sender_name' => $this->sender_name !== null ? (string) $this->sender_name : null,
            'content' => (string) $this->content,
            'attachment_url' => $this->attachment_url !== null ? (string) $this->attachment_url : null,
            'scene_snapshot' => is_array($this->scene_snapshot) ? $this->scene_snapshot : null,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
