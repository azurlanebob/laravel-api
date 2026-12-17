<?php

declare(strict_types=1);

namespace App\Modules\ChatHotPath\Repositories;

use App\Modules\ChatHotPath\Contracts\MessageRepositoryInterface;
use App\Modules\ChatHotPath\Models\ChatMessage;
use App\Modules\ChatHotPath\Models\ChatMessageTranslation;
use App\Modules\ChatHotPath\Support\SupportedLocales;

final class TiDbMessageRepository implements MessageRepositoryInterface
{
    public function fetchCursorPage(string $roomId, ?string $beforeId, int $limit, string $locale = 'en'): array
    {
        $viewerLocale = SupportedLocales::normalize($locale);
        $query = ChatMessage::query()
            ->where('room_id', $roomId)
            ->orderByDesc('id');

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
                static fn (ChatMessage $m): bool => ($m->source_locale === null || $m->source_locale === '' || $m->source_locale === SupportedLocales::DEFAULT_LOCALE)
                    && ($m->original_content === null || $m->original_content === '')
                    && ChatMessage::containsNonEnglishScript((string) $m->content)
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

        return $messages
            ->map(static fn (ChatMessage $message): array => $message->toContractArray(
                $viewerLocale,
                isset($translationMap[$message->id]) ? (string) $translationMap[$message->id] : null,
            ))
            ->values()
            ->all();
    }
}
