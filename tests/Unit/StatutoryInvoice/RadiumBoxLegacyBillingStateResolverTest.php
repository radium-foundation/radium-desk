<?php

namespace Tests\Unit\StatutoryInvoice;

use App\Services\StatutoryInvoice\RadiumBoxLegacyBillingStateResolver;
use Tests\TestCase;

class RadiumBoxLegacyBillingStateResolverTest extends TestCase
{
    public function test_legacy_dadra_and_nagar_haveli_maps_to_merged_ut(): void
    {
        $this->assertSame(
            'Dadra and Nagar Haveli and Daman and Diu',
            RadiumBoxLegacyBillingStateResolver::resolve('Dadra and Nagar Haveli'),
        );
    }

    public function test_recognised_state_is_unchanged(): void
    {
        $this->assertSame('Karnataka', RadiumBoxLegacyBillingStateResolver::resolve('Karnataka'));
    }

    public function test_other_legacy_names_map_and_unknown_text_is_not_guessed(): void
    {
        $this->assertSame('Odisha', RadiumBoxLegacyBillingStateResolver::resolve('  Orissa  '));
        $this->assertSame('Puducherry', RadiumBoxLegacyBillingStateResolver::resolve('Pondicherry'));
        $this->assertSame('Uttarakhand', RadiumBoxLegacyBillingStateResolver::resolve('Uttaranchal'));
        $this->assertSame(
            'Dadra and Nagar Haveli and Daman and Diu',
            RadiumBoxLegacyBillingStateResolver::resolve('Daman & Diu'),
        );
        $this->assertSame('Narnia', RadiumBoxLegacyBillingStateResolver::resolve('Narnia'));
        $this->assertSame('12 Street, Orissa', RadiumBoxLegacyBillingStateResolver::resolve('12 Street, Orissa'));
        $this->assertNull(RadiumBoxLegacyBillingStateResolver::resolve('   '));
        $this->assertNull(RadiumBoxLegacyBillingStateResolver::resolve(null));
    }
}
