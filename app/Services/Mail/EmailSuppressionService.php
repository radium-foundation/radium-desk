<?php

namespace App\Services\Mail;

use App\Models\EmailSuppression;
use Illuminate\Support\Carbon;

final class EmailSuppressionService
{
    public function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    public function isInternalEmail(string $email): bool
    {
        return str_ends_with($this->normalizeEmail($email), '@radiumbox.com');
    }

    public function isExemptRecipient(string $email): bool
    {
        return $this->isInternalEmail($email);
    }

    public function isMailboxFullDiagnostic(?string $diagnostic): bool
    {
        if ($diagnostic === null || trim($diagnostic) === '') {
            return false;
        }

        $haystack = strtolower($diagnostic);
        $markers = ['4.2.2', '5.2.2', 'out of storage', 'over quota', 'mailbox full', 'quota exceeded'];
        foreach ($markers as $marker) {
            if (str_contains($haystack, $marker)) {
                return true;
            }
        }

        return false;
    }

    /**
     * ZeptoMail rejected the send due to a ZeptoMail-side suppression rule (e.g. suppressed domain),
     * not an SMTP mailbox-not-found hard bounce.
     */
    public function isZeptomailRecipientSuppressionDiagnostic(?string $diagnostic): bool
    {
        if ($diagnostic === null || trim($diagnostic) === '') {
            return false;
        }

        $haystack = strtolower($diagnostic);

        return str_contains($haystack, '554 5.1.8')
            && str_contains($haystack, 'suppressed');
    }

    public function findActiveSuppression(string $email): ?EmailSuppression
    {
        $normalized = $this->normalizeEmail($email);
        if ($normalized === '' || $this->isExemptRecipient($normalized)) {
            return null;
        }

        $row = EmailSuppression::query()
            ->where('email', $normalized)
            ->active()
            ->first();

        if ($row === null) {
            return null;
        }

        if ($row->reason !== EmailSuppression::REASON_SOFT_BOUNCE_MAILBOX_FULL) {
            return $row;
        }

        if (! (bool) config('mail.soft_bounce_cooldown_enabled', true)) {
            return null;
        }

        $suppressedAt = $row->suppressed_at;
        if ($suppressedAt === null) {
            return $row;
        }

        $expiresAt = $suppressedAt->copy()->addDays((int) config('mail.soft_bounce_cooldown_days', 14));
        if (now()->greaterThanOrEqualTo($expiresAt)) {
            $row->released_at = now();
            $row->save();

            return null;
        }

        return $row;
    }

    public function recordSoftBounceMailboxFullFromWebhook(string $email, ?string $diagnostic, ?Carbon $suppressedAt = null): void
    {
        $normalized = $this->normalizeEmail($email);
        if ($normalized === '' || $this->isExemptRecipient($normalized)) {
            return;
        }

        if (! (bool) config('mail.soft_bounce_cooldown_enabled', true)) {
            return;
        }

        if (! $this->isMailboxFullDiagnostic($diagnostic)) {
            return;
        }

        $suppressedAt = $suppressedAt ?? now();

        $active = EmailSuppression::query()
            ->where('email', $normalized)
            ->active()
            ->first();

        if ($active !== null && $this->isPermanentSuppressionReason($active->reason)) {
            return;
        }

        if ($active !== null && $active->reason === EmailSuppression::REASON_SOFT_BOUNCE_MAILBOX_FULL) {
            $active->diagnostic = $diagnostic;
            $active->suppressed_at = $suppressedAt;
            $active->source = EmailSuppression::SOURCE_ZEPTOMAIL_WEBHOOK;
            $active->save();

            return;
        }

        EmailSuppression::query()->updateOrCreate(
            ['email' => $normalized],
            [
                'reason' => EmailSuppression::REASON_SOFT_BOUNCE_MAILBOX_FULL,
                'diagnostic' => $diagnostic,
                'source' => EmailSuppression::SOURCE_ZEPTOMAIL_WEBHOOK,
                'suppressed_at' => $suppressedAt,
                'released_at' => null,
                'released_by' => null,
            ],
        );
    }

