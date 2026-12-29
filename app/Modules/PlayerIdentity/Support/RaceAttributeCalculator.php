<?php

declare(strict_types=1);

namespace App\Modules\PlayerIdentity\Support;

final class RaceAttributeCalculator
{
    public const int NATURAL_ATTRIBUTE_MAX = 120;

    public const int CREATION_ATTRIBUTE_MAX = 95;

    public const int MAX_ADULT_AGE = 25;

    /**
     * Canonical skin tone palette (light to dark + fantasy species tones).
     *
     * @var array<string, array{hex: string, en: string}>
     */
    public const array SKIN_TONES = [
        'tone_01' => ['hex' => '#F9E7DB', 'en' => 'porcelain ivory pale skin'],
        'tone_02' => ['hex' => '#F0CCB6', 'en' => 'fair warm-ivory skin'],
        'tone_03' => ['hex' => '#E4B292', 'en' => 'light peach-beige skin'],
        'tone_04' => ['hex' => '#D29972', 'en' => 'light-medium warm natural skin'],
        'tone_05' => ['hex' => '#BF7E51', 'en' => 'medium sun-kissed tan skin'],
        'tone_06' => ['hex' => '#A3653D', 'en' => 'warm golden-bronze skin'],
        'tone_07' => ['hex' => '#864D2C', 'en' => 'rich deep bronze skin'],
        'tone_08' => ['hex' => '#6A3A20', 'en' => 'deep chestnut brown skin'],
        'tone_09' => ['hex' => '#4E2918', 'en' => 'dark espresso brown skin'],
        'tone_10' => ['hex' => '#331B11', 'en' => 'very deep ebony-brown skin'],
        // Orc tones
        'orc_pale_sage' => ['hex' => '#9BA88D', 'en' => 'pale sage-green orc skin'],
        'orc_olive_green' => ['hex' => '#6F8059', 'en' => 'olive-green orc skin'],
        'orc_moss_bronze' => ['hex' => '#5B6342', 'en' => 'moss-bronze orc skin'],
        'orc_ash_grey' => ['hex' => '#6E7370', 'en' => 'war-ash grey orc skin'],
        'orc_dark_iron' => ['hex' => '#474D44', 'en' => 'dark iron-green orc skin'],
        // Dragonborn scale tones
        'scale_ivory' => ['hex' => '#D9D2C5', 'en' => 'ivory-white reptilian dragon scales'],
        'scale_bronze' => ['hex' => '#8C583A', 'en' => 'burnished bronze reptilian dragon scales'],
        'scale_crimson' => ['hex' => '#7A2E2A', 'en' => 'deep crimson reptilian dragon scales'],
        'scale_emerald' => ['hex' => '#2F5947', 'en' => 'emerald-green reptilian dragon scales'],
        'scale_obsidian' => ['hex' => '#2D3036', 'en' => 'obsidian-black reptilian dragon scales'],
        // Star-Cantor Kin tone
        'astral_pale' => ['hex' => '#EFEBF5', 'en' => 'moonlit cool-pale skin'],
    ];

    /** @var list<string> */
    public const array CORE_ATTRIBUTE_KEYS = ['strength', 'constitution', 'agility', 'magic'];

    /** @var array<string, list<string>> */
    public const array FACIAL_FEATURE_ENUMS = [
        'face_shape' => ['oval', 'round', 'square', 'heart', 'diamond', 'long'],
        'eyebrow_shape' => ['high_arched', 'straight_thick', 'soft_thin', 'heavy_brow', 'angled_sharp', 'faint_sparse'],
        'eye_size' => ['large', 'medium', 'small_narrow'],
        'eye_shape' => ['almond', 'round', 'hooded', 'upturned', 'downturned', 'slit_reptilian'],
        'eye_color' => ['dark_brown', 'amber', 'hazel', 'emerald_green', 'ice_blue', 'sapphire_blue', 'steel_grey', 'violet_silver', 'crimson', 'gold'],
        'nose_shape' => ['straight_refined', 'aquiline', 'button_small', 'broad_flat', 'crooked_broken'],
        'lip_shape' => ['thin_firm', 'balanced', 'full_plump', 'cupid_bow', 'wide_mouth'],
        'chin_jaw_shape' => ['round_soft', 'pointed_v', 'square_cleft', 'sharp_jaw', 'heavy_protruding'],
        'ear_shape' => ['human_rounded', 'elf_long_pointed', 'half_elf_soft_pointed', 'orc_notched_pointed', 'dwarf_broad'],
        'innate_marks' => ['none', 'freckles', 'beauty_mark_eye', 'beauty_mark_lip', 'faint_astral_mark', 'birthmark'],
    ];

