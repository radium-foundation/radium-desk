<?php

namespace App\Services\SerialValidation;

/**
 * Rewrites the known Morpho MSO typo where the 5th character is the digit 1
 * instead of the letter I. Every other serial is left unchanged.
 */
final class MorphoFifthCharacterSerialCorrector
{
    public const PATTERN = '/^\d{4}1\d{6}$/';

    public const AUDIT_CORRECTION = 'morpho_fifth_char_1_to_i';

    public const TIMELINE_TITLE = 'Serial auto-corrected';

    public function __construct(
        private readonly CanonicalProductResolver $products,
    ) {}

    public function correctedSerial(string $serial, ?string $product): ?string
    {
        $normalized = strtoupper(trim($serial));

        if (preg_match(self::PATTERN, $normalized) !== 1 || ! $this->isMsoMorpho($product)) {
            return null;
        }

        return substr($normalized, 0, 4).'I'.substr($normalized, 5);
    }

    public function isMsoMorpho(?string $product): bool
    {
        if (! filled($product)) {
            return false;
        }

        if ($this->products->resolve($product) === 'MSO E3') {
            return true;
        }

        $compact = strtoupper(preg_replace('/[^A-Z0-9]/', '', $product) ?? '');

        return preg_match('/^(?:MORPHO)?MSO(?:1300|E3)/', $compact) === 1;
    }

    public function timelineNote(string $originalSerial, string $correctedSerial): ?string
    {
        $original = strtoupper(trim($originalSerial));
        $corrected = strtoupper(trim($correctedSerial));

        if (preg_match(self::PATTERN, $original) !== 1 || strlen($original) !== 11) {
            return null;
        }

        $expected = substr($original, 0, 4).'I'.substr($original, 5);

        if ($corrected !== $expected) {
            return null;
        }

        return $original.' → '.$corrected.' (Morpho 5th char 1 → I)';
    }

    /**
     * @param  array<string, mixed>|null  $newValues
     */
    public function isAutoCorrectionAudit(?array $newValues): bool
    {
        return ($newValues['correction'] ?? null) === self::AUDIT_CORRECTION;
    }

    /**
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     * @return array{title: string, detail: string}
     */
    public function timelinePresentation(?array $oldValues, ?array $newValues): array
    {
        $original = (string) ($newValues['original_serial'] ?? $oldValues['serial_number'] ?? '—');
        $corrected = (string) ($newValues['serial_number'] ?? '—');
        $note = (string) ($newValues['note'] ?? '');
        $morphoNote = $this->timelineNote($original, $corrected);

        if ($this->isAutoCorrectionAudit($newValues) || $morphoNote !== null) {
            return [
                'title' => self::TIMELINE_TITLE,
                'detail' => $morphoNote ?? ($note !== '' ? $note : $original.' → '.$corrected.' (Morpho 5th char 1 → I)'),
            ];
        }

        return [
            'title' => 'Corrected by IRA',
            'detail' => $original.' → '.$corrected,
        ];
    }
}
