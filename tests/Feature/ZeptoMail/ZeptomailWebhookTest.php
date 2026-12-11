<?php

namespace Tests\Feature\ZeptoMail;

use App\Models\Order;
use App\Models\User;
use App\Models\ZeptomailOutboundEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ZeptomailWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const REQUEST_ID = 'req-zeptomail-test-001';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'inbound_email.zeptomail.webhook_secret' => 'test-webhook-secret',
        ]);
    }

    public function test_webhook_returns_503_when_secret_not_configured(): void
    {
        config(['inbound_email.zeptomail.webhook_secret' => null]);

        $this->postJson(route('webhooks.zeptomail'), $this->deliveredPayload())
            ->assertStatus(503);
    }

    public function test_webhook_returns_401_when_token_invalid(): void
    {
        $this->postJson(route('webhooks.zeptomail'), $this->deliveredPayload(), [
            'X-ZeptoMail-Webhook-Secret' => 'wrong-secret',
        ])->assertStatus(401);
    }

    public function test_webhook_accepts_query_token_and_processes_delivered(): void
    {
        $this->seedOrder('buyer@example.com', '2026-12-09 08:00:00');
        $order = $this->seedOrder('buyer@example.com', '2026-12-11 10:00:00');

        $url = route('webhooks.zeptomail').'?token='.urlencode('test-webhook-secret');

        $this->postJson($url, $this->deliveredPayload())
            ->assertOk()
            ->assertJson(['status' => 'ok']);

        $row = ZeptomailOutboundEmail::query()->where('request_id', self::REQUEST_ID)->first();
        $this->assertNotNull($row);
        $this->assertSame(ZeptomailOutboundEmail::STATUS_DELIVERED, $row->event_status);
        $this->assertSame($order->id, $row->order_id);
        $this->assertNotNull($row->delivered_at);
    }

    public function test_webhook_upsert_is_idempotent_and_tracks_open_and_bounces(): void
    {
        $this->postJson(route('webhooks.zeptomail'), $this->deliveredPayload(), $this->authHeaders())
            ->assertOk();

        $this->postJson(route('webhooks.zeptomail'), $this->openedPayload(), $this->authHeaders())
            ->assertOk();

        $this->assertSame(1, ZeptomailOutboundEmail::query()->where('request_id', self::REQUEST_ID)->count());
        $opened = ZeptomailOutboundEmail::query()->where('request_id', self::REQUEST_ID)->first();
        $this->assertSame(ZeptomailOutboundEmail::STATUS_OPENED, $opened?->event_status);
        $this->assertNotNull($opened?->opened_at);

        $this->postJson(route('webhooks.zeptomail'), $this->softBouncePayload(), $this->authHeaders())
            ->assertOk();

        $bounced = ZeptomailOutboundEmail::query()->where('request_id', self::REQUEST_ID)->first();
        $this->assertSame(ZeptomailOutboundEmail::STATUS_SOFT_BOUNCE, $bounced?->event_status);
        $this->assertNotNull($bounced?->bounced_at);
        $this->assertStringContainsString('relaying-issues', (string) $bounced?->bounce_reason);
    }

    /**
     * @return array<string, mixed>
     */
    private function deliveredPayload(): array
    {
        return [
            'event_name' => ['delivered'],
            'event_message' => [
                [
                    'request_id' => self::REQUEST_ID,
                    'email_info' => [
                        'subject' => 'Order update',
                        'processed_time' => '2026-12-11T10:00:00Z',
                        'from' => ['address' => 'notify@radiumbox.com', 'name' => 'Radium'],
                        'to' => [
                            ['email_address' => ['address' => 'buyer@example.com', 'name' => 'Buyer']],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function openedPayload(): array
    {
        return [
            'event_name' => ['email_open'],
            'event_message' => [
                [
                    'request_id' => self::REQUEST_ID,
                    'email_info' => [
                        'subject' => 'Order update',
                        'processed_time' => '2026-12-11T10:05:00Z',
                        'from' => ['address' => 'notify@radiumbox.com', 'name' => 'Radium'],
                        'to' => [
                            ['email_address' => ['address' => 'buyer@example.com', 'name' => 'Buyer']],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function softBouncePayload(): array
    {
        return [
            'event_name' => ['softbounce'],
            'event_message' => [
                [
                    'request_id' => self::REQUEST_ID,
                    'email_info' => [
                        'subject' => 'Order update',
                        'processed_time' => '2026-12-11T10:10:00Z',
                        'from' => ['address' => 'notify@radiumbox.com', 'name' => 'Radium'],
                        'to' => [
                            ['email_address' => ['address' => 'buyer@example.com', 'name' => 'Buyer']],
                        ],
                    ],
                    'event_data' => [
                        [
                            'object' => 'softbounce',
                            'details' => [
                                [
                                    'reason' => 'relaying-issues',
                                    'bounced_recipient' => 'buyer@example.com',
                                    'time' => '2026-12-11T10:10:00Z',
                                    'diagnostic_message' => 'policy-related',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(): array
    {
        return ['X-ZeptoMail-Webhook-Secret' => 'test-webhook-secret'];
    }

    private function seedOrder(string $email, string $createdAt): Order
    {
        Carbon::setTestNow(Carbon::parse($createdAt, config('app.timezone')));
        $creator = User::factory()->create();

        return Order::query()->create([
            'order_id' => 'RD-'.uniqid(),
            'serial_number' => 'SN-'.uniqid(),
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'customer_name' => 'Buyer',
            'customer_email' => $email,
            'customer_phone' => '9876512345',
            'status' => 'active',
            'created_by' => $creator->id,
        ]);
    }
}