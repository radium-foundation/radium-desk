<?php

namespace App\Services\Operations;

use App\Enums\OutboxEventStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OperationalLogPruner
{
    /** @var list<string> */
    public const ALLOWED_TABLES = [
        'interakt_webhook_logs',
        'cashfree_webhook_logs',
        'bonvoice_webhook_logs',
        'outbox_events',
        'notifications',
        'audit_logs',
    ];

    /**
     * @return array<string, array{
     *     candidate_count: int,
     *     deleted_count: int,
     *     chunks_executed: int,
     *     elapsed_ms: int,
     *     retention_days: int,
     *     skipped_missing_table: bool,
     * }>
     */
    public function prune(
        bool $dryRun,
        int $chunkSize,
        int $maxChunks,
        int $sleepMs,
        ?string $onlyTable = null,
        ?Carbon $at = null,
    ): array {
        $at ??= now();
        $tables = $onlyTable !== null ? [$onlyTable] : self::ALLOWED_TABLES;
        $summaries = [];

        foreach ($tables as $table) {
            $summaries[$table] = $this->pruneTable(
                $table,
                $dryRun,
                $chunkSize,
                $maxChunks,
                $sleepMs,
                $at,
            );
        }

        return $summaries;
    }

    /**
     * @return array{
     *     candidate_count: int,
     *     deleted_count: int,
     *     chunks_executed: int,
     *     elapsed_ms: int,
     *     retention_days: int,
     *     skipped_missing_table: bool,
     * }
     */
    public function pruneTable(
        string $table,
        bool $dryRun,
        int $chunkSize,
        int $maxChunks,
        int $sleepMs,
        Carbon $at,
    ): array {
        $started = microtime(true);
        $retentionDays = max(1, (int) config("log_pruning.retention_days.{$table}", 30));
        $cutoff = $at->copy()->subDays($retentionDays);

        if (! Schema::hasTable($table)) {
            return [
                'candidate_count' => 0,
                'deleted_count' => 0,
                'chunks_executed' => 0,
                'elapsed_ms' => 0,
                'retention_days' => $retentionDays,
                'skipped_missing_table' => true,
            ];
        }

        $primaryKey = 'id';
        $candidateCount = $this->eligibleQuery($table, $cutoff, $at)->count();

        if ($dryRun) {
            return [
                'candidate_count' => $candidateCount,
                'deleted_count' => 0,
                'chunks_executed' => 0,
                'elapsed_ms' => (int) round((microtime(true) - $started) * 1000),
                'retention_days' => $retentionDays,
                'skipped_missing_table' => false,
            ];
        }

        $deletedCount = 0;
        $chunksExecuted = 0;
        $maxDeletes = max(0, $chunkSize * $maxChunks);

        while ($chunksExecuted < $maxChunks && $deletedCount < $maxDeletes) {
            $batchLimit = min($chunkSize, $maxDeletes - $deletedCount);

            $ids = $this->eligibleQuery($table, $cutoff, $at)
                ->orderBy($primaryKey)
                ->limit($batchLimit)
                ->pluck($primaryKey);

            if ($ids->isEmpty()) {
                break;
            }

            $batchDeleted = DB::table($table)->whereIn($primaryKey, $ids->all())->delete();
            $deletedCount += $batchDeleted;
            $chunksExecuted++;

            if ($batchDeleted < $batchLimit) {
                break;
            }

            if ($chunksExecuted < $maxChunks && $deletedCount < $maxDeletes && $sleepMs > 0) {
                usleep($sleepMs * 1000);
            }
        }

        return [
            'candidate_count' => $candidateCount,
            'deleted_count' => $deletedCount,
            'chunks_executed' => $chunksExecuted,
            'elapsed_ms' => (int) round((microtime(true) - $started) * 1000),
            'retention_days' => $retentionDays,
            'skipped_missing_table' => false,
        ];
    }

    /**
     * @return \Illuminate\Database\Query\Builder
     */
    private function eligibleQuery(string $table, Carbon $cutoff, Carbon $at)
    {
        $query = DB::table($table);

        if ($table === 'outbox_events') {
            return $query
                ->where('status', OutboxEventStatus::Completed->value)
                ->whereNotNull('processed_at')
                ->where('processed_at', '<', $cutoff);
        }

        if ($table === 'notifications') {
            $readCutoff = $at->copy()->subDays(max(1, (int) config('log_pruning.retention_days.notifications_read', 30)));
            $unreadCutoff = $at->copy()->subDays(max(1, (int) config('log_pruning.retention_days.notifications_unread', 90)));

            return $query->where(function ($builder) use ($readCutoff, $unreadCutoff) {
                $builder
                    ->where(function ($readQuery) use ($readCutoff) {
                        $readQuery
                            ->whereNotNull('read_at')
                            ->where('created_at', '<', $readCutoff);
                    })
                    ->orWhere(function ($unreadQuery) use ($unreadCutoff) {
                        $unreadQuery
                            ->whereNull('read_at')
                            ->where('created_at', '<', $unreadCutoff);
                    });
            });
        }

        return $query->where('created_at', '<', $cutoff);
    }
}