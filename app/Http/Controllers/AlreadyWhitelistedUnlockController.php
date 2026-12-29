<?php

namespace App\Http\Controllers;

use App\Models\Incident;
use App\Services\AlreadyWhitelistedUnlockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AlreadyWhitelistedUnlockController extends Controller
{
    public function __construct(
        private readonly AlreadyWhitelistedUnlockService $unlockService,
    ) {}

    public function store(Request $request, Incident $incident): RedirectResponse
    {
        $actor = $request->user();

        if ($actor === null || ! $this->unlockService->canActorUnlock($actor)) {
            abort(403);
        }

        try {
            $this->unlockService->unlock(
                incident: $incident,
                actor: $actor,
                trigger: AlreadyWhitelistedUnlockService::TRIGGER_EXPLICIT,
            );
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        return back()->with('status', 'aw-unlocked-for-rd');
    }
}
