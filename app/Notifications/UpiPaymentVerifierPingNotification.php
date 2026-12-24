<?php

namespace App\Notifications;

use App\Models\UpiPaymentRequest;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class UpiPaymentVerifierPingNotification extends Notification
{
    use Queueable;

    public const TYPE = 'upi.payment_verifier_ping';

    public function __construct(
        private readonly UpiPaymentRequest $request,
        private readonly User $agent,
        private readonly string $utrHint,
        private readonly string $note,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $channels = ['database'];

        if (config('todos.telegram_enabled', false)) {
            $channels[] = 'user-telegram';
        }

        return $channels;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $url = route('pos.upi.customer-requests.show', $this->request);
        $orderLabel = $this->request->order?->order_id;

        return [
            'type' => self::TYPE,
            'title' => 'Customer paid — verify UPI',
            'message' => $this->request->public_ref.' · ₹'.$this->request->amount,
            'url' => $url,
            'upi_payment_request_id' => $this->request->id,
            'public_ref' => $this->request->public_ref,
            'customer_name' => $this->request->customer_name,
            'customer_phone' => $this->request->customer_phone,
            'amount' => (string) $this->request->amount,
            'order_id' => $orderLabel,
            'agent_name' => $this->agent->name,
            'utr_hint' => $this->utrHint !== '' ? $this->utrHint : null,
            'note' => $this->note !== '' ? $this->note : null,
        ];
    }

    public function toUserTelegram(object $notifiable): string
    {
        $lines = [
            'Customer paid — verify UPI',
            $this->request->customer_name.' · '.$this->request->customer_phone,
            '₹'.$this->request->amount.' · '.$this->request->public_ref,
        ];

        if ($this->request->order?->order_id) {
            $lines[] = 'Order '.$this->request->order->order_id;
        }

        $lines[] = 'Agent: '.$this->agent->name;

        if ($this->utrHint !== '') {
            $lines[] = 'UTR hint: '.$this->utrHint;
        }

        if ($this->note !== '') {
            $lines[] = 'Note: '.$this->note;
        }

        $lines[] = route('pos.upi.customer-requests.show', $this->request);

        return implode("\n", $lines);
    }
}
