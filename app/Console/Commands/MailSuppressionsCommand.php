<?php

namespace App\Console\Commands;

use App\Models\ZeptomailOutboundEmail;
use App\Services\Mail\EmailSuppressionService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;

#[Signature('mail:suppressions
    {--import-zoho-csv= : Path to Zoho SuppressionList.csv}
    {--release= : Release (re-enable) a suppressed email address}
    {--backfill-from-zeptomail : Seed suppressions from zeptomail_outbound_emails hard_bounce rows}
    {--dry-run : Preview changes without writing (default)}
    {--apply : Persist changes}')]
#[Description('Manage outbound email suppressions (Zoho CSV import, ZeptoMail backfill, release)')]
class MailSuppressionsCommand extends Command
{
    public function __construct(
        private readonly EmailSuppressionService $emailSuppressionService,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $release = $this->option('release');
        if (is_string($release) && $release !== '') {
            return $this->handleRelease($release);
        }

        $csvPath = $this->option('import-zoho-csv');
        if (is_string($csvPath) && $csvPath !== '') {
            return $this->handleZohoCsvImport($csvPath);
        }

        if ((bool) $this->option('backfill-from-zeptomail')) {
            return $this->handleZeptomailBackfill();
        }

        $this->error('Provide --import-zoho-csv, --release, or --backfill-from-zeptomail.');

        return self::FAILURE;
    }

    private function handleRelease(string $email): int
    {
        if ($this->emailSuppressionService->release($email)) {
            $this->info('Released suppression for '.$this->emailSuppressionService->normalizeEmail($email).'.');

            return self::SUCCESS;
        }

        $this->warn('No active suppression found for '.$email.'.');

        return self::FAILURE;
    }

    private function handleZohoCsvImport(string $path): int
    {
        if (! File::isFile($path)) {
            $this->error('CSV file not found: '.$path);

            return self::FAILURE;
        }

        $apply = $this->shouldApply();
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            $this->error('Unable to open CSV: '.$path);

            return self::FAILURE;
        }

        $header = fgetcsv($handle);
        if (! is_array($header)) {
            fclose($handle);
            $this->error('CSV header missing.');

            return self::FAILURE;
        }

        $columns = $this->mapHeaderColumns($header);
        if ($columns['email'] === null) {
            fclose($handle);
            $this->error('CSV must include an EMAIL column.');

            return self::FAILURE;
        }

        $processed = 0;
        $written = 0;

        while (($row = fgetcsv($handle)) !== false) {
            if (! is_array($row)) {
                continue;
            }
            $email = trim((string) ($row[$columns['email']] ?? ''));
            if ($email === '') {
                continue;
            }
            if ($this->emailSuppressionService->isInternalEmail($email)) {
                continue;
            }

            ++$processed;
            $category = $columns['category'] !== null ? trim((string) ($row[$columns['category']] ?? '')) : null;
            $description = $columns['description'] !== null ? trim((string) ($row[$columns['description']] ?? '')) : null;
            $modifiedRaw = $columns['modified'] !== null ? trim((string) ($row[$columns['modified']] ?? '')) : null;
            $modifiedAt = $this->parseCsvTime($modifiedRaw);

            if ($apply) {
                $this->emailSuppressionService->upsertFromZohoCsvRow($email, $category, $description, $modifiedAt);
                ++$written;
            }
        }

        fclose($handle);

        $mode = $apply ? 'apply' : 'dry-run';
        $this->info(sprintf('Zoho CSV %s: %d row(s) eligible, %d written.', $mode, $processed, $written));

        return self::SUCCESS;
    }

    private function handleZeptomailBackfill(): int
    {
        $apply = $this->shouldApply();
        $processed = 0;
        $written = 0;

        ZeptomailOutboundEmail::query()
            ->where('event_status', ZeptomailOutboundEmail::STATUS_HARD_BOUNCE)
            ->orderBy('id')
            ->chunkById(500, function ($rows) use ($apply, &$processed, &$written): void {
                foreach ($rows as $row) {
                    if ($this->emailSuppressionService->isInternalEmail((string) $row->to_email)) {
                        continue;
                    }
                    ++$processed;
                    if ($apply) {
                        $this->emailSuppressionService->upsertFromZeptomailBackfill(
                            (string) $row->to_email,
                            $row->bounce_reason,
                            $row->bounced_at,
                        );
                        ++$written;
                    }
                }
            });

        $mode = $apply ? 'apply' : 'dry-run';
        $this->info(sprintf('ZeptoMail backfill %s: %d row(s) eligible, %d written.', $mode, $processed, $written));

        return self::SUCCESS;
    }

    private function shouldApply(): bool
    {
        return (bool) $this->option('apply');
    }

    /**
     * @param  list<string|null>  $header
     * @return array{email: ?int, category: ?int, modified: ?int, description: ?int}
     */
    private function mapHeaderColumns(array $header): array
    {
        $normalized = [];
        foreach ($header as $index => $name) {
            $normalized[strtoupper(trim((string) $name))] = $index;
        }

        return [
            'email' => $normalized['EMAIL'] ?? null,
            'category' => $normalized['CATEGORY'] ?? null,
            'modified' => $normalized['MODIFIED TIME'] ?? ($normalized['MODIFIED_TIME'] ?? null),
            'description' => $normalized['DESCRIPTION'] ?? null,
        ];
    }

    private function parseCsvTime(?string $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}