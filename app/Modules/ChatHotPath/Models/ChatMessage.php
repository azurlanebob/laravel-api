<?php

declare(strict_types=1);

namespace App\Modules\ChatHotPath\Models;

use App\Modules\ChatHotPath\Support\SupportedLocales;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class ChatMessage extends Model
{
    protected $table = 'chat_messages';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'id',
        'world_id',
        'room_id',
        'chapter_id',
        'sender_type',
        'entry_type',
        'sender_id',
        'sender_name',
        'character_id',
        'source_locale',
        'content',
        'original_content',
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
     * @return HasMany<ChatMessageTranslation, $this>
     */
    public function translations(): HasMany
    {
        return $this->hasMany(ChatMessageTranslation::class, 'message_id', 'id');
    }

    /**
     * Serialize to the exact OpenAPI 3.1 Message schema (aligned with go-chat).
     *
     * @return array{
     *     id: string,
     *     room_id: string,
     *     sender_type: string,
     *     entry_type: string,
     *     beat_type: ?string,
     *     sender_id: string,
     *     sender_name: ?string,
     *     character_id: ?string,
     *     content: string,
     *     source_locale: string,
     *     original_content: ?string,
     *     canonical_content: string,
     *     locale: string,
     *     is_translated: bool,
     *     translation_pending: bool,
     *     attachment_url: ?string,
     *     sender_avatar_url: ?string,
     *     star_timestamp: int,
     *     scene_snapshot: ?array<string, mixed>,
     *     created_at: string
     * }
     */
    public function toContractArray(?string $viewerLocale = null, ?string $translatedContent = null, ?string $senderAvatarUrl = null): array
    {
        $viewer = SupportedLocales::normalize($viewerLocale);
        $sourceLocale = SupportedLocales::normalize($this->source_locale ?: SupportedLocales::DEFAULT_LOCALE);
        $canonicalContent = (string) $this->content;
        $rawOriginal = $this->original_content !== null && $this->original_content !== ''
            ? (string) $this->original_content
            : null;

        $displayContent = $canonicalContent;
        $resolvedLocale = SupportedLocales::DEFAULT_LOCALE;
        $isTranslated = false;
        $translationPending = false;

        if ($sourceLocale === $viewer && $rawOriginal !== null) {
            $displayContent = $rawOriginal;
            $resolvedLocale = $viewer;
        } elseif ($viewer === SupportedLocales::DEFAULT_LOCALE) {
            if ($sourceLocale === SupportedLocales::DEFAULT_LOCALE && $rawOriginal === null && self::containsNonEnglishScript($canonicalContent)) {
                $rawOriginal = $canonicalContent;
                if ($translatedContent !== null && $translatedContent !== '') {
                    $displayContent = $translatedContent;
                    $resolvedLocale = SupportedLocales::DEFAULT_LOCALE;
                    $isTranslated = true;
                } else {
                    $displayContent = $canonicalContent;
                    $resolvedLocale = SupportedLocales::DEFAULT_LOCALE;
                    $translationPending = true;
                }
            } elseif ($canonicalContent === '' && $rawOriginal !== null && $sourceLocale !== SupportedLocales::DEFAULT_LOCALE) {
                if ($translatedContent !== null && $translatedContent !== '') {
                    $displayContent = $translatedContent;
                    $canonicalContent = $translatedContent;
                    $resolvedLocale = SupportedLocales::DEFAULT_LOCALE;
                    $isTranslated = true;
                } else {
                    $displayContent = $rawOriginal;
                    $resolvedLocale = $sourceLocale;
                    $translationPending = true;
                }
            } else {
                $displayContent = $canonicalContent;
                $resolvedLocale = SupportedLocales::DEFAULT_LOCALE;
                $isTranslated = $sourceLocale !== SupportedLocales::DEFAULT_LOCALE;
            }
        } elseif ($translatedContent !== null && $translatedContent !== '') {
            $displayContent = $translatedContent;
            $resolvedLocale = $viewer;
            $isTranslated = true;
        } elseif ($sourceLocale === $viewer) {
            $displayContent = $canonicalContent;
            $resolvedLocale = $viewer;
        } else {
            if ($canonicalContent !== '') {
                $displayContent = $canonicalContent;
                $resolvedLocale = SupportedLocales::DEFAULT_LOCALE;
            } else {
                $displayContent = (string) ($rawOriginal ?? '');
                $resolvedLocale = $sourceLocale;
            }
            $translationPending = true;
        }

        $starTs = (int) ($this->star_timestamp ?? 0);
        if ($starTs === 0 && is_array($this->scene_snapshot) && isset($this->scene_snapshot['star_timestamp'])) {
            $starTs = (int) $this->scene_snapshot['star_timestamp'];
        }

        $senderType = (string) ($this->sender_type ?: 'user');
        $beatType = (is_array($this->scene_snapshot) && isset($this->scene_snapshot['beat_type']) && is_string($this->scene_snapshot['beat_type']) && trim($this->scene_snapshot['beat_type']) !== '')
            ? trim($this->scene_snapshot['beat_type'])
            : null;
        $entryType = trim((string) ($this->entry_type ?? ''));
        if ($entryType === '' || ($senderType !== 'narrator' && $beatType === 'action_only' && $entryType === 'dialogue')) {
            $entryType = $senderType === 'narrator'
                ? 'narration'
                : ($beatType === 'action_only' ? 'action' : 'dialogue');
        }
        if ($beatType === null && $entryType === 'action') {
            $beatType = 'action_only';
        }

        return [
            'id' => (string) $this->id,
            'room_id' => (string) $this->room_id,
            'sender_type' => $senderType,
            'entry_type' => $entryType,
            'beat_type' => $beatType,
            'sender_id' => (string) $this->sender_id,
            'sender_name' => $this->sender_name !== null ? (string) $this->sender_name : null,
            'character_id' => ($this->character_id !== null && $this->character_id !== '') ? (string) $this->character_id : null,
            'content' => $displayContent,
            'source_locale' => $sourceLocale,
            'original_content' => $rawOriginal,
            'canonical_content' => $canonicalContent,
            'locale' => $resolvedLocale,
            'is_translated' => $isTranslated,
            'translation_pending' => $translationPending,
            'attachment_url' => $this->attachment_url !== null ? (string) $this->attachment_url : null,
            'sender_avatar_url' => ($senderAvatarUrl !== null && $senderAvatarUrl !== '') ? $senderAvatarUrl : null,
            'star_timestamp' => $starTs,
            'scene_snapshot' => is_array($this->scene_snapshot) ? $this->scene_snapshot : null,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }

    public static function containsNonEnglishScript(string $text): bool
    {
        return preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Cyrillic}]/u', $text) === 1;
    }
}
