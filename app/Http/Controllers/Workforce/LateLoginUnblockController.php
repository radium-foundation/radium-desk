<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\Controller;
use App\Http\Requests\UnblockLateLoginRequest;
use App\Models\LateLoginUnblock;
use App\Services\Operations\LateLoginGateService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LateLoginUnblockController extends Controller
{
    public function __construct(
        private readonly LateLoginGateService $lateLoginGate,
    ) {}

    public function index(Request $request): View
    {
        abort_unless($this->lateLoginGate->canUnblock($request->user()), 403);

        return view('workforce-management.late-login-blocks.index', [
            'blocks' => $this->lateLoginGate->todayBlocked(),
        ]);
    }

    public function unblock(UnblockLateLoginRequest $request, LateLoginUnblock $lateLoginUnblock): RedirectResponse
    {
        $this->lateLoginGate->unblock(
            record: $lateLoginUnblock,
            actor: $request->user(),
            note: $request->validated('unblock_note'),
        );

        return redirect()
            ->route('workforce-management.late-login-blocks.index')
            ->with('status', 'Unblocked for today. They can sign in now.');
    }
}
