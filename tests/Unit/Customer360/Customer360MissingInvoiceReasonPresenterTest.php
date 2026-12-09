<?php

namespace Tests\Unit\Customer360;

use App\Models\CommerceOrder;
use App\Models\Incident;
use App\Models\Order;
use App\Services\Customer360\Customer360MissingInvoiceReasonPresenter;
use Tests\TestCase;

class Customer360MissingInvoiceReasonPresenterTest extends TestCase
{
    public function test_ineligible_commerce_order_uses_calm_operator_copy(): void
    {
        $incident = new Incident;
        $incident->setRelation('order', new Order(['order_id' => 'RDS8165']));

        $commerceOrder = new CommerceOrder([
            'source_id' => 'RDS8165',
            'invoice_eligible' => false,
            'payment_status' => 'paid',
        ]);

        $reason = (new Customer360MissingInvoiceReasonPresenter)->forIncident($incident, $commerceOrder, null);

        $this->assertSame('Invoice pending — waiting for admin step.', $reason);
        $this->assertStringNotContainsString('RDS8165', $reason);
        $this->assertStringNotContainsString('not invoice-eligible', $reason);
    }
}
