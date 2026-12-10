<?php

namespace App\Console\Commands;

use App\Services\WhatsAppCloud\WhatsAppCloudClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('whatsapp-cloud:test-send {phone} {message}')]
#[Description('Send a Meta WhatsApp Cloud text message smoke test')]
class WhatsAppCloudTestSendCommand extends Command
{
    public function handle(WhatsAppCloudClient $client): int
    {
        if (! config('whatsapp_cloud.enabled')) {
            $this->error('META_WHATSAPP_ENABLED is false — refusing to send.');

            return self::FAILURE;
        }

        $record = $client->sendText(
            (string) $this->argument('phone'),
            (string) $this->argument('message'),
        );

        $this->info(sprintf(
            'Sent WhatsApp Cloud message wamid=%s to customer_phone=%s',
            $record->wamid,
            $record->customer_phone,
        ));

        return self::SUCCESS;
    }
}