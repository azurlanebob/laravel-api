<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\PlayerIdentity\Support\StarCalendar;
use App\Modules\World\Models\World;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class EconomySeeder extends Seeder
{
    public function run(): void
    {
        $now = now('UTC');

        if (Schema::hasTable('currencies')) {
            $this->seedMedievalCurrencies($now);
        }

        if (Schema::hasTable('item_templates')) {
            $this->seedMedievalItemTemplates($now);
        }

        if (Schema::hasTable('wallets') && Schema::hasTable('inventories')) {
            $this->backfillCharactersAndDefaultNpcs($now);
        }
    }

    private function seedMedievalCurrencies(mixed $now): void
    {
        $denominations = [
            [
                'key' => 'gold',
                'label' => '金幣',
                'multiplier' => 10000,
                'translations' => [
                    'en' => 'Gold',
                    'zh-TW' => '金幣',
                    'zh-CN' => '金币',
                    'ja' => '金貨',
                    'ko' => '금화',
                    'es' => 'Oro',
                    'pt-BR' => 'Ouro',
                    'fr' => 'Or',
                    'de' => 'Gold',
                    'ru' => 'Золото',
                    'id' => 'Emas',
                ],
            ],
            [
                'key' => 'silver',
                'label' => '銀幣',
                'multiplier' => 100,
                'translations' => [
                    'en' => 'Silver',
                    'zh-TW' => '銀幣',
                    'zh-CN' => '银币',
                    'ja' => '銀貨',
                    'ko' => '은화',
                    'es' => 'Plata',
                    'pt-BR' => 'Prata',
                    'fr' => 'Argent',
                    'de' => 'Silber',
                    'ru' => 'Серебро',
                    'id' => 'Perak',
                ],
            ],
            [
                'key' => 'copper',
                'label' => '銅幣',
                'multiplier' => 1,
                'translations' => [
                    'en' => 'Copper',
                    'zh-TW' => '銅幣',
                    'zh-CN' => '铜币',
                    'ja' => '銅貨',
                    'ko' => '동화',
                    'es' => 'Cobre',
                    'pt-BR' => 'Cobre',
                    'fr' => 'Cuivre',
                    'de' => 'Kupfer',
                    'ru' => 'Медь',
                    'id' => 'Tembaga',
                ],
            ],
        ];

        $currencyTranslations = [
            'en' => 'Orion Standard Coinage',
            'zh-TW' => '奧瑞恩標準幣制',
            'zh-CN' => '奥瑞恩标准币制',
            'ja' => 'オリオン標準通貨',
            'ko' => '오리온 표준 화폐',
            'es' => 'Moneda Estándar de Orión',
            'pt-BR' => 'Moeda Padrão de Órion',
            'fr' => "Monnaie Standard d'Orion",
            'de' => 'Orion-Standardwährung',
            'ru' => 'Стандартная монета Ориона',
            'id' => 'Mata Uang Standar Orion',
        ];

        DB::table('currencies')->updateOrInsert(
            ['id' => 'orion_standard'],
            [
                'world_id' => World::DEFAULT_WORLD_ID,
                'code' => 'orion_standard',
                'name' => '奧瑞恩標準幣制',
                'base_unit_name' => 'copper',
                'denominations' => json_encode($denominations, JSON_UNESCAPED_UNICODE),
                'exchange_rate_to_base' => 1.000000,
                'is_default' => true,
                'is_active' => true,
                'translations' => json_encode($currencyTranslations, JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );
    }

    private function seedMedievalItemTemplates(mixed $now): void
    {
        $templates = [
            [
                'id' => 'tpl_gold_bar',
                'code' => 'gold_bar',
                'category' => 'currency_item',
                'canonical_name' => 'Gold Bar',
                'translations' => [
                    'en' => 'Gold Bar',
                    'zh-TW' => '金塊',
                    'zh-CN' => '金块',
                    'ja' => '金の延べ棒',
                    'ko' => '금괴',
                    'es' => 'Lingote de oro',
                    'pt-BR' => 'Barra de ouro',
                    'fr' => "Lingot d'or",
                    'de' => 'Goldbarren',
                    'ru' => 'Золотой слиток',
                    'id' => 'Batangan Emas',
                ],
                'description' => 'Stamped royal bullion valued at 1,000,000 copper coins; too valuable for tavern pocket change.',
                'rarity_tier' => 3,
                'is_stackable' => true,
                'is_trackable' => true,
                'base_value' => 1000000,
                'value_currency_id' => 'orion_standard',
                'base_stats' => [],
            ],
            [
                'id' => 'tpl_wooden_staff',
                'code' => 'wooden_staff',
                'category' => 'weapon',
                'canonical_name' => 'Wooden Traveling Staff',
                'translations' => [
                    'en' => 'Wooden Traveling Staff',
                    'zh-TW' => '木製旅杖',
                    'zh-CN' => '木制旅杖',
                    'ja' => '木製の旅杖',
                    'ko' => '나무 여행 지팡이',
                    'es' => 'Bastón de viaje de madera',
                    'pt-BR' => 'Cajado de viagem de madeira',
                    'fr' => 'Bâton de voyage en bois',
                    'de' => 'Hölzerner Wanderstab',
                    'ru' => 'Деревянный дорожный посох',
                    'id' => 'Tongkat Kayu Perjalanan',
                ],
                'description' => 'A sturdy seasoned ash traveling staff suited for long roads.',
                'rarity_tier' => 1,
                'is_stackable' => false,
                'is_trackable' => true,
                'base_value' => 15,
                'value_currency_id' => 'orion_standard',
                'base_stats' => [],
            ],
            [
                'id' => 'tpl_linen_pack',
                'code' => 'linen_pack',
                'category' => 'armor',
                'canonical_name' => 'Linen Satchel',
                'translations' => [
                    'en' => 'Linen Satchel',
                    'zh-TW' => '麻布行囊',
                    'zh-CN' => '麻布行囊',
                    'ja' => '麻布の旅袋',
                    'ko' => '삼베 배낭',
                    'es' => 'Morral de lino',
                    'pt-BR' => 'Bolsa de linho',
                    'fr' => 'Besace en lin',
                    'de' => 'Leinenbeutel',
                    'ru' => 'Льняная сума',
                    'id' => 'Tas Kain Linen',
                ],
                'description' => 'A simple woven linen satchel worn across the shoulder.',
                'rarity_tier' => 1,
                'is_stackable' => false,
                'is_trackable' => true,
                'base_value' => 12,
                'value_currency_id' => 'orion_standard',
                'base_stats' => [],
            ],
            [
                'id' => 'tpl_brass_lantern',
                'code' => 'brass_lantern',
                'category' => 'material',
                'canonical_name' => 'Windproof Brass Lantern',
                'translations' => [
                    'en' => 'Windproof Brass Lantern',
                    'zh-TW' => '防風銅提燈',
                    'zh-CN' => '防风铜提灯',
                    'ja' => '防風真鍮ランタン',
                    'ko' => '방풍 황동 랜턴',
                    'es' => 'Farol de latón cortavientos',
                    'pt-BR' => 'Lanterna de latão à prova de vento',
                    'fr' => 'Lanterne en laiton coupe-vent',
                    'de' => 'Windfeste Messinglaterne',
                    'ru' => 'Ветрозащитный латунный фонарь',
                    'id' => 'Lentera Kuningan Tahan Angin',
                ],
                'description' => 'A hooded brass oil lantern built to endure coastal gusts.',
                'rarity_tier' => 1,
                'is_stackable' => false,
                'is_trackable' => true,
                'base_value' => 25,
                'value_currency_id' => 'orion_standard',
                'base_stats' => [],
            ],
            [
                'id' => 'tpl_rusted_hammer',
                'code' => 'rusted_hammer',
                'category' => 'weapon',
                'canonical_name' => 'Slightly Rusted Iron Hammer',
                'translations' => [
                    'en' => 'Slightly Rusted Iron Hammer',
                    'zh-TW' => '略微生鏽的鐵錘',
                    'zh-CN' => '略微生锈的铁锤',
                    'ja' => '少し錆びた鉄槌',
                    'ko' => '약간 녹슨 철 망치',
                    'es' => 'Martillo de hierro ligeramente oxidado',
                    'pt-BR' => 'Martelo de ferro levemente enferrujado',
                    'fr' => 'Marteau en fer légèrement rouillé',
                    'de' => 'Leicht rostiger Eisenhammer',
                    'ru' => 'Слегка ржавый железный молот',
                    'id' => 'Palu Besi Sedikit Berkarat',
                ],
                'description' => 'A weathered iron utility hammer showing light surface rust.',
                'rarity_tier' => 1,
                'is_stackable' => false,
                'is_trackable' => true,
                'base_value' => 18,
                'value_currency_id' => 'orion_standard',
                'base_stats' => [],
            ],
            [
                'id' => 'tpl_emblem_cloak',
                'code' => 'emblem_cloak',
                'category' => 'armor',
                'canonical_name' => 'Worn Emblem Cloak',
                'translations' => [
                    'en' => 'Worn Emblem Cloak',
                    'zh-TW' => '刻有聖徽的舊斗篷',
                    'zh-CN' => '刻有圣徽的旧斗篷',
                    'ja' => '聖紋入りの古いマント',
                    'ko' => '성휘가 새겨진 낡은 망토',
                    'es' => 'Capa desgastada con emblema',
                    'pt-BR' => 'Manto gasto com emblema',
                    'fr' => 'Vieille cape à emblème',
                    'de' => 'Abgetragener Wappenmantel',
                    'ru' => 'Потёртый плащ с эмблемой',
                    'id' => 'Jubah Lambang Usang',
                ],
                'description' => 'A travel-worn cloak bearing a faded stitched emblem near the clasp.',
                'rarity_tier' => 1,
                'is_stackable' => false,
                'is_trackable' => true,
                'base_value' => 30,
                'value_currency_id' => 'orion_standard',
                'base_stats' => [],
            ],
            [
                'id' => 'tpl_herb_pouch',
                'code' => 'herb_pouch',
                'category' => 'material',
                'canonical_name' => 'Worn Herb Pouch',
                'translations' => [
                    'en' => 'Worn Herb Pouch',
                    'zh-TW' => '舊草藥皮囊',
                    'zh-CN' => '旧草药皮囊',
                    'ja' => '古い薬草革袋',
                    'ko' => '낡은 약초 가죽 주머니',
                    'es' => 'Bolsa de cuero para hierbas',
                    'pt-BR' => 'Bolsa de couro para ervas',
                    'fr' => "Bourse en cuir d'herboriste",
                    'de' => 'Abgenutzter Kräuterbeutel',
                    'ru' => 'Поношенный кожаный мешочек для трав',
                    'id' => 'Kantong Kulit Herbal Usang',
                ],
                'description' => 'A soft leather belt pouch scented with dried sage and yarrow.',
                'rarity_tier' => 1,
                'is_stackable' => false,
                'is_trackable' => true,
                'base_value' => 14,
                'value_currency_id' => 'orion_standard',
                'base_stats' => [],
            ],
            [
                'id' => 'tpl_rune_longsword',
                'code' => 'rune_longsword',
                'category' => 'weapon',
                'canonical_name' => 'Faintly Glowing Rune Longsword',
                'translations' => [
                    'en' => 'Faintly Glowing Rune Longsword',
                    'zh-TW' => '微光符文長劍',
                    'zh-CN' => '微光符文长剑',
                    'ja' => '淡く輝くルーンの長剣',
                    'ko' => '희미하게 빛나는 룬 장검',
                    'es' => 'Espada larga rúnica tenue',
                    'pt-BR' => 'Espada longa rúnica tênue',
                    'fr' => 'Épée longue runique',
                    'de' => 'Schwach leuchtendes Runen-Langschwert',
                    'ru' => 'Тускло сияющий рунный длинный меч',
                    'id' => 'Pedang Panjang Rune Berpendar',
                ],
                'description' => 'A balanced steel longsword etched with faint protective runes.',
                'rarity_tier' => 2,
                'is_stackable' => false,
                'is_trackable' => true,
                'base_value' => 5000,
                'value_currency_id' => 'orion_standard',
                'base_stats' => [],
            ],
            [
                'id' => 'tpl_hot_stew',
                'code' => 'hot_stew',
                'category' => 'consumable',
                'canonical_name' => 'Tavern Hot Meal & Stew',
                'translations' => [
                    'en' => 'Tavern Hot Meal & Stew',
                    'zh-TW' => '酒館熱湯餐點',
                    'zh-CN' => '酒馆热汤餐点',
                    'ja' => '酒場の温かいシチュー定食',
                    'ko' => '선술집 따뜻한 스튜 정식',
                    'es' => 'Estofado caliente de la taberna',
                    'pt-BR' => 'Ensopado quente da taverna',
                    'fr' => 'Ragoût chaud de la taverne',
                    'de' => 'Warmer Tavernen-Eintopf',
                    'ru' => 'Горячее рагу таверны',
                    'id' => 'Hidangan Sup Hangat Kedai',
                ],
                'description' => 'A hearty bowl of harbor stew with crusty hearth bread (canonical 10-copper meal anchor).',
                'rarity_tier' => 1,
                'is_stackable' => true,
                'is_trackable' => false,
                'base_value' => 10,
                'value_currency_id' => 'orion_standard',
                'base_stats' => [],
            ],
            [
                'id' => 'tpl_tavern_ale',
                'code' => 'tavern_ale',
                'category' => 'consumable',
                'canonical_name' => 'Mug of Harbor Ale',
                'translations' => [
                    'en' => 'Mug of Harbor Ale',
                    'zh-TW' => '港邊麥酒',
                    'zh-CN' => '港边麦酒',
                    'ja' => '港のエール',
                    'ko' => '항구 에일 맥주',
                    'es' => 'Jarra de cerveza del puerto',
                    'pt-BR' => 'Caneca de cerveja do porto',
                    'fr' => 'Chope de bière du port',
                    'de' => 'Krug Hafen-Ale',
                    'ru' => 'Кружка портового эля',
                    'id' => 'Segelas Bir Pelabuhan',
                ],
                'description' => 'A foaming oak mug of amber coastal ale.',
                'rarity_tier' => 1,
                'is_stackable' => true,
                'is_trackable' => false,
                'base_value' => 4,
                'value_currency_id' => 'orion_standard',
                'base_stats' => [],
            ],
            [
                'id' => 'tpl_wooden_wagon',
                'code' => 'wooden_wagon',
                'category' => 'vehicle',
                'canonical_name' => 'Two-Wheeled Wooden Cart',
                'translations' => [
                    'en' => 'Two-Wheeled Wooden Cart',
                    'zh-TW' => '雙輪木車',
                    'zh-CN' => '双轮木车',
                    'ja' => '二輪の木製荷車',
                    'ko' => '이륜 나무 수레',
                    'es' => 'Carro de madera de dos ruedas',
                    'pt-BR' => 'Carroça de madeira de duas rodas',
                    'fr' => 'Charrette en bois à deux roues',
                    'de' => 'Zweirädriger Holzkarren',
                    'ru' => 'Двухколёсная деревянная повозка',
                    'id' => 'Gerobak Kayu Beroda Dua',
                ],
                'description' => 'A sturdy oak two-wheeled cart drawn by a draft animal on roads and packed trails.',
                'rarity_tier' => 1,
                'is_stackable' => false,
                'is_trackable' => true,
                'base_value' => 2400,
                'value_currency_id' => 'orion_standard',
                'base_stats' => [
                    'vehicle_kind' => 'wagon',
                    'cruise_speed_m_per_min' => 165,
                    'max_safe_speed_m_per_min' => 240,
                    'requires_draft_animal' => true,
                    'terrain_modes' => ['road', 'open_plain'],
                ],
            ],
            [
                'id' => 'tpl_travel_carriage',
                'code' => 'travel_carriage',
                'category' => 'vehicle',
                'canonical_name' => 'Covered Travel Carriage',
                'translations' => [
                    'en' => 'Covered Travel Carriage',
                    'zh-TW' => '旅用馬車',
                    'zh-CN' => '旅用马车',
                    'ja' => '旅用の幌馬車',
                    'ko' => '여행용 마차',
                    'es' => 'Carruaje de viaje cubierto',
                    'pt-BR' => 'Carruagem de viagem coberta',
                    'fr' => 'Calèche de voyage couverte',
                    'de' => 'Gedeckte Reisekutsche',
                    'ru' => 'Крытый дорожный экипаж',
                    'id' => 'Kereta Kuda Perjalanan',
                ],
                'description' => 'A spring-mounted covered carriage built for long inter-city journeys along royal roads.',
                'rarity_tier' => 2,
                'is_stackable' => false,
                'is_trackable' => true,
                'base_value' => 8500,
                'value_currency_id' => 'orion_standard',
                'base_stats' => [
                    'vehicle_kind' => 'carriage',
                    'cruise_speed_m_per_min' => 183,
                    'max_safe_speed_m_per_min' => 270,
                    'requires_draft_animal' => true,
                    'terrain_modes' => ['road'],
                ],
            ],
            [
                'id' => 'tpl_wooden_rowboat',
                'code' => 'wooden_rowboat',
                'category' => 'vehicle',
                'canonical_name' => 'Timber Harbor Skiff',
                'translations' => [
                    'en' => 'Timber Harbor Skiff',
                    'zh-TW' => '木造小舟',
                    'zh-CN' => '木造小舟',
                    'ja' => '木造の小舟',
                    'ko' => '목조 나룻배',
                    'es' => 'Bote de madera',
                    'pt-BR' => 'Barco a remo de madeira',
                    'fr' => 'Barque en bois',
                    'de' => 'Hölzernes Ruderboot',
                    'ru' => 'Деревянная вёсельная лодка',
                    'id' => 'Perahu Dayung Kayu',
                ],
                'description' => 'A tar-sealed coastal and river rowboat moored near docks and lakes.',
                'rarity_tier' => 1,
                'is_stackable' => false,
                'is_trackable' => true,
                'base_value' => 3200,
                'value_currency_id' => 'orion_standard',
                'base_stats' => [
                    'vehicle_kind' => 'boat',
                    'cruise_speed_m_per_min' => 120,
                    'max_safe_speed_m_per_min' => 160,
                    'requires_draft_animal' => false,
                    'terrain_modes' => ['water'],
                ],
            ],
            [
                'id' => 'tpl_winter_sled',
                'code' => 'winter_sled',
                'category' => 'vehicle',
                'canonical_name' => 'Ashwood Snow Sled',
                'translations' => [
                    'en' => 'Ashwood Snow Sled',
                    'zh-TW' => '白蠟木雪橇',
                    'zh-CN' => '白蜡木雪橇',
                    'ja' => 'トネリコ材の雪橇',
                    'ko' => '물푸레나무 썰매',
                    'es' => 'Trineo de fresno',
                    'pt-BR' => 'Trenó de freixo',
                    'fr' => 'Traîneau en frêne',
                    'de' => 'Eschenholz-Schlitten',
                    'ru' => 'Ясеневые сани',
                    'id' => 'Kereta Salju Kayu',
                ],
                'description' => 'An iron-shod wooden sled designed to glide across deep winter snowfields.',
                'rarity_tier' => 1,
                'is_stackable' => false,
                'is_trackable' => true,
                'base_value' => 2200,
                'value_currency_id' => 'orion_standard',
                'base_stats' => [
                    'vehicle_kind' => 'sled',
                    'cruise_speed_m_per_min' => 170,
                    'max_safe_speed_m_per_min' => 250,
                    'requires_draft_animal' => true,
                    'terrain_modes' => ['snow', 'road'],
                ],
            ],
        ];

        foreach ($templates as $tpl) {
            DB::table('item_templates')->updateOrInsert(
                ['world_id' => World::DEFAULT_WORLD_ID, 'code' => $tpl['code']],
                [
                    'id' => $tpl['id'],
                    'world_id' => World::DEFAULT_WORLD_ID,
                    'code' => $tpl['code'],
                    'category' => $tpl['category'],
                    'canonical_name' => $tpl['canonical_name'],
                    'translations' => json_encode($tpl['translations'], JSON_UNESCAPED_UNICODE),
                    'description' => $tpl['description'],
                    'rarity_tier' => $tpl['rarity_tier'],
                    'is_stackable' => $tpl['is_stackable'],
                    'is_trackable' => $tpl['is_trackable'],
                    'base_value' => $tpl['base_value'],
                    'value_currency_id' => $tpl['value_currency_id'],
                    'base_stats' => json_encode($tpl['base_stats'] === [] ? new \stdClass() : $tpl['base_stats'], JSON_UNESCAPED_UNICODE),
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            );
        }
    }

    private function backfillCharactersAndDefaultNpcs(mixed $now): void
    {
        $templateByZh = [
            '木製旅杖' => 'tpl_wooden_staff',
            '麻布行囊' => 'tpl_linen_pack',
            '防風銅提燈' => 'tpl_brass_lantern',
            '略微生鏽的鐵錘' => 'tpl_rusted_hammer',
            '刻有聖徽的舊斗篷' => 'tpl_emblem_cloak',
            '舊草藥皮囊' => 'tpl_herb_pouch',
        ];
        $templates = DB::table('item_templates')
            ->where('world_id', World::DEFAULT_WORLD_ID)
            ->get()
            ->keyBy('id');

        if (Schema::hasTable('player_characters')) {
            $chars = DB::table('player_characters')->get();
            foreach ($chars as $char) {
                $worldId = (string) ($char->world_id ?: World::DEFAULT_WORLD_ID);
                if ($worldId !== World::DEFAULT_WORLD_ID) {
                    continue;
                }
                $starTs = (int) ($char->current_star_timestamp ?? 0);

                $hasWallet = DB::table('wallets')
                    ->where('world_id', $worldId)
                    ->where('owner_type', 'character')
                    ->where('owner_id', $char->id)
                    ->where('currency_id', 'orion_standard')
                    ->exists();
                if (! $hasWallet) {
                    DB::table('wallets')->insert([
                        'id' => strtoupper((string) Str::ulid()),
                        'world_id' => $worldId,
                        'owner_type' => 'character',
                        'owner_id' => $char->id,
                        'currency_id' => 'orion_standard',
                        'balance' => 50,
                        'updated_star_timestamp' => $starTs,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                $hasAnyInventory = DB::table('inventories')
                    ->where('world_id', $worldId)
                    ->where('owner_type', 'character')
                    ->where('owner_id', $char->id)
                    ->exists();

                if (! $hasAnyInventory) {
                    $vis = json_decode((string) ($char->visibility_profile ?? '{}'), true);
                    $eqList = is_array($vis['visible_equipment'] ?? null) ? $vis['visible_equipment'] : [];
                    foreach ($eqList as $entry) {
                        $label = is_array($entry) ? trim((string) ($entry['value'] ?? '')) : trim((string) $entry);
                        if ($label === '') {
                            continue;
                        }
                        $tplId = $templateByZh[$label] ?? null;
                        $tpl = $tplId !== null ? ($templates[$tplId] ?? null) : null;
                        $invId = strtoupper((string) Str::ulid());
                        $isTrackable = $tpl ? (bool) $tpl->is_trackable : true;
                        $canonicalName = $tpl ? $tpl->canonical_name : $label;
                        DB::table('inventories')->insert([
                            'id' => $invId,
                            'world_id' => $worldId,
                            'owner_type' => 'character',
                            'owner_id' => $char->id,
                            'template_id' => $tpl?->id,
                            'custom_name' => $canonicalName,
                            'original_name' => $label,
                            'source_locale' => 'zh-TW',
                            'translations' => $tpl ? $tpl->translations : json_encode(['zh-TW' => $label], JSON_UNESCAPED_UNICODE),
                            'category' => $tpl ? $tpl->category : 'narrative',
                            'quantity' => 1,
                            'item_status' => 'equipped',
                            'instance_stats' => json_encode(new \stdClass()),
                            'acquired_star_timestamp' => $starTs,
                            'updated_star_timestamp' => $starTs,
                            'is_trackable' => $isTrackable,
                            'condition_score' => 100,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                        $this->appendAcquiredState($worldId, $invId, 'character', (string) $char->id, 1, 'equipped', $tpl?->code, $canonicalName, $label, $starTs, (string) $char->id, $now);
                    }
                }
            }
        }

        // Seed default NPC wallets & inventories (strictly hidden from player UI)
        $defaultNpcSeeds = [
            'npc-innkeeper' => [
                'balance' => 5000,
                'items' => [
                    ['tpl_id' => 'tpl_hot_stew', 'qty' => 10, 'status' => 'intact'],
                    ['tpl_id' => 'tpl_tavern_ale', 'qty' => 15, 'status' => 'intact'],
                ],
            ],
            'npc-knight' => [
                'balance' => 1200,
                'items' => [
                    ['tpl_id' => 'tpl_rune_longsword', 'qty' => 1, 'status' => 'equipped'],
                ],
            ],
        ];

        foreach ($defaultNpcSeeds as $npcId => $seed) {
            if (Schema::hasTable('npcs') && ! DB::table('npcs')->where('id', $npcId)->exists()) {
                continue;
            }
            $hasWallet = DB::table('wallets')
                ->where('world_id', World::DEFAULT_WORLD_ID)
                ->where('owner_type', 'npc')
                ->where('owner_id', $npcId)
                ->where('currency_id', 'orion_standard')
                ->exists();
            if (! $hasWallet) {
                DB::table('wallets')->insert([
                    'id' => strtoupper((string) Str::ulid()),
                    'world_id' => World::DEFAULT_WORLD_ID,
                    'owner_type' => 'npc',
                    'owner_id' => $npcId,
                    'currency_id' => 'orion_standard',
                    'balance' => $seed['balance'],
                    'updated_star_timestamp' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $hasInv = DB::table('inventories')
                ->where('world_id', World::DEFAULT_WORLD_ID)
                ->where('owner_type', 'npc')
                ->where('owner_id', $npcId)
                ->exists();
            if (! $hasInv) {
                foreach ($seed['items'] as $itemSpec) {
                    $tpl = $templates[$itemSpec['tpl_id']] ?? null;
                    if (! $tpl) {
                        continue;
                    }
                    $invId = strtoupper((string) Str::ulid());
                    $isTrackable = (bool) $tpl->is_trackable;
                    DB::table('inventories')->insert([
                        'id' => $invId,
                        'world_id' => World::DEFAULT_WORLD_ID,
                        'owner_type' => 'npc',
                        'owner_id' => $npcId,
                        'template_id' => $tpl->id,
                        'custom_name' => $tpl->canonical_name,
                        'original_name' => $tpl->canonical_name,
                        'source_locale' => 'en',
                        'translations' => $tpl->translations,
                        'category' => $tpl->category,
                        'quantity' => $itemSpec['qty'],
                        'item_status' => $itemSpec['status'],
                        'instance_stats' => json_encode(new \stdClass()),
                        'acquired_star_timestamp' => 0,
                        'updated_star_timestamp' => 0,
                        'is_trackable' => $isTrackable,
                        'condition_score' => 100,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    if ($isTrackable) {
                        $this->appendAcquiredState(World::DEFAULT_WORLD_ID, $invId, 'npc', (string) $npcId, (int) $itemSpec['qty'], (string) $itemSpec['status'], (string) $tpl->code, (string) $tpl->canonical_name, (string) $tpl->canonical_name, 0, null, $now);
                    }
                }
            }
        }

        $this->backfillMissingAcquiredStates($now);
    }

    public function backfillMissingAcquiredStates(mixed $now = null): void
    {
        if (! Schema::hasTable('inventories') || ! Schema::hasTable('world_entity_states')) {
            return;
        }
        $now ??= now('UTC');
        $templates = Schema::hasTable('item_templates')
            ? DB::table('item_templates')->get()->keyBy('id')
            : collect();

        $rows = DB::table('inventories')
            ->where('is_trackable', true)
            ->get();

        foreach ($rows as $row) {
            $tpl = $row->template_id !== null ? ($templates[$row->template_id] ?? null) : null;
            $canonical = (string) ($row->custom_name ?: ($tpl?->canonical_name ?: $row->original_name));
            $zhName = (string) ($row->original_name ?: $canonical);
            $causalCharId = $row->owner_type === 'character' ? (string) $row->owner_id : null;
            $this->appendAcquiredState(
                (string) ($row->world_id ?: World::DEFAULT_WORLD_ID),
                (string) $row->id,
                (string) $row->owner_type,
                (string) $row->owner_id,
                (int) ($row->quantity ?? 1),
                (string) ($row->item_status ?: 'intact'),
                $tpl?->code,
                $canonical,
                $zhName,
                (int) ($row->acquired_star_timestamp ?? 0),
                $causalCharId,
                $now,
            );
        }
    }

    private function appendAcquiredState(
        string $worldId,
        string $inventoryId,
        string $ownerType,
        string $ownerId,
        int $qty,
        string $itemStatus,
        ?string $templateCode,
        string $canonicalName,
        string $zhName,
        int $starTs,
        ?string $causalCharacterId,
        mixed $now,
    ): void {
        if (! Schema::hasTable('world_entity_states')) {
            return;
        }
        $exists = DB::table('world_entity_states')
            ->where('world_id', $worldId)
            ->where('entity_type', 'item')
            ->where('entity_id', $inventoryId)
            ->exists();
        if ($exists) {
            return;
        }
        $summaryEn = "{$canonicalName} was acquired.";
        $summaryZh = "取得「{$zhName}」。";
        DB::table('world_entity_states')->insert([
            'id' => strtoupper((string) Str::ulid()),
            'world_id' => $worldId,
            'entity_type' => 'item',
            'entity_id' => $inventoryId,
            'status' => 'acquired',
            'prerequisite_status' => null,
            'state_payload' => json_encode([
                'to_owner' => ['owner_type' => $ownerType, 'owner_id' => $ownerId],
                'quantity' => $qty,
                'item_status' => $itemStatus,
                'condition_score' => 100,
                'template_code' => $templateCode,
                'canonical_name' => $canonicalName,
            ], JSON_UNESCAPED_UNICODE),
            'summary_en' => $summaryEn,
            'summary_original' => $summaryZh,
            'summary_translations' => json_encode(['en' => $summaryEn, 'zh-TW' => $summaryZh], JSON_UNESCAPED_UNICODE),
            'source_locale' => 'en',
            'is_major_event' => false,
            'effective_star_time' => $starTs > 0 ? json_encode(StarCalendar::fromTimestamp($starTs), JSON_UNESCAPED_UNICODE) : null,
            'effective_star_timestamp' => $starTs,
            'causal_character_id' => $causalCharacterId,
            'created_at' => $now,
        ]);
    }
}
