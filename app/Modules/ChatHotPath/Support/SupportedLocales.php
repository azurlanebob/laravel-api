<?php

declare(strict_types=1);

namespace App\Modules\ChatHotPath\Support;

final class SupportedLocales
{
    public const string DEFAULT_LOCALE = 'en';

    /** @var list<string> */
    public const array ALL = [
        'en',
        'zh-CN',
        'zh-TW',
        'ja',
        'ko',
        'es',
        'pt-BR',
        'fr',
        'de',
        'ru',
        'id',
    ];

    public static function normalize(?string $raw): string
    {
        if ($raw === null) {
            return self::DEFAULT_LOCALE;
        }
        $normalized = strtolower(str_replace('_', '-', trim($raw)));
        if ($normalized === '') {
            return self::DEFAULT_LOCALE;
        }

        foreach (self::ALL as $canonical) {
            if (strtolower($canonical) === $normalized) {
                return $canonical;
            }
        }

        $parts = explode('-', $normalized);
        $base = $parts[0] ?? '';

        if ($base === 'zh') {
            foreach ($parts as $part) {
                if (in_array($part, ['hant', 'tw', 'hk', 'mo'], true)) {
                    return 'zh-TW';
                }
            }

            return 'zh-CN';
        }

        if ($base === 'pt') {
            return 'pt-BR';
        }

        if ($base === 'in') {
            return 'id';
        }

        foreach (self::ALL as $canonical) {
            if (strtolower($canonical) === $base) {
                return $canonical;
            }
        }

        return self::DEFAULT_LOCALE;
    }

    public static function fromAcceptLanguage(?string $header): string
    {
        if ($header === null || trim($header) === '') {
            return self::DEFAULT_LOCALE;
        }

        foreach (explode(',', $header) as $segment) {
            $tag = trim(explode(';', $segment)[0] ?? '');
            if ($tag === '' || $tag === '*') {
                continue;
            }
            $matched = self::normalize($tag);
            if ($matched !== self::DEFAULT_LOCALE || str_starts_with(strtolower($tag), 'en')) {
                return $matched;
            }
        }

        return self::DEFAULT_LOCALE;
    }
}
