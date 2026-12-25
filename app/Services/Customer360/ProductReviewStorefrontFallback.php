<?php

namespace App\Services\Customer360;

use App\Models\CommerceOrder;
use App\Models\CommerceOrderItem;
use App\Models\Order;
use Illuminate\Support\Str;

final class ProductReviewStorefrontFallback
{
    public function __construct(
        private readonly ProductReviewLinkAllowlist $allowlist,
    ) {}

    public function applies(Order $order): bool
    {
        $code = strtoupper(trim((string) $order->order_id));
        if (str_starts_with($code, 'RDP')) {
            return true;
        }

        $placedAt = $order->legacy_order_date ?? $order->created_at;
        if ($placedAt === null) {
            return false;
        }

        return $placedAt->lt('2026-12-07 00:00:00');
    }

    /**
     * @return list<array{
     *     product_id: string,
     *     product_name: string,
     *     signed_review_url: ?string,
     *     review_submitted: bool,
     *     rating: ?int
     * }>
     */
    public function products(Order $order): array
    {
        $commerce = CommerceOrder::query()
            ->with('items')
            ->where(function ($query) use ($order): void {
                $query->where('support_order_id', $order->id)
                    ->orWhere('source_order_id', (string) $order->order_id)
                    ->orWhere('source_id', (string) $order->order_id);
            })
            ->orderByDesc('id')
            ->first();

        $products = [];
        if ($commerce !== null) {
            foreach ($commerce->items as $item) {
                $product = $this->productFromItem($item);
                if ($product !== null) {
                    $products[] = $product;
                }
            }
        }

        if ($products === []) {
            $fallback = $this->productFromName(
                trim((string) ($order->product_name ?: $order->device_model ?: 'RadiumBox product')),
                'order-'.$order->id,
            );
            if ($fallback !== null) {
                $products[] = $fallback;
            }
        }

        return $products;
    }

    /**
     * @return array{
     *     product_id: string,
     *     product_name: string,
     *     signed_review_url: ?string,
     *     review_submitted: bool,
     *     rating: ?int
     * }|null
     */
    private function productFromItem(CommerceOrderItem $item): ?array
    {
        $name = trim((string) ($item->description ?: $item->catalog_sku ?: $item->sku ?: 'Product'));
        $id = trim((string) ($item->model_id ?: $item->product_id ?: $item->id));

        return $this->productFromName($name, $id !== '' ? $id : 'item-'.$item->id);
    }

    /**
     * @return array{
     *     product_id: string,
     *     product_name: string,
     *     signed_review_url: ?string,
     *     review_submitted: bool,
     *     rating: ?int
     * }|null
     */
    private function productFromName(string $name, string $productId): ?array
    {
        $slug = $this->slugForName($name);
        $url = $slug !== ''
            ? 'https://radiumbox.com/product/'.$slug
            : 'https://radiumbox.com/';

        if (! $this->allowlist->allows($url) && $url !== 'https://radiumbox.com/') {
            $url = 'https://radiumbox.com/product/'.$slug;
        }

        if (! $this->allowlist->allows($url)) {
            return null;
        }

        return [
            'product_id' => $productId,
            'product_name' => $name !== '' ? $name : 'Product',
            'signed_review_url' => $url,
            'review_submitted' => false,
            'rating' => null,
        ];
    }

    private function slugForName(string $name): string
    {
        $known = [
            'MIS 100' => 'single-iris-scanner-mantra-mis-100-v2',
            'CLEANING KIT' => 'evolis-high-trust-regular-cleaning-kit-for-zenius-primacy-elypso-card-printers',
        ];

        $upper = strtoupper($name);
        foreach ($known as $needle => $slug) {
            if (str_contains($upper, $needle)) {
                return $slug;
            }
        }

        $base = trim(explode(',', $name)[0] ?? $name);
        $base = preg_replace('/\bx\s*\d+\b/i', '', $base) ?? $base;

        return Str::slug($base);
    }
}
