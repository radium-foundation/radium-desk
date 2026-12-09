<?php

namespace App\Services\Integrations;

use App\Enums\ExternalCustomerCommunicationChannel;
use App\Enums\OutgoingEmailMessageStatus;
use App\Models\ExternalCustomerCommunication;
use App\Models\Order;
use App\Models\OutgoingEmailMessage;
use App\Models\WhatsAppTemplateDispatch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Storefront rows that are not already represented by a Desk email or WhatsApp dispatch.
 * The same window is used by the Customer 360 timeline.
 */
final class ExternalCustomerCommunicationDeskDuplicateMatcher
{
    public function __construct(
        private readonly ExternalCustomerCommunicationOrderReferences $references,
    ) {}

    /**
     * @return Collection<int, ExternalCustomerCommunication>
     */
    public function visibleRows(Order $order): Collection
    {
        $keys = $this->references->forOrder($order);

        if ($keys === []) {
            return collect();
        }

        $rows = ExternalCustomerCommunication::query()
            ->whereIn('order_reference', $keys)
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->get();

        $emails = $this->deskEmails($order);
        $whatsapps = $this->deskWhatsAppDispatches($order);

        return $rows
            ->reject(fn (ExternalCustomerCommunication $row): bool => $this->duplicatesDeskMessage($row, $emails, $whatsapps))
            ->values();
    }

    /**
     * @return Collection<int, OutgoingEmailMessage>
     */
    private function deskEmails(Order $order): Collection
    {
        $order->loadMissing('incidents');
        $incidentIds = $order->incidents->pluck('id')->filter()->values();

        return OutgoingEmailMessage::query()
            ->where('status', OutgoingEmailMessageStatus::Sent)
            ->where(function (Builder $builder) use ($order, $incidentIds): void {
                $builder->where('order_id', $order->id);

                if ($incidentIds->isNotEmpty()) {
                    $builder->orWhereIn('incident_id', $incidentIds);
                }
            })
            ->get(['subject', 'to_email', 'sent_at']);
    }

    /**
     * @return Collection<int, WhatsAppTemplateDispatch>
     */
    private function deskWhatsAppDispatches(Order $order): Collection
    {
        return WhatsAppTemplateDispatch::query()
            ->where('order_id', $order->id)
            ->get([
                'template_key',
                'template_name',
                'template_display_name',
                'customer_phone',
                'dispatched_at',
            ]);
    }

    /**
     * @param  Collection<int, OutgoingEmailMessage>  $emails
     * @param  Collection<int, WhatsAppTemplateDispatch>  $whatsapps
     */
    private function duplicatesDeskMessage(
        ExternalCustomerCommunication $row,
        Collection $emails,
        Collection $whatsapps,
    ): bool {
        $sentAt = $row->sent_at;

        if ($sentAt === null) {
            return false;
        }

        if ($row->channel === ExternalCustomerCommunicationChannel::Email) {
            return $emails->contains(function (OutgoingEmailMessage $message) use ($row, $sentAt): bool {
                if ($message->sent_at === null || abs($message->sent_at->diffInSeconds($sentAt)) > 60) {
                    return false;
                }

                return strcasecmp(trim((string) $message->subject), trim($row->subject_or_template)) === 0
                    && strcasecmp(trim((string) $message->to_email), trim($row->recipient)) === 0;
            });
        }

        return $whatsapps->contains(function (WhatsAppTemplateDispatch $dispatch) use ($row, $sentAt): bool {
            if ($dispatch->dispatched_at === null || abs($dispatch->dispatched_at->diffInSeconds($sentAt)) > 60) {
                return false;
            }

            $subject = trim($row->subject_or_template);
            $nameMatches = false;

            foreach ([
                trim((string) $dispatch->template_display_name),
                trim((string) $dispatch->template_name),
                trim((string) $dispatch->template_key),
            ] as $name) {
                if ($name !== '' && strcasecmp($name, $subject) === 0) {
                    $nameMatches = true;
                    break;
                }
            }

            if (! $nameMatches) {
                return false;
            }

            $phone = trim((string) $dispatch->customer_phone);
            $recipient = trim($row->recipient);

            return $phone === '' || $recipient === '' || strcasecmp($phone, $recipient) === 0;
        });
    }
}
