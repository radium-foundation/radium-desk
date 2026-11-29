<?php

namespace App\Http\Controllers;

use App\Services\Auth\HumanInactivityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SessionHumanActivityController extends Controller
{
    public function __invoke(Request $request, HumanInactivityService $humanInactivity): JsonResponse
    {
        abort_unless($request->user() !== null, 401);

        $humanInactivity->recordHumanInteraction($request);

        return response()->json(['recorded' => true]);
    }
}
