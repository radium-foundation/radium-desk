<?php

namespace App\Services\HardwareFulfilment\Data;

final class HardwareConsolidatedManifestOutcome
{
    /**
     * @param  list<HardwareBulkDownloadRow>  $rows
     */
    public function __construct(
        public readonly array $rows,
        public readonly ?string $pdfBytes,
        public readonly string $filename,
        public readonly int $submittedCount,
        public readonly ?string $message = null,
    ) {}

    public function selectedCount(): int
    {
        return count($this->rows);
    }

    public function includedCount(): int
    {
        return count(array_filter(
            $this->rows,
            static fn (HardwareBulkDownloadRow $row): bool => $row->result === 'included',
        ));
    }

    public function excludedCount(): int
    {
        return count(array_filter(
            $this->rows,
            static fn (HardwareBulkDownloadRow $row): bool => $row->result === 'excluded',
        ));
    }

    public function failedCount(): int
    {
        return count(array_filter(
            $this->rows,
            static fn (HardwareBulkDownloadRow $row): bool => $row->result === 'failed',
        ));
    }

    public function hasPdf(): bool
    {
        return is_string($this->pdfBytes) && str_starts_with($this->pdfBytes, '%PDF');
    }
}
