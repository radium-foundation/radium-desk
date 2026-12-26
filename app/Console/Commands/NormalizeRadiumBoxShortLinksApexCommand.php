<?php

namespace App\Console\Commands;

use App\Models\ShortLink;
use App\Services\ShortLinks\ShortLinkService;
use Illuminate\Console\Command;

class NormalizeRadiumBoxShortLinksApexCommand extends Command
{
    protected $signature = 'short-links:normalize-radiumbox-apex {--dry-run : Report rows that would be updated without writing}';

    protected $description = 'Rewrite short link targets from www.radiumbox.com to radiumbox.com and refresh target_url_hash';

    public function handle(ShortLinkService $shortLinks): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $updated = 0;
        $skipped = 0;

        ShortLink::query()
            ->orderBy('id')
            ->chunkById(200, function ($links) use ($shortLinks, $dryRun, &$updated, &$skipped): void {
                foreach ($links as $link) {
                    if (! $shortLinks->targetUrlUsesWwwRadiumBoxHost((string) $link->target_url)) {
                        continue;
                    }

                    $apexUrl = $shortLinks->normalizeRadiumBoxWwwToApex((string) $link->target_url);
                    $apexHash = $shortLinks->hashTargetUrl($apexUrl);

                    if ($apexUrl === $link->target_url && $apexHash === $link->target_url_hash) {
                        $skipped++;

                        continue;
                    }

                    $this->line(sprintf(
                        '%s #%d slug=%s: %s -> %s',
                        $dryRun ? '[dry-run]' : 'Updating',
                        $link->id,
                        $link->slug,
                        $link->target_url,
                        $apexUrl,
                    ));

                    if (! $dryRun) {
                        $link->forceFill([
                            'target_url' => $apexUrl,
                            'target_url_hash' => $apexHash,
                        ])->save();
                    }

                    $updated++;
                }
            });

        $this->info(sprintf(
            'Done. %s %d row(s); %d already normalized.',
            $dryRun ? 'Would update' : 'Updated',
            $updated,
            $skipped,
        ));

        return self::SUCCESS;
    }
}