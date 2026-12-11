<?php

namespace App\Services\Inbox;

use App\Models\BonvoiceCallEvent;
use App\Models\Incident;
use App\Models\Order;
use App\Models\OutgoingEmailMessage;
use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Services\Bonvoice\BonvoiceAgentResolver;
use App\Services\Bonvoice\BonvoiceCustomerCallService;
use App\Services\WhatsAppCloud\WhatsAppCloudPhoneNormalizer;
use App\Support\BonvoiceCallStatuses;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class CustomerLastInteractedAgentResolver
{
    public function __construct(
        private readonly BonvoiceCustomerCallService $bonvoiceCustomerCallService,
        private readonly BonvoiceAgentResolver $bonvoiceAgentResolver,
        private readonly WhatsAppCloudPhoneNormalizer $phoneNormalizer,
    ) {}

    /**
     * @param  callable(User): bool  $isEligibleAgent
     */
    public function resolve(
        ?string $customerPhone,
        ?string $customerEmail,
        callable $isEligibleAgent,
    ): ?User {
        $bestUser = null;
        $bestAt = null;

        foreach ($this->ivrInteractions($customerPhone, $isEligibleAgent) as $row) {
            $this->consider($row['user'], $row['at'], $bestUser, $bestAt);
        }

        foreach ($this->caseAndOrderInteractions($customerPhone, $customerEmail, $isEligibleAgent) as $row) {
            $this->consider($row['user'], $row['at'], $bestUser, $bestAt);
        }

        foreach ($this->whatsappReplyInteractions($customerPhone, $isEligibleAgent) as $row) {
            $this->consider($row['user'], $row['at'], $bestUser, $bestAt);
        }

        foreach ($this->emailReplyInteractions($customerEmail, $customerPhone, $isEligibleAgent) as $row) {
            $this->consider($row['user'], $row['at'], $bestUser, $bestAt);
        }

        return $bestUser;
    }

    /**
     * @param  callable(User): bool  $isEligibleAgent
     * @return list<array{user: User, at: Carbon}>
     */
    private function ivrInteractions(?string $customerPhone, callable $isEligibleAgent): array
    {
        if (! filled($customerPhone)) {
            return [];
        }

        $rows = [];
        foreach ($this->bonvoiceCustomerCallService->dedupedCallsForCustomer($customerPhone) as $call) {
            if (! $call instanceof BonvoiceCallEvent) {
                continue;
            }

            if (! BonvoiceCallStatuses::isAnsweredCall($call->status, $call->call_type)) {
                continue;
            }

            $agent = $this->bonvoiceAgentResolver->resolveUserForCall($call);
            if ($agent === null || ! $isEligibleAgent($agent)) {
                continue;
            }

            $at = $call->started_at ?? $call->updated_at;
            if ($at === null) {
                continue;
            }

            $rows[] = ['user' => $agent, 'at' => $at instanceof Carbon ? $at : Carbon::parse($at)];
        }

        return $rows;
    }

    /**
     * @param  callable(User): bool  $isEligibleAgent
     * @return list<array{user: User, at: Carbon}>
     */
    private function caseAndOrderInteractions(?string $customerPhone, ?string $customerEmail, callable $isEligibleAgent): array
    {
        $orderIds = $this->matchingOrderIds($customerPhone, $customerEmail);
        if ($orderIds === []) {
            return [];
        }

        $rows = [];
        $incidents = Incident::query()
            ->with(['assignee', 'updater'])
            ->whereIn('order_id', $orderIds)
            ->orderByDesc('updated_at')
            ->limit(40)
            ->get();

        foreach ($incidents as $incident) {
            foreach ([$incident->assignee, $incident->updater] as $user) {
                if (! $user instanceof User || ! $isEligibleAgent($user)) {
                    continue;
                }

                $at = $incident->updated_at ?? $incident->created_at;
                if ($at === null) {
                    continue;
                }

                $rows[] = ['user' => $user, 'at' => $at instanceof Carbon ? $at : Carbon::parse($at)];
            }
        }

        $orders = Order::query()
            ->whereIn('id', $orderIds)
            ->orderByDesc('updated_at')
            ->limit(20)
            ->get(['id', 'created_by', 'updated_at', 'created_at']);

        foreach ($orders as $order) {
            $creator = $order->created_by !== null ? User::query()->find($order->created_by) : null;
            if ($creator instanceof User && $isEligibleAgent($creator)) {
                $at = $order->created_at;
                if ($at !== null) {
                    $rows[] = ['user' => $creator, 'at' => $at instanceof Carbon ? $at : Carbon::parse($at)];
                }
            }
        }

        return $rows;
    }

    /**
     * @return list<int>
     */
    private function matchingOrderIds(?string $customerPhone, ?string $customerEmail): array
    {
        $query = Order::query()->select('id');

        $phone = filled($customerPhone) ? preg_replace('/\D+/', '', $customerPhone) : '';
        $email = filled($customerEmail) ? strtolower(trim($customerEmail)) : '';

        if ($phone === '' && $email === '') {
            return [];
        }

        $query->where(function (Builder $inner) use ($phone, $email): void {
            if ($phone !== '') {
                $inner->orWhereRaw("REPLACE(REPLACE(REPLACE(customer_phone, '+', ''), '-', ''), ' ', '') LIKE ?", ['%'.$phone.'%']);
            }
            if ($email !== '') {
                $inner->orWhereRaw('LOWER(customer_email) = ?', [$email]);
            }
        });

        return $query->limit(50)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * @param  callable(User): bool  $isEligibleAgent
     * @return list<array{user: User, at: Carbon}>
     */
    private function whatsappReplyInteractions(?string $customerPhone, callable $isEligibleAgent): array
    {
        if (! filled($customerPhone)) {
            return [];
        }

        $digits = preg_replace('/\D+/', '', $customerPhone) ?? '';
        if ($digits === '') {
            return [];
        }

        $rows = [];
        $messages = WhatsAppCloudMessage::query()
            ->with('sender')
            ->where('direction', 'outbound')
            ->where('is_auto_reply', false)
            ->whereNotNull('sent_by_user_id')
            ->where(function (Builder $inner) use ($digits): void {
                $inner->where('customer_phone', 'like', '%'.$digits.'%')
                    ->orWhere('wa_id', 'like', '%'.$digits.'%');
            })
            ->orderByDesc('created_at')
            ->limit(25)
            ->get();

        foreach ($messages as $message) {
            $user = $message->sender;
            if (! $user instanceof User || ! $isEligibleAgent($user) || $message->created_at === null) {
                continue;
            }

            $rows[] = ['user' => $user, 'at' => $message->created_at];
        }

        return $rows;
    }

    /**
     * @param  callable(User): bool  $isEligibleAgent
     * @return list<array{user: User, at: Carbon}>
     */
    private function emailReplyInteractions(?string $customerEmail, ?string $customerPhone, callable $isEligibleAgent): array
    {
        $email = filled($customerEmail) ? strtolower(trim($customerEmail)) : '';
        $rows = [];

        if ($email !== '') {
            $outbound = OutgoingEmailMessage::query()
                ->with('sentBy')
                ->whereNotNull('sent_at')
                ->whereNotNull('sent_by_user_id')
                ->where(function (Builder $inner) use ($email): void {
                    $inner->whereRaw('LOWER(to_email) = ?', [$email]);
                })
                ->orderByDesc('sent_at')
                ->limit(25)
                ->get();

            foreach ($outbound as $message) {
                $user = $message->sentBy;
                if (! $user instanceof User || ! $isEligibleAgent($user) || $message->sent_at === null) {
                    continue;
                }

                $rows[] = ['user' => $user, 'at' => $message->sent_at];
            }
        }

        if ($email === '' && filled($customerPhone)) {
            $orderEmails = Order::query()
                ->whereRaw("REPLACE(REPLACE(REPLACE(customer_phone, '+', ''), '-', ''), ' ', '') LIKE ?", ['%'.preg_replace('/\D+/', '', $customerPhone).'%'])
                ->whereNotNull('customer_email')
                ->pluck('customer_email')
                ->map(fn ($value): string => strtolower(trim((string) $value)))
                ->filter()
                ->unique()
                ->take(5);

            foreach ($orderEmails as $mappedEmail) {
                foreach ($this->emailReplyInteractions($mappedEmail, null, $isEligibleAgent) as $row) {
                    $rows[] = $row;
                }
            }
        }

        return $rows;
    }

    private function consider(User $user, Carbon $at, ?User &$bestUser, ?Carbon &$bestAt): void
    {
        if ($bestAt === null || $at->greaterThan($bestAt)) {
            $bestUser = $user;
            $bestAt = $at;
        }
    }
}