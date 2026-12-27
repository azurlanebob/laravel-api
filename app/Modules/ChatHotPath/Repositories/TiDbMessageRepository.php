<?php

declare(strict_types=1);

namespace App\Modules\ChatHotPath\Repositories;

use App\Modules\ChatHotPath\Contracts\MessageRepositoryInterface;
use App\Modules\ChatHotPath\Models\ActorAvatar;
use App\Modules\ChatHotPath\Models\ChatMessage;
use App\Modules\ChatHotPath\Models\ChatMessageTranslation;
use App\Modules\ChatHotPath\Support\SupportedLocales;

final class TiDbMessageRepository implements MessageRepositoryInterface
{
    public function fetchCursorPage(string $roomId, ?string $beforeId, int $limit, string $locale = 'en', ?int $viewerStarTimestamp = null, ?string $characterId = null): array
    {
        $viewerLocale = SupportedLocales::normalize($locale);
        $query = ChatMessage::query()
            ->where('room_id', $roomId)
            ->orderByDesc('id');

        if ($characterId !== null && $characterId !== '') {
            $query->where('character_id', $characterId);
            if ($viewerStarTimestamp !== null && $viewerStarTimestamp > 0) {
                $query->where(static function ($sub) use ($viewerStarTimestamp): void {
                    $sub->whereNull('star_timestamp')
                        ->orWhere('star_timestamp', 0)
                        ->orWhere('star_timestamp', '<=', $viewerStarTimestamp);
                });
            }
        }

        if ($beforeId !== null && $beforeId !== '') {
            $query->where('id', '<', $beforeId);
        }

        // Fetch limit + 1 rows to determine `has_more` without running COUNT(*) or OFFSET
        $messages = $query
            ->limit($limit + 1)
            ->get();

        $needTranslations = $viewerLocale !== SupportedLocales::DEFAULT_LOCALE;
        if (! $needTranslations && $messages->isNotEmpty()) {
            $needTranslations = $messages->contains(
                static fn (ChatMessage $m): bool => (
                    ($m->source_locale === null || $m->source_locale === '' || $m->source_locale === SupportedLocales::DEFAULT_LOCALE)
                    && ($m->original_content === null || $m->original_content === '')
                    && ChatMessage::containsNonEnglishScript((string) $m->content)
                ) || (
                    $m->source_locale !== null
                    && $m->source_locale !== ''
                    && $m->source_locale !== SupportedLocales::DEFAULT_LOCALE
                    && trim((string) $m->content) === ''
                )
            );
        }

        $translationMap = [];
        if ($needTranslations && $messages->isNotEmpty()) {
            $ids = $messages->pluck('id')->all();
            $translationMap = ChatMessageTranslation::query()
                ->whereIn('message_id', $ids)
                ->where('locale', $viewerLocale)
                ->pluck('translated_content', 'message_id')
                ->all();
        }

        /** @var array<string, array<string, list<ActorAvatar>>> $avatarsByActor */
        $avatarsByActor = [
            ActorAvatar::ACTOR_TYPE_NPC => [],
            ActorAvatar::ACTOR_TYPE_CHARACTER => [],
        ];

        $npcIds = $messages
            ->filter(static fn (ChatMessage $m): bool => $m->sender_type === 'npc' && $m->sender_id !== '')
            ->pluck('sender_id')
            ->unique()
            ->values()
            ->all();

        $characterIds = $messages
            ->filter(static fn (ChatMessage $m): bool => $m->sender_type === 'user' && (str_starts_with((string) $m->sender_id, 'char:') || trim((string) ($m->character_id ?? '')) !== ''))
            ->map(static fn (ChatMessage $m): string => str_starts_with((string) $m->sender_id, 'char:')
                ? substr((string) $m->sender_id, 5)
                : trim((string) ($m->character_id ?? '')))
            ->filter(static fn (string $id): bool => $id !== '')
            ->unique()
            ->values()
            ->all();

        if ($npcIds !== [] || $characterIds !== []) {
            $avatarRows = ActorAvatar::query()
                ->where(static function ($q) use ($npcIds, $characterIds): void {
                    if ($npcIds !== []) {
                        $q->orWhere(static function ($sub) use ($npcIds): void {
                            $sub->where('actor_type', ActorAvatar::ACTOR_TYPE_NPC)
                                ->whereIn('actor_id', $npcIds);
                        });
                    }
                    if ($characterIds !== []) {
                        $q->orWhere(static function ($sub) use ($characterIds): void {
                            $sub->where('actor_type', ActorAvatar::ACTOR_TYPE_CHARACTER)
                                ->whereIn('actor_id', $characterIds);
                        });
                    }
                })
                ->orderByDesc('effective_star_timestamp')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get();

            foreach ($avatarRows as $avatarRow) {
                $avatarsByActor[(string) $avatarRow->actor_type][(string) $avatarRow->actor_id][] = $avatarRow;
            }
        }

        return $messages
            ->map(static function (ChatMessage $message) use ($viewerLocale, $translationMap, $avatarsByActor, $viewerStarTimestamp): array {
                $avatarUrl = self::resolveAvatarUrl($message, $avatarsByActor, $viewerStarTimestamp);

                return $message->toContractArray(
                    $viewerLocale,
                    isset($translationMap[$message->id]) ? (string) $translationMap[$message->id] : null,
                    $avatarUrl,
                );
            })
            ->values()
            ->all();
    }

    /**
     * Resolve the causal actor avatar URL (for both NPCs and player characters) at the message's
     * authoring Star Calendar timestamp (capped by viewerStarTimestamp when supplied so future portraits never leak).
     *
     * @param  array<string, array<string, list<ActorAvatar>>>  $avatarsByActor
     */
    private static function resolveAvatarUrl(ChatMessage $message, array $avatarsByActor, ?int $viewerStarTimestamp): ?string
    {
        $actorType = '';
        $actorId = '';
        if ($message->sender_type === 'npc' && $message->sender_id !== '') {
            $actorType = ActorAvatar::ACTOR_TYPE_NPC;
            $actorId = (string) $message->sender_id;
        } elseif ($message->sender_type === 'user') {
            $senderId = (string) $message->sender_id;
            $actorId = str_starts_with($senderId, 'char:')
                ? substr($senderId, 5)
                : trim((string) ($message->character_id ?? ''));
            if ($actorId === '') {
                return null;
            }
            $actorType = ActorAvatar::ACTOR_TYPE_CHARACTER;
        } else {
            return null;
        }

        $timeline = $avatarsByActor[$actorType][$actorId] ?? [];
        if ($timeline === []) {
            return null;
        }

        $msgTs = (int) ($message->star_timestamp ?? 0);
        if ($msgTs === 0 && is_array($message->scene_snapshot) && isset($message->scene_snapshot['star_timestamp'])) {
            $msgTs = (int) $message->scene_snapshot['star_timestamp'];
        }

        if ($msgTs > 0 && $viewerStarTimestamp !== null && $viewerStarTimestamp > 0) {
            $cap = min($msgTs, $viewerStarTimestamp);
        } elseif ($msgTs > 0) {
            $cap = $msgTs;
        } elseif ($viewerStarTimestamp !== null && $viewerStarTimestamp > 0) {
            $cap = $viewerStarTimestamp;
        } else {
            $cap = 0;
        }

        return ActorAvatar::resolveUrlAt($timeline, $cap);
    }
}
