<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class AcplLowBalanceNotification extends Notification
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
            'title' => 'ACPL Balance Low (₹'.$balanceLabel.')',
            'message' => 'Current Startek ACPL wallet balance is ₹'.$balanceLabel.' (below ₹'.$thresholdLabel.' threshold).',
            'url' => route('oem.startek.wallet'),
        ];
    }
}