    /** @var array<string, list<string>> */
    public const array BODY_FEATURE_ENUMS = [
        'height_tier' => ['petite_short', 'below_average', 'average_height', 'tall', 'towering'],
        'body_build' => ['fragile_thin', 'lean_lithe', 'average_balanced', 'curvy_soft', 'toned_athletic', 'broad_muscular', 'burly_heavy'],
        'shoulder_width' => ['narrow', 'average', 'broad'],
        'chest_size_female' => ['flat', 'small', 'medium', 'full', 'voluptuous'],
        'chest_size_male' => ['narrow_lean', 'average', 'broad_defined', 'barrel_chested'],
        'waist_hip_ratio' => ['straight_cylindrical', 'hourglass_defined', 'tapered_v', 'thick_sturdy'],
        'limb_proportion' => ['long_slender', 'balanced', 'short_sturdy'],
        'birthmarks' => ['none', 'birthmark'],
    ];

    /** @var array<string, list<string>> */
    public const array MUTABLE_APPEARANCE_ENUMS = [
        'hair_color' => ['jet_black', 'dark_brown', 'chestnut', 'auburn', 'golden_blonde', 'ash_blonde', 'silver_white', 'crimson', 'emerald'],
        'hair_length' => ['bald', 'buzz_short', 'short', 'shoulder', 'long_waist'],
        'hair_texture' => ['straight', 'wavy', 'curly', 'coarse_braided'],
        'facial_hair' => ['clean_shaven', 'stubble', 'trimmed_goatee', 'full_beard', 'braided_beard'],
    ];

    /**
     * Growth maturity cap: first 20% of natural lifespan, capped at 25 years.
     */
    public static function adultAge(int $naturalLifespanYears): int
    {
        $safe = max(1, $naturalLifespanYears);

        return min(self::MAX_ADULT_AGE, max(1, (int) round($safe * 0.20)));
    }

    /**
     * Compute age-scaled height (cm) and weight (kg) at a given Star Calendar timestamp <= T.
     *
     * @return array{height_cm: int, weight_kg: int, growth_progress: float, age_years: float, adult_age: int}
     */
    public static function effectivePhysicalAt(
        int $adultHeightCm,
        int $adultWeightKg,
        int $birthStarTimestamp,
        int $asOfStarTimestamp,
        int $naturalLifespanYears,
        ?int $heightOverrideCm = null,
    ): array {
        $adultAge = self::adultAge($naturalLifespanYears);
        $ageYears = 0.0;
        if ($asOfStarTimestamp > $birthStarTimestamp) {
            $ageYears = ($asOfStarTimestamp - $birthStarTimestamp) / StarCalendar::MINUTES_PER_YEAR;
        }
        $p = max(0.0, min(1.0, $ageYears / max(1, $adultAge)));
        $g = (2.0 * $p) - ($p * $p);

        $safeH = max(30, $adultHeightCm);
        $safeW = max(3, $adultWeightKg);

        $heightCm = $heightOverrideCm !== null && $heightOverrideCm > 0
            ? $heightOverrideCm
            : (int) round($safeH * (0.28 + (0.72 * $g)));
        $weightCm = (int) round($safeW * (0.06 + (0.94 * ($g ** 1.8))));

        return [
            'height_cm' => max(25, $heightCm),
            'weight_kg' => max(2, $weightCm),
            'growth_progress' => $p,
            'age_years' => $ageYears,
            'adult_age' => $adultAge,
        ];
    }

    /**
     * Find matching WorldRace entry in a WorldPack races array by label or key.
     *
     * @param  array<int, mixed>  $races
     * @return array<string, mixed>
     */
    public static function findRaceData(array $races, string $raceName): array
    {
        $needle = mb_strtolower(trim($raceName));
        foreach ($races as $r) {
            if (! is_array($r)) {
                continue;
            }
            $label = mb_strtolower(trim((string) ($r['label'] ?? '')));
            $key = mb_strtolower(trim((string) ($r['key'] ?? '')));
            if ($needle !== '' && ($needle === $label || $needle === $key)) {
                return $r;
            }
            foreach (is_array($r['translations'] ?? null) ? $r['translations'] : [] as $tr) {
                if (is_string($tr) && $needle !== '' && mb_strtolower(trim($tr)) === $needle) {
                    return $r;
                }
            }
        }

        // Default to human / first race fallback
        foreach ($races as $r) {
            if (is_array($r)) {
                return $r;
            }
        }

        return [
            'key' => 'human',
            'label' => '人類',
            'entity_kind' => 'sentient',
            'natural_lifespan_years' => 100,
            'height_range_cm' => [155, 188],
            'weight_range_kg' => [48, 92],
            'attribute_ranges' => [
                'strength' => [35, 65],
                'constitution' => [35, 65],
                'agility' => [35, 65],
                'magic' => [25, 65],
            ],
            'mandatory_visual_traits_en' => 'human proportions, rounded human ears',
            'skin_tone_range' => ['tone_01', 'tone_02', 'tone_03', 'tone_04', 'tone_05', 'tone_06', 'tone_07', 'tone_08', 'tone_09', 'tone_10'],
            'allowed_eye_colors' => ['dark_brown', 'amber', 'hazel', 'emerald_green', 'ice_blue', 'sapphire_blue', 'steel_grey'],
            'allowed_hair_colors' => ['jet_black', 'dark_brown', 'chestnut', 'auburn', 'golden_blonde', 'ash_blonde', 'silver_white'],
        ];
    }

