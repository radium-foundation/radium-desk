<?php

namespace Tests\Unit\WhatsAppCloud;

use App\Models\WhatsAppCloudMessage;
use App\Services\WhatsAppCloud\WhatsAppCloudCustomerPhoneMatcher;
use App\Services\WhatsAppCloud\WhatsAppCloudLinkedPhoneInboxPresenter;
use App\Services\WhatsAppCloud\WhatsAppCloudPhoneNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WhatsAppCloudLinkedPhoneInboxPresenterTest extends TestCase
{
    use RefreshDatabase;

    public function test_delivery_status_uses_bounded_recent_templates_not_full_thread_scan(): void
    {
        config(['whatsapp_cloud.phone_number_id' => '555666777']);

        $primaryWaId = '918886340672';
        $dispatchAt = Carbon::parse('2026-07-26 12:00:00');

        for ($i = 0; $i < 40; $i++) {
            WhatsAppCloudMessage::query()->create([
                'wamid' => 'wamid.NOISE-'.$i,
                'phone_number_id' => '555666777',
                'wa_id' => $primaryWaId,
                'customer_phone' => '8886340672',
                'direction' => 'outbound',
                'message_type' => 'template',
                'body' => 'order_tracking_update',
                'media_status' => 'none',
                'delivery_status' => 'sent',
                'created_at' => $dispatchAt->copy()->subDays(3),
            ]);
        }

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.TARGET-GUIDE',
            'phone_number_id' => '555666777',
            'wa_id' => $primaryWaId,
            'customer_phone' => '8886340672',
            'direction' => 'outbound',
            'message_type' => 'template',
            'body' => 'driver_installation_guide',
            'media_status' => 'none',
            'delivery_status' => 'read',
            'created_at' => $dispatchAt->copy()->subMinutes(2),
        ]);

        $presenter = new WhatsAppCloudLinkedPhoneInboxPresenter(
            app(WhatsAppCloudPhoneNormalizer::class),
            app(WhatsAppCloudCustomerPhoneMatcher::class),
        );

        $queries = 0;
        DB::listen(static function () use (&$queries): void {
            $queries++;
        });

        $method = new \ReflectionMethod($presenter, 'deliveryStatusForPrimaryTemplate');
        $method->setAccessible(true);

        $status = $method->invoke($presenter, $primaryWaId, 'driver_installation_guide', $dispatchAt);

        $this->assertSame('Read', $status);
        $this->assertLessThanOrEqual(3, $queries);
    }
}
