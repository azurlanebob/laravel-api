<?php

declare(strict_types=1);

use App\Modules\PlayerIdentity\Support\StarCalendar;
use App\Modules\World\Models\World;
use Database\Seeders\WorldPackSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('chat_messages')) {
            Schema::table('chat_messages', function (Blueprint $table): void {
                if (! Schema::hasColumn('chat_messages', 'chapter_id')) {
                    $table->string('chapter_id', 32)->nullable()->after('room_id');
                }
                if (! Schema::hasColumn('chat_messages', 'entry_type')) {
                    $table->string('entry_type', 24)->default('dialogue')->after('sender_type');
                }
                $table->index(['chapter_id', 'star_timestamp', 'id'], 'idx_chat_messages_chapter_star_id');
            });

            DB::table('chat_messages')
                ->where('sender_type', 'narrator')
                ->update(['entry_type' => 'narration']);
            DB::table('chat_messages')
                ->where('sender_type', '!=', 'narrator')
                ->where(function ($q): void {
                    $q->whereNull('entry_type')->orWhere('entry_type', '');
                })
                ->update(['entry_type' => 'dialogue']);
        }

        if (! Schema::hasTable('chapters')) {
            Schema::create('chapters', function (Blueprint $table): void {
                $table->string('id', 32)->primary();
                $table->string('world_id', 64)->default(World::DEFAULT_WORLD_ID);
                $table->string('room_id', 64);
                $table->string('character_id', 32)->nullable();
                $table->string('location_id', 64)->nullable();
                $table->string('location_name', 160)->nullable();
                $table->string('title_canonical', 255)->nullable();
                $table->string('title_custom', 255)->nullable();
                $table->json('title_translations')->nullable();
                $table->string('title_status', 24)->default('pending');
                $table->bigInteger('start_star_timestamp')->default(0);
                $table->bigInteger('end_star_timestamp')->default(0);
                $table->timestamp('created_at', 3)->useCurrent();
                $table->timestamp('updated_at', 3)->nullable();

                $table->index(
                    ['world_id', 'room_id', 'character_id', 'start_star_timestamp', 'id'],
                    'idx_chapters_narrative_line',
                );
                $table->index(
                    ['world_id', 'character_id', 'start_star_timestamp', 'id'],
                    'idx_chapters_world_char',
                );
            });
        }

        if (! Schema::hasTable('story_participants')) {
            Schema::create('story_participants', function (Blueprint $table): void {
                $table->string('message_id', 32);
                $table->string('entity_type', 16);
                $table->string('entity_id', 64);
                $table->string('world_id', 64)->default(World::DEFAULT_WORLD_ID);
                $table->string('participant_role', 16)->default('present');
                $table->bigInteger('star_timestamp')->default(0);
                $table->timestamp('created_at', 3)->useCurrent();

                $table->primary(['message_id', 'entity_type', 'entity_id']);
                $table->index(
                    ['world_id', 'entity_type', 'entity_id', 'message_id'],
                    'idx_story_participants_entity_msg',
                );
                $table->index(
                    ['world_id', 'entity_type', 'entity_id', 'star_timestamp', 'message_id'],
                    'idx_story_participants_entity_chron',
                );
            });

            if (Schema::hasTable('chat_messages')) {
                $now = now('UTC');
                DB::table('chat_messages')
                    ->orderBy('id')
                    ->chunk(200, function ($rows) use ($now): void {
                        $batch = [];
                        foreach ($rows as $row) {
                            $worldId = trim((string) ($row->world_id ?? '')) ?: World::DEFAULT_WORLD_ID;
                            $starTs = (int) ($row->star_timestamp ?? 0);
                            $charId = trim((string) ($row->character_id ?? ''));
                            if ($charId !== '') {
                                $batch[] = [
                                    'message_id' => (string) $row->id,
                                    'entity_type' => 'character',
                                    'entity_id' => $charId,
                                    'world_id' => $worldId,
                                    'participant_role' => $row->sender_type === 'user' ? 'speaker' : 'present',
                                    'star_timestamp' => $starTs,
                                    'created_at' => $now,
                                ];
                            }
                            if ($row->sender_type === 'npc' && trim((string) $row->sender_id) !== '') {
                                $batch[] = [
                                    'message_id' => (string) $row->id,
                                    'entity_type' => 'npc',
                                    'entity_id' => trim((string) $row->sender_id),
                                    'world_id' => $worldId,
                                    'participant_role' => 'speaker',
                                    'star_timestamp' => $starTs,
                                    'created_at' => $now,
                                ];
                            }
                        }
                        if ($batch !== []) {
                            DB::table('story_participants')->insertOrIgnore($batch);
                        }
                    });
            }
        }

        if (Schema::hasTable('npcs')) {
            Schema::table('npcs', function (Blueprint $table): void {
                if (! Schema::hasColumn('npcs', 'age_at_spawn')) {
                    $table->unsignedInteger('age_at_spawn')->nullable()->after('race');
                }
                if (! Schema::hasColumn('npcs', 'birth_star_timestamp')) {
                    $table->bigInteger('birth_star_timestamp')->nullable()->after('age_at_spawn');
                }
                if (! Schema::hasColumn('npcs', 'natural_lifespan_years')) {
                    $table->unsignedInteger('natural_lifespan_years')->nullable()->after('birth_star_timestamp');
                }
                if (! Schema::hasColumn('npcs', 'expected_death_star_timestamp')) {
                    $table->bigInteger('expected_death_star_timestamp')->nullable()->after('natural_lifespan_years');
                }
                if (! Schema::hasColumn('npcs', 'death_star_timestamp')) {
                    $table->bigInteger('death_star_timestamp')->nullable()->after('expected_death_star_timestamp');
                }
            });
        }

        if (Schema::hasTable('worlds')) {
            (new WorldPackSeeder)->run();
        }

        $this->backfillNpcLifespans();
    }

    public function down(): void
    {
        if (Schema::hasTable('npcs')) {
            Schema::table('npcs', function (Blueprint $table): void {
                $cols = [];
                foreach ([
                    'death_star_timestamp',
                    'expected_death_star_timestamp',
                    'natural_lifespan_years',
                    'birth_star_timestamp',
                    'age_at_spawn',
                ] as $col) {
                    if (Schema::hasColumn('npcs', $col)) {
                        $cols[] = $col;
                    }
                }
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        Schema::dropIfExists('story_participants');
        Schema::dropIfExists('chapters');

        if (Schema::hasTable('chat_messages')) {
            Schema::table('chat_messages', function (Blueprint $table): void {
                $table->dropIndex('idx_chat_messages_chapter_star_id');
                $cols = [];
                if (Schema::hasColumn('chat_messages', 'entry_type')) {
                    $cols[] = 'entry_type';
                }
                if (Schema::hasColumn('chat_messages', 'chapter_id')) {
                    $cols[] = 'chapter_id';
                }
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }

    private function backfillNpcLifespans(): void
    {
        if (! Schema::hasTable('npcs')) {
            return;
        }

        $defaultStartTs = StarCalendar::toTimestamp(StarCalendar::defaultStartTime());
        $lifespanMap = [
            '人類' => 100,
            'human' => 100,
            '獸人' => 75,
            'orc' => 75,
            '龍裔' => 120,
            'dragonborn' => 120,
            '半精靈' => 180,
            'half_elf' => 180,
            '星詠混血' => 240,
            'star_cantor_kin' => 240,
            '矮人' => 350,
            'dwarf' => 350,
            '精靈' => 700,
            'elf' => 700,
        ];

        $now = now('UTC');
        $npcs = DB::table('npcs')->get();
        foreach ($npcs as $npc) {
            if ($npc->birth_star_timestamp !== null && $npc->expected_death_star_timestamp !== null) {
                continue;
            }
            $raceKey = mb_strtolower(trim((string) ($npc->race ?? '人類')));
            $baseLifespan = $lifespanMap[$raceKey] ?? $lifespanMap[trim((string) ($npc->race ?? ''))] ?? 100;

            $age = match ($npc->id) {
                'npc-innkeeper' => 34,
                'npc-knight' => 42,
                default => max(20, min((int) round($baseLifespan * 0.35), 220)),
            };
            if ($npc->age_at_spawn !== null && (int) $npc->age_at_spawn > 0) {
                $age = (int) $npc->age_at_spawn;
            }

            $lifespan = $npc->natural_lifespan_years !== null && (int) $npc->natural_lifespan_years > 0
                ? (int) $npc->natural_lifespan_years
                : $baseLifespan;

            $spawnTs = $defaultStartTs;
            $birthTs = $spawnTs - ($age * StarCalendar::MINUTES_PER_YEAR);
            $expectedDeathTs = $birthTs + ($lifespan * StarCalendar::MINUTES_PER_YEAR);

            DB::table('npcs')->where('id', $npc->id)->update([
                'age_at_spawn' => $age,
                'birth_star_timestamp' => $birthTs,
                'natural_lifespan_years' => $lifespan,
                'expected_death_star_timestamp' => $expectedDeathTs,
                'updated_at' => $now,
            ]);
        }
    }
};
