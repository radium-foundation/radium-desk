<?php

namespace App\Http\Controllers\Pos;

use App\Enums\InventorySerialStatus;
use App\Http\Controllers\Controller;
use App\Models\InventoryBranch;
use App\Models\InventoryProduct;
use App\Models\InventorySerial;
use App\Models\InventoryStockBalance;
use App\Services\Inventory\PosSaleService;
use App\Services\Pos\PosCustomerIdentityResolver;
use App\Services\Pos\PosRadiumMoneyWalletService;
use App\Services\Pos\PosUpiIntentService;
use App\Services\StatutoryInvoice\BuyerGstin;
use App\Services\StatutoryInvoice\StatutoryLocationSeries;
use App\Support\Finance\IndianStates;
use App\Support\Inventory\InventoryBranchScope;
use App\Support\Inventory\InventorySerialNumber;
use App\Support\Inventory\PosAccess;
use App\Support\Inventory\PosLineAddons;
use App\Support\Inventory\PosSalePaymentState;
use App\Support\Inventory\PosSerialMatchEvaluator;
use App\Support\StatutoryInvoice\StatutoryBillingStructured;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CounterController extends Controller
{
    public const POS_PAYMENT_METHOD_UNPAID = 'Unpaid';

    public const POS_PAYMENT_METHOD_RADIUM_MONEY = PosRadiumMoneyWalletService::PAYMENT_METHOD;

    /** @var list<string> */
    public const POS_COUNTER_PAYMENT_METHODS = [
        self::POS_PAYMENT_METHOD_UNPAID,
        'HDFC D',
        'HDFC M',
        'INDUS',
        'CASH',
    ];

    public function __construct(
        private readonly PosSaleService $sales,
        private readonly PosUpiIntentService $upiIntents,
        private readonly PosRadiumMoneyWalletService $radiumMoney,
    ) {
        $this->middleware(function ($request, $next) {
            abort_unless(PosAccess::allows($request->user()), 403);

            return $next($request);
        });
    }

    public function create(Request $request): View
    {
        abort_unless(
            PosAccess::allowsPermission($request->user(), RolePermissionSeeder::PERMISSION_POS_SELL),
            403,
        );

        $user = $request->user();
        $branches = InventoryBranchScope::allowedBranches($user);
        $operatingBranch = $this->resolveOperatingBranch($request, $branches);

        return view('pos.counter.create', [
            'branches' => $branches,
            'operatingBranch' => $operatingBranch,
            'posPaymentMethods' => self::POS_COUNTER_PAYMENT_METHODS,
            'defaultPlaceOfSupplyState' => $this->defaultPlaceOfSupplyForBranch($operatingBranch),
            'defaultBillingAddress' => $this->defaultBillingAddressForBranch($operatingBranch),
            'needsBranchAssignment' => InventoryBranchScope::needsAssignment($user),
            'idempotencyKey' => old('idempotency_key', (string) Str::uuid()),
            'searchProductsUrl' => route('pos.products.search'),
            'searchSerialsUrl' => route('pos.serials.search'),
            'matchSerialsUrl' => route('pos.serials.match'),
            'matchSerialsPostUrl' => route('pos.serials.match.post'),
            'customerLookupConfig' => $this->customerLookupConfig(
                resultsId: 'pos-customer-results',
                statusId: 'pos-customer-status',
                fieldIds: [
                    'phone' => 'customer_phone',
                    'name' => 'customer_name',
                    'email' => 'customer_email',
                    'gstin' => 'buyer_gstin',
                    'billing_address' => 'billing_address',
                    'billing_city' => 'billing_city',
                    'billing_state' => 'billing_state',
                    'billing_pincode' => 'billing_pincode',
                    'place_of_supply_state' => 'place_of_supply_state',
                ],
                searchInputIds: ['customer_phone', 'customer_name', 'customer_email'],
                selectedMessage: 'Existing POS customer selected. Legal identity for this sale is stored on the sale; the customer master is not changed unless you confirm an update.',
                noResultsMessage: 'No matching POS customers. A new customer will be created on complete.',
            ),
            'upiReceivingAccounts' => $this->upiIntents->enabledReceivingAccounts(),
            'canVerifyUpi' => PosAccess::allowsPermission($user, RolePermissionSeeder::PERMISSION_POS_PAYMENTS_VERIFY),
            'placeOfSupplyStates' => IndianStates::names(),
            'posLineAddonOptions' => PosLineAddons::options(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(
            PosAccess::allowsPermission($request->user(), RolePermissionSeeder::PERMISSION_POS_SELL),
            403,
        );

        $data = $request->validate([
            'branch_id' => ['required', 'exists:inventory_branches,id'],
            'customer_name' => ['required', 'string', 'max:160'],
            'customer_phone' => ['required', 'string', 'max:20'],
            'customer_email' => ['nullable', 'email', 'max:160'],
            'payment_status' => ['nullable', Rule::in([
                PosSalePaymentState::PAYMENT_STATUS_PAID,
                PosSalePaymentState::PAYMENT_STATUS_PENDING,
            ])],
            'payment_method' => ['nullable', 'string', 'max:64'],
            'payment_reference' => ['nullable', 'string', 'max:128'],
            'wallet_amount' => ['nullable', 'numeric', 'min:0'],
            'receiving_bank_account_id' => ['nullable', 'integer', 'exists:finance_bank_accounts,id'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'shipping_amount' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:80'],
            'buyer_gstin' => ['nullable', 'string', 'max:32', function (string $attribute, mixed $value, \Closure $fail): void {
                $normalized = BuyerGstin::normalize(is_string($value) ? $value : null);
                if ($normalized !== null && ! BuyerGstin::isValid($normalized)) {
                    $fail('Enter a valid 15-character GSTIN or leave it blank for B2C.');
                }
            }],
            'billing_address' => ['nullable', 'string', 'max:1000'],
            'billing_city' => ['nullable', 'string', 'max:120'],
            'billing_state' => ['nullable', 'string', 'max:64', Rule::in(IndianStates::names())],
            'billing_pincode' => ['nullable', 'string', 'max:6'],
            'place_of_supply_state' => [
                Rule::requiredIf(function () use ($request): bool {
                    $normalized = BuyerGstin::normalize(is_string($request->input('buyer_gstin')) ? $request->input('buyer_gstin') : null);

                    return $normalized !== null && BuyerGstin::isValid($normalized);
                }),
                'nullable',
                'string',
                'max:64',
                Rule::in(IndianStates::names()),
            ],
            'customer_identity_resolution' => ['nullable', 'string', Rule::in([
                PosCustomerIdentityResolver::RESOLUTION_SALE_ONLY,
                PosCustomerIdentityResolver::RESOLUTION_UPDATE_MASTER,
            ])],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.product_id' => ['required', 'exists:inventory_products,id'],
            'lines.*.variant_id' => ['nullable', 'exists:inventory_product_variants,id'],
            'lines.*.qty' => ['required', 'integer', 'min:1'],
            'lines.*.serials' => ['nullable', 'string'],
            'lines.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'lines.*.discount' => ['nullable', 'numeric', 'min:0'],
            'lines.*.addons' => ['nullable', 'array'],
            'lines.*.addons.rd_service' => ['nullable', 'string', Rule::in(array_keys(PosLineAddons::RD_SERVICE))],
            'lines.*.addons.warranty' => ['nullable', 'string', Rule::in(array_keys(PosLineAddons::WARRANTY))],
            'lines.*.addons.otg' => ['nullable', 'string', Rule::in(array_keys(PosLineAddons::OTG))],
        ]);

        $data['payment_status'] = $data['payment_status'] ?? PosSalePaymentState::PAYMENT_STATUS_PAID;
        $paymentMethodInput = trim((string) ($data['payment_method'] ?? ''));
        if ($paymentMethodInput === self::POS_PAYMENT_METHOD_UNPAID) {
            $data['payment_status'] = PosSalePaymentState::PAYMENT_STATUS_PENDING;
            $paymentMethodInput = '';
        }

        $walletAmount = round((float) ($data['wallet_amount'] ?? 0), 2);

        $branch = InventoryBranchScope::requireBranchId($data['branch_id'], $request->user());
        $request->session()->put('pos.operating_branch_id', $branch->id);

        $lines = [];
        foreach ($data['lines'] as $line) {
            if (empty($line['product_id'])) {
                continue;
            }
            $lines[] = [
                'product_id' => (int) $line['product_id'],
                'variant_id' => ! empty($line['variant_id']) ? (int) $line['variant_id'] : null,
                'qty' => (int) $line['qty'],
                'serials' => $line['serials'] ?? '',
                'unit_price' => $line['unit_price'] ?? null,
                'discount' => $line['discount'] ?? 0,
                'addons' => PosLineAddons::normalize(
                    isset($line['addons']) && is_array($line['addons']) ? $line['addons'] : null,
                ),
            ];
        }

        $customer = [
            'name' => $data['customer_name'],
            'phone' => $data['customer_phone'],
            'email' => $data['customer_email'] ?? null,
            'gstin' => BuyerGstin::normalize($data['buyer_gstin'] ?? null),
        ];
        $buyerGstin = BuyerGstin::normalize($data['buyer_gstin'] ?? null);
        $billingState = $data['billing_state'] ?? null;
        if ($billingState === null && $buyerGstin !== null) {
            $billingCity = trim((string) ($data['billing_city'] ?? ''));
            $billingPin = trim((string) ($data['billing_pincode'] ?? ''));
            $placeOfSupply = StatutoryBillingStructured::nullable($data['place_of_supply_state'] ?? null);
            if ($billingCity !== '' && $billingPin !== '' && $placeOfSupply !== null) {
                $billingState = $placeOfSupply;
            }
        }

        $statutory = [
            'buyer_gstin' => $buyerGstin,
            'billing_address' => isset($data['billing_address']) && is_string($data['billing_address'])
                ? trim($data['billing_address'])
                : null,
            'billing_city' => $data['billing_city'] ?? null,
            'billing_state' => $billingState,
            'billing_pincode' => $data['billing_pincode'] ?? null,
            'place_of_supply_state' => $data['place_of_supply_state'] ?? null,
        ];

        $quote = $this->sales->quoteTotals(
            $lines,
            (float) ($data['discount'] ?? 0),
            (float) ($data['shipping_amount'] ?? 0),
        );
        $cartTotal = round((float) $quote['total'], 2);

        if ($walletAmount > 0) {
            $liveBalance = $this->radiumMoney->postedBalance(
                $customer['phone'],
                $customer['email'] ?? null,
            );
            if ($walletAmount - (float) $liveBalance > 0.001) {
                throw ValidationException::withMessages([
                    'wallet_amount' => 'Radium Money amount cannot exceed the live wallet balance of ₹'.$liveBalance.'.',
                ]);
            }
            if ($walletAmount - $cartTotal > 0.001) {
                throw ValidationException::withMessages([
                    'wallet_amount' => 'Radium Money amount cannot exceed the cart total.',
                ]);
            }
            if (abs($walletAmount - $cartTotal) <= 0.001) {
                $paymentMethodInput = self::POS_PAYMENT_METHOD_RADIUM_MONEY;
                $data['payment_status'] = PosSalePaymentState::PAYMENT_STATUS_PAID;
            }
        }

        if ($data['payment_status'] === PosSalePaymentState::PAYMENT_STATUS_PAID
            && $paymentMethodInput === '') {
            throw ValidationException::withMessages([
                'payment_method' => 'Select a payment method for paid sales.',
            ]);
        }

        if ($data['payment_status'] === PosSalePaymentState::PAYMENT_STATUS_PAID
            && strcasecmp($paymentMethodInput, 'UPI') === 0) {
            $intent = $this->upiIntents->create(
                branch: $branch,
                customer: $customer,
                lines: $lines,
                receivingBankAccountId: (int) ($data['receiving_bank_account_id'] ?? $this->upiIntents->enabledReceivingAccounts()->first()?->id ?? 0),
                actor: $request->user(),
                headerDiscount: (float) ($data['discount'] ?? 0),
                shippingAmount: (float) ($data['shipping_amount'] ?? 0),
                notes: $data['notes'] ?? null,
                saleIdempotencyKey: $data['idempotency_key'] ?? null,
                statutory: $statutory,
                customerIdentityResolution: $data['customer_identity_resolution'] ?? null,
                walletAmount: $walletAmount,
            );

            return redirect()->route('pos.upi.intents.show', $intent)
                ->with('status', 'UPI payment created. The QR is an instruction only — it is not payment confirmation.');
        }

        $paymentReceived = $data['payment_status'] === PosSalePaymentState::PAYMENT_STATUS_PAID;

        $sale = $this->sales->completeSale(
            branch: $branch,
            customer: $customer,
            lines: $lines,
            paymentMethod: $paymentMethodInput,
            actor: $request->user(),
            headerDiscount: (float) ($data['discount'] ?? 0),
            shippingAmount: (float) ($data['shipping_amount'] ?? 0),
            paymentReference: $paymentReceived ? ($data['payment_reference'] ?? null) : null,
            notes: $data['notes'] ?? null,
            idempotencyKey: $data['idempotency_key'] ?? null,
            statutory: $statutory,
            paymentReceived: $paymentReceived,
            customerIdentityResolution: $data['customer_identity_resolution'] ?? null,
            walletAmount: $walletAmount,
        );

        $message = $paymentReceived
            ? 'Sale '.$sale->sale_no.' completed.'
            : 'Sale '.$sale->sale_no.' completed. Payment is pending — record the actual payment in Finance when received.';

        return redirect()->route('pos.sales.show', $sale)->with('status', $message);
    }

    public function searchProducts(Request $request): JsonResponse
    {
        abort_unless(
            PosAccess::allowsPermission($request->user(), RolePermissionSeeder::PERMISSION_POS_SELL),
            403,
        );

        $branch = InventoryBranchScope::requireBranchId($request->input('branch_id'), $request->user());
        $q = $request->string('q')->trim()->toString();
        if (strlen($q) < 1) {
            return response()->json(['products' => []]);
        }

        $products = InventoryProduct::query()
            ->with(['variants' => fn ($variants) => $variants->where('is_active', true)->orderBy('name')])
            ->where('is_active', true)
            ->where(function ($query) use ($q) {
                $query->where('sku', 'like', '%'.$q.'%')
                    ->orWhere('name', 'like', '%'.$q.'%')
                    ->orWhereHas('variants', function ($variants) use ($q) {
                        $variants->where('is_active', true)
                            ->where(function ($inner) use ($q) {
                                $inner->where('sku', 'like', '%'.$q.'%')
                                    ->orWhere('name', 'like', '%'.$q.'%');
                            });
                    });
            })
            ->orderBy('name')
            ->limit(20)
            ->get();

        $productIds = $products->pluck('id')->all();
        $balances = InventoryStockBalance::query()
            ->where('branch_id', $branch->id)
            ->whereIn('product_id', $productIds)
            ->get()
            ->groupBy('product_id');

        return response()->json([
            'products' => $products->map(function (InventoryProduct $product) use ($balances): array {
                $rows = $balances->get($product->id) ?? collect();
                $rows = $rows instanceof Collection ? $rows : collect($rows);
                $variantRows = $rows->keyBy(fn ($row) => (int) ($row->variant_id ?? 0));

                return [
                    'id' => $product->id,
                    'sku' => $product->sku,
                    'name' => $product->name,
                    'is_serialized' => $product->is_serialized,
                    'rd_service_available' => (bool) $product->rd_service_available,
                    'amc_available' => (bool) $product->amc_available,
                    'gst_percentage' => (float) $product->gst_percentage,
                    'unit_price' => (float) $product->unit_price,
                    'available_qty' => (int) $rows->sum('available_qty'),
                    'variants' => $product->variants->map(function ($variant) use ($product, $variantRows): array {
                        $balance = $variantRows->get($variant->id);

                        return [
                            'id' => $variant->id,
                            'sku' => $variant->sku,
                            'name' => $variant->name,
                            'unit_price' => (float) $product->priceFor($variant),
                            'available_qty' => (int) ($balance?->available_qty ?? 0),
                        ];
                    })->values()->all(),
                ];
            })->values()->all(),
        ]);
    }

    public function searchSerials(Request $request): JsonResponse
    {
        abort_unless(
            PosAccess::allowsPermission($request->user(), RolePermissionSeeder::PERMISSION_POS_SELL),
            403,
        );

        $branch = InventoryBranchScope::requireBranchId($request->input('branch_id'), $request->user());
        $q = $request->string('q')->trim()->toString();
        $productId = $request->integer('product_id');
        $variantId = $request->integer('variant_id');

        $serials = InventorySerial::query()
            ->with(['product', 'variant'])
            ->where('branch_id', $branch->id)
            ->where('status', InventorySerialStatus::Available)
            ->when($productId > 0, fn ($query) => $query->where('product_id', $productId))
            ->when($variantId > 0, fn ($query) => $query->where('variant_id', $variantId))
            ->when($q !== '', fn ($query) => $query->where('serial_number', 'like', '%'.$q.'%'))
            ->orderBy('serial_number')
            ->limit(20)
            ->get();

        return response()->json([
            'serials' => $serials->map(fn (InventorySerial $serial): array => [
                'id' => $serial->id,
                'serial_number' => $serial->serial_number,
                'product_id' => $serial->product_id,
                'variant_id' => $serial->variant_id,
                'sku' => $serial->product?->sku,
                'product_name' => $serial->product?->name,
            ])->values()->all(),
        ]);
    }

    public function matchSerial(Request $request, PosSerialMatchEvaluator $evaluator): JsonResponse
    {
        return $this->respondSerialMatch($request, $evaluator);
    }

    public function matchSerialPost(Request $request, PosSerialMatchEvaluator $evaluator): JsonResponse
    {
        return $this->respondSerialMatch($request, $evaluator);
    }

    private function respondSerialMatch(Request $request, PosSerialMatchEvaluator $evaluator): JsonResponse
    {
        abort_unless(
            PosAccess::allowsPermission($request->user(), RolePermissionSeeder::PERMISSION_POS_SELL),
            403,
        );

        $branch = InventoryBranchScope::requireBranchId($request->input('branch_id'), $request->user());
        $productId = $request->integer('product_id');
        abort_unless($productId > 0, 422, 'Product is required.');

        $product = InventoryProduct::query()->findOrFail($productId);
        abort_unless($product->is_serialized, 422, 'Product is not serialized.');

        $variantId = $request->integer('variant_id');
        $variant = $variantId > 0
            ? $product->variants()->whereKey($variantId)->first()
            : null;

        $rawSerials = $request->input('serials', $request->input('serial'));
        if ($rawSerials === null) {
            return response()->json(['parsed_count' => 0, 'results' => []]);
        }

        $serialNumbers = is_array($rawSerials)
            ? InventorySerialNumber::parseList($rawSerials)
            : InventorySerialNumber::parseList((string) $rawSerials);

        return response()->json([
            'parsed_count' => count($serialNumbers),
            'results' => $evaluator->evaluate($branch, $product, $variant, $serialNumbers),
        ]);
    }

    /**
     * @param  array<string, string>  $fieldIds
     * @param  list<string>  $searchInputIds
     * @return array<string, mixed>
     */
    private function customerLookupConfig(
        string $resultsId,
        string $statusId,
        array $fieldIds,
        array $searchInputIds,
        string $selectedMessage,
        string $noResultsMessage,
    ): array {
        return [
            'searchUrl' => route('pos.customers.search'),
            'showUrlTemplate' => route('pos.customers.show', ['customer' => '__ID__']),
            'lookupUrl' => route('pos.customers.lookup'),
            'resultsId' => $resultsId,
            'statusId' => $statusId,
            'fieldIds' => $fieldIds,
            'searchInputIds' => $searchInputIds,
            'selectedMessage' => $selectedMessage,
            'noResultsMessage' => $noResultsMessage,
        ];
    }

    /**
     * Last-used session branch, otherwise the user's primary active branch
     * (Delhi when they can sell there, else the first active branch they can use).
     *
     * @param  Collection<int, InventoryBranch>  $branches
     */
    private function resolveOperatingBranch(Request $request, Collection $branches): ?InventoryBranch
    {
        if ($branches->isEmpty()) {
            return null;
        }

        $user = $request->user();

        if ($request->filled('branch_id')) {
            $branch = InventoryBranchScope::requireBranchId($request->input('branch_id'), $user);
            $request->session()->put('pos.operating_branch_id', $branch->id);

            return $branch;
        }

        $sessionId = (int) $request->session()->get('pos.operating_branch_id');
        if ($sessionId > 0) {
            $sessionBranch = $branches->first(
                fn (InventoryBranch $branch): bool => (int) $branch->id === $sessionId,
            );
            if ($sessionBranch !== null) {
                return $sessionBranch;
            }

            $request->session()->forget('pos.operating_branch_id');
        }

        $branch = $this->preferredActiveBranch($branches);
        $request->session()->put('pos.operating_branch_id', $branch->id);

        return $branch;
    }

    /**
     * @param  Collection<int, InventoryBranch>  $branches
     */
    private function preferredActiveBranch(Collection $branches): InventoryBranch
    {
        $delhiCodes = array_map(
            static fn (mixed $code): string => strtoupper(trim((string) $code)),
            (array) config('statutory_invoices.location_series.locations.delhi.branch_codes', ['DELHI-RETAIL']),
        );

        $delhi = $branches->first(function (InventoryBranch $branch) use ($delhiCodes): bool {
            $code = strtoupper(trim($branch->code));
            $name = strtoupper(trim($branch->name));

            return in_array($code, $delhiCodes, true)
                || str_contains($code, 'DELHI')
                || str_contains($name, 'DELHI');
        });

        return $delhi ?? $branches->first();
    }

    private function defaultPlaceOfSupplyForBranch(?InventoryBranch $branch): ?string
    {
        if ($branch === null) {
            return null;
        }

        $location = app(StatutoryLocationSeries::class)->resolveFromBranchCode($branch->code);
        if ($location === null) {
            return null;
        }

        $state = config('statutory_invoices.location_series.locations.'.$location.'.state');

        return is_string($state) && trim($state) !== '' ? trim($state) : null;
    }

    private function defaultBillingAddressForBranch(?InventoryBranch $branch): ?string
    {
        if ($branch === null) {
            return null;
        }

        $location = app(StatutoryLocationSeries::class)->resolveFromBranchCode($branch->code);
        if ($location === null) {
            return null;
        }

        $address = config('statutory_invoices.location_series.locations.'.$location.'.address');

        return is_string($address) && trim($address) !== '' ? trim($address) : null;
    }
}
