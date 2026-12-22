<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PruneLlmLogsCommand extends Command
{
    protected $signature = 'llm-logs:prune
                            {--days=7 : Retain logs newer than this many days}
                            {--chunk=1000 : Maximum rows deleted per TiDB-safe transaction batch}';

    protected $description = 'Prune llm_logs entries older than the 7-day retention window in TiDB-safe batches.';

    public function handle(): int
    {
        $days = (int) $this->option('days');
        $chunk = (int) $this->option('chunk');

        if ($days < 1) {
            $this->error('The --days option must be at least 1.');

            return self::FAILURE;
        }
        if ($chunk < 1 || $chunk > 5000) {
            $this->error('The --chunk option must be between 1 and 5000.');

            return self::FAILURE;
        }

        $cutoff = now()->subDays($days);
        $totalDeleted = 0;

        while (true) {
            $ids = DB::table('llm_logs')
                ->where('created_at', '<', $cutoff)
                ->orderBy('id')
                ->limit($chunk)
                ->pluck('id')
                ->all();

            if ($ids === []) {
                break;
            }

            $deleted = DB::table('llm_logs')
                ->whereIn('id', $ids)
                ->delete();

            $totalDeleted += $deleted;

            if ($deleted === 0) {
                break;
            }
        }

        Log::info('llm_logs.pruned', [
            'retention_days' => $days,
            'chunk_size' => $chunk,
            'deleted_count' => $totalDeleted,
            'cutoff_utc' => $cutoff->toIso8601String(),
        ]);

        $this->info(sprintf('Pruned %d llm_logs rows older than %d days.', $totalDeleted, $days));

        return self::SUCCESS;
    }
}
