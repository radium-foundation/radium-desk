<?php

namespace App\Services\OutgoingEmail;

use App\Models\Incident;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class OutgoingEmailComposeGate
{
    /**
     * A new outbound email for a Service Case that has no inbound message to reply to.
     *
     * @return array{allowed: bool, reason: ?string, to_email: ?string, mailbox: ?string}
     */
    public function evaluate(User $user, Incident $incident): array
    {
        if (! (bool) config('inbound_email.reply.enabled')) {
            return $this->deny('reply_disabled');
        }

        if (! $user->can('email.reply') && ! $this->isAssignedOwner($user, $incident)) {
            return $this->deny('missing_permission');
        }

        $mailbox = $this->mailbox();

        if ($mailbox === '') {
            return $this->deny('mailbox_not_enabled');
        }

        $incident->loadMissing('order');
        $toEmail = strtolower(trim((string) ($incident->order?->customer_email ?? '')));

        if ($toEmail === '' || filter_var($toEmail, FILTER_VALIDATE_EMAIL) === false) {
            return $this->deny('missing_customer_email');
        }

        if (Gate::forUser($user)->denies('view', $incident)) {
            return $this->deny('cannot_view_incident');
        }

        return [
            'allowed' => true,
            'reason' => null,
            'to_email' => $toEmail,
            'mailbox' => $mailbox,
        ];
    }

    /**
     * @return array{allowed: bool, reason: ?string, to_email: ?string, mailbox: ?string}
     */
    private function deny(string $reason): array
    {
        return [
            'allowed' => false,
            'reason' => $reason,
            'to_email' => null,
            'mailbox' => null,
        ];
    }

    private function mailbox(): string
    {
        $mailboxes = config('inbound_email.reply.mailboxes', []);

        if (! is_array($mailboxes)) {
            return '';
        }

        foreach ($mailboxes as $mailbox) {
            $mailbox = strtolower(trim((string) $mailbox));

            if ($mailbox !== '' && filter_var($mailbox, FILTER_VALIDATE_EMAIL)) {
                return $mailbox;
            }
        }

        return '';
    }

    private function isAssignedOwner(User $user, Incident $incident): bool
    {
        if ($incident->assigned_to_user_id === null) {
            return false;
        }

        return (int) $incident->assigned_to_user_id === (int) $user->id;
    }
}
