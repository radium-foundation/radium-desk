<?php

namespace App\Console\Commands;

use App\Services\WhatsAppCloud\WhatsAppCloudClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('whatsapp-cloud:test-template {phone} {template=hello_world} {--lang=en_US} {--var=*}')]
#[Description('Send a Meta WhatsApp Cloud template message smoke test')]
class WhatsAppCloudTestTemplateCommand extends Command
{
    public function handle(WhatsAppCloudClient $client): int
    {
        if (! config('whatsapp_cloud.enabled')) {
            $this->error('META_WHATSAPP_ENABLED is false — refusing to send.');

            return self::FAILURE;
        }

        /** @var list<string> $vars */
        $vars = $this->option('var');
        if (! is_array($vars)) {
            $vars = [];
        }

        $record = $client->sendTemplate(
            (string) $this->argument('phone'),
            (string) $this->argument('template'),
            (string) $this->option('lang'),
            $vars,
        );

        $this->info(sprintf(
            'Sent WhatsApp Cloud template message wamid=%s to customer_phone=%s body=%s',
            $record->wamid,
            $record->customer_phone,
            $record->body,
        ));

        return self::SUCCESS;
    }
}