    /**
     * Deterministically generate adult physical dimensions, base attributes, congenital appearance profile,
     * and initial mutable appearance state for quick whitelist character creation or backfill.
     *
     * @param  array<string, mixed>  $raceData
     * @param  ?array<string, mixed>  $hints
     * @return array{
     *     adult_height_cm: int,
     *     adult_weight_kg: int,
     *     natural_lifespan_years: int,
     *     base_attributes: array{strength: int, constitution: int, agility: int, magic: int},
     *     appearance_profile: array<string, mixed>,
     *     mutable_appearance: array<string, mixed>
     * }
     */
    public static function generateForCharacter(
        array $raceData,
        string $gender,
        string $bodyType,
        string $seedKey,
        ?array $hints = null,
        ?array $rawAppearanceProfile = null,
        ?array $rawMutableAppearance = null,
    ): array {
        $hash = self::deterministicInt($seedKey);
        $lifespan = max(1, (int) ($raceData['natural_lifespan_years'] ?? 100));

        [$minH, $maxH] = self::normalizeRange($raceData['height_range_cm'] ?? [155, 188], 120, 220);
        [$minW, $maxW] = self::normalizeRange($raceData['weight_range_kg'] ?? [48, 92], 35, 160);

        $hPct = (($hash % 101) / 100.0);
        $wPct = (((int) ($hash / 7) % 101) / 100.0);

        // Apply qualitative body_type biases cleanly
        $bt = trim($bodyType);
        if (str_contains($bt, '高大') || str_contains($bt, '修長') || $bt === 'tall') {
            $hPct = 0.65 + (0.35 * $hPct);
        } elseif (str_contains($bt, '嬌小') || $bt === 'petite') {
            $hPct = 0.0 + (0.35 * $hPct);
        }
        if (str_contains($bt, '壯碩') || str_contains($bt, '高大結實') || $bt === 'muscular' || $bt === 'heavy') {
            $wPct = 0.65 + (0.35 * $wPct);
        } elseif (str_contains($bt, '纖細') || str_contains($bt, '嬌小') || $bt === 'slender') {
            $wPct = 0.0 + (0.35 * $wPct);
        }

        $adultHeightCm = (int) round($minH + (($maxH - $minH) * $hPct));
        $adultWeightKg = (int) round($minW + (($maxW - $minW) * $wPct));

        $ranges = self::extractAttributeRanges($raceData);
        $baseAttrs = self::rollAndBalanceAttributes($ranges, $bodyType, $hash, $hints);

        $appProfile = self::normalizeAppearanceProfile(
            $raceData,
            $gender,
            $bodyType,
            $adultHeightCm,
            $hash,
            $rawAppearanceProfile,
        );
        $mutable = self::normalizeMutableAppearance($raceData, $gender, $hash, $rawMutableAppearance);

        return [
            'adult_height_cm' => $adultHeightCm,
            'adult_weight_kg' => $adultWeightKg,
            'natural_lifespan_years' => $lifespan,
            'base_attributes' => $baseAttrs,
            'appearance_profile' => $appProfile,
            'mutable_appearance' => $mutable,
        ];
    }

