<?php

namespace App\Jobs;

use App\Infrastructure\Queue\QueueRouting;
use App\Models\StatutoryInvoice;
use App\Services\StatutoryInvoice\StatutoryInvoiceShareService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class AutoEmailIssuedCommerceStatutoryInvoiceJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120, 600];

    public function __construct(
        public readonly int $statutoryInvoiceId,
    ) {
        $this->onQueue(QueueRouting::notifications());
    }

    public function handle(StatutoryInvoiceShareService $shareService): void
    {
        $invoice = StatutoryInvoice::query()->find($this->statutoryInvoiceId);
        if ($invoice === null) {
            return;
        }

        try {
            $shareService->emailIssuedCommerceInvoice($invoice);
        } catch (Throwable $exception) {
            Log::warning('statutory_invoice.auto_email.failed', [
                'invoice_id' => $invoice->id,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
