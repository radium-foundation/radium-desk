<?php

namespace App\Console\Commands;

use App\Models\ShortLink;
use App\Services\ShortLinks\ShortLinkService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

#[Signature('desk:import-short-io-csv {file : Path to the Short-io CSV export} {--dry-run : Preview without writing}')]
#[Description('Idempotently import Short-io links into short_links, preserving slugs and click counts.')]
class ImportShortIoCsvCommand extends Command
{
    public function handle(ShortLinkService $shortLinks): int
    {
        $path = (string) $this->argument('file');
        if (! is_readable($path)) {
            $this->error('CSV file is not readable: '.$path);

            return self::FAILURE;
        }

        $handle = fopen($path, 'r');
        if ($handle === false) {
            $this->error('Unable to open CSV file: '.$path);

            return self::FAILURE;
        }

        $header = fgetcsv($handle);
        if (! is_array($header) || $header === []) {
            fclose($handle);
            $this->error('CSV header row is missing.');

            return self::FAILURE;
        }

        $map = $this->headerMap($header);
        if ($map['slug'] === null || $map['target'] === null) {
            fclose($handle);
            $this->error('CSV must include a path/slug column and an original URL column.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $created = 0;
        $updated = 0;
        $skipped = 0;
        $errors = 0;
        $rowNumber = 1;

        while (($row = fgetcsv($handle)) !== false) {
            $rowNumber++;
            if ($this->rowIsEmpty($row)) {
                continue;
            }

            try {
                $slug = $shortLinks->normalizeSlug((string) ($row[$map['slug']] ?? ''));
                $target = trim((string) ($row[$map['target']] ?? ''));
                $title = $map['title'] !== null ? trim((string) ($row[$map['title']] ?? '')) : '';
                $clicks = $map['clicks'] !== null ? (int) ($row[$map['clicks']] ?? 0) : 0;

                if ($slug === '' || $target === '') {
                    $skipped++;

                    continue;
                }

                $shortLinks->assertValidSlug($slug);
                $shortLinks->assertSafeHttpUrl($target);

                $existing = ShortLink::query()->where('slug', $slug)->first();
                if ($dryRun) {
                    if ($existing === null) {
                        $created++;
                    } else {
                        $updated++;
                    }

                    continue;
                }

                $shortLinks->upsert([
                    'slug' => $slug,
                    'target_url' => $target,
                    'title' => $title !== '' ? $title : $existing?->title,
                    'source' => 'short_io_import',
                    'is_static' => true,
                    'is_active' => true,
                    'click_count' => max($clicks, 0),
                ]);

                if ($existing === null) {
                    $created++;
                } else {
                    $updated++;
                }
            } catch (InvalidArgumentException|ValidationException $exception) {
                $errors++;
                $this->warn('Row '.$rowNumber.': '.$exception->getMessage());
            } catch (Throwable $exception) {
                $errors++;
                $this->warn('Row '.$rowNumber.': '.$exception->getMessage());
            }
        }

        fclose($handle);

        $this->table(
            ['created', 'updated', 'skipped', 'errors', 'mode'],
            [[$created, $updated, $skipped, $errors, $dryRun ? 'dry-run' : 'apply']],
        );

        return $errors > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  list<string|null>  $header
     * @return array{slug: ?int, target: ?int, title: ?int, clicks: ?int}
     */
    private function headerMap(array $header): array
    {
        $normalized = [];
        foreach ($header as $index => $label) {
            $normalized[$index] = strtolower(trim((string) $label));
        }

        return [
            'slug' => $this->findColumn($normalized, ['path', 'slug']),
            'target' => $this->findColumn($normalized, ['originalurl', 'original url', 'original_url', 'url', 'target']),
            'title' => $this->findColumn($normalized, ['title']),
            'clicks' => $this->findColumn($normalized, ['clicks', 'click count', 'totalclicks']),
        ];
    }

    /**
     * @param  array<int, string>  $normalized
     * @param  list<string>  $candidates
     */
    private function findColumn(array $normalized, array $candidates): ?int
    {
        foreach ($normalized as $index => $label) {
            $compact = str_replace([' ', '_', '-'], '', $label);
            foreach ($candidates as $candidate) {
                $candidateCompact = str_replace([' ', '_', '-'], '', $candidate);
                if ($label === $candidate || $compact === $candidateCompact) {
                    return $index;
                }
            }
        }

        return null;
    }

    /**
     * @param  list<string|null>  $row
     */
    private function rowIsEmpty(array $row): bool
    {
        foreach ($row as $value) {
            if (trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }
}