    /**
     * Enforce global balance lock on a player-created custom race before persisting to worlds.races.
     *
     * @param  array<string, mixed>  $race
     * @return array<string, mixed>
     */
    public static function enforceCustomRaceBalance(array $race): array
    {
        $minH = 145;
        $maxH = 200;
        if (isset($race['height_range_cm']) && is_array($race['height_range_cm']) && count($race['height_range_cm']) >= 2) {
            [$minH, $maxH] = self::normalizeRange($race['height_range_cm'], 100, 235);
            if ($maxH - $minH < 12) {
                $maxH = min(235, $minH + 20);
            }
        }
        $minW = 40;
        $maxW = 110;
        if (isset($race['weight_range_kg']) && is_array($race['weight_range_kg']) && count($race['weight_range_kg']) >= 2) {
            [$minW, $maxW] = self::normalizeRange($race['weight_range_kg'], 25, 180);
            if ($maxW - $minW < 15) {
                $maxW = min(180, $minW + 25);
            }
        }

        $ranges = [];
        $rawAttrRanges = is_array($race['attribute_ranges'] ?? null) ? $race['attribute_ranges'] : [];
        foreach (self::CORE_ATTRIBUTE_KEYS as $k) {
            $pair = $rawAttrRanges[$k] ?? [30, 65];
            [$lo, $hi] = self::normalizeRange($pair, 5, self::CREATION_ATTRIBUTE_MAX);
            if ($hi - $lo < 15) {
                $hi = min(self::CREATION_ATTRIBUTE_MAX, $lo + 25);
                if ($hi - $lo < 15) {
                    $lo = max(5, $hi - 25);
                }
            }
            $ranges[$k] = [$lo, $hi];
        }

        // Balance lock: cap total median sum <= 220 (comparable to core 7 races) & ensure at least one weakness
        $medianSum = 0.0;
        $lowestKey = self::CORE_ATTRIBUTE_KEYS[0];
        $lowestMid = 999.0;
        foreach ($ranges as $k => [$lo, $hi]) {
            $mid = ($lo + $hi) / 2.0;
            $medianSum += $mid;
            if ($mid < $lowestMid) {
                $lowestMid = $mid;
                $lowestKey = $k;
            }
        }

        $maxMedianBudget = 220.0;
        if ($medianSum > $maxMedianBudget) {
            $excessPerAttr = (int) ceil(($medianSum - $maxMedianBudget) / 4.0);
            foreach ($ranges as $k => [$lo, $hi]) {
                $newLo = max(5, $lo - $excessPerAttr);
                $newHi = max($newLo + 15, $hi - $excessPerAttr);
                $ranges[$k] = [$newLo, min(self::CREATION_ATTRIBUTE_MAX, $newHi)];
            }
        }

        // Ensure at least one weakness (median <= 45)
        $hasWeakness = false;
        foreach ($ranges as [$lo, $hi]) {
            if ((($lo + $hi) / 2.0) <= 45.0) {
                $hasWeakness = true;
                break;
            }
        }
        if (! $hasWeakness) {
            $ranges[$lowestKey] = [15, 45];
        }

        $race['height_range_cm'] = [$minH, $maxH];
        $race['weight_range_kg'] = [$minW, $maxW];
        $race['attribute_ranges'] = $ranges;
        $race['playable'] = true;
        $race['entity_kind'] = 'sentient';
        $race['size_tier'] = (string) ($race['size_tier'] ?? ($maxH >= 195 ? 'large' : ($maxH <= 145 ? 'small' : 'medium')));
        $race['natural_lifespan_years'] = max(40, min(800, (int) ($race['natural_lifespan_years'] ?? 120)));
        $race['lifespan_variance_pct'] = max(10, min(30, (int) ($race['lifespan_variance_pct'] ?? 20)));
        $race['mandatory_visual_traits_en'] = trim((string) ($race['mandatory_visual_traits_en'] ?? ''))
            ?: trim((string) ($race['visual_prompt_en'] ?? 'fantasy humanoid proportions'));

        if (empty($race['skin_tone_range']) || ! is_array($race['skin_tone_range'])) {
            $race['skin_tone_range'] = ['tone_01', 'tone_02', 'tone_03', 'tone_04', 'tone_05', 'tone_06'];
        }
        if (empty($race['allowed_eye_colors']) || ! is_array($race['allowed_eye_colors'])) {
            $race['allowed_eye_colors'] = self::FACIAL_FEATURE_ENUMS['eye_color'];
        }
        if (empty($race['allowed_hair_colors']) || ! is_array($race['allowed_hair_colors'])) {
            $race['allowed_hair_colors'] = self::MUTABLE_APPEARANCE_ENUMS['hair_color'];
        }

        return $race;
    }

    /**
     * Aggregate three-layer attributes at observation timestamp <= T:
     * base + clamped(training_delta, ±20% of each base) <= 120, plus external_bonuses (can exceed 120).
     *
     * @param  array{strength?: int, constitution?: int, agility?: int, magic?: int}  $base
     * @param  list<array<string, mixed>>  $trainingEntries
     * @param  list<array<string, mixed>>  $externalEntries
     * @return array{
     *     effective: array{strength: int, constitution: int, agility: int, magic: int},
     *     natural: array{strength: int, constitution: int, agility: int, magic: int},
     *     training_deltas: array{strength: int, constitution: int, agility: int, magic: int},
     *     external_bonuses: array{strength: int, constitution: int, agility: int, magic: int},
     *     active_external_labels: list<string>
     * }
     */
    public static function aggregateEffectiveAttributes(
        array $base,
        array $trainingEntries,
        array $externalEntries,
        int $asOfStarTimestamp,
    ): array {
        $rawTraining = ['strength' => 0, 'constitution' => 0, 'agility' => 0, 'magic' => 0];
        foreach ($trainingEntries as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $ts = (int) ($entry['effective_star_timestamp'] ?? 0);
            if ($asOfStarTimestamp > 0 && $ts > $asOfStarTimestamp) {
                continue;
            }
            $payload = is_array($entry['state_payload'] ?? null) ? $entry['state_payload'] : $entry;
            foreach (self::CORE_ATTRIBUTE_KEYS as $k) {
                $rawTraining[$k] += (int) ($payload[$k.'_delta'] ?? ($payload[$k] ?? 0));
            }
        }

        $extTotals = ['strength' => 0, 'constitution' => 0, 'agility' => 0, 'magic' => 0];
        $extLabels = [];
        foreach ($externalEntries as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $ts = (int) ($entry['effective_star_timestamp'] ?? 0);
            if ($asOfStarTimestamp > 0 && $ts > $asOfStarTimestamp) {
                continue;
            }
            $payload = is_array($entry['state_payload'] ?? null) ? $entry['state_payload'] : $entry;
            $endsAt = (int) ($payload['ends_at_star_timestamp'] ?? 0);
            $isPermanent = (bool) ($payload['is_permanent'] ?? false);
            if (! $isPermanent && $endsAt > 0 && $asOfStarTimestamp > $endsAt) {
                continue;
            }
            $hasBonus = false;
            foreach (self::CORE_ATTRIBUTE_KEYS as $k) {
                $b = (int) ($payload[$k.'_bonus'] ?? ($payload[$k] ?? 0));
                if ($b !== 0) {
                    $extTotals[$k] += $b;
                    $hasBonus = true;
                }
            }
            if ($hasBonus) {
                $lbl = trim((string) ($payload['source_label'] ?? ($entry['summary_original'] ?? '')));
                if ($lbl !== '' && ! in_array($lbl, $extLabels, true)) {
                    $extLabels[] = $lbl;
                }
            }
        }

        $clampedTraining = [];
        $natural = [];
        $effective = [];
        foreach (self::CORE_ATTRIBUTE_KEYS as $k) {
            $bVal = max(0, min(self::CREATION_ATTRIBUTE_MAX, (int) ($base[$k] ?? 45)));
            $bound = (int) round($bVal * 0.20);
            $tVal = max(-$bound, min($bound, $rawTraining[$k]));
            $natVal = max(0, min(self::NATURAL_ATTRIBUTE_MAX, $bVal + $tVal));
            $effVal = max(0, $natVal + $extTotals[$k]);

            $clampedTraining[$k] = $tVal;
            $natural[$k] = $natVal;
            $effective[$k] = $effVal;
        }

        return [
            'effective' => $effective,
            'natural' => $natural,
            'training_deltas' => $clampedTraining,
            'external_bonuses' => $extTotals,
            'active_external_labels' => $extLabels,
        ];
    }

