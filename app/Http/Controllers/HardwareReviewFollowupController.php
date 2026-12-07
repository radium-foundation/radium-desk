<?php

namespace App\Http\Controllers;

use App\Enums\HardwareReviewOutcome;
use App\Models\HardwareFulfilment;
use App\Models\User;
use App\Services\HardwareFulfilment\HardwareReviewClaimException;
use App\Services\HardwareFulfilment\HardwareReviewFollowupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class HardwareReviewFollowupController extends Controller
{
    public function __construct(
        private readonly HardwareReviewFollowupService $reviews,
    ) {}

    public function claim(Request $request, HardwareFulfilment $fulfilment): JsonResponse|RedirectResponse
    {
        $user = $this->actor($request);
        abort_unless(HardwareReviewFollowupService::canClaim($user), 403);

        try {
            $followup = $this->reviews->claim($user, $fulfilment);
        } catch (HardwareReviewClaimException $exception) {
            return $this->respond($request, $exception->getMessage(), $exception->httpStatus);
        }

        $followup->loadMissing('claimer');

        return $this->respond($request, 'Claimed by '.$followup->ownerName());
    }

    public function dismiss(Request $request, HardwareFulfilment $fulfilment): JsonResponse|RedirectResponse
    {
        $user = $this->actor($request);
        abort_unless(HardwareReviewFollowupService::canAdminister($user), 403);

        $validated = $request->validate([
            'outcome' => ['required', Rule::enum(HardwareReviewOutcome::class)],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->reviews->dismiss(
                $user,
                $fulfilment,
                HardwareReviewOutcome::from($validated['outcome']),
                $validated['notes'] ?? null,
            );
        } catch (HardwareReviewClaimException $exception) {
            return $this->respond($request, $exception->getMessage(), $exception->httpStatus);
        }

        return $this->respond($request, 'Review dismissed.');
    }

    public function release(Request $request, HardwareFulfilment $fulfilment): JsonResponse|RedirectResponse
    {
        $user = $this->actor($request);
        abort_unless(HardwareReviewFollowupService::canAdminister($user), 403);

        try {
            $this->reviews->release($fulfilment);
        } catch (HardwareReviewClaimException $exception) {
            return $this->respond($request, $exception->getMessage(), $exception->httpStatus);
        }

        return $this->respond($request, 'Review claim released.');
    }

    public function reassign(Request $request, HardwareFulfilment $fulfilment): JsonResponse|RedirectResponse
    {
        $user = $this->actor($request);
        abort_unless(HardwareReviewFollowupService::canAdminister($user), 403);

        $validated = $request->validate([
            'assignee_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        $assignee = User::query()->findOrFail($validated['assignee_id']);

        try {
            $followup = $this->reviews->reassign($fulfilment, $assignee);
        } catch (HardwareReviewClaimException $exception) {
            return $this->respond($request, $exception->getMessage(), $exception->httpStatus);
        }

        $followup->loadMissing('claimer');

        return $this->respond($request, 'Claimed by '.$followup->ownerName());
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function respond(Request $request, string $message, int $status = 200): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message], $status);
        }

        $redirect = redirect()->route('dashboard', [
            'workspace' => 'hardware',
            'hw_filter' => 'review',
        ]);

        if ($status >= 400) {
            return $redirect->withErrors(['review' => $message]);
        }

        return $redirect->with('status', $message);
    }
}
