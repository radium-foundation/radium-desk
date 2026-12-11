<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Services\Inbox\InboxPerformanceService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\View\View;

class InboxPerformanceController extends Controller
{
    /** @var list<string> */
    private const ALLOWED_RANGES = ['today', 'yesterday', '7d', '30d'];

    /** @var list<string> */
    private const ALLOWED_CHANNELS = ['all', 'whatsapp', 'email'];

    public function __construct(
        private readonly InboxPerformanceService $inboxPerformanceService,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless($user !== null, 403);
        abort_unless($user->hasAnyRole(RolePermissionSeeder::ADMIN_TEAM_ROLES), 403);

        $range = (string) $request->query('range', 'today');
        $channel = (string) $request->query('channel', 'all');
        if (! in_array($range, self::ALLOWED_RANGES, true)) {
            $range = 'today';
        }
        if (! in_array($channel, self::ALLOWED_CHANNELS, true)) {
            $channel = 'all';
        }

        $report = $this->inboxPerformanceService->buildReport($range, $channel);

        return view('operations.inbox-performance', [
            'report' => $report,
            'range' => $range,
            'channel' => $channel,
            'allowedRanges' => self::ALLOWED_RANGES,
            'allowedChannels' => self::ALLOWED_CHANNELS,
        ]);
    }
}