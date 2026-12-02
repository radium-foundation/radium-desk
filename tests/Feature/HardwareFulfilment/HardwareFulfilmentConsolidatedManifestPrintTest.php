<?php

namespace Tests\Feature\HardwareFulfilment;

use App\Enums\CommerceOrderStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\ShipmentStatus;
use App\Enums\StatutoryInvoiceChannel;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\HardwareFulfilmentEvent;
use App\Models\InventoryBranch;
use App\Models\InventoryUserBranch;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\ShipmentEvent;
use App\Models\User;
use App\Services\HardwareFulfilment\HardwareFulfilmentEligibility;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class HardwareFulfilmentConsolidatedManifestPrintTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Http::preventStrayRequests();

        config([
            'shipping.enabled' => true,
            'shipping.provider' => 'shiprocket',
            'shipping.http_enabled' => true,
            'shipping.base_url' => 'https://apiv2.shiprocket.in/v1/external',
            'shipping.api_email' => 'ship@example.test',
            'shipping.api_password' => 'secret',
            'shipping.timeout_seconds' => 2,
            'shipping.connect_timeout_seconds' => 1,
            'shipping.token_ttl_seconds' => 86400,
            'shipping.token_expiry_margin_seconds' => 120,
            'shipping.auth_connect_retries' => 0,
            'shipping.document_download_allowed_hosts' => ['sr-cdn.shiprocket.in'],
            'shipping.document_download_max_bytes' => 1024 * 1024,
            'shipping.document_download_timeout_seconds' => 5,
        ]);

        Cache::flush();
        $this->seedShiprocketToken();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_multi_order_selection_downloads_one_official_pdf_in_selection_order(): void
    {
        $admin = $this->adminUser();
        [$first, $firstShipment] = $this->fulfilmentWithShipment('RDE930001', 'AWB930001', '101', 'MAN-101');
        [$skipped] = $this->fulfilmentWithShipment('RDE930002', 'AWB930002', '202', null);
        [$third, $thirdShipment] = $this->fulfilmentWithShipment('RDE930003', 'AWB930003', '303', null, manifestPath: 'private/manifests/303.pdf');

        $before = [
            $firstShipment->only(['manifest_url', 'manifest_id', 'manifest_path', 'awb', 'status', 'external_order_id']),
            $thirdShipment->only(['manifest_url', 'manifest_id', 'manifest_path', 'awb', 'status', 'external_order_id']),
        ];
        $shipmentEvents = ShipmentEvent::query()->count();
        $fulfilmentEvents = HardwareFulfilmentEvent::query()->count();

        Http::fake([
            'https://apiv2.shiprocket.in/v1/external/manifests/print' => Http::response([
                'manifest_url' => 'https://sr-cdn.shiprocket.in/consolidated.pdf',
            ], 200),
            'https://sr-cdn.shiprocket.in/*' => Http::response('%PDF-1.4 consolidated', 200, [
                'Content-Type' => 'application/pdf',
            ]),
        ]);

        $response = $this->actingAs($admin)
            ->post(route('inventory.hardware-fulfilments.bulk.download.consolidated-manifest'), [
                'fulfilment_ids' => [$first->id, $skipped->id, $third->id, $first->id],
            ]);

        $response->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $response->headers->get('content-type'));
        $this->assertMatchesRegularExpression(
            '/filename=shiprocket-manifest-\d{8}-\d{6}\.pdf/',
            (string) $response->headers->get('content-disposition'),
        );
        $this->assertStringStartsWith('%PDF', $response->streamedContent());

        $summary = $this->summary($response);
        $this->assertSame(3, $summary['selected']);
        $this->assertSame(2, $summary['submitted']);
        $this->assertSame(2, $summary['included']);
        $this->assertSame(1, $summary['excluded']);
        $this->assertSame(0, $summary['failed']);
        $this->assertTrue($summary['pdf_ready']);
        $this->assertSame([(int) $first->id, (int) $skipped->id, (int) $third->id], array_column($summary['rows'], 'fulfilment_id'));
        $this->assertSame('Not manifested yet.', $summary['rows'][1]['exclusion_reason']);

        Http::assertSent(function ($request): bool {
            return $request->method() === 'POST'
                && str_ends_with($request->url(), '/manifests/print')
                && $request['order_ids'] === [101, 303];
        });
        $this->assertSame(1, $this->externalApiCallCount());
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/manifests/generate')
            || str_contains($request->url(), '/courier/generate/pickup')
            || str_contains($request->url(), '/orders/create')
            || str_contains($request->url(), '/auth/login'));

        $firstShipment->refresh();
        $thirdShipment->refresh();
        $this->assertSame($before[0], $firstShipment->only(['manifest_url', 'manifest_id', 'manifest_path', 'awb', 'status', 'external_order_id']));
        $this->assertSame($before[1], $thirdShipment->only(['manifest_url', 'manifest_id', 'manifest_path', 'awb', 'status', 'external_order_id']));
        $this->assertSame($shipmentEvents, ShipmentEvent::query()->count());
        $this->assertSame($fulfilmentEvents, HardwareFulfilmentEvent::query()->count());
    }

    public function test_duplicate_provider_order_ids_are_reported_and_sent_once(): void
    {
        $admin = $this->adminUser();
        [$first] = $this->fulfilmentWithShipment('RDE930011', 'AWB930011', '101', 'MAN-101');
        [$duplicate] = $this->fulfilmentWithShipment('RDE930012', 'AWB930012', '0101', 'MAN-0101');

        Http::fake([
            'https://apiv2.shiprocket.in/v1/external/manifests/print' => Http::response([
                'manifest_url' => 'https://sr-cdn.shiprocket.in/consolidated.pdf',
            ], 200),
            'https://sr-cdn.shiprocket.in/*' => Http::response('%PDF-1.4 consolidated', 200),
        ]);

        $response = $this->actingAs($admin)
            ->post(route('inventory.hardware-fulfilments.bulk.download.consolidated-manifest'), [
                'fulfilment_ids' => [$first->id, $duplicate->id],
            ]);

        $response->assertOk();
        $summary = $this->summary($response);
        $this->assertSame(1, $summary['submitted']);
        $this->assertSame(1, $summary['included']);
        $this->assertSame(1, $summary['excluded']);
        $this->assertSame('Duplicate provider order id already included.', $summary['rows'][1]['exclusion_reason']);
        Http::assertSent(function ($request): bool {
            return str_ends_with($request->url(), '/manifests/print')
                && ($request->data()['order_ids'] ?? null) === [101];
        });
    }

    public function test_missing_external_order_id_is_excluded(): void
    {
        $admin = $this->adminUser();
        [$fulfilment] = $this->fulfilmentWithShipment('RDE930021', 'AWB930021', 'ORD-21', 'MAN-21');

        $response = $this->actingAs($admin)
            ->postJson(route('inventory.hardware-fulfilments.bulk.download.consolidated-manifest'), [
                'fulfilment_ids' => [$fulfilment->id],
            ]);

        $response->assertStatus(422);
        $response->assertJsonPath('excluded', 1);
        $response->assertJsonPath('rows.0.exclusion_reason', 'Missing numeric provider order id.');
        $response->assertJsonPath('pdf_ready', false);
        Http::assertNothingSent();
    }

    public function test_zero_eligible_rows_return_422_without_provider_calls(): void
    {
        $admin = $this->adminUser();
        [$fulfilment] = $this->fulfilmentWithShipment('RDE930031', 'AWB930031', '404', null);

        $response = $this->actingAs($admin)
            ->postJson(route('inventory.hardware-fulfilments.bulk.download.consolidated-manifest'), [
                'fulfilment_ids' => [$fulfilment->id],
            ]);

        $response->assertStatus(422);
        $response->assertJsonPath('submitted', 0);
        $response->assertJsonPath('message', 'No manifested orders were eligible for consolidated print.');
        Http::assertNothingSent();
    }

    public function test_frozen_and_branch_inaccessible_rows_are_excluded_without_leaking_branch_details(): void
    {
        $mumbai = InventoryBranch::query()->firstOrCreate(
            ['code' => 'MUMBAI'],
            ['name' => 'Mumbai', 'is_active' => true],
        );
        $operator = User::factory()->create(['is_active' => true]);
        $operator->assignRole(RolePermissionSeeder::ROLE_HARDWARE_TEAM);
        InventoryUserBranch::query()->firstOrCreate([
            'user_id' => $operator->id,
            'branch_id' => $mumbai->id,
        ]);

        $delhi = InventoryBranch::query()->firstOrCreate(
            ['code' => 'DELHI-RETAIL'],
            ['name' => 'Delhi', 'is_active' => true],
        );
        [$otherBranch] = $this->fulfilmentWithShipment('RDE930041', 'AWB930041', '411', 'MAN-411');
        $otherBranch->forceFill(['fulfilment_branch_id' => $delhi->id])->save();

        [$frozen] = $this->fulfilmentWithShipment(HardwareFulfilmentEligibility::FROZEN_SOURCE_IDS[0], 'AWB930042', '412', 'MAN-412');

        $branchResponse = $this->actingAs($operator)
            ->postJson(route('inventory.hardware-fulfilments.bulk.download.consolidated-manifest'), [
                'fulfilment_ids' => [$otherBranch->id],
            ]);
        $branchResponse->assertStatus(422);
        $branchResponse->assertJsonPath('rows.0.exclusion_reason', 'Not authorized for this fulfilment branch.');
        $branchResponse->assertJsonPath('rows.0.source_id', '');
        $branchResponse->assertJsonPath('rows.0.awb', null);

        $admin = $this->adminUser();
        $frozenResponse = $this->actingAs($admin)
            ->postJson(route('inventory.hardware-fulfilments.bulk.download.consolidated-manifest'), [
                'fulfilment_ids' => [$frozen->id],
            ]);
        $frozenResponse->assertStatus(422);
        $frozenResponse->assertJsonPath('rows.0.exclusion_reason', 'Frozen pending hardware order.');
        $frozenResponse->assertJsonPath('rows.0.source_id', HardwareFulfilmentEligibility::FROZEN_SOURCE_IDS[0]);
        Http::assertNothingSent();
    }

    public function test_invalid_and_non_allowlisted_manifest_urls_are_rejected(): void
    {
        $admin = $this->adminUser();
        [$privateHost] = $this->fulfilmentWithShipment('RDE930051', 'AWB930051', '501', 'MAN-501');
        [$foreignHost] = $this->fulfilmentWithShipment('RDE930052', 'AWB930052', '502', 'MAN-502');

        Http::fake([
            'https://apiv2.shiprocket.in/v1/external/manifests/print' => Http::sequence()
                ->push(['manifest_url' => 'http://127.0.0.1/secret.pdf'], 200)
                ->push(['manifest_url' => 'https://evil.test/a.pdf'], 200),
        ]);

        $private = $this->actingAs($admin)
            ->postJson(route('inventory.hardware-fulfilments.bulk.download.consolidated-manifest'), [
                'fulfilment_ids' => [$privateHost->id],
            ]);
        $private->assertStatus(422);
        $private->assertJsonPath('failed', 1);
        $private->assertJsonPath('pdf_ready', false);
        $private->assertJsonPath('message', 'Shiprocket manifest print failed.');

        $foreign = $this->actingAs($admin)
            ->postJson(route('inventory.hardware-fulfilments.bulk.download.consolidated-manifest'), [
                'fulfilment_ids' => [$foreignHost->id],
            ]);
        $foreign->assertStatus(422);
        $foreign->assertJsonPath('failed', 1);
        $foreign->assertJsonPath('message', 'Manifest PDF could not be downloaded.');

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '127.0.0.1')
            || str_contains($request->url(), 'evil.test')
            || str_contains($request->url(), '/manifests/generate'));
    }

    public function test_non_pdf_body_is_rejected_after_allowlisted_fetch(): void
    {
        $admin = $this->adminUser();
        [$fulfilment, $shipment] = $this->fulfilmentWithShipment('RDE930061', 'AWB930061', '601', 'MAN-601');
        $events = ShipmentEvent::query()->count();

        Http::fake([
            'https://apiv2.shiprocket.in/v1/external/manifests/print' => Http::response([
                'manifest_url' => 'https://sr-cdn.shiprocket.in/not-a-pdf',
            ], 200),
            'https://sr-cdn.shiprocket.in/*' => Http::response('hello', 200, [
                'Content-Type' => 'text/plain',
            ]),
        ]);

        $this->actingAs($admin)
            ->postJson(route('inventory.hardware-fulfilments.bulk.download.consolidated-manifest'), [
                'fulfilment_ids' => [$fulfilment->id],
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Manifest PDF could not be downloaded.');

        Http::assertSent(fn ($request): bool => $request->url() === 'https://sr-cdn.shiprocket.in/not-a-pdf');
        $shipment->refresh();
        $this->assertSame('MAN-601', $shipment->manifest_id);
        $this->assertSame($events, ShipmentEvent::query()->count());
    }

    public function test_dashboard_exposes_consolidated_manifest_print_control(): void
    {
        $admin = $this->adminUser();
        $html = $this->actingAs($admin)
            ->get(route('dashboard', ['workspace' => 'hardware']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Print manifest (1-page)', $html);
        $this->assertStringContainsString('data-hardware-print-consolidated-manifest', $html);
        $this->assertStringContainsString('hardware-fulfilments/bulk/download/consolidated-manifest', $html);
        $this->assertStringContainsString('Download manifests', $html);
        $this->assertStringContainsString('data-hardware-download-manifests', $html);
    }

    public function test_unauthorized_user_cannot_print_consolidated_manifest(): void
    {
        $stranger = User::factory()->create(['is_active' => true]);
        [$fulfilment] = $this->fulfilmentWithShipment('RDE930071', 'AWB930071', '701', 'MAN-701');

        $this->actingAs($stranger)
            ->post(route('inventory.hardware-fulfilments.bulk.download.consolidated-manifest'), [
                'fulfilment_ids' => [$fulfilment->id],
            ])
            ->assertForbidden();

        Http::assertNothingSent();
    }

    private function seedShiprocketToken(): void
    {
        $key = 'shipping:shiprocket:token:'.hash('sha256', "ship@example.test\0secret");
        Cache::put($key, [
            'token' => 'tok-print',
            'ttl_seconds' => 86400,
            'cached_at' => now()->getTimestamp(),
        ], 3600);
    }

    private function externalApiCallCount(): int
    {
        $count = 0;
        foreach (Http::recorded() as [$request]) {
            if (str_contains($request->url(), '/v1/external/')) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(TestResponse $response): array
    {
        $decoded = json_decode(base64_decode((string) $response->headers->get('X-Hardware-Bulk-Download-Summary')), true);

        $this->assertIsArray($decoded);

        return $decoded;
    }

    private function adminUser(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(RolePermissionSeeder::ROLE_ADMIN);
        $branch = InventoryBranch::query()->firstOrCreate(
            ['code' => 'DELHI-RETAIL'],
            ['name' => 'Delhi', 'is_active' => true],
        );
        InventoryUserBranch::query()->firstOrCreate([
            'user_id' => $user->id,
            'branch_id' => $branch->id,
        ]);

        return $user;
    }

    /**
     * @return array{0: HardwareFulfilment, 1: Shipment}
     */
    private function fulfilmentWithShipment(
        string $orderId,
        string $awb,
        string $externalOrderId,
        ?string $manifestId,
        ?string $manifestUrl = null,
        ?string $manifestPath = null,
    ): array {
        $creator = User::factory()->create(['is_active' => true]);
        $order = Order::query()->create([
            'order_id' => $orderId,
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'status' => 'active',
            'created_by' => $creator->id,
        ]);

        $commerce = CommerceOrder::query()->create([
            'order_no' => 'CO-'.$orderId,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $orderId,
            'idempotency_key' => 'statutory:radiumbox_com:commerce_order:'.$orderId,
            'payload_hash' => hash('sha256', $orderId),
            'status' => CommerceOrderStatus::InvoicePending,
            'invoice_eligible' => true,
            'payment_status' => 'paid',
            'currency' => 'INR',
            'received_at' => now(),
            'support_order_id' => $order->id,
        ]);

        $branch = InventoryBranch::query()->firstOrCreate(
            ['code' => 'DELHI-RETAIL'],
            ['name' => 'Delhi', 'is_active' => true],
        );

        $fulfilment = HardwareFulfilment::query()->create([
            'commerce_order_id' => $commerce->id,
            'channel' => StatutoryInvoiceChannel::RadiumBoxCom,
            'source_type' => 'commerce_order',
            'source_id' => $orderId,
            'idempotency_key' => $commerce->idempotency_key,
            'state' => HardwareFulfilmentState::AwbAssigned,
            'support_order_id' => $order->id,
            'fulfilment_branch_id' => $branch->id,
            'ingested_at' => now(),
        ]);

        $shipment = Shipment::query()->create([
            'shipment_no' => 'HW-'.$orderId,
            'commerce_order_id' => $commerce->id,
            'hardware_fulfilment_id' => $fulfilment->id,
            'provider' => 'shiprocket',
            'status' => ShipmentStatus::AwbAssigned,
            'external_order_id' => $externalOrderId,
            'external_shipment_id' => 'shp-'.$orderId,
            'awb' => $awb,
            'manifest_url' => $manifestUrl,
            'manifest_id' => $manifestId,
            'manifest_path' => $manifestPath,
            'manifest_disk' => $manifestPath !== null ? 'local' : null,
            'idempotency_key' => 'ship:'.$orderId,
            'correlation_id' => (string) Str::uuid(),
        ]);

        $fulfilment->forceFill([
            'shipment_id' => $shipment->id,
            'awb' => $awb,
        ])->save();

        return [$fulfilment->fresh(['shipment', 'commerceOrder']) ?? $fulfilment, $shipment];
    }
}
