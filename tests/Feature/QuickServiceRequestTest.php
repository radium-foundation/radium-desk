<?php

namespace Tests\Feature;

use App\Enums\IncidentSource;
use App\Enums\NewContactIntent;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\DashboardService;
use App\Services\SettingService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class QuickServiceRequestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);

        $dayAdmin = User::factory()->create(['email' => 'day-admin@test.com']);
        $dayAdmin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $nightAdmin = User::factory()->create(['email' => 'night-admin@test.com']);
        $nightAdmin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        app(SettingService::class)->setMany([
            'assignment.timezone' => config('app.timezone'),
            'assignment.day_shift_start' => '09:00',
            'assignment.day_shift_end' => '18:30',
            'assignment.day_shift_admin_user_id' => (string) $dayAdmin->id,
            'assignment.night_shift_admin_user_id' => (string) $nightAdmin->id,
            'assignment.fallback_admin_1_user_id' => '',
            'assignment.fallback_admin_2_user_id' => '',
        ]);
    }

    public function test_existing_device_service_intake_creates_verification_needed_case(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $response = $this->actingAs($agent)->post(route('service-requests.quick.store'), [
            'action' => 'new_contact',
            'intent' => NewContactIntent::ExistingDeviceService->value,
            'customer_name' => 'Device Service Customer',
            'phone' => '9876543210',
            'serial_number' => '7881953',
            'product' => 'MFS 110',
            'source' => IncidentSource::Call->value,
            'notes' => 'Customer reported device not powering on.',
        ]);

        $incident = Incident::query()->first();
        $this->assertNotNull($incident);

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('status', 'service-case-created');
        $response->assertSessionHas('service_case_reference', 'SC00001');
        $response->assertSessionHas('open_customer_360_incident_id', $incident->id);
        $response->assertSessionMissing('reopen_quick_create');

        $this->assertTrue(Order::isInquiryOrderId($incident->order->order_id));
        $this->assertSame('7881953', $incident->order->serial_number);
        $this->assertSame('Service', $incident->category);
        $this->assertSame(IncidentSource::Call, $incident->source);
    }

    public function test_quick_create_requires_comment_and_allows_high_priority(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent)->post(route('service-requests.quick.store'), [
            'action' => 'new_contact',
            'intent' => NewContactIntent::GeneralSupport->value,
            'customer_name' => 'General Support Customer',
            'phone' => '9876543211',
            'source' => IncidentSource::Call->value,
            'notes' => 'Customer reported intermittent connectivity.',
            'high_priority' => '1',
        ])->assertRedirect();

        $incident = Incident::query()->first();
        $this->assertNotNull($incident);
        $this->assertTrue($incident->high_priority);
        $this->assertSame('Customer reported intermittent connectivity.', $incident->description);
    }

    public function test_quick_create_rejects_missing_comment(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent)
            ->from(route('dashboard'))
            ->post(route('service-requests.quick.store'), [
                'action' => 'new_contact',
                'intent' => NewContactIntent::GeneralSupport->value,
                'customer_name' => 'Missing Comment Customer',
                'phone' => '9876543212',
                'source' => IncidentSource::Call->value,
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('notes');
    }

    public function test_quick_create_rejects_missing_customer_name_for_new_contact(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent)
            ->from(route('dashboard'))
            ->post(route('service-requests.quick.store'), [
                'action' => 'new_contact',
                'intent' => NewContactIntent::GeneralSupport->value,
                'phone' => '9876543213',
                'source' => IncidentSource::Call->value,
                'notes' => 'Caller asked about office hours.',
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('customer_name');

        $this->assertSame(0, Incident::query()->count());
    }

    public function test_quick_create_rejects_missing_intent_for_new_contact(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent)
            ->from(route('dashboard'))
            ->post(route('service-requests.quick.store'), [
                'action' => 'new_contact',
                'customer_name' => 'Missing Intent Customer',
                'phone' => '9876543215',
                'source' => IncidentSource::Call->value,
                'notes' => 'Caller asked about office hours.',
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('intent');

        $this->assertSame(0, Incident::query()->count());
    }

    public function test_quick_create_allows_new_contact_with_selected_intent(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent)->post(route('service-requests.quick.store'), [
            'action' => 'new_contact',
            'intent' => NewContactIntent::GeneralSupport->value,
            'customer_name' => 'Intent Selected Customer',
            'phone' => '9876543216',
            'source' => IncidentSource::Call->value,
            'notes' => 'Caller asked about office hours.',
        ])->assertRedirect();

        $incident = Incident::query()->first();
        $this->assertNotNull($incident);
        $this->assertSame('Intent Selected Customer', $incident->order->customer_name);
    }

    public function test_quick_create_stores_customer_name_for_new_contact(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent)->post(route('service-requests.quick.store'), [
            'action' => 'new_contact',
            'intent' => NewContactIntent::GeneralSupport->value,
            'customer_name' => 'Jane Doe',
            'phone' => '9876543214',
            'source' => IncidentSource::Call->value,
            'notes' => 'Caller asked about office hours.',
        ])->assertRedirect();

        $incident = Incident::query()->first();
        $this->assertNotNull($incident);
        $this->assertSame('Jane Doe', $incident->order->customer_name);
    }

    public function test_dashboard_opens_customer_360_after_successful_quick_create(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->withSession([
            'status' => 'service-case-created',
            'service_case_reference' => 'SC00001',
            'open_customer_360_incident_id' => 42,
        ])
            ->actingAs($agent)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-show-on-load="false"', false)
            ->assertSee('data-open-customer-360-incident-id="42"', false)
            ->assertSee('data-open-customer-360-reference="SC00001"', false)
            ->assertSee('Service Case SC00001 created successfully.');
    }

    public function test_buy_device_inquiry_case_is_excluded_from_assign_ref_no_selection(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(RolePermissionSeeder::ROLE_ADMIN);

        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent)->post(route('service-requests.quick.store'), [
            'action' => 'new_contact',
            'intent' => NewContactIntent::BuyDevice->value,
            'customer_name' => 'Buy Device Customer',
            'phone' => '9876543217',
            'source' => IncidentSource::Call->value,
            'notes' => 'Interested in purchasing a device.',
        ])->assertRedirect();

        $incident = Incident::query()->with('order')->first();
        $this->assertNotNull($incident);
        $this->assertTrue(Order::isInquiryOrderId($incident->order->order_id));

        $rowHtml = view(
            'dashboard.partials.service-case-row',
            app(DashboardService::class)->serviceCaseRowViewData($incident->fresh(['order', 'creator', 'assignee']), $admin),
        )->render();

        $this->assertStringNotContainsString('service-case-select', $rowHtml);
        $this->assertStringNotContainsString('data-inline-transaction="true"', $rowHtml);
    }

    public function test_existing_order_intake_rejects_serial_mismatch(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'RD3421021',
            'serial_number' => '7881953',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $this->actingAs($agent)
            ->from(route('dashboard'))
            ->post(route('service-requests.quick.store'), [
                'action' => 'existing_order',
                'matched_order_id' => $order->id,
                'serial_number' => '9999999',
                'source' => IncidentSource::Email->value,
                'notes' => 'Customer reported a different serial number.',
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('serial_number');

        $this->assertSame(0, Incident::query()->where('order_id', $order->id)->count());
    }

    public function test_existing_order_open_only_redirects_without_creating_service_case(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'RD3421021',
            'serial_number' => '7881953',
            'product_name' => 'MFS 110',
            'device_model' => 'MFS 110',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $this->actingAs($agent)->post(route('service-requests.quick.store'), [
            'action' => 'existing_order',
            'matched_order_id' => $order->id,
            'open_only' => '1',
            'serial_number' => '7881953',
            'source' => IncidentSource::WhatsApp->value,
            'notes' => 'Open existing order without creating a case.',
        ])
            ->assertRedirect(route('orders.show', $order))
            ->assertSessionHas('status', 'order-found');

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(0, Incident::query()->where('order_id', $order->id)->count());
    }

    public function test_legacy_import_with_blank_product_model_creates_service_case_for_rd153045(): void
    {
        config([
            'radiumbox.enabled' => true,
            'radiumbox.base_url' => 'https://admin.radiumbox.com',
            'radiumbox.admin_fallback_enabled' => true,
            'radiumbox.timeout_seconds' => 5,
            'radiumbox.connect_timeout_seconds' => 3,
        ]);

        Http::fake([
            'admin.radiumbox.com/api/search/order*' => Http::response([
                'status' => 200,
                'data' => [
                    'order' => [
                        'invoicecode' => 'INS0139815',
                        'orderdate' => '2025-12-01 00:00:00',
                        'status' => 'Completed',
                        'payment_status' => 'Paid',
                        'payment_method' => 'Cashfree',
                        'userdetails' => json_encode([
                            'name' => 'RD153045 Customer',
                            'phone' => '9876543210',
                        ]),
                    ],
                    'rd_order' => [
                        'rdorderid' => 'RD153045',
                        'product_name' => '',
                        'serial_no' => '',
                        'status' => 'Completed',
                        'created_at' => '2025-12-01 00:00:00',
                        'userdetails' => json_encode([
                            'name' => 'RD153045 Customer',
                            'phone' => '9876543210',
                        ]),
                    ],
                ],
            ]),
        ]);

        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent)
            ->postJson(route('service-requests.quick.store'), [
                'action' => 'legacy_import',
                'legacy_order_id' => 'RD153045',
                'source' => IncidentSource::Call->value,
                'notes' => 'Import legacy order RD153045 with no product model.',
            ])
            ->assertOk()
            ->assertJsonPath('display_reference', 'SC00001');

        $order = Order::query()->where('order_id', 'RD153045')->first();
        $this->assertNotNull($order);
        $this->assertNull($order->product_name);
        $this->assertNull($order->device_model);
        $this->assertSame('INS0139815', $order->invoice_number);
        $this->assertSame('Completed', $order->legacy_order_status);

        $incident = Incident::query()->where('order_id', $order->id)->first();
        $this->assertNotNull($incident);
        $this->assertSame('Legacy service request — General', $incident->title);
        $this->assertSame('Import legacy order RD153045 with no product model.', $incident->description);
    }

    public function test_unpaid_legacy_import_is_rejected_and_does_not_create_a_service_case(): void
    {
        $this->fakeLegacySpokeOrder('RD153099', 'unpaid');

        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent)
            ->postJson(route('service-requests.quick.store'), [
                'action' => 'legacy_import',
                'legacy_order_id' => 'RD153099',
                'source' => IncidentSource::Call->value,
                'notes' => 'Do not assign a reference for this unpaid order.',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('legacy_order_id');

        $this->assertNull(Order::query()->where('order_id', 'RD153099')->first());
        $this->assertSame(0, Incident::query()->count());
    }

    public function test_failed_legacy_radiumbox_import_is_rejected(): void
    {
        $this->fakeLegacySpokeOrder('RD153100', 'Failed');

        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent)
            ->postJson(route('service-requests.quick.store'), [
                'action' => 'legacy_radiumbox',
                'legacy_order_id' => 'RD153100',
                'source' => IncidentSource::Call->value,
                'notes' => 'Payment failed, so this must stay out of Assign Ref. No.',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('legacy_order_id');

        $this->assertNull(Order::query()->where('order_id', 'RD153100')->first());
        $this->assertSame(0, Incident::query()->count());
    }

    public function test_unpaid_order_can_be_saved_as_an_inquiry_without_importing_it(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $this->actingAs($agent)
            ->postJson(route('service-requests.quick.store'), [
                'action' => 'new_contact',
                'intent' => NewContactIntent::GeneralSupport->value,
                'customer_name' => 'Unpaid Customer',
                'phone' => '9876543210',
                'email' => 'unpaid@example.com',
                'source' => IncidentSource::Call->value,
                'notes' => 'Failed/unpaid order RD153099',
            ])
            ->assertOk();

        $this->assertNull(Order::query()->where('order_id', 'RD153099')->first());

        $order = Order::query()->first();
        $this->assertNotNull($order);
        $this->assertTrue(Order::isInquiryOrderId((string) $order->order_id));
        $this->assertSame('Unpaid Customer', $order->customer_name);
        $this->assertSame('9876543210', $order->customer_phone);
        $this->assertSame('unpaid@example.com', $order->customer_email);

        $incident = Incident::query()->where('order_id', $order->id)->first();
        $this->assertNotNull($incident);
        $this->assertSame('Failed/unpaid order RD153099', $incident->description);
        $this->assertSame('General support inquiry', $incident->title);
    }

    private function fakeLegacySpokeOrder(string $orderId, string $paymentStatus): void
    {
        config([
            'radiumbox.enabled' => true,
            'radiumbox.base_url' => 'https://admin.radiumbox.com',
            'radiumbox.admin_fallback_enabled' => true,
            'radiumbox.timeout_seconds' => 5,
            'radiumbox.connect_timeout_seconds' => 3,
        ]);

        Http::fake([
            'admin.radiumbox.com/api/search/order*' => Http::response([
                'status' => 200,
                'data' => [
                    'order' => [
                        'invoicecode' => 'INS0139815',
                        'orderdate' => '2025-12-01 00:00:00',
                        'status' => 'Completed',
                        'payment_status' => $paymentStatus,
                        'payment_method' => 'Cashfree',
                        'userdetails' => json_encode([
                            'name' => 'Unpaid Customer',
                            'phone' => '9876543210',
                            'email' => 'unpaid@example.com',
                        ]),
                    ],
                    'rd_order' => [
                        'rdorderid' => $orderId,
                        'product_name' => 'MFS 110',
                        'serial_no' => '',
                        'status' => 'Completed',
                        'payment_status' => $paymentStatus,
                        'created_at' => '2025-12-01 00:00:00',
                        'userdetails' => json_encode([
                            'name' => 'Unpaid Customer',
                            'phone' => '9876543210',
                            'email' => 'unpaid@example.com',
                        ]),
                    ],
                ],
            ]),
        ]);
    }
}
