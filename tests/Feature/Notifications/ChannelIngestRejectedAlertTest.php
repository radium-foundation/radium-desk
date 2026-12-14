<?php

namespace Tests\Feature\Notifications;

use App\Models\User;
use App\Notifications\OperationalChannelIngestRejectedNotification;
use App\Services\ChannelIngest\ChannelIngestAuthenticator;
use App\Enums\StatutoryInvoiceChannel;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ChannelIngestRejectedAlertTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-rdservice-in-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'channel_ingest.secrets.rdservice_in' => self::SECRET,
            'channel_ingest.secrets.radiumbox_com' => 'test-radiumbox-secret',
            'channel_ingest.secrets.rdservice_net' => '',
            'channel_ingest.auto_issue_invoice' => false,
            'channel_ingest.cutover_approved' => false,
            'statutory_invoices.series_code' => '',
            'statutory_invoices.number_format' => '',
            'statutory_invoices.post_finance_journals' => false,
        ]);

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_paid_commerce_422_notifies_ops_roles_not_support(): void
    {
        $agent = $this->userWithRole(RolePermissionSeeder::ROLE_AGENT);
        $support = $this->userWithRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);
        $opsAdmin = $this->userWithRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN);
        $admin = $this->userWithRole(RolePermissionSeeder::ROLE_ADMIN);
        $superAdmin = $this->userWithRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        Cache::flush();

        $payload = $this->payload('RD-ALERT-422');
        $payload['lines'] = [[
            'description' => 'RD Technical Support — included',
            'sku' => 'RD-SUPPORT',
            'qty' => 1,
            'unit_price' => 0,
            'hsn_sac' => '998313',
            'gst_percentage' => 18,
            'taxable_value' => 0,
            'tax_total' => 0,
            'line_total' => 0,
        ]];

        $this->signedPost($payload)
            ->assertStatus(422)
            ->assertJsonPath('status', 'rejected');

        $notificationClass = OperationalChannelIngestRejectedNotification::class;
        $this->assertSame(1, $admin->notifications()->where('type', $notificationClass)->count());
        $this->assertSame(1, $opsAdmin->notifications()->where('type', $notificationClass)->count());
        $this->assertSame(1, $superAdmin->notifications()->where('type', $notificationClass)->count());
        $this->assertSame(0, $agent->notifications()->where('type', $notificationClass)->count());
        $this->assertSame(0, $support->notifications()->where('type', $notificationClass)->count());

        $row = $admin->notifications()->first();
        $this->assertNotNull($row);
        $data = $row->data;
        $this->assertStringContainsString('RD-ALERT-422', (string) ($data['title'] ?? ''));
        $this->assertStringContainsString('rdservice_in', (string) ($data['message'] ?? ''));
        $this->assertStringContainsString('billable statutory invoice line', (string) ($data['message'] ?? ''));
        $this->assertSame('channel_422:rdservice_in:RD-ALERT-422', $data['dedupe_key'] ?? null);
    }

    public function test_repeat_422_for_same_source_is_deduped_within_cooldown(): void
    {
        $admin = $this->userWithRole(RolePermissionSeeder::ROLE_ADMIN);

        Cache::flush();

        $payload = $this->rejectPayload('RD-DEDUPE-422');

        $this->signedPost($payload)->assertStatus(422);
        $this->signedPost($payload)->assertStatus(422);

        $this->assertSame(
            1,
            $admin->notifications()->where('type', OperationalChannelIngestRejectedNotification::class)->count(),
        );
    }

    public function test_successful_ingest_sends_no_channel_422_alert(): void
    {
        $admin = $this->userWithRole(RolePermissionSeeder::ROLE_ADMIN);

        Cache::flush();

        $this->signedPost($this->payload('RD-ALERT-201'))->assertCreated();

        $this->assertSame(
            0,
            $admin->notifications()->where('type', OperationalChannelIngestRejectedNotification::class)->count(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function rejectPayload(string $sourceId): array
    {
        $payload = $this->payload($sourceId);
        $payload['lines'] = [];

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function signedPost(array $payload)
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $channel = (string) ($payload['channel'] ?? StatutoryInvoiceChannel::RdServiceIn->value);
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_DESK_CHANNEL' => $channel,
            'HTTP_X_DESK_TIMESTAMP' => $timestamp,
            'HTTP_X_DESK_SIGNATURE' => (new ChannelIngestAuthenticator)->signature($timestamp, $body, self::SECRET),
        ];

        return $this->call('POST', '/api/v1/channel-orders', [], [], [], $headers, $body);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $sourceId): array
    {
        return [
            'channel' => StatutoryInvoiceChannel::RdServiceIn->value,
            'source_type' => 'commerce_order',
            'source_id' => $sourceId,
            'source_order_id' => $sourceId,
            'payment_status' => 'paid',
            'payment_provider' => 'cashfree',
            'payment_reference' => 'pay_'.$sourceId,
            'payment_method' => 'UPI',
            'currency' => 'INR',
            'customer' => [
                'name' => 'Walk-in',
                'phone' => '9000000001',
                'gstin' => null,
            ],
            'seller_gstin' => '07AAICP1128M1Z9',
            'seller_name' => 'RADium Desk',
            'place_of_supply_state' => 'Delhi',
            'lines' => [
                [
                    'description' => 'RD Service',
                    'sku' => 'RD-SVC',
                    'qty' => 1,
                    'unit_price' => 100,
                    'hsn_sac' => '998313',
                    'gst_percentage' => 18,
                    'taxable_value' => 100,
                    'tax_total' => 18,
                    'line_total' => 118,
                ],
            ],
        ];
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        return $user;
    }
}