    /**
     * Convert numeric attributes and physical height/weight into strictly non-numeric qualitative keys
     * for player-facing read-only cards (§12.4).
     *
     * @param  array{strength: int, constitution: int, agility: int, magic: int}  $effectiveAttrs
     * @param  array<string, mixed>  $raceData
     * @param  array<string, mixed>  $mutableAppearance
     * @param  list<string>  $externalLabels
     * @return array<string, mixed>
     */
    public static function buildNarrativeAttributes(
        array $effectiveAttrs,
        int $heightCm,
        int $weightKg,
        array $raceData,
        float $ageYears,
        int $adultAge,
        string $bodyType,
        array $mutableAppearance = [],
        array $externalLabels = [],
    ): array {
        $p = max(0.0, min(1.0, $ageYears / max(1, $adultAge)));
        $growthStage = match (true) {
            $p < 0.25 => 'infant',
            $p < 0.55 => 'child',
            $p < 1.0 => 'adolescent',
            default => 'adult',
        };

        [$minH, $maxH] = self::normalizeRange($raceData['height_range_cm'] ?? [155, 188], 100, 235);
        $span = max(1, $maxH - $minH);
        $rel = ($heightCm - $minH) / $span;
        $heightImpression = match (true) {
            $growthStage === 'infant' => 'infant_tiny',
            $growthStage === 'child' => 'child_growing',
            $growthStage === 'adolescent' => 'adolescent_growing',
            $rel < 0.20 => 'petite_short',
            $rel < 0.40 => 'below_average',
            $rel < 0.65 => 'average_height',
            $rel < 0.85 => 'tall',
            default => 'towering',
        };

        $tiers = [];
        foreach (self::CORE_ATTRIBUTE_KEYS as $k) {
            $tiers[$k] = self::scoreToNarrativeTier((int) ($effectiveAttrs[$k] ?? 45));
        }

        // Clean mutable appearance without exposing engineering internals
        $cleanMutable = [
            'hair_color' => (string) ($mutableAppearance['hair_color'] ?? ''),
            'hair_length' => (string) ($mutableAppearance['hair_length'] ?? ''),
            'hair_texture' => (string) ($mutableAppearance['hair_texture'] ?? ''),
            'facial_hair' => (string) ($mutableAppearance['facial_hair'] ?? ''),
            'scars' => array_values(array_filter(is_array($mutableAppearance['scars'] ?? null) ? $mutableAppearance['scars'] : [], 'is_string')),
            'tattoos' => array_values(array_filter(is_array($mutableAppearance['tattoos'] ?? null) ? $mutableAppearance['tattoos'] : [], 'is_string')),
        ];

        return [
            'growth_stage' => $growthStage,
            'height_impression' => $heightImpression,
            'build_impression' => $bodyType !== '' ? $bodyType : '一般體型',
            'attribute_tiers' => $tiers,
            'has_external_bonuses' => $externalLabels !== [],
            'external_bonus_labels' => $externalLabels,
            'mutable_appearance' => $cleanMutable,
        ];
    }

    public static function scoreToNarrativeTier(int $score): string
    {
        return match (true) {
            $score <= 19 => 'feeble',
            $score <= 39 => 'below_average',
            $score <= 59 => 'ordinary',
            $score <= 74 => 'capable',
            $score <= 89 => 'exceptional',
            $score <= 104 => 'masterful',
            $score <= 120 => 'pinnacle',
            default => 'transcendent',
        };
    }

