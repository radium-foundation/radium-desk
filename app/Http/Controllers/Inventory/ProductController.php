<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\DeviceModel;
use App\Models\InventoryProduct;
use App\Services\Inventory\CatalogPriceSyncService;
use App\Services\Inventory\InventoryAvailabilitySyncService;
use App\Services\StatutoryInvoice\EInvoiceUqcMapper;
use App\Support\Inventory\InventoryAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ProductController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            abort_unless(
                InventoryAccess::allowsPermission(
                    $request->user(),
                    RolePermissionSeeder::PERMISSION_INVENTORY_PRODUCTS_MANAGE,
                ),
                403,
            );

            return $next($request);
        });
    }

    public function index(Request $request): View
    {
        $search = $request->string('q')->trim()->toString();

        $products = InventoryProduct::query()
            ->with('deviceModel')
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($inner) use ($search) {
                    $inner->where('sku', 'like', '%'.$search.'%')
                        ->orWhere('name', 'like', '%'.$search.'%');
                });
            })
            ->orderBy('name')
            ->paginate(30)
            ->withQueryString();

        return view('inventory.products.index', [
            'products' => $products,
            'filters' => $request->only(['q']),
        ]);
    }

    public function create(): View
    {
        return view('inventory.products.create', $this->formOptions());
    }

    public function store(Request $request): RedirectResponse
    {
        $product = InventoryProduct::query()->create($this->validated($request));
        $this->syncVariants($request, $product);

        return redirect()->route('inventory.products.edit', $product)->with('status', 'Product created.');
    }

    public function edit(InventoryProduct $product): View
    {
        $product->load('variants');

        return view('inventory.products.edit', array_merge($this->formOptions(), [
            'product' => $product,
            'catalogPriceSync' => app(CatalogPriceSyncService::class)->latestLogFor($product),
            'catalogPriceSyncEnabled' => (bool) config('radiumbox.catalog_price_sync.enabled'),
        ]));
    }

    public function update(Request $request, InventoryProduct $product): RedirectResponse
    {
        $product->update($this->validated($request, $product->id));
        $this->syncVariants($request, $product);

        $fresh = $product->fresh();
        app(CatalogPriceSyncService::class)->dispatchIfEligible($fresh);
        app(InventoryAvailabilitySyncService::class)->dispatchIfEligible($fresh);

        return redirect()->route('inventory.products.edit', $product)->with('status', 'Product updated.');
    }

    public function retryStorefrontSync(InventoryProduct $product): RedirectResponse
    {
        app(CatalogPriceSyncService::class)->retry($product);

        return redirect()
            ->route('inventory.products.edit', $product)
            ->with('status', 'Storefront price sync queued.');
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        return [
            'deviceModels' => DeviceModel::query()->orderBy('display_order')->orderBy('name')->get(),
            'uqcCodes' => EInvoiceUqcMapper::codes(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?int $ignoreId = null): array
    {
        $unique = 'unique:inventory_products,sku';
        if ($ignoreId !== null) {
            $unique .= ','.$ignoreId;
        }

        $uqc = is_string($request->input('uqc')) ? strtoupper(trim($request->input('uqc'))) : '';
        $merge = ['uqc' => $uqc === '' ? null : $uqc];
        if ($request->exists('reorder_level') && ($request->input('reorder_level') === '' || $request->input('reorder_level') === null)) {
            $merge['reorder_level'] = null;
        }
        if ($request->exists('mrp')) {
            $merge['mrp'] = $this->normalizedMrpInput($request->input('mrp'));
        }
        $request->merge($merge);

        $data = $request->validate([
            'sku' => ['required', 'string', 'max:64', $unique],
            'name' => ['required', 'string', 'max:160'],
            'hsn_code' => ['nullable', 'string', 'max:16'],
            'uqc' => ['nullable', 'string', Rule::in(EInvoiceUqcMapper::codes())],
            'gst_percentage' => ['required', 'numeric', 'min:0', 'max:100'],
            'unit_price' => ['required', 'numeric', 'min:0'],
            'mrp' => [
                'nullable',
                'numeric',
                'min:0',
                function (string $attribute, mixed $value, \Closure $fail) use ($request): void {
                    if ($value === null || $value === '' || ! is_numeric($value) || round((float) $value, 2) <= 0) {
                        return;
                    }

                    $unitPrice = round((float) $request->input('unit_price'), 2);
                    if (round((float) $value, 2) <= $unitPrice) {
                        $fail('MRP must be higher than Unit Price.');
                    }
                },
            ],
            'reorder_level' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'device_model_id' => ['nullable', 'exists:device_models,id'],
            'is_serialized' => ['sometimes', 'boolean'],
            'tracks_batch' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'sell_on_radiumbox' => ['sometimes', 'boolean'],
            'rd_service_available' => ['sometimes', 'boolean'],
            'amc_available' => ['sometimes', 'boolean'],
        ]);

        $data['sku'] = strtoupper($data['sku']);
        $data['uqc'] = isset($data['uqc']) && is_string($data['uqc']) && $data['uqc'] !== ''
            ? $data['uqc']
            : null;
        if (array_key_exists('mrp', $data) && $data['mrp'] !== null) {
            $data['mrp'] = round((float) $data['mrp'], 2);
        }
        $data['is_serialized'] = $request->boolean('is_serialized');
        $data['tracks_batch'] = $request->boolean('tracks_batch');
        $data['is_active'] = $request->boolean('is_active');
        $data['sell_on_radiumbox'] = $request->boolean('sell_on_radiumbox');
        $data['rd_service_available'] = $request->boolean('rd_service_available');
        $data['amc_available'] = $request->boolean('amc_available');

        return $data;
    }

    private function normalizedMrpInput(mixed $raw): mixed
    {
        if (is_string($raw)) {
            $raw = trim($raw);
        }

        if ($raw === '' || $raw === null) {
            return null;
        }

        if (is_numeric($raw) && round((float) $raw, 2) <= 0) {
            return null;
        }

        return $raw;
    }

    private function syncVariants(Request $request, InventoryProduct $product): void
    {
        $rows = $request->input('variants', []);
        if (! is_array($rows)) {
            return;
        }

        foreach ($rows as $row) {
            $sku = strtoupper(trim((string) ($row['sku'] ?? '')));
            $name = trim((string) ($row['name'] ?? ''));
            if ($sku === '' || $name === '') {
                continue;
            }

            $product->variants()->updateOrCreate(
                ['sku' => $sku],
                [
                    'name' => $name,
                    'unit_price' => $row['unit_price'] !== '' && $row['unit_price'] !== null
                        ? $row['unit_price']
                        : null,
                    'is_active' => ! empty($row['is_active']),
                ],
            );
        }
    }
}
