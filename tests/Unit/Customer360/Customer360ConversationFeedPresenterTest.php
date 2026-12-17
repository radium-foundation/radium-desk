<?php

namespace Tests\Unit\Customer360;

use App\Services\IncomingEmail\IncomingEmailConversationService;
use App\Services\WhatsAppCloud\WhatsAppCloudCustomerPhoneMatcher;
use App\Support\Customer360\Customer360ConversationFeedPresenter;
use PHPUnit\Framework\TestCase;

class Customer360ConversationFeedPresenterTest extends TestCase
{
    public function test_entries_sort_newest_first_and_keep_known_attribution(): void
    {
        $presenter = new Customer360ConversationFeedPresenter(
            $this->createMock(IncomingEmailConversationService::class),
            null,
            $this->createMock(WhatsAppCloudCustomerPhoneMatcher::class),
        );

        $feed = $presenter->present([
            [
                'channel' => 'Email',
                'occurred_at' => '2026-12-01T10:00:00+05:30',
                'timestamp_label' => '01 Dec, 10:00 AM',
                'preview' => 'Older email',
                'attribution' => 'Customer',
                'view_url' => null,
            ],
            [
                'channel' => 'Note',
                'occurred_at' => '2026-12-02T09:00:00+05:30',
                'timestamp_label' => '02 Dec, 09:00 AM',
                'preview' => 'Latest note',
                'attribution' => 'Gaurav',
                'view_url' => null,
            ],
            [
                'channel' => 'WhatsApp',
                'occurred_at' => '2026-12-01T18:00:00+05:30',
                'timestamp_label' => '01 Dec, 06:00 PM',
                'preview' => 'Outbound update',
                'attribution' => null,
                'view_url' => null,
            ],
        ]);

        $this->assertSame('Note', $feed['entries'][0]['channel']);
        $this->assertSame('Gaurav', $feed['entries'][0]['attribution']);
        $this->assertSame('WhatsApp', $feed['entries'][1]['channel']);
        $this->assertNull($feed['entries'][1]['attribution']);
        $this->assertSame('Customer', $feed['entries'][2]['attribution']);
        $this->assertSame(4, $feed['preview_limit']);
    }

    public function test_raw_template_placeholders_are_omitted_from_previews(): void
    {
        $presenter = new Customer360ConversationFeedPresenter(
            $this->createMock(IncomingEmailConversationService::class),
            null,
            $this->createMock(WhatsAppCloudCustomerPhoneMatcher::class),
        );

        $feed = $presenter->present([
            [
                'channel' => 'WhatsApp',
                'occurred_at' => '2026-12-02T09:00:00+05:30',
                'timestamp_label' => '02 Dec, 09:00 AM',
                'preview' => 'Hello {{1}}, your case {{2}} is updated',
                'attribution' => null,
                'view_url' => null,
            ],
        ]);

        $this->assertSame('Hello …, your case … is updated', $feed['entries'][0]['preview']);
        $this->assertStringNotContainsString('{{1}}', $feed['entries'][0]['preview']);
        $this->assertNull($feed['entries'][0]['attribution']);
    }

    public function test_matching_email_and_zeptomail_delivery_collapse_to_one_status_pill(): void
    {
        $presenter = new Customer360ConversationFeedPresenter(
            $this->createMock(IncomingEmailConversationService::class),
            null,
            $this->createMock(WhatsAppCloudCustomerPhoneMatcher::class),
        );

        $feed = $presenter->present([
            [
                'channel' => 'Email',
                'occurred_at' => '2026-12-16T12:00:00+05:30',
                'preview' => 'Invoice attached',
                'purpose' => 'Invoice attached',
                'attribution' => null,
                'view_url' => null,
            ],
            [
                'channel' => 'Email',
                'occurred_at' => '2026-12-16T12:00:40+05:30',
                'preview' => 'Invoice attached',
                'purpose' => 'Invoice attached',
                'status' => 'delivered',
                'delivery_record' => true,
                'attribution' => null,
                'view_url' => null,
            ],
        ]);

        $this->assertCount(1, $feed['entries']);
        $this->assertSame('Email', $feed['entries'][0]['channel']);
        $this->assertSame('Invoice attached', $feed['entries'][0]['preview']);
        $this->assertSame('delivered', $feed['entries'][0]['status']);
        $this->assertArrayNotHasKey('delivery_record', $feed['entries'][0]);
    }
}
