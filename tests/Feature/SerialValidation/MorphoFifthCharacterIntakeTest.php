<?php

namespace Tests\Feature\SerialValidation;

use App\Models\AuditLog;
use App\Models\Order;
use App\Services\Timeline\Customer360TimelineService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EnsuresCashfreeSystemUser;
use Tests\TestCase;

class MorphoFifthCharacterIntakeTest extends TestCase
{
    use EnsuresCashfreeSystemUser;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cashfree.verify_signature' => false,
            'automation.display_name' => 'Ira',
            'radiumbox.enabled' => false,
        ]);

        $this->seed(RolePermissionSeeder::class);
        $this->ensureCashfreeSystemUser();
        $this->seed(SettingsSeeder::class);
    }

    public function test_cashfree_morpho_fifth_character_one_is_corrected_and_recorded_for_ira(): void
    {
        $this->postJson('/api/webhooks/cashfree', $this->payload(
            cfPaymentId: '6178750001',
            orderId: 'RD3477001',
            productName: 'MSO 1300',
            serial: '24391036064',
        ))->assertOk();

        $order = Order::query()->where('cashfree_payment_id', '6178750001')->first();
        $this->assertNotNull($order);
        $this->assertSame('2439I036064', $order->serial_number);
        $this->assertSame('MSO 1300', $order->device_model);

        $audit = AuditLog::query()
            ->where('event', 'serial.corrected_by_ira')
            ->where('auditable_type', $order->getMorphClass())
            ->where('auditable_id', $order->id)
            ->first();

        $this->assertNotNull($audit);
        $this->assertSame('24391036064', $audit->old_values['serial_number'] ?? null);
        $this->assertSame('2439I036064', $audit->new_values['serial_number'] ?? null);
        $this->assertSame('24391036064', $audit->new_values['original_serial'] ?? null);
        $this->assertSame('morpho_fifth_char_1_to_i', $audit->new_values['correction'] ?? null);
        $this->assertSame(
            '24391036064 → 2439I036064 (Morpho 5th char 1 → I)',
            $audit->new_values['note'] ?? null,
        );

        $incident = $order->latestIncident();
        $this->assertNotNull($incident);

        $business = app(Customer360TimelineService::class)->businessForIncident($incident->fresh());
        $item = $business->items()->first(fn ($entry): bool => $entry->title === 'Serial auto-corrected');

        $this->assertNotNull($item);
        $this->assertStringContainsString('24391036064 → 2439I036064 (Morpho 5th char 1 → I)', $item->summary);
        $this->assertSame('IRA', $item->rawEvents[0]->actor->displayName);
        $this->assertTrue($item->rawEvents[0]->actor->isAutomation);

        $operator = app(Customer360TimelineService::class)->forIncident($incident->fresh());
        $operatorEvent = $operator->groups
            ->flatMap(fn ($group) => $group->events)
            ->first(fn ($event): bool => $event->title === 'Serial auto-corrected');

        $this->assertNotNull($operatorEvent);
        $this->assertSame('IRA', $operatorEvent->actor->displayName);
        $this->assertStringContainsString('24391036064 → 2439I036064 (Morpho 5th char 1 → I)', (string) $operatorEvent->summary);
    }

    public function test_cashfree_does_not_rewrite_non_morpho_existing_i_or_wrong_length_serials(): void
    {
        $cases = [
            ['6178750002', 'RD3477002', 'MFS 110', '24391036064'],
            ['6178750003', 'RD3477003', 'MSO E3', '2439I036064'],
            ['6178750004', 'RD3477004', 'MSO 1300', '2439103606'],
            ['6178750005', 'RD3477005', 'Access FM220 L1', '24391036065'],
        ];

        foreach ($cases as [$paymentId, $orderId, $product, $serial]) {
            $this->postJson('/api/webhooks/cashfree', $this->payload(
                cfPaymentId: $paymentId,
                orderId: $orderId,
                productName: $product,
                serial: $serial,
            ))->assertOk();

            $order = Order::query()->where('cashfree_payment_id', $paymentId)->first();
            $this->assertNotNull($order, $orderId);
            $this->assertSame(strtoupper($serial), $order->serial_number, $orderId);
            $this->assertDatabaseMissing('audit_logs', [
                'event' => 'serial.corrected_by_ira',
                'auditable_type' => $order->getMorphClass(),
                'auditable_id' => $order->id,
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $cfPaymentId, string $orderId, string $productName, string $serial): array
    {
        return [
            'type' => 'PAYMENT_SUCCESS_WEBHOOK',
            'event_time' => '2026-12-17T08:30:00+05:30',
            'data' => [
                'order' => [
                    'order_id' => $orderId,
                    'order_amount' => 499,
                    'order_currency' => 'INR',
                    'order_tags' => [
                        'product_name' => $productName,
                        'rd_service_name' => '1 Year Unlimited',
                        'serial_no' => $serial,
                    ],
                ],
                'payment' => [
                    'cf_payment_id' => $cfPaymentId,
                    'payment_status' => 'SUCCESS',
                    'payment_amount' => 499,
                    'payment_currency' => 'INR',
                    'payment_time' => '2026-12-17T08:29:00+05:30',
                    'payment_group' => 'upi',
                    'bank_reference' => '234928698581',
                ],
                'customer_details' => [
                    'customer_name' => 'Morpho Customer',
                    'customer_email' => 'morpho@example.com',
                    'customer_phone' => '9908734801',
                ],
                'payment_gateway_details' => [
                    'gateway_name' => 'CASHFREE',
                    'gateway_order_id' => '1634766330',
                    'gateway_payment_id' => '1504280029',
                ],
            ],
        ];
    }
}
