<?php

namespace Tests\Unit\SerialValidation;

use App\Services\SerialValidation\MorphoFifthCharacterSerialCorrector;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MorphoFifthCharacterSerialCorrectorTest extends TestCase
{
    #[DataProvider('correctionExamples')]
    public function test_correction_is_limited_to_morpho_fifth_character_ones(
        string $serial,
        ?string $product,
        ?string $expected,
    ): void {
        $corrected = app(MorphoFifthCharacterSerialCorrector::class)->correctedSerial($serial, $product);

        $this->assertSame($expected, $corrected);
    }

    public static function correctionExamples(): array
    {
        return [
            'morpho mso e3 digit one' => ['24391036064', 'MSO E3', '2439I036064'],
            'morpho mso 1300 digit one' => [' 24391036064 ', 'MSO 1300', '2439I036064'],
            'morpho already contains I' => ['2439I036064', 'MSO E3', null],
            'morpho lowercase i' => ['2439i036064', 'MSO 1300', null],
            'morpho wrong length' => ['2439103606', 'MSO E3', null],
            'morpho L is not this rule' => ['2439L036064', 'MSO E3', null],
            'morpho other fifth character' => ['2439X036064', 'MSO E3', null],
            'mantra matching pattern' => ['24391036064', 'MFS 110', null],
            'startek matching pattern' => ['24391036064', 'Access FM220 L1', null],
            'precision matching pattern' => ['24391036064', 'PB 1000', null],
            'iritech matching pattern' => ['24391036064', 'Iritech IriShield', null],
            'marc 11 is not mso' => ['24391036064', 'MARC 11', null],
            'missing product' => ['24391036064', null, null],
        ];
    }

    public function test_timeline_note_names_the_morpho_character_swap(): void
    {
        $note = app(MorphoFifthCharacterSerialCorrector::class)->timelineNote('24391036064', '2439I036064');

        $this->assertSame('24391036064 → 2439I036064 (Morpho 5th char 1 → I)', $note);
    }
}
