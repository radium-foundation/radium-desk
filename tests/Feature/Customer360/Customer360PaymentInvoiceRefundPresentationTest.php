<?php

namespace Tests\Feature\Customer360;

use App\Enums\ApprovedRefundMethod;
use App\Enums\CustomerPreferredRefundMethod;
use App\Enums\IncidentSource;
use App\Enums\IncidentStatus;
use App\Enums\RefundStatus;
use App\Models\Incident;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\IncidentReferenceService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class Customer360PaymentInvoiceRefundPresentationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_payment_invoice_refunds_list_shows_method_and_execution_reference(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $order = Order::query()->create([
            'order_id' => 'RDS16580-TEST',
            'serial_number' => 'SN-C360-REF',
            'product_name' => 'Precision PB1000',
            'device_model' => 'PB 1000',
            'status' => 'active',
            'created_by' => $agent->id,
        ]);

        $incident = Incident::query()->create([
            'order_id' => $order->id,
            'reference_no' => app(IncidentReferenceService::class)->generate(),
            'category' => 'General',
            'source' => IncidentSource::Internal->value,
            'title' => 'Refund presentation',
            'description' => 'Refund presentation fixture.',
            'status' => IncidentStatus::Closed->value,
            'created_by' => $agent->id,
        ]);

        $refund = RefundRequest::query()->create([
            'order_id' => $order->id,
            'incident_id' => $incident->id,
            'reference_no' => 'REF-67597',
            'amount' => 581.00,
            'refund_amount' => 581.00,
            'reason' => 'Fixture',
            'status' => RefundStatus::Closed,
            'customer_preferred_method' => CustomerPreferredRefundMethod::Opm,
            'approved_refund_method' => ApprovedRefundMethod::Cashfree,
            'execution_transaction_id' => "Refund ID REF_87a23c02-d6c0-41de-8f69-81bfe5553088\t26/12/2026",
            'requested_by' => $agent->id,
        ]);

        $incident->setRelation('refundRequests', collect([$refund]));

        $html = Blade::render(
            view('customer-360.partials.payment-invoice-refund', [
                'incident' => $incident,
                'healthCard' => [],
            ])->render(),
        );

        $this->assertStringContainsString('REF-67597', $html);
        $this->assertStringContainsString('₹581.00', $html);
        $this->assertStringContainsString('OPM (Cashfree)', $html);
        $this->assertStringContainsString(
            'Ref: Refund ID REF_87a23c02-d6c0-41de-8f69-81bfe5553088 26/12/2026',
            $html,
        );
    }
}
