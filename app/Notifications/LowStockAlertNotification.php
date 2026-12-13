<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class LowStockAlertNotification extends Notification
{
    use Queueable;

    /**
     * @param  list<array{sku: string, name: string, qty: int}>  $items
     */
    public function __construct(
        private readonly array $items,
        private readonly int $threshold,
        private readonly string $dedupeKey = '',
    ) {}

    public function dedupeKey(): string
    {
        if ($this->dedupeKey !== '') {
            return $this->dedupeKey;
        }

        $sku = (string) ($this->items[0]['sku'] ?? 'aggregate');

        return 'low-stock:'.$sku;
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $count = count($this->items);
        $preview = collect($this->items)
            ->take(3)
            ->map(fn (array $item): string => $item['sku'].' ('.$item['qty'].')')
            ->implode(', ');

        $remaining = $count - min(3, $count);
        if ($remaining > 0) {
            $preview .= ' +'.$remaining.' more';
        }

        return [
            'title' => $count === 1
                ? 'Low Stock: '.(string) ($this->items[0]['sku'] ?? 'SKU')
                : 'Low Stock Alert ('.$count.' items)',
            'message' => $preview,
            'url' => route('inventory.stock.index'),
            'low_stock_threshold' => $this->threshold,
            'dedupe_key' => $this->dedupeKey(),
        ];
    }
}