    public function releaseTemporarySoftBounceIfActive(string $email): void
    {
        $normalized = $this->normalizeEmail($email);
        if ($normalized === '') {
            return;
        }

        $row = EmailSuppression::query()
            ->where('email', $normalized)
            ->active()
            ->first();

        if ($row === null || $row->reason !== EmailSuppression::REASON_SOFT_BOUNCE_MAILBOX_FULL) {
            return;
        }

        $row->released_at = now();
        $row->save();
    }

    public function recordHardBounceFromWebhook(string $email, ?string $diagnostic, ?Carbon $suppressedAt = null): void
    {
        $normalized = $this->normalizeEmail($email);
        if ($normalized === '' || $this->isInternalEmail($normalized)) {
            return;
        }

        if ($this->isZeptomailRecipientSuppressionDiagnostic($diagnostic)) {
            $alreadyActive = EmailSuppression::query()
                ->where('email', $normalized)
                ->active()
                ->exists();

            if (! $alreadyActive) {
                return;
            }
        }

        $this->upsertActiveSuppression(
            email: $normalized,
            reason: EmailSuppression::REASON_HARD_BOUNCE,
            diagnostic: $diagnostic,
            source: EmailSuppression::SOURCE_ZEPTOMAIL_WEBHOOK,
            suppressedAt: $suppressedAt ?? now(),
        );
    }

    public function recordNxdomainSuppression(string $email, ?string $diagnostic = null): EmailSuppression
    {
        $normalized = $this->normalizeEmail($email);

        return $this->upsertActiveSuppression(
            email: $normalized,
            reason: EmailSuppression::REASON_NXDOMAIN,
            diagnostic: $diagnostic,
            source: EmailSuppression::SOURCE_MX_GUARD,
            suppressedAt: now(),
        );
    }

    public function upsertFromZohoCsvRow(string $email, ?string $category, ?string $description, ?Carbon $modifiedAt): EmailSuppression
    {
        $normalized = $this->normalizeEmail($email);
        $diagnostic = trim(implode(' | ', array_filter([
            $category !== null && $category !== '' ? 'category: '.$category : null,
            $description,
        ])));

        return $this->upsertActiveSuppression(
            email: $normalized,
            reason: EmailSuppression::REASON_ZOHO_IMPORT,
            diagnostic: $diagnostic !== '' ? $diagnostic : null,
            source: EmailSuppression::SOURCE_ZOHO_CSV,
            suppressedAt: $modifiedAt ?? now(),
        );
    }

    public function upsertFromZeptomailBackfill(string $email, ?string $diagnostic, ?Carbon $suppressedAt): EmailSuppression
    {
        return $this->upsertActiveSuppression(
            email: $this->normalizeEmail($email),
            reason: EmailSuppression::REASON_HARD_BOUNCE,
            diagnostic: $diagnostic,
            source: EmailSuppression::SOURCE_ZEPTOMAIL_BACKFILL,
            suppressedAt: $suppressedAt ?? now(),
        );
    }

    public function release(string $email, ?int $releasedBy = null): bool
    {
        $normalized = $this->normalizeEmail($email);
        $row = EmailSuppression::query()->where('email', $normalized)->active()->first();
        if ($row === null) {
            return false;
        }

        $row->released_at = now();
        $row->released_by = $releasedBy;
        $row->save();

        return true;
    }

    public function recordBlock(EmailSuppression $suppression): void
    {
        $suppression->increment('hit_count');
        $suppression->forceFill(['last_blocked_at' => now()])->save();
    }

    private function isPermanentSuppressionReason(string $reason): bool
    {
        return in_array($reason, [
            EmailSuppression::REASON_HARD_BOUNCE,
            EmailSuppression::REASON_NXDOMAIN,
            EmailSuppression::REASON_ZOHO_IMPORT,
            EmailSuppression::REASON_MANUAL,
        ], true);
    }

    private function upsertActiveSuppression(
        string $email,
        string $reason,
        ?string $diagnostic,
        string $source,
        Carbon $suppressedAt,
    ): EmailSuppression {
        /** @var EmailSuppression $row */
        $row = EmailSuppression::query()->updateOrCreate(
            ['email' => $email],
            [
                'reason' => $reason,
                'diagnostic' => $diagnostic,
                'source' => $source,
                'suppressed_at' => $suppressedAt,
                'released_at' => null,
                'released_by' => null,
            ],
        );

        return $row->fresh() ?? $row;
    }
}