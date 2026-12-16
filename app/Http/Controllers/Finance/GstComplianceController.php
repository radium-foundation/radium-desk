<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Services\StatutoryInvoice\Whitebooks\Data\GstComplianceResult;
use App\Services\StatutoryInvoice\Whitebooks\WhitebooksGstComplianceClient;
use App\Support\Finance\FinanceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Read-only GST compliance cockpit. The page itself never calls WhiteBooks.
 */
final class GstComplianceController extends Controller
{
    public function __construct(
        private readonly WhitebooksGstComplianceClient $client,
    ) {}

    public function index(Request $request): View
    {
        $this->guard();

        $location = strtolower((string) $request->query('location', 'mumbai'));
        if (! in_array($location, ['mumbai', 'delhi'], true)) {
            $location = 'mumbai';
        }

        return view('finance.gst-compliance.index', [
            'location' => $location,
            'connected' => [
                'mumbai' => $this->client->isConnected('mumbai'),
                'delhi' => $this->client->isConnected('delhi'),
            ],
            'ready' => [
                'mumbai' => $this->client->isReady('mumbai'),
                'delhi' => $this->client->isReady('delhi'),
            ],
            'period' => now('Asia/Kolkata')->format('mY'),
        ]);
    }

    public function requestOtp(Request $request): JsonResponse
    {
        $this->guard();

        return $this->json($this->client->requestOtp($this->location($request)));
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $this->guard();

        return $this->json($this->client->verifyOtp(
            $this->location($request),
            (string) $request->input('otp', ''),
        ));
    }

    public function notices(Request $request): JsonResponse
    {
        $this->guard();

        $date = $request->query('date');

        return $this->json($this->client->listNotices(
            $this->location($request),
            is_string($date) ? $date : null,
        ));
    }

    public function notice(Request $request, string $refId): JsonResponse
    {
        $this->guard();

        return $this->json($this->client->getNoticeDetails($this->location($request), $refId));
    }

    public function balances(Request $request): JsonResponse
    {
        $this->guard();

        $period = $request->query('period');

        return $this->json($this->client->getLedgerBalances(
            $this->location($request),
            is_string($period) ? $period : null,
        ));
    }

    public function gstr2b(Request $request): JsonResponse
    {
        $this->guard();

        return $this->json($this->client->getGstr2b(
            $this->location($request),
            (string) $request->query('period', ''),
        ));
    }

    private function guard(): void
    {
        abort_unless((bool) config('statutory_invoices.gst_compliance_cockpit.enabled', false), 404);
        abort_unless(FinanceAccess::allowsInvoices(request()->user()), 403);
    }

    private function location(Request $request): string
    {
        $location = $request->input('location', $request->query('location', 'mumbai'));

        return is_string($location) ? $location : 'mumbai';
    }

    private function json(GstComplianceResult $result): JsonResponse
    {
        return response()->json($result->toArray(), match ($result->code) {
            'ok' => 200,
            'session_expired' => 409,
            'rate_limited' => 429,
            'timeout', 'unavailable', 'unconfigured', 'unauthorized' => 503,
            'not_found' => 404,
            default => 422,
        });
    }
}
