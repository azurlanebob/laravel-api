<?php

declare(strict_types=1);

use App\Modules\PlayerIdentity\Support\RaceAttributeCalculator;
use Database\Seeders\WorldPackSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('player_characters')) {
            Schema::table('player_characters', function (Blueprint $table): void {
                if (! Schema::hasColumn('player_characters', 'adult_height_cm')) {
                    $table->unsignedSmallInteger('adult_height_cm')->nullable()->after('age');
                }
                if (! Schema::hasColumn('player_characters', 'adult_weight_kg')) {
                    $table->unsignedSmallInteger('adult_weight_kg')->nullable()->after('adult_height_cm');
                }
                if (! Schema::hasColumn('player_characters', 'natural_lifespan_years')) {
                    $table->unsignedSmallInteger('natural_lifespan_years')->nullable()->after('adult_weight_kg');
                }
                if (! Schema::hasColumn('player_characters', 'base_attributes')) {
                    $table->json('base_attributes')->nullable()->after('natural_lifespan_years');
                }
                if (! Schema::hasColumn('player_characters', 'appearance_profile')) {
                    $table->json('appearance_profile')->nullable()->after('base_attributes');
                }
            });
        }

        if (Schema::hasTable('npcs')) {
            Schema::table('npcs', function (Blueprint $table): void {
                if (! Schema::hasColumn('npcs', 'adult_height_cm')) {
                    $table->unsignedSmallInteger('adult_height_cm')->nullable()->after('size_tier');
                }
                if (! Schema::hasColumn('npcs', 'adult_weight_kg')) {
                    $table->unsignedSmallInteger('adult_weight_kg')->nullable()->after('adult_height_cm');
                }
                if (! Schema::hasColumn('npcs', 'base_attributes')) {
                    $table->json('base_attributes')->nullable()->after('adult_weight_kg');
                }
                if (! Schema::hasColumn('npcs', 'appearance_profile')) {
                    $table->json('appearance_profile')->nullable()->after('base_attributes');
                }
            });
        }

        if (Schema::hasTable('worlds')) {
            (new WorldPackSeeder)->run();
        }

        $now = now('UTC');
        $worldRacesByWorld = [];
        if (Schema::hasTable('worlds')) {
            foreach (DB::table('worlds')->get(['id', 'races']) as $w) {
                $decoded = is_string($w->races) ? json_decode($w->races, true) : $w->races;
                $worldRacesByWorld[(string) $w->id] = is_array($decoded) ? $decoded : [];
            }
        }

        if (Schema::hasTable('npcs')) {
            $seedDefaults = [
                'npc-innkeeper' => [
                    'adult_height_cm' => 165,
                    'adult_weight_kg' => 58,
                    'base_attributes' => ['strength' => 42, 'constitution' => 52, 'agility' => 48, 'magic' => 32],
                    'appearance_seed_prompt' => 'realistic medieval photograph portrait of a warm-hearted human female tavern innkeeper, human proportions, rounded human ears, warm amber eyes, oval balanced face, light peach-beige skin',
                    'appearance_profile' => [
                        'skin_tone_code' => 'tone_03',
                        'skin_tone_hex' => '#E4B292',
                        'facial_features' => [
                            'face_shape' => 'oval',
                            'eyebrow_shape' => 'soft_thin',
                            'eye_size' => 'medium',
                            'eye_shape' => 'almond',
                            'eye_color' => 'amber',
                            'nose_shape' => 'straight_refined',
                            'lip_shape' => 'balanced',
                            'chin_jaw_shape' => 'round_soft',
                            'ear_shape' => 'human_rounded',
                            'innate_marks' => 'none',
                        ],
                        'body_features' => [
                            'height_tier' => 'average_height',
                            'body_build' => 'average_balanced',
                            'shoulder_width' => 'average',
                            'chest_size' => 'medium',
                            'waist_hip_ratio' => 'hourglass_defined',
                            'limb_proportion' => 'balanced',
                            'birthmarks' => 'none',
                        ],
                    ],
                    'mutable' => [
                        'hair_color' => 'chestnut',
                        'hair_length' => 'shoulder',
                        'hair_texture' => 'wavy',
                        'facial_hair' => 'clean_shaven',
                        'scars' => [],
                        'tattoos' => [],
                    ],
                ],
                'npc-knight' => [
                    'adult_height_cm' => 179,
                    'adult_weight_kg' => 73,
                    'base_attributes' => ['strength' => 58, 'constitution' => 56, 'agility' => 70, 'magic' => 54],
                    'appearance_seed_prompt' => 'realistic medieval photograph portrait of a stoic half-elf male wandering swordsman, softly pointed half-elf ears, sharp grey eyes, sculpted diamond face with high cheekbones, sharp defined jawline, light-medium warm natural skin',
                    'appearance_profile' => [
                        'skin_tone_code' => 'tone_04',
                        'skin_tone_hex' => '#D29972',
                        'facial_features' => [
                            'face_shape' => 'diamond',
                            'eyebrow_shape' => 'angled_sharp',
                            'eye_size' => 'medium',
                            'eye_shape' => 'hooded',
                            'eye_color' => 'steel_grey',
                            'nose_shape' => 'straight_refined',
                            'lip_shape' => 'thin_firm',
                            'chin_jaw_shape' => 'sharp_jaw',
                            'ear_shape' => 'half_elf_soft_pointed',
                            'innate_marks' => 'none',
                        ],
                        'body_features' => [
                            'height_tier' => 'tall',
                            'body_build' => 'toned_athletic',
                            'shoulder_width' => 'broad',
                            'chest_size' => 'broad_defined',
                            'waist_hip_ratio' => 'tapered_v',
                            'limb_proportion' => 'long_slender',
                            'birthmarks' => 'none',
                        ],
                    ],
                    'mutable' => [
                        'hair_color' => 'dark_brown',
                        'hair_length' => 'short',
                        'hair_texture' => 'wavy',
                        'facial_hair' => 'stubble',
                        'scars' => [],
                        'tattoos' => [],
                    ],
                ],
            ];

            foreach (DB::table('npcs')->get() as $npcRow) {
                $npcId = (string) $npcRow->id;
                $worldId = (string) ($npcRow->world_id ?? 'world_medieval') ?: 'world_medieval';
                $updates = [];

                if (isset($seedDefaults[$npcId])) {
                    $def = $seedDefaults[$npcId];
                    $existingSeed = (string) ($npcRow->appearance_seed_prompt ?? '');
                    if (
                        $existingSeed === ''
                        || str_contains($existingSeed, 'chestnut hair')
                        || str_contains($existingSeed, 'dark tousled hair')
                        || str_contains($existingSeed, 'linen apron')
                        || str_contains($existingSeed, 'traveling cloak')
                    ) {
                        $updates['appearance_seed_prompt'] = $def['appearance_seed_prompt'];
                    }
                    if ($npcRow->adult_height_cm === null) {
                        $updates['adult_height_cm'] = $def['adult_height_cm'];
                    }
                    if ($npcRow->adult_weight_kg === null) {
                        $updates['adult_weight_kg'] = $def['adult_weight_kg'];
                    }
                    if ($npcRow->base_attributes === null) {
                        $updates['base_attributes'] = json_encode($def['base_attributes'], JSON_UNESCAPED_UNICODE);
                    }
                    if ($npcRow->appearance_profile === null) {
                        $updates['appearance_profile'] = json_encode($def['appearance_profile'], JSON_UNESCAPED_UNICODE);
                    }

                    if (Schema::hasTable('world_entity_states')) {
                        $hasMutable = DB::table('world_entity_states')
                            ->where('world_id', $worldId)
                            ->where('entity_type', 'actor_appearance_state')
                            ->where('entity_id', $npcId)
                            ->exists();
                        if (! $hasMutable) {
                            DB::table('world_entity_states')->insert([
                                'id' => strtoupper((string) Str::ulid()),
                                'world_id' => $worldId,
                                'entity_type' => 'actor_appearance_state',
                                'entity_id' => $npcId,
                                'status' => 'active',
                                'state_payload' => json_encode($def['mutable'], JSON_UNESCAPED_UNICODE),
                                'summary_en' => 'Initial appearance traits',
                                'summary_original' => '初始外觀特徵',
                                'source_locale' => 'zh-TW',
                                'is_major_event' => false,
                                'effective_star_timestamp' => 0,
                                'created_at' => $now,
                            ]);
                        }
                    }
                } elseif (
                    $npcRow->adult_height_cm === null
                    || $npcRow->adult_weight_kg === null
                    || $npcRow->base_attributes === null
                    || $npcRow->appearance_profile === null
                ) {
                    $races = $worldRacesByWorld[$worldId] ?? ($worldRacesByWorld['world_medieval'] ?? []);
                    $raceData = RaceAttributeCalculator::findRaceData($races, (string) ($npcRow->race ?? '人類'));
                    $gen = RaceAttributeCalculator::generateForCharacter(
                        $raceData,
                        (string) ($npcRow->gender ?? '未指定'),
                        (string) ($npcRow->body_type ?? '一般體型'),
                        $npcId,
                    );
                    if ($npcRow->adult_height_cm === null) {
                        $updates['adult_height_cm'] = $gen['adult_height_cm'];
                    }
                    if ($npcRow->adult_weight_kg === null) {
                        $updates['adult_weight_kg'] = $gen['adult_weight_kg'];
                    }
                    if ($npcRow->base_attributes === null) {
                        $updates['base_attributes'] = json_encode($gen['base_attributes'], JSON_UNESCAPED_UNICODE);
                    }
                    if ($npcRow->appearance_profile === null) {
                        $updates['appearance_profile'] = json_encode($gen['appearance_profile'], JSON_UNESCAPED_UNICODE);
                    }
                }

                if ($updates !== []) {
                    $updates['updated_at'] = $now;
                    DB::table('npcs')->where('id', $npcId)->update($updates);
                }
            }
        }

        if (Schema::hasTable('player_characters')) {
            foreach (DB::table('player_characters')->get() as $charRow) {
                $charId = (string) $charRow->id;
                if (
                    $charRow->adult_height_cm !== null
                    && $charRow->adult_weight_kg !== null
                    && $charRow->natural_lifespan_years !== null
                    && $charRow->base_attributes !== null
                    && $charRow->appearance_profile !== null
                ) {
                    continue;
                }
                $worldId = (string) ($charRow->world_id ?? 'world_medieval') ?: 'world_medieval';
                $vis = is_string($charRow->visibility_profile) ? json_decode($charRow->visibility_profile, true) : $charRow->visibility_profile;
                $visArr = is_array($vis) ? $vis : [];
                $races = $worldRacesByWorld[$worldId] ?? ($worldRacesByWorld['world_medieval'] ?? []);
                $raceData = RaceAttributeCalculator::findRaceData($races, (string) ($visArr['race'] ?? '人類'));
                $gen = RaceAttributeCalculator::generateForCharacter(
                    $raceData,
                    (string) ($visArr['gender'] ?? '未指定'),
                    (string) ($visArr['body_type'] ?? '一般體型'),
                    $charId,
                );

                $updates = [];
                if ($charRow->adult_height_cm === null) {
                    $updates['adult_height_cm'] = $gen['adult_height_cm'];
                }
                if ($charRow->adult_weight_kg === null) {
                    $updates['adult_weight_kg'] = $gen['adult_weight_kg'];
                }
                if ($charRow->natural_lifespan_years === null) {
                    $updates['natural_lifespan_years'] = $gen['natural_lifespan_years'];
                }
                if ($charRow->base_attributes === null) {
                    $updates['base_attributes'] = json_encode($gen['base_attributes'], JSON_UNESCAPED_UNICODE);
                }
                if ($charRow->appearance_profile === null) {
                    $updates['appearance_profile'] = json_encode($gen['appearance_profile'], JSON_UNESCAPED_UNICODE);
                }
                if ($updates !== []) {
                    $updates['updated_at'] = $now;
                    DB::table('player_characters')->where('id', $charId)->update($updates);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('npcs')) {
            Schema::table('npcs', function (Blueprint $table): void {
                $cols = [];
                foreach (['adult_height_cm', 'adult_weight_kg', 'base_attributes', 'appearance_profile'] as $col) {
                    if (Schema::hasColumn('npcs', $col)) {
                        $cols[] = $col;
                    }
                }
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('player_characters')) {
            Schema::table('player_characters', function (Blueprint $table): void {
                $cols = [];
                foreach (['adult_height_cm', 'adult_weight_kg', 'natural_lifespan_years', 'base_attributes', 'appearance_profile'] as $col) {
                    if (Schema::hasColumn('player_characters', $col)) {
                        $cols[] = $col;
                    }
                }
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
