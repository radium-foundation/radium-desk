<?php

namespace App\Services\Upi;

use App\Enums\UpiPaymentRequestStatus;
use App\Models\UpiPaymentRequest;
use App\Models\User;
use App\Notifications\UpiPaymentVerifierPingNotification;
use App\Support\Inventory\PosAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

final class UpiPaymentVerifierPingService
{
    private const COOLDOWN_SECONDS = 120;

    public function __construct(
        private readonly UpiPaymentRequestService $requests,
    ) {}

    public function ping(UpiPaymentRequest $request, User $actor, ?string $utrHint = null, ?string $note = null): array
    {
        $request = $this->requests->refreshExpiry($request);

        if ($request->status !== UpiPaymentRequestStatus::Pending) {
            throw ValidationException::withMessages([
                'request' => 'Only pending UPI payment requests can ping the verifier.',
            ]);
        }

        $cooldownKey = 'upi-verifier-ping:'.$request->id;
        if (Cache::has($cooldownKey)) {
            $pingedAt = Cache::get('upi-verifier-ping-meta:'.$request->id);
            throw ValidationException::withMessages([
                'ping' => 'Shipra was already pinged recently'.($pingedAt ? ' at '.$pingedAt : '').'.',
            ]);
        }

        $utrHint = trim((string) $utrHint);
        $note = trim((string) $note);
        $pingedAt = now();

        $payload = [
            'pinged_at' => $pingedAt->toIso8601String(),
            'pinged_by' => $actor->id,
            'pinged_by_name' => $actor->name,
            'utr_hint' => $utrHint !== '' ? $utrHint : null,
            'note' => $note !== '' ? $note : null,
        ];

        Cache::put('upi-verifier-ping-meta:'.$request->id, $pingedAt->timezone(config('app.timezone'))->format('H:i'), self::COOLDOWN_SECONDS);
        Cache::put($cooldownKey, true, self::COOLDOWN_SECONDS);
        Cache::put('upi-verifier-ping-full:'.$request->id, $payload, now()->addDays(7));

        $verifiers = $this->resolveVerifiers();
        if ($verifiers->isEmpty()) {
            throw ValidationException::withMessages([
                'ping' => 'No active payment verifier is configured to receive pings.',
            ]);
        }

        Notification::send($verifiers, new UpiPaymentVerifierPingNotification($request, $actor, $utrHint, $note));

        return $payload;
    }

    /**
     * @return Collection<int, User>
     */
    private function resolveVerifiers(): Collection
    {
        $candidates = User::query()
            ->where('is_active', true)
            ->get()
            ->filter(fn (User $user): bool => PosAccess::allowsPermission($user, RolePermissionSeeder::PERMISSION_POS_PAYMENTS_VERIFY));

        $nonSuper = $candidates->reject(fn (User $user): bool => $user->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN));

        return $nonSuper->isNotEmpty() ? $nonSuper->values() : $candidates->values();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function latestPingMeta(UpiPaymentRequest $request): ?array
    {
        $full = Cache::get('upi-verifier-ping-full:'.$request->id);

        return is_array($full) ? $full : null;
    }

    public function pingBadgeLabel(UpiPaymentRequest $request): ?string
    {
        $meta = $this->latestPingMeta($request);
        if ($meta === null || empty($meta['pinged_at'])) {
            return null;
        }

        $at = Carbon::parse((string) $meta['pinged_at'])->timezone(config('app.timezone'));

        return 'Shipra pinged at '.$at->format('H:i');
    }
}
