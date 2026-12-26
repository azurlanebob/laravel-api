<?php

declare(strict_types=1);

namespace App\Modules\Economy\Models;

use App\Modules\PlayerIdentity\Support\StarCalendar;
use Illuminate\Database\Eloquent\Model;

final class InventoryItem extends Model
{
    public const string OWNER_CHARACTER = 'character';

    public const string OWNER_NPC = 'npc';

    public const string OWNER_LOCATION = 'location';

    public const string STATUS_INTACT = 'intact';

    public const string STATUS_EQUIPPED = 'equipped';

    public const string STATUS_WEATHERED = 'weathered';

    public const string STATUS_DAMAGED = 'damaged';

    public const string STATUS_RUSTY = 'rusty';

    public const string STATUS_MAINTAINED = 'maintained';

    public const string STATUS_SAFEKEEPING = 'safekeeping';

    public const string STATUS_BROKEN = 'broken';

    public const string STATUS_DESTROYED = 'destroyed';

    public const string STATUS_MELTED = 'melted';

    public const string PLACEMENT_ON_GROUND = 'on_ground';

    public const string PLACEMENT_ON_SURFACE = 'on_surface';

    public const string PLACEMENT_EMBEDDED = 'embedded';

    public const string PLACEMENT_HIDDEN = 'hidden';

    public const string PLACEMENT_STORED = 'stored';

    public const string PLACEMENT_SUBMERGED = 'submerged';