    /**
     * @param  array<string, mixed>  $raceData
     * @param  ?array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public static function normalizeAppearanceProfile(
        array $raceData,
        string $gender,
        string $bodyType,
        int $adultHeightCm,
        int $hash,
        ?array $raw = null,
    ): array {
        $in = is_array($raw) ? $raw : [];
        $raceKey = (string) ($raceData['key'] ?? 'human');
        $allowedSkins = is_array($raceData['skin_tone_range'] ?? null) && $raceData['skin_tone_range'] !== []
            ? $raceData['skin_tone_range']
            : ['tone_02', 'tone_03', 'tone_04', 'tone_05', 'tone_06'];

        $skinCode = trim((string) ($in['skin_tone_code'] ?? ''));
        if (! in_array($skinCode, $allowedSkins, true) || ! isset(self::SKIN_TONES[$skinCode])) {
            $skinCode = (string) $allowedSkins[$hash % count($allowedSkins)];
            if (! isset(self::SKIN_TONES[$skinCode])) {
                $skinCode = 'tone_04';
            }
        }
        $skinHex = self::SKIN_TONES[$skinCode]['hex'];

        $allowedEyes = is_array($raceData['allowed_eye_colors'] ?? null) && $raceData['allowed_eye_colors'] !== []
            ? $raceData['allowed_eye_colors']
            : self::FACIAL_FEATURE_ENUMS['eye_color'];

        $rawFace = is_array($in['facial_features'] ?? null) ? $in['facial_features'] : [];
        $defaultEar = match ($raceKey) {
            'elf' => 'elf_long_pointed',
            'half_elf' => 'half_elf_soft_pointed',
            'orc' => 'orc_notched_pointed',
            'dwarf' => 'dwarf_broad',
            default => 'human_rounded',
        };
        $defaultEyeShape = $raceKey === 'dragonborn' ? 'slit_reptilian' : self::pickEnum($rawFace['eye_shape'] ?? null, ['almond', 'round', 'hooded', 'upturned', 'downturned'], $hash, 3);

        $facial = [
            'face_shape' => self::pickEnum($rawFace['face_shape'] ?? null, self::FACIAL_FEATURE_ENUMS['face_shape'], $hash, 5),
            'eyebrow_shape' => self::pickEnum($rawFace['eyebrow_shape'] ?? null, self::FACIAL_FEATURE_ENUMS['eyebrow_shape'], $hash, 7),
            'eye_size' => self::pickEnum($rawFace['eye_size'] ?? null, self::FACIAL_FEATURE_ENUMS['eye_size'], $hash, 11),
            'eye_shape' => $defaultEyeShape,
            'eye_color' => self::pickEnum($rawFace['eye_color'] ?? null, $allowedEyes, $hash, 13),
            'nose_shape' => self::pickEnum($rawFace['nose_shape'] ?? null, self::FACIAL_FEATURE_ENUMS['nose_shape'], $hash, 17),
            'lip_shape' => self::pickEnum($rawFace['lip_shape'] ?? null, self::FACIAL_FEATURE_ENUMS['lip_shape'], $hash, 19),
            'chin_jaw_shape' => self::pickEnum($rawFace['chin_jaw_shape'] ?? null, self::FACIAL_FEATURE_ENUMS['chin_jaw_shape'], $hash, 23),
            'ear_shape' => self::pickEnum($rawFace['ear_shape'] ?? null, self::FACIAL_FEATURE_ENUMS['ear_shape'], $hash, 29, $defaultEar),
            'innate_marks' => self::pickEnum($rawFace['innate_marks'] ?? null, self::FACIAL_FEATURE_ENUMS['innate_marks'], $hash, 31, $raceKey === 'star_cantor_kin' ? 'faint_astral_mark' : 'none'),
        ];

        $rawBody = is_array($in['body_features'] ?? null) ? $in['body_features'] : [];
        [$minH, $maxH] = self::normalizeRange($raceData['height_range_cm'] ?? [155, 188], 100, 235);
        $relH = ($adultHeightCm - $minH) / max(1, $maxH - $minH);
        $heightTier = match (true) {
            $relH < 0.20 => 'petite_short',
            $relH < 0.40 => 'below_average',
            $relH < 0.65 => 'average_height',
            $relH < 0.85 => 'tall',
            default => 'towering',
        };
        $defaultBuild = match (true) {
            str_contains($bodyType, '纖細') => 'lean_lithe',
            str_contains($bodyType, '高大結實') => 'toned_athletic',
            str_contains($bodyType, '壯碩') => 'broad_muscular',
            str_contains($bodyType, '嬌小') => 'fragile_thin',
            str_contains($bodyType, '修長') => 'lean_lithe',
            default => 'average_balanced',
        };
        $isFemale = str_contains($gender, '女') || strtolower($gender) === 'female';
        $isMale = str_contains($gender, '男') || strtolower($gender) === 'male';
        $chestEnum = $isFemale
            ? self::BODY_FEATURE_ENUMS['chest_size_female']
            : ($isMale ? self::BODY_FEATURE_ENUMS['chest_size_male'] : ['neutral']);
        $chestSize = self::pickEnum($rawBody['chest_size'] ?? null, $chestEnum, $hash, 37, $isFemale ? 'medium' : ($isMale ? 'average' : 'neutral'));

        $body = [
            'height_tier' => $heightTier,
            'body_build' => self::pickEnum($rawBody['body_build'] ?? null, self::BODY_FEATURE_ENUMS['body_build'], $hash, 41, $defaultBuild),
            'shoulder_width' => self::pickEnum($rawBody['shoulder_width'] ?? null, self::BODY_FEATURE_ENUMS['shoulder_width'], $hash, 43),
            'chest_size' => $chestSize,
            'waist_hip_ratio' => self::pickEnum($rawBody['waist_hip_ratio'] ?? null, self::BODY_FEATURE_ENUMS['waist_hip_ratio'], $hash, 47, $isFemale ? 'hourglass_defined' : 'straight_cylindrical'),
            'limb_proportion' => self::pickEnum($rawBody['limb_proportion'] ?? null, self::BODY_FEATURE_ENUMS['limb_proportion'], $hash, 53),
            'birthmarks' => self::pickEnum($rawBody['birthmarks'] ?? null, self::BODY_FEATURE_ENUMS['birthmarks'], $hash, 59, 'none'),
        ];
        if ($raceKey === 'dragonborn' || ! empty($rawBody['tail_style'])) {
            $body['tail_style'] = trim((string) ($rawBody['tail_style'] ?? 'scaled_dragon_tail')) ?: 'scaled_dragon_tail';
        }

        $customTraits = [];
        foreach (is_array($in['custom_traits_en'] ?? null) ? $in['custom_traits_en'] : [] as $ct) {
            if (is_string($ct)) {
                $clean = trim(mb_substr($ct, 0, 120));
                if ($clean !== '') {
                    $customTraits[] = $clean;
                }
            }
        }

        return [
            'skin_tone_code' => $skinCode,
            'skin_tone_hex' => $skinHex,
            'facial_features' => $facial,
            'body_features' => $body,
            'custom_traits_en' => array_slice(array_values(array_unique($customTraits)), 0, 6),
        ];
    }

    /**
     * @param  array<string, mixed>  $raceData
     * @param  ?array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public static function normalizeMutableAppearance(
        array $raceData,
        string $gender,
        int $hash,
        ?array $raw = null,
    ): array {
        $in = is_array($raw) ? $raw : [];
        $allowedHair = is_array($raceData['allowed_hair_colors'] ?? null) && $raceData['allowed_hair_colors'] !== []
            ? $raceData['allowed_hair_colors']
            : self::MUTABLE_APPEARANCE_ENUMS['hair_color'];

        $isFemale = str_contains($gender, '女') || strtolower($gender) === 'female';
        $defaultHairLen = $isFemale ? 'shoulder' : 'short';
        $defaultFacialHair = 'clean_shaven';
        if ((string) ($raceData['key'] ?? '') === 'dwarf' && ! $isFemale) {
            $defaultFacialHair = 'full_beard';
        }

        $scars = [];
        foreach (is_array($in['scars'] ?? null) ? $in['scars'] : [] as $s) {
            if (is_string($s) && trim($s) !== '') {
                $scars[] = trim(mb_substr($s, 0, 80));
            }
        }
        $tattoos = [];
        foreach (is_array($in['tattoos'] ?? null) ? $in['tattoos'] : [] as $t) {
            if (is_string($t) && trim($t) !== '') {
                $tattoos[] = trim(mb_substr($t, 0, 80));
            }
        }
        $customMutable = [];
        foreach (is_array($in['custom_mutable_traits_en'] ?? null) ? $in['custom_mutable_traits_en'] : [] as $cm) {
            if (is_string($cm) && trim($cm) !== '') {
                $customMutable[] = trim(mb_substr($cm, 0, 120));
            }
        }

        return [
            'hair_color' => self::pickEnum($in['hair_color'] ?? null, $allowedHair, $hash, 61),
            'hair_length' => self::pickEnum($in['hair_length'] ?? null, self::MUTABLE_APPEARANCE_ENUMS['hair_length'], $hash, 67, $defaultHairLen),
            'hair_texture' => self::pickEnum($in['hair_texture'] ?? null, self::MUTABLE_APPEARANCE_ENUMS['hair_texture'], $hash, 71),
            'facial_hair' => $isFemale
                ? 'clean_shaven'
                : self::pickEnum($in['facial_hair'] ?? null, self::MUTABLE_APPEARANCE_ENUMS['facial_hair'], $hash, 73, $defaultFacialHair),
            'scars' => array_slice(array_values(array_unique($scars)), 0, 5),
            'tattoos' => array_slice(array_values(array_unique($tattoos)), 0, 5),
            'custom_mutable_traits_en' => array_slice(array_values(array_unique($customMutable)), 0, 4),
        ];
    }

    /**
     * @param  array<string, mixed>  $raceData
     * @return array{strength: array{0: int, 1: int}, constitution: array{0: int, 1: int}, agility: array{0: int, 1: int}, magic: array{0: int, 1: int}}
     */
    private static function extractAttributeRanges(array $raceData): array
    {
        $raw = is_array($raceData['attribute_ranges'] ?? null) ? $raceData['attribute_ranges'] : [];
        $out = [];
        foreach (self::CORE_ATTRIBUTE_KEYS as $k) {
            $out[$k] = self::normalizeRange($raw[$k] ?? [35, 65], 0, self::CREATION_ATTRIBUTE_MAX);
        }

        return $out;
    }

