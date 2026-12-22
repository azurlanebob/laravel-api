<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Support;

final class StarCalendar
{
    public const int DEFAULT_YEAR = 1100;

    public const int DEFAULT_MONTH = 1;

    public const int DEFAULT_DAY = 1;

    public const int DEFAULT_HOUR = 18;

    public const int DEFAULT_MINUTE = 30;

    /**
     * Canonical character creation time periods (早上 / 中午 / 下午 / 晚上) mapped to 24-hour clock.
     *
     * @var array<string, array{hour: int, minute: int}>
     */
    public const array CREATION_TIME_PERIOD_MAP = [
        'morning' => ['hour' => 8, 'minute' => 0],
        '早上' => ['hour' => 8, 'minute' => 0],
        'noon' => ['hour' => 12, 'minute' => 0],
        '中午' => ['hour' => 12, 'minute' => 0],
        'afternoon' => ['hour' => 15, 'minute' => 0],
        '下午' => ['hour' => 15, 'minute' => 0],
        'evening' => ['hour' => 20, 'minute' => 0],
        '晚上' => ['hour' => 20, 'minute' => 0],
    ];

    /**
     * @var list<string>
     */
    public const array CREATION_PERIOD_VALUES = [
        'morning',
        'noon',
        'afternoon',
        'evening',
        '早上',
        '中午',
        '下午',
        '晚上',
    ];

    public const int MONTHS_PER_YEAR = 12;

    public const int DAYS_PER_MONTH = 30;

    public const int MINUTES_PER_DAY = 1440;

    public const int MINUTES_PER_YEAR = 518400; // 12 * 30 * 1440

    /**
     * @return array{year: int, month: int, day: int, hour: int, minute: int}
     */
    public static function defaultStartTime(): array
    {
        return [
            'year' => self::DEFAULT_YEAR,
            'month' => self::DEFAULT_MONTH,
            'day' => self::DEFAULT_DAY,
            'hour' => self::DEFAULT_HOUR,
            'minute' => self::DEFAULT_MINUTE,
        ];
    }

    /**
     * Normalize an incoming StarTime array with overflow/underflow rollover (12 months * 30 days).
     *
     * @param  array<string, mixed>  $raw
     * @return array{year: int, month: int, day: int, hour: int, minute: int}
     */
    public static function normalize(array $raw): array
    {
        $year = isset($raw['year']) ? (int) $raw['year'] : self::DEFAULT_YEAR;
        $month = isset($raw['month']) ? (int) $raw['month'] : self::DEFAULT_MONTH;
        $day = isset($raw['day']) ? (int) $raw['day'] : self::DEFAULT_DAY;
        $hour = isset($raw['hour']) ? (int) $raw['hour'] : self::DEFAULT_HOUR;
        $minute = isset($raw['minute']) ? (int) $raw['minute'] : self::DEFAULT_MINUTE;

        $totalMinutes = self::toTimestamp([
            'year' => $year,
            'month' => $month,
            'day' => $day,
            'hour' => $hour,
            'minute' => $minute,
        ]);

        return self::fromTimestamp($totalMinutes);
    }

    /**
     * Resolve character creation start time from date fields and optional broad time period (早上/中午/下午/晚上).
     *
     * @param  array<string, mixed>  $raw
     * @return array{year: int, month: int, day: int, hour: int, minute: int}
     */
    public static function resolveCreationStartTime(array $raw, ?string $topLevelPeriod = null): array
    {
        $periodKey = null;
        if (isset($raw['time_period']) && is_string($raw['time_period']) && $raw['time_period'] !== '') {
            $periodKey = trim($raw['time_period']);
        } elseif ($topLevelPeriod !== null && $topLevelPeriod !== '') {
            $periodKey = trim($topLevelPeriod);
        }

        if ($periodKey !== null && isset(self::CREATION_TIME_PERIOD_MAP[$periodKey])) {
            $mapped = self::CREATION_TIME_PERIOD_MAP[$periodKey];
            $raw['hour'] = $mapped['hour'];
            $raw['minute'] = $mapped['minute'];
        }

        return self::normalize($raw);
    }

    /**
     * Convert a StarTime struct into canonical sortable minutes from Star Year 0, Month 1, Day 1 00:00.
     *
     * @param  array{year?: int, month?: int, day?: int, hour?: int, minute?: int}  $starTime
     */
    public static function toTimestamp(array $starTime): int
    {
        $year = (int) ($starTime['year'] ?? self::DEFAULT_YEAR);
        $month = (int) ($starTime['month'] ?? self::DEFAULT_MONTH);
        $day = (int) ($starTime['day'] ?? self::DEFAULT_DAY);
        $hour = (int) ($starTime['hour'] ?? self::DEFAULT_HOUR);
        $minute = (int) ($starTime['minute'] ?? self::DEFAULT_MINUTE);

        $totalDays = ($year * 360) + (($month - 1) * self::DAYS_PER_MONTH) + ($day - 1);

        return ($totalDays * self::MINUTES_PER_DAY) + ($hour * 60) + $minute;
    }

