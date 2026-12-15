<?php

namespace App\Services\OutgoingEmail;

use App\Enums\OutgoingEmailMessageStatus;
use App\Models\Incident;
use App\Models\IncomingEmailMessage;
use App\Models\OutgoingEmailMessage;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\IncomingEmail\Gmail\GmailApiClient;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class OutgoingEmailReplyService
{
    public function __construct(
        private readonly OutgoingEmailReplyGate $replyGate,
        private readonly OutgoingEmailMimeBuilder $mimeBuilder,
        private readonly OutgoingEmailTemplatePreviewService $templatePreviewService,
        private readonly GmailApiClient $gmailApiClient,
        private readonly AuditLogService $auditLogService,
        private readonly OutgoingEmailComposeGate $composeGate,
        private readonly OutgoingEmailInboxSignatureService $inboxSignatureService,
    ) {}

    /**
     * @return array{
     *     can_reply: bool,
     *     reason: ?string,
     *     to_email: ?string,
     *     default_subject: ?string,
     *     mailbox: ?string,
     *     templates: list<array{key: string, label: string}>
     * }
     */
    public function context(User $user, IncomingEmailMessage $message): array
    {
        $gate = $this->replyGate->evaluate($user, $message);

        return [
            'can_reply' => $gate['allowed'],
            'reason' => $gate['reason'],
            'to_email' => $message->from_email,
            'default_subject' => $this->templatePreviewService->defaultReplySubject($message),
            'mailbox' => $message->mailbox,
            'templates' => $gate['allowed']
                ? $this->templatePreviewService->availableTemplates($user)
                : [],
        ];
    }

    /**
     * @return array{subject: string, body_html: string, template_key: string}
     */
    public function previewTemplate(User $user, IncomingEmailMessage $message, string $templateKey): array
    {
        $this->assertCanReply($user, $message);

        return $this->templatePreviewService->preview($message, $templateKey, $user);
    }

    /**
     * Email Inbox composer: preview without IRA linked-case gate (blank + linked templates).
     *
     * @return array{subject: string, body_html: string, template_key: string}
     */
    public function previewTemplateForInbox(User $user, IncomingEmailMessage $message, string $templateKey): array
    {
        $gate = $this->replyGate->evaluateForInbox($user, $message);

        if (! $gate['allowed']) {
            abort(403, 'Email reply is not allowed: '.($gate['reason'] ?? 'denied'));
        }

        return $this->templatePreviewService->previewForInbox($message, $templateKey, $user);
    }

    /**
     * @param  list<UploadedFile>  $uploadedFiles
     */
    public function sendForInbox(
        User $user,
        IncomingEmailMessage $message,
        string $subject,
        string $bodyHtml,
        ?string $templateKey = null,
        array $uploadedFiles = [],
    ): OutgoingEmailMessage {
        $gate = $this->replyGate->evaluateForInbox($user, $message);

        if (! $gate['allowed']) {
            abort(403, 'Email reply is not allowed: '.($gate['reason'] ?? 'denied'));
        }

        $bodyHtml = $this->inboxSignatureService->appendToBodyHtml($bodyHtml, $user);

        return $this->dispatchSend(
            $user,
            $message,
            $subject,
            $bodyHtml,
            $templateKey,
            $uploadedFiles,
        );
    }

    public function send(
        User $user,
        IncomingEmailMessage $message,
        string $subject,
        string $bodyHtml,
        ?string $templateKey = null,
    ): OutgoingEmailMessage {
        $this->assertCanReply($user, $message);

        return $this->dispatchSend($user, $message, $subject, $bodyHtml, $templateKey, []);
    }

    /**
     * @param  list<UploadedFile>  $uploadedFiles
     */
    private function dispatchSend(
        User $user,
        IncomingEmailMessage $message,
        string $subject,
        string $bodyHtml,
        ?string $templateKey,
        array $uploadedFiles,
    ): OutgoingEmailMessage {

        $subject = trim($subject);
        $bodyHtml = trim($bodyHtml);

        if ($subject === '') {
            throw new RuntimeException('Reply subject is required.');
        }

        if ($bodyHtml === '' || trim(strip_tags($bodyHtml)) === '') {
            throw new RuntimeException('Reply body is required.');
        }

        $mailbox = strtolower(trim((string) $message->mailbox));
        $toEmail = strtolower(trim((string) $message->from_email));
        $bodyText = trim(html_entity_decode(strip_tags($bodyHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $preview = Str::limit($bodyText, 280, '…');

        $message->loadMissing('incident');

        [$mimeAttachments, $storedAttachments] = $this->normalizeUploadedAttachments($uploadedFiles);

        $outgoing = OutgoingEmailMessage::query()->create([
            'in_reply_to_incoming_email_message_id' => $message->id,
            'incident_id' => $message->incident_id,
            'order_id' => $message->order_id ?? $message->incident?->order_id,
            'mailbox' => $mailbox,
            'to_email' => $toEmail,
            'subject' => $subject,
            'body_html' => $bodyHtml,
            'body_text' => $bodyText !== '' ? $bodyText : null,
            'preview' => $preview,
            'attachments' => $storedAttachments !== [] ? $storedAttachments : null,
            'thread_id' => $message->thread_id,
            'template_key' => $templateKey !== null && trim($templateKey) !== ''
                ? trim($templateKey)
                : null,
            'sent_by_user_id' => $user->id,
            'status' => OutgoingEmailMessageStatus::Queued,
            'provider' => 'gmail',
        ]);

        try {
            $raw = $this->mimeBuilder->buildRawBase64Url(
                fromEmail: $mailbox,
                toEmail: $toEmail,
                subject: $subject,
                bodyHtml: $bodyHtml,
                inReplyToMessageId: $message->rfc_message_id,
                references: $this->replyReferencesHeader($message),
                attachments: $mimeAttachments,
            );

            $generatedMessageId = $this->mimeBuilder->extractGeneratedMessageId($raw);

            $response = $this->gmailApiClient->sendRawMessage(
                $mailbox,
                $raw,
                $message->thread_id,
            );

            $outgoing->update([
                'status' => OutgoingEmailMessageStatus::Sent,
                'provider_message_id' => $response['id'],
                'thread_id' => $response['threadId'] !== '' ? $response['threadId'] : $message->thread_id,
                'rfc_message_id' => $generatedMessageId,
                'sent_at' => now(),
                'error' => null,
            ]);

            $this->auditLogService->log(
                userId: $user->id,
                event: 'outgoing_email.sent',
                auditable: $outgoing->fresh(),
                newValues: [
                    'mailbox' => $mailbox,
                    'to_email' => $toEmail,
                    'subject' => $subject,
                    'thread_id' => $outgoing->thread_id,
                    'provider_message_id' => $response['id'],
                    'in_reply_to_incoming_email_message_id' => $message->id,
                    'template_key' => $outgoing->template_key,
                ],
            );

            return $outgoing->fresh();
        } catch (Throwable $exception) {
            $outgoing->update([
                'status' => OutgoingEmailMessageStatus::Failed,
                'error' => $exception->getMessage(),
            ]);

            $this->auditLogService->log(
                userId: $user->id,
                event: 'outgoing_email.failed',
                auditable: $outgoing->fresh(),
                newValues: [
                    'mailbox' => $mailbox,
                    'to_email' => $toEmail,
                    'subject' => $subject,
                    'error' => $exception->getMessage(),
                ],
            );

            throw $exception;
        }
    }

    /**
     * Send a new customer email when the Service Case has no inbound message to thread.
     */
    public function sendStandalone(
        User $user,
        Incident $incident,
        string $subject,
        string $bodyHtml,
        ?string $templateKey = null,
    ): OutgoingEmailMessage {
        $gate = $this->composeGate->evaluate($user, $incident);

        if (! $gate['allowed']) {
            abort(403, 'Email is not allowed: '.($gate['reason'] ?? 'denied'));
        }

        $subject = trim($subject);
        $bodyHtml = trim($bodyHtml);

        if ($subject === '') {
            throw new RuntimeException('Email subject is required.');
        }

        if ($bodyHtml === '' || trim(strip_tags($bodyHtml)) === '') {
            throw new RuntimeException('Email body is required.');
        }

        $mailbox = (string) $gate['mailbox'];
        $toEmail = (string) $gate['to_email'];
        $bodyText = trim(html_entity_decode(strip_tags($bodyHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $preview = Str::limit($bodyText, 280, '…');
        $storedTemplateKey = $templateKey !== null && trim($templateKey) !== ''
            ? trim($templateKey)
            : null;

        $outgoing = OutgoingEmailMessage::query()->create([
            'in_reply_to_incoming_email_message_id' => null,
            'incident_id' => $incident->id,
            'order_id' => $incident->order_id,
            'mailbox' => $mailbox,
            'to_email' => $toEmail,
            'subject' => $subject,
            'body_html' => $bodyHtml,
            'body_text' => $bodyText !== '' ? $bodyText : null,
            'preview' => $preview,
            'thread_id' => null,
            'template_key' => $storedTemplateKey,
            'sent_by_user_id' => $user->id,
            'status' => OutgoingEmailMessageStatus::Queued,
            'provider' => 'gmail',
        ]);

        try {
            $raw = $this->mimeBuilder->buildRawBase64Url(
                fromEmail: $mailbox,
                toEmail: $toEmail,
                subject: $subject,
                bodyHtml: $bodyHtml,
            );

            $generatedMessageId = $this->mimeBuilder->extractGeneratedMessageId($raw);
            $response = $this->gmailApiClient->sendRawMessage($mailbox, $raw);

            $outgoing->update([
                'status' => OutgoingEmailMessageStatus::Sent,
                'provider_message_id' => $response['id'],
                'thread_id' => $response['threadId'] !== '' ? $response['threadId'] : null,
                'rfc_message_id' => $generatedMessageId,
                'sent_at' => now(),
                'error' => null,
            ]);

            $this->auditLogService->log(
                userId: $user->id,
                event: 'outgoing_email.sent',
                auditable: $outgoing->fresh(),
                newValues: [
                    'mailbox' => $mailbox,
                    'to_email' => $toEmail,
                    'subject' => $subject,
                    'thread_id' => $outgoing->thread_id,
                    'provider_message_id' => $response['id'],
                    'in_reply_to_incoming_email_message_id' => null,
                    'template_key' => $outgoing->template_key,
                ],
            );

            return $outgoing->fresh();
        } catch (Throwable $exception) {
            $outgoing->update([
                'status' => OutgoingEmailMessageStatus::Failed,
                'error' => $exception->getMessage(),
            ]);

            $this->auditLogService->log(
                userId: $user->id,
                event: 'outgoing_email.failed',
                auditable: $outgoing->fresh(),
                newValues: [
                    'mailbox' => $mailbox,
                    'to_email' => $toEmail,
                    'subject' => $subject,
                    'error' => $exception->getMessage(),
                ],
            );

            throw $exception;
        }
    }

    private function assertCanReply(User $user, IncomingEmailMessage $message): void
    {
        $gate = $this->replyGate->evaluate($user, $message);

        if (! $gate['allowed']) {
            abort(403, 'Email reply is not allowed: '.($gate['reason'] ?? 'denied'));
        }
    }

    /**
     * @param  list<UploadedFile>  $uploadedFiles
     * @return array{0: list<array{filename: string, mime_type: string, content: string}>, 1: list<array{filename: string, mime_type: string, size: int}>}
     */
    private function normalizeUploadedAttachments(array $uploadedFiles): array
    {
        $maxCount = max(1, (int) config('inbound_email.inbox.max_attachments', 3));
        $maxBytes = max(1, (int) config('inbound_email.inbox.max_attachment_mb', 10)) * 1024 * 1024;

        $valid = [];
        foreach ($uploadedFiles as $file) {
            if ($file instanceof UploadedFile && $file->isValid()) {
                $valid[] = $file;
            }
        }

        if (count($valid) > $maxCount) {
            throw new RuntimeException('You can attach at most '.$maxCount.' files.');
        }

        $mime = [];
        $stored = [];
        $totalBytes = 0;

        foreach ($valid as $file) {
            $binary = $file->get();
            if (! is_string($binary)) {
                continue;
            }

            $size = strlen($binary);
            if ($size > $maxBytes || ($totalBytes + $size) > $maxBytes) {
                throw new RuntimeException('Attachments must be '.$this->maxAttachmentMegabytes().' MB or less combined.');
            }

            $totalBytes += $size;
            $filename = $file->getClientOriginalName() !== ''
                ? $file->getClientOriginalName()
                : 'attachment';
            $mimeType = $file->getMimeType() ?: 'application/octet-stream';

            $mime[] = [
                'filename' => $filename,
                'mime_type' => $mimeType,
                'content' => $binary,
            ];
            $stored[] = [
                'filename' => $filename,
                'mime_type' => $mimeType,
                'size' => $size,
            ];
        }

        return [$mime, $stored];
    }

    private function maxAttachmentMegabytes(): int
    {
        return max(1, (int) config('inbound_email.inbox.max_attachment_mb', 10));
    }

    private function replyReferencesHeader(IncomingEmailMessage $message): ?string
    {
        $headers = $message->headers ?? [];
        if (! is_array($headers)) {
            return null;
        }

        foreach (['References', 'references'] as $key) {
            $value = $headers[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }
}
