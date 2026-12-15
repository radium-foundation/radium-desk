<?php

namespace App\Console\Commands;

use App\Models\WhatsAppCloudMessage;
use App\Services\Inbox\SecondaryContactLinkService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

#[Signature('whatsapp-cloud:backfill-secondary-links {--days=7} {--dry-run}')]
#[Description('Retro-link recent unlinked WhatsApp contacts from order codes, phones, or device serials')]
class BackfillWhatsAppSecondaryLinksCommand extends Command
{
    public function handle(SecondaryContactLinkService $links): int
    {
        $days = max(1, (int) $this->option('days'));
        $dryRun = (bool) $this->option('dry-run');
        $since = Carbon::now()->subDays($days);

        $waIds = WhatsAppCloudMessage::query()
            ->where('direction', 'inbound')
            ->where('created_at', '>=', $since)
            ->distinct()
            ->orderBy('wa_id')
            ->pluck('wa_id');

        $scanned = 0;
        $linked = 0;

        foreach ($waIds as $waId) {
            $waId = trim((string) $waId);
            if ($waId === '') {
                continue;
            }

            $scanned++;
            $orderCode = $links->previewWhatsAppAutoLinkOrderCode($waId);
            if ($orderCode === null) {
                continue;
            }

            $linked++;
            $this->line($waId.' => '.$orderCode);

            if (! $dryRun) {
                $links->linkWhatsAppContact($waId, $orderCode, null);
            }
        }

        $verb = $dryRun ? 'would link' : 'Linked';
        $this->info(sprintf('%s %d of %d contact(s).', $verb, $linked, $scanned));

        return self::SUCCESS;
    }
}
