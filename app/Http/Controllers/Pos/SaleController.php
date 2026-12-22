<?php

namespace App\Http\Controllers\Pos;

use App\Enums\InventorySaleStatus;
use App\Enums\StatutoryInvoiceStatus;
use App\Http\Controllers\Controller;
use App\Models\InventorySale;
use App\Services\Inventory\PosSalePlaceOfSupplyCorrectionService;
use App\Services\Inventory\PosSaleService;
use App\Services\Pos\PosSaleStatutoryInvoicePresenter;
use App\Services\StatutoryInvoice\StatutoryInvoiceCancellationOrchestrator;
use App\Support\Finance\FinanceAccess;
use App\Support\Finance\IndianStates;
use App\Support\Inventory\InventoryBranchScope;
use App\Support\Inventory\PosAccess;
use App\Support\Inventory\PosSaleFinancePaymentBadge;
use App\Support\Inventory\PosSerialSwapAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SaleController extends Controller
{
    public function __construct(
        private readonly PosSaleService $sales,
        private readonly PosSaleStatutoryInvoicePresenter $statutoryPresentation,
        private readonly PosSalePlaceOfSupplyCorrectionService $placeOfSupplyCorrections,
    ) {
        $this->middleware(function ($request, $next) {
            abort_unless(PosAccess::allows($request->user()), 403);

            return $next($request);
        });
    }

    public function index(Request $request): View
    {
        $user = $request->user();
        $search = $request->string('q')->trim()->toString();

        $sales = InventoryBranchScope::constrain(
            InventorySale::query()->with(['branch', 'customer', 'createdBy', 'statutoryInvoice']),
            $user,
        )
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($inner) use ($search) {
                    $inner->where('sale_no', 'like', '%'.$search.'%')
                        ->orWhere('invoice_number', 'like', '%'.$search.'%')
                        ->orWhereHas('statutoryInvoice', function ($invoice) use ($search) {
                            $invoice->where('invoice_number', 'like', '%'.$search.'%');
                        })
                        ->orWhereHas('customer', function ($customer) use ($search) {
                            $customer->where('phone', 'like', '%'.$search.'%')
                                ->orWhere('name', 'like', '%'.$search.'%');
                        });
                });
            })
            ->when($request->filled('branch_id'), function ($q) use ($request, $user) {
                $branch = InventoryBranchScope::requireBranchId($request->integer('branch_id'), $user);
                $q->where('branch_id', $branch->id);
            })
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->latest('id')
            ->paginate(30)
            ->withQueryString();

        return view('pos.sales.index', [
            'sales' => $sales,
            'paymentBadges' => PosSaleFinancePaymentBadge::forSales($sales->getCollection()),
            'branches' => InventoryBranchScope::allowedBranches($user, activeOnly: false),
            'filters' => $request->only(['q', 'branch_id', 'status']),
            'canSell' => PosAccess::allowsPermission($user, RolePermissionSeeder::PERMISSION_POS_SELL),
            'canViewCustomerLedger' => FinanceAccess::allowsReceivables($user)
                || FinanceAccess::allowsPermission($user, RolePermissionSeeder::PERMISSION_FINANCE_PAYMENTS_VIEW),
            'needsBranchAssignment' => InventoryBranchScope::needsAssignment($user),
        ]);
    }

    public function show(Request $request, InventorySale $sale): View
    {
        $sale->load(['branch', 'customer', 'createdBy', 'lines.product', 'lines.variant', 'lines.serials.serial', 'serials.serial', 'upiIntent.receivingBankAccount', 'shiprocketShipment']);
        InventoryBranchScope::assertCanOperate($request->user(), $sale->branch);

        $canCorrectPlaceOfSupply = FinanceAccess::allowsInvoiceIssue($request->user())
            && $sale->status === InventorySaleStatus::Completed
            && $sale->statutory_invoice_id === null;

        return view('pos.sales.show', [
            'sale' => $sale->loadMissing('statutoryInvoice'),
            'canCancel' => PosAccess::allowsPermission($request->user(), RolePermissionSeeder::PERMISSION_POS_CANCEL),
            'canCorrectPlaceOfSupply' => $canCorrectPlaceOfSupply,
            'placeOfSupplyStates' => IndianStates::names(),
            'pendingPlaceOfSupplyTaxReview' => $canCorrectPlaceOfSupply
                && $this->placeOfSupplyCorrections->pendingTaxReviewBlocksIssuance($sale),
            'statutoryPresentation' => $this->statutoryPresentation->forSale($sale, $request->user()),
            'canSwapSerial' => PosSerialSwapAccess::allows($request->user()),
            'serialSwaps' => $sale->serialExchanges()
                ->whereNotNull('executed_at')
                ->with(['originalSerial', 'replacementSerial', 'performedBy'])
                ->orderBy('executed_at')
                ->get(),
        ]);
    }

    public function invoice(Request $request, InventorySale $sale): View
    {
        $sale->load(['branch', 'customer', 'createdBy', 'lines.product', 'lines.variant', 'lines.serials.serial', 'serials.serial', 'upiIntent.receivingBankAccount', 'shiprocketShipment']);
        InventoryBranchScope::assertCanOperate($request->user(), $sale->branch);

        return view('pos.sales.invoice', [
            'sale' => $sale->loadMissing('statutoryInvoice'),
            'serialReplacements' => $sale->serialExchanges()
                ->whereNotNull('executed_at')
                ->with(['originalSerial', 'replacementSerial'])
                ->orderBy('executed_at')
                ->orderBy('id')
                ->get(),
        ]);
    }

    public function correctPlaceOfSupply(Request $request, InventorySale $sale): RedirectResponse
    {
        abort_unless(
            FinanceAccess::allowsInvoiceIssue($request->user())
                && $request->user()?->can(RolePermissionSeeder::PERMISSION_FINANCE_INVOICES_ISSUE),
            403,
        );
        InventoryBranchScope::assertCanOperate($request->user(), $sale->branch);

        $data = $request->validate([
            'place_of_supply_state' => ['required', 'string', 'max:64', Rule::in(IndianStates::names())],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $result = $this->placeOfSupplyCorrections->correct(
                $sale,
                $request->user(),
                $data['place_of_supply_state'],
                $data['reason'],
            );
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        $status = 'Place of supply updated to '.$result->newPlace.'.';
        if ($result->taxClassificationChanged) {
            $status .= ' Tax treatment (IGST vs CGST/SGST) changed — Finance tax review is required before statutory invoice issuance.';
        } elseif ($result->eligibility->eligible) {
            $status .= ' Statutory invoice issuance is now eligible via Finance Hub (subject to remaining checks).';
        } elseif ($result->eligibility->errors !== []) {
            $status .= ' Remaining blockers: '.implode(' ', $result->eligibility->errors);
        }

        return redirect()
            ->route('pos.sales.show', $sale)
            ->with('status', $status);
    }

    public function acknowledgePlaceOfSupplyTaxReview(Request $request, InventorySale $sale): RedirectResponse
    {
        abort_unless(
            FinanceAccess::allowsInvoiceIssue($request->user())
                && $request->user()?->can(RolePermissionSeeder::PERMISSION_FINANCE_INVOICES_ISSUE),
            403,
        );
        InventoryBranchScope::assertCanOperate($request->user(), $sale->branch);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $this->placeOfSupplyCorrections->acknowledgeTaxReview($sale, $request->user(), $data['reason']);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        return redirect()
            ->route('pos.sales.show', $sale)
            ->with('status', 'Finance tax review recorded. Statutory invoice issuance may proceed if all other checks pass.');
    }

    public function cancel(Request $request, InventorySale $sale): RedirectResponse
    {
        abort_unless(
            PosAccess::allowsPermission($request->user(), RolePermissionSeeder::PERMISSION_POS_CANCEL),
            403,
        );
        InventoryBranchScope::assertCanOperate($request->user(), $sale->branch);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $sale->loadMissing('statutoryInvoice');
        $invoice = $sale->statutoryInvoice;
        if ($invoice !== null && $invoice->status === StatutoryInvoiceStatus::Issued) {
            app(StatutoryInvoiceCancellationOrchestrator::class)->cancel(
                invoice: $invoice->fresh(['items', 'eInvoiceRecord', 'inventorySale']),
                actor: $request->user(),
                reason: $data['reason'],
                idempotencyKey: StatutoryInvoiceCancellationOrchestrator::DEFAULT_IDEMPOTENCY_PREFIX.'pos-sale:'.$sale->id,
            );
        } else {
            $this->sales->cancelSale($sale, $request->user(), $data['reason']);
        }

        return redirect()->route('pos.sales.show', $sale)->with('status', 'Sale cancelled and stock restored.');
    }

    public function returnSale(Request $request, InventorySale $sale): RedirectResponse
    {
        abort_unless(
            PosAccess::allowsPermission($request->user(), RolePermissionSeeder::PERMISSION_POS_CANCEL),
            403,
        );
        InventoryBranchScope::assertCanOperate($request->user(), $sale->branch);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $this->sales->returnSale($sale, $request->user(), $data['reason']);

        return redirect()->route('pos.sales.show', $sale)->with('status', 'Sale returned and stock restored.');
    }
}
