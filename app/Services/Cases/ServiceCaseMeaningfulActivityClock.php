<?php

namespace App\Services\Cases;

use App\Enums\OutgoingEmailMessageStatus;
use App\Enums\RemarkOrigin;
use App\Enums\WhatsAppTemplateDispatchStatus;
use App\Enums\WhatsAppTemplateTriggerSource;
use App\Models\Incident;
use App\Models\User;
use App\Services\SupportAppointmentBookingWorkflowService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Meaningful human/communication activity for the 7-day idle rule.
 *
 * Counted:
 * - Agent remarks whose metadata origin is explicitly manual.
 * - Outbound WhatsApp template dispatches sent with trigger source manual.
 * - Outbound emails linked to the case, status sent, sent by a non-system user.
 * - Inbound email messages linked to the case by incident_id.
 * - Customer or staff appointment bookings recorded as support_appointment.booked.
 *
 * Not counted:
 * - incidents.updated_at and other bulk/system touches.
 * - System remarks, including close and automation remarks.
 * - WhatsApp dispatches from automation, IRA, scheduler, or webhooks.
 * - Appointment updated_at. Status changes have no actor column, and the only
 *   production writer completes appointments during case close. That signal
 *   cannot be separated from system writes, so it is ignored.
 * - Inbound WhatsApp stored on interakt_messages. Those rows are keyed by
 *   phone number and have no incident foreign key, so they are not used.
 */
class ServiceCaseMeaningfulActivityClock
{
    /**
     * @param  list<int>  $incidentIds
     * @return array<int, Carbon|null>
     */
    public function latestFor(array $incidentIds): array
    {
        $latest = [];

        foreach ($incidentIds as $incidentId) {
            $latest[$incidentId] = null;
        }

        if ($latest === []) {
            return [];
        }

        $ids = array_keys($latest);
        $systemUserId = $this->systemUserId();

        $this->consider($latest, $this->manualRemarkTimes($ids));
        $this->consider($latest, $this->manualWhatsAppTimes($ids));
        $this->consider($latest, $this->outboundEmailTimes($ids, $systemUserId));
        $this->consider($latest, $this->inboundEmailTimes($ids));
        $this->consider($latest, $this->appointmentBookingTimes($ids));

        return $latest;
    }

    public function latestForIncident(Incident $incident): ?Carbon
    {
        return $this->latestFor([(int) $incident->id])[(int) $incident->id] ?? null;
    }

    /**
     * @param  array<int, Carbon|null>  $latest
     * @param  array<int, mixed>  $times
     */
    private function consider(array &$latest, array $times): void
    {
        foreach ($times as $incidentId => $at) {
            if ($at === null || ! array_key_exists((int) $incidentId, $latest)) {
                continue;
            }

            $parsed = $at instanceof Carbon ? $at : Carbon::parse((string) $at);

            if ($latest[(int) $incidentId] === null || $parsed->gt($latest[(int) $incidentId])) {
                $latest[(int) $incidentId] = $parsed;
            }
        }
    }

    /**
     * @param  list<int>  $incidentIds
     * @return array<int, mixed>
     */
    private function manualRemarkTimes(array $incidentIds): array
    {
        return DB::table('remarks')
            ->select('remarkable_id', DB::raw('MAX(created_at) as activity_at'))
            ->where('remarkable_type', (new Incident)->getMorphClass())
            ->whereIn('remarkable_id', $incidentIds)
            ->where('metadata->origin', RemarkOrigin::Manual->value)
            ->groupBy('remarkable_id')
            ->pluck('activity_at', 'remarkable_id')
            ->all();
    }

    /**
     * @param  list<int>  $incidentIds
     * @return array<int, mixed>
     */
    private function manualWhatsAppTimes(array $incidentIds): array
    {
        return DB::table('whatsapp_template_dispatches')
            ->select('incident_id', DB::raw('MAX(COALESCE(dispatched_at, created_at)) as activity_at'))
            ->whereIn('incident_id', $incidentIds)
            ->where('status', WhatsAppTemplateDispatchStatus::Sent->value)
            ->where('trigger_source', WhatsAppTemplateTriggerSource::Manual->value)
            ->groupBy('incident_id')
            ->pluck('activity_at', 'incident_id')
            ->all();
    }

    /**
     * @param  list<int>  $incidentIds
     * @return array<int, mixed>
     */
    private function outboundEmailTimes(array $incidentIds, ?int $systemUserId): array
    {
        $query = DB::table('outgoing_email_messages')
            ->select('incident_id', DB::raw('MAX(COALESCE(sent_at, created_at)) as activity_at'))
            ->whereIn('incident_id', $incidentIds)
            ->where('status', OutgoingEmailMessageStatus::Sent->value)
            ->whereNotNull('sent_by_user_id');

        if ($systemUserId !== null) {
            $query->where('sent_by_user_id', '!=', $systemUserId);
        }

        return $query
            ->groupBy('incident_id')
            ->pluck('activity_at', 'incident_id')
            ->all();
    }

    /**
     * @param  list<int>  $incidentIds
     * @return array<int, mixed>
     */
    private function inboundEmailTimes(array $incidentIds): array
    {
        return DB::table('incoming_email_messages')
            ->select('incident_id', DB::raw('MAX(COALESCE(received_at, created_at)) as activity_at'))
            ->whereIn('incident_id', $incidentIds)
            ->groupBy('incident_id')
            ->pluck('activity_at', 'incident_id')
            ->all();
    }

    /**
     * @param  list<int>  $incidentIds
     * @return array<int, mixed>
     */
    private function appointmentBookingTimes(array $incidentIds): array
    {
        return DB::table('audit_logs')
            ->select('auditable_id', DB::raw('MAX(created_at) as activity_at'))
            ->where('auditable_type', (new Incident)->getMorphClass())
            ->whereIn('auditable_id', $incidentIds)
            ->where('event', SupportAppointmentBookingWorkflowService::EVENT_APPOINTMENT_BOOKED)
            ->groupBy('auditable_id')
            ->pluck('activity_at', 'auditable_id')
            ->all();
    }

    private function systemUserId(): ?int
    {
        $email = (string) config('cashfree.system_user_email');

        if ($email === '') {
            return null;
        }

        $id = User::query()->where('email', $email)->value('id');

        return $id === null ? null : (int) $id;
    }
}
