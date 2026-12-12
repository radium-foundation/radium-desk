<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class ShiprocketLowBalanceNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly float $balance,
        private readonly float $threshold,
    ) {}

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
        $balanceLabel = number_format($this->balance, 2);
        $thresholdLabel = number_format($this->threshold, 0);

        return [
            'title' => 'Shiprocket Balance Low (₹'.$balanceLabel.')',
            'message' => 'Current Shiprocket wallet balance is ₹'.$balanceLabel.' (below ₹'.$thresholdLabel.' threshold).',
            'url' => route('dashboard'),
        ];
    }
}