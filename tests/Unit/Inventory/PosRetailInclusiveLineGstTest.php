<?php

namespace Tests\Unit\Inventory;

use App\Support\Inventory\PosRetailInclusiveLineGst;
use Tests\TestCase;

class PosRetailInclusiveLineGstTest extends TestCase
{
    public function test_qty_one_599_inclusive_at_18_percent_splits_exactly(): void
    {
        $amounts = PosRetailInclusiveLineGst::unitPriceFromInclusiveLine(599.0, 1, 0.0, 18.0);

        $this->assertSame(507.63, $amounts['unit_price']);
        $this->assertSame(507.63, $amounts['taxable']);
        $this->assertSame(91.37, $amounts['tax']);
        $this->assertSame(599.0, $amounts['line_total']);
    }

    public function test_forward_exclusive_math_matches_sale_service(): void
    {
        $back = PosRetailInclusiveLineGst::unitPriceFromInclusiveLine(599.0, 1, 0.0, 18.0);
        $forward = PosRetailInclusiveLineGst::fromExclusive($back['unit_price'], 1, 0.0, 18.0);

        $this->assertSame(599.0, $forward['line_total']);
        $this->assertSame(91.37, $forward['tax']);
    }
}