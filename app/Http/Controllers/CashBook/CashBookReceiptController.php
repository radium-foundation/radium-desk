<?php

namespace App\Http\Controllers\CashBook;

use App\Http\Controllers\Controller;
use App\Models\CashBookEntry;
use App\Services\Finance\FinanceReceiptStorageService;
use Illuminate\Http\RedirectResponse;

class CashBookReceiptController extends Controller
{
    public function __construct(
        private readonly FinanceReceiptStorageService $receipts,
    ) {}

    public function show(CashBookEntry $cashBookEntry): RedirectResponse|\Symfony\Component\HttpFoundation\StreamedResponse
    {
        $this->authorize('viewReceipt', $cashBookEntry);

        if ($cashBookEntry->receipt_path === null || $cashBookEntry->receipt_disk === null) {
            abort(404);
        }

        return $this->receipts->streamResponse(
            $cashBookEntry->receipt_path,
            $cashBookEntry->receipt_disk,
        );
    }
}