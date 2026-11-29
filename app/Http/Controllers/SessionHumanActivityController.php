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

        $request->validate([
            'source' => 'sometimes|string|max:50',
        ]);

        if ($request->hasAny(['at', 'timestamp', 'client_at', 'interaction_at', 'client_timestamp'])) {
            return response()->json([
                'message' => 'Client timestamps cannot be used for human activity.',
            ], 422);
        }

        $humanInactivity->recordHumanInteraction($request);

        return response()->json(['recorded' => true]);
    }
}