    protected $table = 'inventories';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'world_id',
        'owner_type',
        'owner_id',
        'template_id',
        'custom_name',
        'original_name',
        'source_locale',
        'translations',
        'category',
        'quantity',
        'item_status',
        'instance_stats',
        'acquired_star_timestamp',
        'updated_star_timestamp',
        'is_trackable',
        'condition_score',
        'placement_state',
        'placement_note',
        'dropped_at_star_timestamp',
        'last_evaluated_star_timestamp',
        'terminated_star_timestamp',
    ];

    protected function casts(): array
    {
        return [
            'translations' => 'array',
            'quantity' => 'integer',
            'instance_stats' => 'array',
            'acquired_star_timestamp' => 'integer',
            'updated_star_timestamp' => 'integer',
            'is_trackable' => 'boolean',
            'condition_score' => 'integer',
            'dropped_at_star_timestamp' => 'integer',
            'last_evaluated_star_timestamp' => 'integer',
            'terminated_star_timestamp' => 'integer',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toContractArray(?ItemTemplate $template = null, string $locale = 'en'): array
    {
        $translations = is_array($this->translations) ? $this->translations : [];
        if ($template !== null && is_array($template->translations)) {
            $translations = array_merge($template->translations, $translations);
        }

        $canonicalName = trim((string) ($this->custom_name ?? ''));
        if ($canonicalName === '' && $template !== null) {
            $canonicalName = (string) $template->canonical_name;
        }
        $originalName = trim((string) ($this->original_name ?? ''));
        if ($originalName === '') {
            $originalName = $canonicalName;
        }

        $acquiredTs = (int) $this->acquired_star_timestamp;
        $droppedTs = $this->dropped_at_star_timestamp !== null ? (int) $this->dropped_at_star_timestamp : null;
        $terminatedTs = $this->terminated_star_timestamp !== null ? (int) $this->terminated_star_timestamp : null;
        $displayName = trim((string) ($translations[$locale] ?? ''));
        if ($displayName === '') {
            $displayName = $canonicalName !== '' ? $canonicalName : $originalName;
        }

        return [
            'id' => (string) $this->id,
            'world_id' => (string) $this->world_id,
            'template_id' => $this->template_id !== null ? (string) $this->template_id : null,
            'template_code' => $template?->code,
            'canonical_name' => $canonicalName,
            'display_name' => $displayName,
            'original_name' => $originalName,
            'source_locale' => (string) ($this->source_locale ?: 'en'),
            'translations' => $translations,
            'category' => (string) ($this->category ?: ($template?->category ?? 'narrative')),
            'rarity_tier' => $template ? (int) $template->rarity_tier : 1,
            'is_stackable' => $template ? (bool) $template->is_stackable : false,
            'quantity' => (int) $this->quantity,
            'item_status' => (string) $this->item_status,
            'status_label' => self::statusLabel((string) $this->item_status, $locale),
            'instance_stats' => is_array($this->instance_stats) ? $this->instance_stats : [],
            'base_stats' => $template && is_array($template->base_stats) ? $template->base_stats : [],
            'base_value' => max(
                $template ? (int) $template->base_value : 0,
                is_array($this->instance_stats) ? (int) ($this->instance_stats['base_value_copper'] ?? 0) : 0,
            ),
            'is_trackable' => (bool) $this->is_trackable,
            'condition_score' => (int) $this->condition_score,
            'placement_state' => $this->placement_state,
            'placement_label' => self::placementLabel($this->placement_state, $locale),
            'placement_note' => $this->placement_note,
            'dropped_at_star_timestamp' => $droppedTs,
            'last_evaluated_star_timestamp' => $this->last_evaluated_star_timestamp !== null ? (int) $this->last_evaluated_star_timestamp : null,
            'terminated_star_timestamp' => $terminatedTs,
            'is_terminated' => $terminatedTs !== null,
            'acquired_star_timestamp' => $acquiredTs,
            'acquired_star_time' => $acquiredTs > 0 ? StarCalendar::fromTimestamp($acquiredTs) : null,
            'updated_star_timestamp' => (int) $this->updated_star_timestamp,
        ];
    }

    public static function statusLabel(string $status, string $locale = 'en'): string
    {
        $map = [
            'intact' => ['en' => 'Intact', 'zh-TW' => '完好如初', 'zh-CN' => '完好如初', 'ja' => '良好', 'ko' => '온전함', 'es' => 'Intacto', 'pt-BR' => 'Intacto', 'fr' => 'Intact', 'de' => 'Unversehrt', 'ru' => 'Целый', 'id' => 'Utuh'],
            'equipped' => ['en' => 'Equipped', 'zh-TW' => '穿戴中', 'zh-CN' => '穿戴中', 'ja' => '装備中', 'ko' => '장착 중', 'es' => 'Equipado', 'pt-BR' => 'Equipado', 'fr' => 'Équipé', 'de' => 'Ausgerüstet', 'ru' => 'Надето', 'id' => 'Dipakai'],
            'weathered' => ['en' => 'Weathered', 'zh-TW' => '歷經風霜', 'zh-CN' => '历经风霜', 'ja' => '風化', 'ko' => '풍화됨', 'es' => 'Desgastado', 'pt-BR' => 'Desgastado', 'fr' => 'Érodé', 'de' => 'Verwittert', 'ru' => 'Обветренный', 'id' => 'Lapuk Cuaca'],
            'damaged' => ['en' => 'Damaged', 'zh-TW' => '受損', 'zh-CN' => '受损', 'ja' => '損傷', 'ko' => '손상됨', 'es' => 'Dañado', 'pt-BR' => 'Danificado', 'fr' => 'Endommagé', 'de' => 'Beschädigt', 'ru' => 'Повреждён', 'id' => 'Rusak'],
            'rusty' => ['en' => 'Rusty', 'zh-TW' => '鏽跡斑斑', 'zh-CN' => '锈迹斑斑', 'ja' => '錆びつき', 'ko' => '녹슬음', 'es' => 'Oxidado', 'pt-BR' => 'Enferrujado', 'fr' => 'Rouillé', 'de' => 'Rostig', 'ru' => 'Ржавый', 'id' => 'Berkarat'],
            'maintained' => ['en' => 'Well Maintained', 'zh-TW' => '保養良好', 'zh-CN' => '保养良好', 'ja' => '手入れ済み', 'ko' => '잘 관리됨', 'es' => 'Bien cuidado', 'pt-BR' => 'Bem conservado', 'fr' => 'Bien entretenu', 'de' => 'Gut gepflegt', 'ru' => 'Ухоженный', 'id' => 'Terawat Baik'],
            'safekeeping' => ['en' => 'Lost & Found Safekeeping', 'zh-TW' => '失物招領保管中', 'zh-CN' => '失物招领保管中', 'ja' => '落とし物預かり中', 'ko' => '분실물 보관 중', 'es' => 'Bajo custodia', 'pt-BR' => 'Sob guarda', 'fr' => 'En garde', 'de' => 'In Verwahrung', 'ru' => 'На хранении', 'id' => 'Disimpan Penjaga'],
            'stolen' => ['en' => 'Taken by Another', 'zh-TW' => '落入他人之手', 'zh-CN' => '落入他人之手', 'ja' => '他者の手に', 'ko' => '타인의 손에', 'es' => 'En manos ajenas', 'pt-BR' => 'Em mãos alheias', 'fr' => 'Aux mains d’un autre', 'de' => 'In fremder Hand', 'ru' => 'У другого владельца', 'id' => 'Diambil Orang Lain'],
            'broken' => ['en' => 'Broken', 'zh-TW' => '損毀不堪用', 'zh-CN' => '损毁不堪用', 'ja' => '破損', 'ko' => '파손됨', 'es' => 'Roto', 'pt-BR' => 'Quebrado', 'fr' => 'Brisé', 'de' => 'Zerbrochen', 'ru' => 'Сломан', 'id' => 'Patah'],
            'destroyed' => ['en' => 'Destroyed', 'zh-TW' => '已毀損', 'zh-CN' => '已毁损', 'ja' => '消滅', 'ko' => '파괴됨', 'es' => 'Destruido', 'pt-BR' => 'Destruído', 'fr' => 'Détruit', 'de' => 'Zerstört', 'ru' => 'Уничтожен', 'id' => 'Hancur'],
            'melted' => ['en' => 'Melted Down', 'zh-TW' => '已熔毀', 'zh-CN' => '已熔毁', 'ja' => '溶解処分済み', 'ko' => '용해됨', 'es' => 'Fundido', 'pt-BR' => 'Derretido', 'fr' => 'Fondu', 'de' => 'Eingeschmolzen', 'ru' => 'Переплавлен', 'id' => 'Dilebur'],
        ];
        $key = strtolower(trim($status));
        if (isset($map[$key][$locale])) {
            return $map[$key][$locale];
        }

        return $map[$key]['en'] ?? $map['intact'][$locale] ?? 'Intact';
    }

    public static function placementLabel(?string $placement, string $locale = 'en'): ?string
    {
        $key = strtolower(trim((string) $placement));
        if ($key === '') {
            return null;
        }
        $map = [
            'on_ground' => ['en' => 'Left on the ground', 'zh-TW' => '遺落於地上', 'zh-CN' => '遗落于地上', 'ja' => '地面に置かれた', 'ko' => '바닥에 놓임', 'es' => 'En el suelo', 'pt-BR' => 'No chão', 'fr' => 'Posé au sol', 'de' => 'Auf dem Boden', 'ru' => 'На земле', 'id' => 'Di atas tanah'],
            'on_surface' => ['en' => 'Resting on a table or rack', 'zh-TW' => '置於桌面／架上', 'zh-CN' => '置于桌面／架上', 'ja' => '台や棚の上', 'ko' => '탁자/선반 위', 'es' => 'Sobre la mesa', 'pt-BR' => 'Sobre a mesa', 'fr' => 'Sur une table', 'de' => 'Auf dem Tisch', 'ru' => 'На столе', 'id' => 'Di atas meja'],
            'embedded' => ['en' => 'Driven into earth or stone', 'zh-TW' => '插於土石／牆柱中', 'zh-CN' => '插于土石／墙柱中', 'ja' => '突き刺さった状態', 'ko' => '박혀 있음', 'es' => 'Clavado', 'pt-BR' => 'Cravado', 'fr' => 'Planté', 'de' => 'Eingesteckt', 'ru' => 'Воткнуто', 'id' => 'Tertancap'],
            'hidden' => ['en' => 'Concealed out of sight', 'zh-TW' => '隱蔽藏匿中', 'zh-CN' => '隐蔽藏匿中', 'ja' => '隠された状態', 'ko' => '숨겨짐', 'es' => 'Oculto', 'pt-BR' => 'Escondido', 'fr' => 'Caché', 'de' => 'Versteckt', 'ru' => 'Спрятано', 'id' => 'Tersembunyi'],
            'stored' => ['en' => 'Stored in a chest or container', 'zh-TW' => '收存於箱匣中', 'zh-CN' => '收存于箱匣中', 'ja' => '箱に保管', 'ko' => '보관함에 보관됨', 'es' => 'Guardado en cofre', 'pt-BR' => 'Guardado em baú', 'fr' => 'Rangé dans un coffre', 'de' => 'In Truhe verwahrt', 'ru' => 'В сундуке', 'id' => 'Disimpan dalam peti'],
            'submerged' => ['en' => 'Submerged underwater', 'zh-TW' => '沉於水底／井中', 'zh-CN' => '沉于水底／井中', 'ja' => '水底に沈む', 'ko' => '물속에 잠김', 'es' => 'Sumergido', 'pt-BR' => 'Submerso', 'fr' => 'Submergé', 'de' => 'Unter Wasser', 'ru' => 'Под водой', 'id' => 'Tenggelam di air'],
        ];

        return $map[$key][$locale] ?? $map[$key]['en'] ?? null;
    }
}
