<?php

namespace App\Services\Interakt;

use App\Data\WhatsAppConversationSnapshot;

class InteraktDeepLinkService
{
    /**
     * Inbox link for a known snapshot, or the Interakt app home when a phone
     * exists but no webhook snapshot has been stored yet.
     */
    public function urlForPhone(?WhatsAppConversationSnapshot $snapshot, string $phone): ?string
    {
        if ($snapshot !== null) {
            $url = trim($this->conversationUrl($snapshot));

            return $url !== '' ? $url : null;
        }

        if (trim($phone) === '') {
            return null;
        }

        $appUrl = rtrim((string) config('interakt.app_url'), '/');

        return $appUrl !== '' ? $appUrl : null;
    }

    public function conversationUrl(WhatsAppConversationSnapshot $snapshot): string
    {
        $conversationTemplate = (string) config('interakt.conversation_url_template');

        if ($conversationTemplate !== '') {
            return $this->applyTemplate($conversationTemplate, $snapshot);
        }

        if (filled($snapshot->interaktCustomerId)) {
            return $this->applyTemplate(
                (string) config('interakt.customer_profile_url_template'),
                $snapshot,
            );
        }

        return (string) config('interakt.app_url');
    }

    private function applyTemplate(string $template, WhatsAppConversationSnapshot $snapshot): string
    {
        $replacements = [
            '{app_url}' => rtrim((string) config('interakt.app_url'), '/'),
            '{customer_id}' => (string) ($snapshot->interaktCustomerId ?? ''),
            '{conversation_id}' => (string) ($snapshot->conversationId ?? ''),
            '{phone}' => $snapshot->customerPhone,
            '{message_id}' => (string) ($snapshot->lastMessageId ?? ''),
        ];

        $url = strtr($template, $replacements);

        return rtrim($url, '?&');
    }
}
