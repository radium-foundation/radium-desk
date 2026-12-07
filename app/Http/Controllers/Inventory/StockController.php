<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\InventoryProduct;
use App\Models\InventoryProductVariant;
use App\Models\InventoryStockBalance;
use App\Services\Inventory\InventoryStockService;
use App\Support\Inventory\InventoryAccess;
use App\Support\Inventory\InventoryBranchScope;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class StockController extends Controller
{
    public const LOW_STOCK_AT_MOST = 10;

    public function __construct(
        private readonly InventoryStockService $stock,
    ) {
        $this->middleware(function ($request, $next) {
            abort_unless(InventoryAccess::allows($request->user()), 403);

            return $next($request);
        });
    }

    public function index(Request $request): View
    {
        $user = $request->user();
        $branches = InventoryBranchScope::allowedBranches($user);
        $filters = [
            'branch_id' => $request->string('branch_id')->trim()->toString(),
            'product_id' => $request->string('product_id')->trim()->toString(),
            'q' => $request->string('q')->trim()->toString(),
        ];

        $summaryRow = $this->filteredBalances($request, $user)
            ->selectRaw('COUNT(*) as sku_count')
            ->selectRaw('COALESCE(SUM(available_qty), 0) as available_total')
            ->selectRaw('COALESCE(SUM(reserved_qty), 0) as reserved_total')
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN available_qty > 0 AND available_qty <= ? THEN 1 ELSE 0 END), 0) as low_stock_count',
                [self::LOW_STOCK_AT_MOST],
            )
            ->first();

        $page = $this->filteredBalances($request, $user)
            ->with(['product.packaging', 'variant', 'branch'])
            ->orderByDesc('available_qty')
            ->orderBy('id')
            ->paginate(40)
            ->withQueryString();

        return view('inventory.stock.index', [
            'balances' => $page,
            'branches' => $branches,
            'filters' => $filters,
            'summary' => [
                'sku_count' => (int) ($summaryRow->sku_count ?? 0),
                'available_total' => (int) ($summaryRow->available_total ?? 0),
                'reserved_total' => (int) ($summaryRow->reserved_total ?? 0),
                'low_stock_count' => (int) ($summaryRow->low_stock_count ?? 0),
            ],
            'lowStockMax' => self::LOW_STOCK_AT_MOST,
            'needsBranchAssignment' => InventoryBranchScope::needsAssignment($user),
            'canStockIn' => InventoryAccess::allowsPermission($user, RolePermissionSeeder::PERMISSION_INVENTORY_STOCK_IN),
            'canAdjust' => InventoryAccess::allowsPermission($user, RolePermissionSeeder::PERMISSION_INVENTORY_STOCK_ADJUST),
            'canReserve' => InventoryAccess::allowsPermission($user, RolePermissionSeeder::PERMISSION_INVENTORY_STOCK_RESERVE),
            'canVerifyPackaging' => InventoryAccess::allowsPermission($user, RolePermissionSeeder::PERMISSION_INVENTORY_PACKAGING_VERIFY),
        ]);
    }

    /**
     * @return Builder<InventoryStockBalance>
     */
    private function filteredBalances(Request $request, mixed $user): Builder
    {
        $search = $request->string('q')->trim()->toString();

        return InventoryBranchScope::constrain(InventoryStockBalance::query(), $user)
            ->when($request->filled('branch_id'), function ($query) use ($request, $user): void {
                $branch = InventoryBranchScope::requireBranchId($request->integer('branch_id'), $user);
                $query->where('branch_id', $branch->id);
            })
            ->when($request->filled('product_id'), fn ($query) => $query->where('product_id', $request->integer('product_id')))
            ->when($search !== '', function ($query) use ($search): void {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $query->where(function ($inner) use ($like): void {
                    $inner->whereHas('product', function ($product) use ($like): void {
                        $product->where('sku', 'like', $like)
                            ->orWhere('name', 'like', $like);
                    })->orWhereHas('variant', function ($variant) use ($like): void {
                        $variant->where('sku', 'like', $like)
                            ->orWhere('name', 'like', $like);
                    });
                });
            });
    }

    public function create(Request $request): View
    {
        abort_unless(
            InventoryAccess::allowsPermission($request->user(), RolePermissionSeeder::PERMISSION_INVENTORY_STOCK_IN),
            403,
        );

        $products = InventoryProduct::query()->with('variants')->where('is_active', true)->orderBy('name')->get();

        return view('inventory.stock.create', [
            'branches' => InventoryBranchScope::allowedBranches($request->user()),
            'products' => $products,
            'productVariantOptions' => $products->map(fn (InventoryProduct $product): array => [
                'id' => $product->id,
                'variants' => $product->variants
                    ->where('is_active', true)
                    ->map(fn ($variant): array => [
                        'id' => $variant->id,
                        'label' => trim($variant->sku.' — '.$variant->name),
                    ])
                    ->values()
                    ->all(),
            ])->values()->all(),
            'needsBranchAssignment' => InventoryBranchScope::needsAssignment($request->user()),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(
            InventoryAccess::allowsPermission($request->user(), RolePermissionSeeder::PERMISSION_INVENTORY_STOCK_IN),
            403,
        );

        $data = $request->validate([
            'branch_id' => ['required', 'exists:inventory_branches,id'],
            'product_id' => ['required', 'exists:inventory_products,id'],
            'variant_id' => ['nullable', 'exists:inventory_product_variants,id'],
            'qty' => ['nullable', 'integer', 'min:1'],
            'serials' => ['nullable', 'string'],
            'batch_code' => ['nullable', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $branch = InventoryBranchScope::requireBranchId($data['branch_id'], $request->user());
        $product = InventoryProduct::query()->with('variants')->findOrFail($data['product_id']);
        $variant = ! empty($data['variant_id'])
            ? InventoryProductVariant::query()->findOrFail($data['variant_id'])
            : null;

        if ($variant !== null && (int) $variant->product_id !== (int) $product->id) {
            throw ValidationException::withMessages([
                'variant_id' => 'That variant does not belong to the selected product.',
            ]);
        }

        if ($variant === null && $product->variants->where('is_active', true)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'variant_id' => 'Select a variant. POS sells child SKUs separately from the parent product.',
            ]);
        }

        if ($product->is_serialized) {
            $this->stock->stockInSerialized(
                product: $product,
                branch: $branch,
                serials: $data['serials'] ?? '',
                actor: $request->user(),
                variant: $variant,
                batchCode: $data['batch_code'] ?? null,
                notes: $data['notes'] ?? null,
            );
        } else {
            $this->stock->stockInQuantity(
                product: $product,
                branch: $branch,
                qty: (int) ($data['qty'] ?? 0),
                actor: $request->user(),
                variant: $variant,
                notes: $data['notes'] ?? null,
            );
        }

        return redirect()->route('inventory.stock.index')->with('status', 'Stock received.');
    }
}
