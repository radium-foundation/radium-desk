<?php

namespace Tests\Unit\HardwareFulfilment;

use App\Support\HardwareFulfilment\HardwareWorkspaceCustomerDisplay;
use PHPUnit\Framework\TestCase;

class HardwareWorkspaceCustomerDisplayTest extends TestCase
{
    public function test_first_name_title_case_from_multi_word_name(): void
    {
        $this->assertSame('Gurmail', HardwareWorkspaceCustomerDisplay::firstNameTitleCase('GURMAIL SINGH MASTER'));
        $this->assertSame('Sapam', HardwareWorkspaceCustomerDisplay::firstNameTitleCase('SAPAM DEBORAH'));
        $this->assertSame('Sumit', HardwareWorkspaceCustomerDisplay::firstNameTitleCase('SUMIT SHARMA'));
    }

    public function test_first_name_handles_null_empty_and_single_word(): void
    {
        $this->assertSame('—', HardwareWorkspaceCustomerDisplay::firstNameTitleCase(null));
        $this->assertSame('—', HardwareWorkspaceCustomerDisplay::firstNameTitleCase('   '));
        $this->assertSame('Asha', HardwareWorkspaceCustomerDisplay::firstNameTitleCase('asha'));
    }

    public function test_normalize_full_name_collapses_whitespace(): void
    {
        $this->assertSame(
            'GURMAIL SINGH MASTER',
            HardwareWorkspaceCustomerDisplay::normalizeFullName("GURMAIL   SINGH\nMASTER"),
        );
    }
}
