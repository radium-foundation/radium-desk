<?php

namespace Tests\Unit\Customer360;

use App\Support\Customer360\Customer360ServicePlanLabelPresenter;
use PHPUnit\Framework\TestCase;

class Customer360ServicePlanLabelPresenterTest extends TestCase
{
    public function test_compact_four_unlimited_plan_variants(): void
    {
        $this->assertSame('1Y U', Customer360ServicePlanLabelPresenter::compactForAgent('1-Year Unlimited'));
        $this->assertSame('1Y U', Customer360ServicePlanLabelPresenter::compactForAgent('1 Year Unlimited'));
        $this->assertSame('3Y U', Customer360ServicePlanLabelPresenter::compactForAgent('3-Year Unlimited'));
        $this->assertSame('3Y U', Customer360ServicePlanLabelPresenter::compactForAgent('3 Year Unlimited'));
    }

    public function test_unknown_plan_labels_remain_unchanged(): void
    {
        $this->assertSame('AMC : 2 Year', Customer360ServicePlanLabelPresenter::compactForAgent('AMC : 2 Year'));
        $this->assertSame('Trial Plan', Customer360ServicePlanLabelPresenter::compactForAgent('Trial Plan'));
        $this->assertNull(Customer360ServicePlanLabelPresenter::compactForAgent(null));
    }
}