    /**
     * @param  array<string, array{0: int, 1: int}>  $ranges
     * @param  ?array<string, mixed>  $hints
     * @return array{strength: int, constitution: int, agility: int, magic: int}
     */
    private static function rollAndBalanceAttributes(array $ranges, string $bodyType, int $hash, ?array $hints): array
    {
        $bias = ['strength' => 0.0, 'constitution' => 0.0, 'agility' => 0.0, 'magic' => 0.0];
        $bt = trim($bodyType);
        if (str_contains($bt, '壯碩') || str_contains($bt, '高大結實')) {
            $bias['strength'] += 0.30;
            $bias['constitution'] += 0.25;
            $bias['agility'] -= 0.15;
        } elseif (str_contains($bt, '纖細') || str_contains($bt, '嬌小')) {
            $bias['agility'] += 0.28;
            $bias['strength'] -= 0.20;
        } elseif (str_contains($bt, '修長')) {
            $bias['agility'] += 0.15;
            $bias['magic'] += 0.12;
        }

        if (is_array($hints)) {
            foreach (self::CORE_ATTRIBUTE_KEYS as $k) {
                if (! isset($hints[$k])) {
                    continue;
                }
                $v = $hints[$k];
                if (is_numeric($v)) {
                    $bias[$k] += max(-0.45, min(0.45, ((float) $v) * 0.22));
                } elseif (is_string($v)) {
                    $bias[$k] += match (strtolower(trim($v))) {
                        'peak', 'very_high' => 0.42,
                        'high' => 0.28,
                        'below_average', 'low' => -0.28,
                        'very_low', 'weak' => -0.42,
                        default => 0.0,
                    };
                }
            }
        }

        $vals = [];
        $medianSum = 0;
        foreach (self::CORE_ATTRIBUTE_KEYS as $idx => $k) {
            [$lo, $hi] = $ranges[$k];
            $mid = ($lo + $hi) / 2.0;
            $medianSum += (int) round($mid);
            $noise = ((((int) ($hash / (13 + $idx * 4))) % 21) - 10) / 100.0; // -0.10..+0.10
            $pct = max(0.0, min(1.0, 0.5 + $bias[$k] + $noise));
            $val = (int) round($lo + (($hi - $lo) * $pct));
            $vals[$k] = max($lo, min(min($hi, self::CREATION_ATTRIBUTE_MAX), $val));
        }

        // Enforce point-buy budget cap: total <= medianSum + 10 (prevents all-maxed start)
        $budgetCap = $medianSum + 10;
        $sum = array_sum($vals);
        while ($sum > $budgetCap) {
            $reduced = false;
            foreach (self::CORE_ATTRIBUTE_KEYS as $k) {
                [$lo] = $ranges[$k];
                if ($vals[$k] > $lo && $sum > $budgetCap) {
                    $vals[$k]--;
                    $sum--;
                    $reduced = true;
                }
            }
            if (! $reduced) {
                break;
            }
        }

        return $vals;
    }

