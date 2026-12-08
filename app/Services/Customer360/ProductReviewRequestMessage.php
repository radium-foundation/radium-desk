<?php

namespace App\Services\Customer360;

final class ProductReviewRequestMessage
{
    public static function forProduct(string $productName, string $orderCode, string $reviewUrl): string
    {
        $product = trim($productName) !== '' ? trim($productName) : 'your product';
        $order = trim($orderCode);

        return "Hello, thank you for your order {$order}. If you have a moment, please share your honest feedback on {$product} — the device quality, genuineness, and how it has been working for you.\n{$reviewUrl}";
    }

    public static function forGoogle(string $reviewUrl): string
    {
        return "Hello, if you would like to share honest feedback about your experience with Radium, you can do so here:\n{$reviewUrl}";
    }

    public static function isPolicySafe(string $message): bool
    {
        return preg_match(
            '/5\s*-?\s*stars?|five[\s-]*stars?|discount|cashback|cash\s*back|incentive|coupon|promo(?:tional)?\s*code|free\s+gift/i',
            $message,
        ) !== 1;
    }
}
