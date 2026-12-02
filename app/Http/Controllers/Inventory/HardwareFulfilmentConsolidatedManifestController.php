<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\BulkHardwareFulfilmentDocumentsRequest;
use App\Services\HardwareFulfilment\Data\HardwareBulkDownloadRow;
use App\Services\HardwareFulfilment\Data\HardwareConsolidatedManifestOutcome;
use App\Services\HardwareFulfilment\HardwareConsolidatedManifestPrintService;
use App\Support\HardwareFulfilment\HardwareFulfilmentAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HardwareFulfilmentConsolidatedManifestController extends Controller
{
    private const SUMMARY_HEADER_LIMIT = 6000;

    public function __construct(
        private readonly HardwareConsolidatedManifestPrintService $prints,
    ) {
        $this->middleware(function ($request, $next) {
            abort_unless(HardwareFulfilmentAccess::allowsDocumentDownload($request->user()), 403);

            return $next($request);
        });
    }

    public function download(BulkHardwareFulfilmentDocumentsRequest $request): StreamedResponse|JsonResponse
    {
        $outcome = $this->prints->print(
            $request->validated('fulfilment_ids'),
            $request->user(),
        );
        $payload = $this->serializeOutcome($outcome);

        if (! $outcome->hasPdf()) {
            return response()->json($payload, 422);
        }

        $bytes = $outcome->pdfBytes;
        abort_if($bytes === null, 500);

        return Response::streamDownload(function () use ($bytes): void {
            echo $bytes;
        }, $outcome->filename, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$outcome->filename.'"',
            'X-Hardware-Bulk-Download-Summary' => $this->summaryHeader($payload),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeOutcome(HardwareConsolidatedManifestOutcome $outcome): array
    {
        return [
            'selected' => $outcome->selectedCount(),
            'submitted' => $outcome->submittedCount,
            'included' => $outcome->includedCount(),
            'excluded' => $outcome->excludedCount(),
            'failed' => $outcome->failedCount(),
            'rows' => array_map(
                static fn (HardwareBulkDownloadRow $row): array => [
                    'fulfilment_id' => $row->fulfilmentId,
                    'source_id' => $row->sourceId,
                    'awb' => $row->awb,
                    'carrier' => $row->carrier,
                    'shipment_status' => $row->shipmentStatus,
                    'manifest_available' => $row->manifestAvailable,
                    'result' => $row->result,
                    'exclusion_reason' => $row->exclusionReason,
                    'download_failure' => $row->downloadFailure,
                ],
                $outcome->rows,
            ),
            'pdf_ready' => $outcome->hasPdf(),
            'message' => $outcome->message,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function summaryHeader(array $payload): string
    {
        $encoded = base64_encode(json_encode($payload) ?: '{}');
        if (strlen($encoded) <= self::SUMMARY_HEADER_LIMIT) {
            return $encoded;
        }

        $compact = $payload;
        $compact['rows'] = [];
        $compact['rows_omitted'] = true;

        return base64_encode(json_encode($compact) ?: '{}');
    }
}