    /**
     * @param  mixed  $raw
     * @return array{0: int, 1: int}
     */
    private static function normalizeRange(mixed $raw, int $hardMin, int $hardMax): array
    {
        if (! is_array($raw) || count($raw) < 2) {
            return [$hardMin, $hardMax];
        }
        $a = max($hardMin, min($hardMax, (int) $raw[0]));
        $b = max($hardMin, min($hardMax, (int) $raw[1]));

        return $a <= $b ? [$a, $b] : [$b, $a];
    }

    /**
     * @param  list<string>  $allowed
     */
    private static function pickEnum(mixed $candidate, array $allowed, int $hash, int $salt, ?string $defaultOverride = null): string
    {
        $cand = is_string($candidate) ? strtolower(trim($candidate)) : '';
        if ($cand !== '' && in_array($cand, $allowed, true)) {
            return $cand;
        }
        if ($defaultOverride !== null && in_array($defaultOverride, $allowed, true)) {
            return $defaultOverride;
        }
        if ($allowed === []) {
            return '';
        }

        return $allowed[abs($hash + $salt * 31) % count($allowed)];
    }

    private static function deterministicInt(string $seed): int
    {
        $h = crc32($seed !== '' ? $seed : 'default_seed');

        return abs((int) $h);
    }
}