    /**
     * @return array{year: int, month: int, day: int, hour: int, minute: int}
     */
    public static function fromTimestamp(int $timestamp): array
    {
        $minuteOfDay = (($timestamp % self::MINUTES_PER_DAY) + self::MINUTES_PER_DAY) % self::MINUTES_PER_DAY;
        $totalDays = intdiv($timestamp - $minuteOfDay, self::MINUTES_PER_DAY);

        $dayOfYear = (($totalDays % 360) + 360) % 360;
        $year = intdiv($totalDays - $dayOfYear, 360);
        $month = intdiv($dayOfYear, self::DAYS_PER_MONTH) + 1;
        $day = ($dayOfYear % self::DAYS_PER_MONTH) + 1;

        return [
            'year' => $year,
            'month' => $month,
            'day' => $day,
            'hour' => intdiv($minuteOfDay, 60),
            'minute' => $minuteOfDay % 60,
        ];
    }

    public static function seasonForMonth(int $month): string
    {
        return match (true) {
            $month >= 3 && $month <= 5 => '春',
            $month >= 6 && $month <= 8 => '夏',
            $month >= 9 && $month <= 11 => '秋',
            default => '冬',
        };
    }

    public static function timeOfDayForHour(int $hour): string
    {
        return match (true) {
            $hour >= 5 && $hour <= 9 => '清晨',
            $hour >= 10 && $hour <= 15 => '正午',
            $hour >= 16 && $hour <= 19 => '黃昏',
            default => '深夜',
        };
    }

    /**
     * Derive birth star year and timestamp by subtracting age from starting star time.
     *
     * @param  array{year: int, month: int, day: int, hour: int, minute: int}  $start
     * @return array{birth_star_year: int, birth_star_timestamp: int}
     */
    public static function deriveBirth(array $start, int $age): array
    {
        $safeAge = max(1, $age);
        $startTs = self::toTimestamp($start);

        return [
            'birth_star_year' => $start['year'] - $safeAge,
            'birth_star_timestamp' => $startTs - ($safeAge * self::MINUTES_PER_YEAR),
        ];
    }

    public static function calculateAge(int $birthTimestamp, int $currentTimestamp): int
    {
        if ($currentTimestamp <= $birthTimestamp) {
            return 1;
        }

        return max(1, intdiv($currentTimestamp - $birthTimestamp, self::MINUTES_PER_YEAR));
    }

    /**
     * Format canonical Star Calendar year without ever exposing negative signs (§8.2).
     */
    public static function formatCanonicalYear(int $year, string $eraLabel = '星歷'): string
    {
        if ($year > 0) {
            return sprintf('%s %d 年', $eraLabel, $year);
        }
        if ($year === 0) {
            return sprintf('%s元年', $eraLabel);
        }

        return sprintf('%s前 %d 年', $eraLabel, abs($year));
    }

    /**
     * Format local kingdom/faction era year without ever exposing negative signs or offset (§8.2).
     */
    public static function formatLocalYear(int $starYear, int $yearOffset, string $eraLabel): string
    {
        $localYear = $starYear + $yearOffset;
        if ($localYear > 0) {
            return sprintf('%s %d 年', $eraLabel, $localYear);
        }

        $baseName = self::stripEraSuffix($eraLabel);
        if ($localYear === 0) {
            return sprintf('%s建國元年', $baseName);
        }

        return sprintf('%s建國前 %d 年', $baseName, abs($localYear));
    }

    private static function stripEraSuffix(string $eraLabel): string
    {
        $trimmed = trim($eraLabel);
        foreach (['曆', '歷'] as $suffix) {
            if (str_ends_with($trimmed, $suffix) && mb_strlen($trimmed) > 1) {
                return mb_substr($trimmed, 0, mb_strlen($trimmed) - 1);
            }
        }

        return $trimmed;
    }

    /**
     * @param  array{year: int, month: int, day: int, hour: int, minute: int}  $starTime
     */
    public static function formatDisplay(array $starTime, ?int $yearOffset = null, ?string $eraLabel = null, string $canonicalEraLabel = '星歷'): string
    {
        $season = self::seasonForMonth($starTime['month']);
        $yearText = self::formatCanonicalYear((int) $starTime['year'], $canonicalEraLabel);
        $base = sprintf(
            '%s %d 月 %d 日 %02d:%02d（%s）',
            $yearText,
            $starTime['month'],
            $starTime['day'],
            $starTime['hour'],
            $starTime['minute'],
            $season,
        );

        if ($yearOffset !== null && $eraLabel !== null && $yearOffset !== 0) {
            return sprintf('%s · %s', $base, self::formatLocalYear((int) $starTime['year'], $yearOffset, $eraLabel));
        }

        return $base;
    }
}
