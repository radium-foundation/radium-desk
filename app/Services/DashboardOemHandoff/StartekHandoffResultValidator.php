<?php

namespace App\Services\DashboardOemHandoff;

use App\Support\Orders\OrderSerialOwnership;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class StartekHandoffResultValidator
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function validateDraft(string $expectedSerial, array $payload): array
    {
        $outcome = (string) ($payload['outcome'] ?? 'inconclusive');
        $fields = $payload['fields'] ?? [];
        if (! is_array($fields)) {
            throw ValidationException::withMessages(['fields' => ['Startek result fields must be an array.']]);
        }

        $normalizedSerial = OrderSerialOwnership::normalizeSerial($expectedSerial);
        if ($normalizedSerial === null) {
            throw ValidationException::withMessages(['serial_number' => ['Session serial is invalid.']]);
        }

        $displayedSerial = OrderSerialOwnership::normalizeSerial($this->stringOrNull($fields['serial_number'] ?? null));
        if ($displayedSerial !== null && Str::upper($displayedSerial) !== Str::upper($normalizedSerial)) {
            throw ValidationException::withMessages([
                'fields' => ['Displayed Startek serial does not match the active Desk session serial.'],
            ]);
        }

        $validity = $this->parseDate($this->stringOrNull($fields['validity_date'] ?? null));
        $warranty = $this->parseDate($this->stringOrNull($fields['warranty_date'] ?? null));
        $normalizedOutcome = in_array($outcome, ['found', 'not_found', 'inconclusive'], true) ? $outcome : 'inconclusive';

        if ($normalizedOutcome === 'found' && $validity === null && $warranty === null) {
            throw ValidationException::withMessages(['fields' => ['Startek result contains no usable expiry fields.']]);
        }

        return [
            'oem' => 'startek',
            'schema_version' => 1,
            'outcome' => $normalizedOutcome,
            'serial_number' => $normalizedSerial,
            'capture_method' => 'desk_live',
            'warranty_expiry_date' => $warranty,
            'rd_expiry_date' => $validity,
            'captured_at' => now()->toIso8601String(),
            'fields' => [
                'serial_number' => $normalizedSerial,
                'device_code' => $this->stringOrNull($fields['device_code'] ?? null),
                'firmware' => $this->stringOrNull($fields['firmware'] ?? null),
                'validity_date' => $validity,
                'warranty_date' => $warranty,
                'is_blocked' => (bool) ($fields['is_blocked'] ?? false),
                'last_registration' => $this->stringOrNull($fields['last_registration'] ?? null),
            ],
        ];
    }

    private function stringOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $string = trim((string) $value);

        return $string === '' ? null : $string;
    }

    private function parseDate(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            return $value;
        }

        throw ValidationException::withMessages([
            'fields' => ['Startek date field format is not supported.'],
        ]);
    }
}