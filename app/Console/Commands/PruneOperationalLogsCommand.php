<?php

namespace App\Console\Commands;

use App\Services\Operations\OperationalLogPruner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('desk:prune-operational-logs
    {--dry-run : Count eligible rows per table without deleting}
    {--table= : Prune a single allowlisted table}
    {--chunk= : Rows per delete batch (default from config, min 100, max 10000)}
    {--max-chunks= : Maximum delete batches per table (default from config)}
    {--sleep-ms= : Milliseconds to sleep between batches (default from config)}')]
#[Description('Chunk-prune high-volume operational log tables using retention windows')]
class PruneOperationalLogsCommand extends Command
{
    public function __construct(
        private readonly OperationalLogPruner $pruner,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        if (! (bool) config('log_pruning.enabled', true)) {
            $this->warn('Operational log pruning is disabled (log_pruning.enabled=false).');

            return self::SUCCESS;
        }

        $onlyTable = $this->option('table');
        if ($onlyTable !== null && $onlyTable !== '') {
            if (! in_array($onlyTable, OperationalLogPruner::ALLOWED_TABLES, true)) {
                $this->error(sprintf(
                    'Invalid --table value. Allowed: %s',
                    implode(', ', OperationalLogPruner::ALLOWED_TABLES),
                ));

                return self::FAILURE;
            }
        } else {
            $onlyTable = null;
        }

        try {
            $chunkSize = $this->resolveChunkSize();
            $maxChunks = $this->resolveMaxChunks();
            $sleepMs = $this->resolveSleepMs();
        } catch (\InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->info('Dry run — no rows will be deleted.');
        }

        $summaries = $this->pruner->prune(
            dryRun: $dryRun,
            chunkSize: $chunkSize,
            maxChunks: $maxChunks,
            sleepMs: $sleepMs,
            onlyTable: $onlyTable,
        );

        foreach ($summaries as $table => $summary) {
            if ($summary['skipped_missing_table']) {
                $this->line(sprintf('%s: table missing, skipped.', $table));

                continue;
            }

            $this->line(sprintf(
                '%s: candidates=%d deleted=%d chunks=%d retention_days=%d elapsed_ms=%d',
                $table,
                $summary['candidate_count'],
                $summary['deleted_count'],
                $summary['chunks_executed'],
                $summary['retention_days'],
                $summary['elapsed_ms'],
            ));

            Log::info('[LogPruner] table pruned', [
                'table' => $table,
                'dry_run' => $dryRun,
                'matched' => $summary['candidate_count'],
                'deleted' => $summary['deleted_count'],
                'chunks' => $summary['chunks_executed'],
                'elapsed_ms' => $summary['elapsed_ms'],
                'retention_days' => $summary['retention_days'],
            ]);
        }

        return self::SUCCESS;
    }

    private function resolveChunkSize(): int
    {
        $value = $this->option('chunk');
        $chunkSize = $value === null || $value === ''
            ? (int) config('log_pruning.chunk_size', 2000)
            : (int) $value;

        if ($chunkSize < 100 || $chunkSize > 10000) {
            throw new \InvalidArgumentException('The --chunk option must be between 100 and 10000.');
        }

        return $chunkSize;
    }

    private function resolveMaxChunks(): int
    {
        $value = $this->option('max-chunks');
        $maxChunks = $value === null || $value === ''
            ? (int) config('log_pruning.max_chunks_per_table', 250)
            : (int) $value;

        if ($maxChunks < 1) {
            throw new \InvalidArgumentException('The --max-chunks option must be a positive integer.');
        }

        return $maxChunks;
    }

    private function resolveSleepMs(): int
    {
        $value = $this->option('sleep-ms');
        $sleepMs = $value === null || $value === ''
            ? (int) config('log_pruning.sleep_ms', 100)
            : (int) $value;

        if ($sleepMs < 0) {
            throw new \InvalidArgumentException('The --sleep-ms option must be zero or a positive integer.');
        }

        return $sleepMs;
    }
}