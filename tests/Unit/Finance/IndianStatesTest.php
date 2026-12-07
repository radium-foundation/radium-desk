<?php

namespace Tests\Unit\Finance;

use App\Support\Finance\GstStateCodes;
use App\Support\Finance\IndianStates;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IndianStatesTest extends TestCase
{
    #[DataProvider('legacyAliases')]
    public function test_legacy_alias_maps_to_the_official_registry_name(string $supplied, string $canonical): void
    {
        $this->assertSame($canonical, IndianStates::canonical($supplied));
        $this->assertTrue(IndianStates::contains($canonical));
        $this->assertNotNull(GstStateCodes::codeForName($supplied));
        $this->assertSame(GstStateCodes::codeForName($canonical), GstStateCodes::codeForName($supplied));
    }

    public function test_official_names_match_case_and_separator_variants_without_changing_the_canonical_string(): void
    {
        $this->assertSame('Jammu and Kashmir', IndianStates::canonical('Jammu & Kashmir'));
        $this->assertSame('Jammu and Kashmir', IndianStates::canonical('  jammu   and   kashmir  '));
        $this->assertSame('Andaman and Nicobar Islands', IndianStates::canonical('Andaman & Nicobar Islands'));
        $this->assertSame('Maharashtra', IndianStates::canonical('maharashtra'));
        $this->assertSame('Delhi', IndianStates::canonical('DELHI'));
    }

    public function test_blank_junk_and_address_text_do_not_resolve_to_a_state(): void
    {
        foreach ([
            null,
            '',
            '   ',
            '27',
            'MH',
            'Narnia',
            'Somewhere in Orissa',
            '12 Harbour Road, Pondicherry 605001',
            'Delhi NCR Region',
            'New Delhi City',
            'maharastra',
        ] as $supplied) {
            $this->assertNull(IndianStates::canonical($supplied), (string) $supplied);
        }
    }

    public function test_structured_state_is_rewritten_only_when_it_is_an_exact_known_name(): void
    {
        $this->assertSame(
            [
                'line1' => '12 Harbour Road, Orissa',
                'city' => 'Cuttack',
                'state' => 'Odisha',
            ],
            IndianStates::withCanonicalState([
                'line1' => '12 Harbour Road, Orissa',
                'city' => 'Cuttack',
                'state' => 'Orissa',
            ]),
        );

        $unknown = [
            'line1' => '12 Harbour Road, Orissa',
            'state' => 'Somewhere in Orissa',
        ];
        $this->assertSame($unknown, IndianStates::withCanonicalState($unknown));
        $this->assertNull(IndianStates::withCanonicalState(null));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function legacyAliases(): array
    {
        $merged = 'Dadra and Nagar Haveli and Daman and Diu';

        return [
            'daman and diu' => ['Daman and Diu', $merged],
            'daman ampersand' => ['Daman & Diu', $merged],
            'daman spaced' => ['  daman   &   diu  ', $merged],
            'dadra' => ['Dadra and Nagar Haveli', $merged],
            'dadra ampersand' => ['Dadra & Nagar Haveli', $merged],
            'merged ampersand' => ['Dadra and Nagar Haveli & Daman and Diu', $merged],
            'merged mixed' => ['Dadra & Nagar Haveli and Daman & Diu', $merged],
            'orissa' => ['Orissa', 'Odisha'],
            'orissa case' => ['ORISSA', 'Odisha'],
            'pondicherry' => ['Pondicherry', 'Puducherry'],
            'uttaranchal' => ['Uttaranchal', 'Uttarakhand'],
            'nct of delhi' => ['NCT of Delhi', 'Delhi'],
            'delhi ncr' => ['Delhi NCR', 'Delhi'],
            'new delhi' => ['New Delhi', 'Delhi'],
            'andaman short' => ['Andaman & Nicobar', 'Andaman and Nicobar Islands'],
            'andaman and' => ['Andaman and Nicobar', 'Andaman and Nicobar Islands'],
        ];
    }
}
