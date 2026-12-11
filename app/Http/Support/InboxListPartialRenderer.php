<?php

namespace App\Http\Support;

use App\Support\AppDateFormatter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InboxListPartialRenderer
{
    /**
     * @param  callable(Request): array{needs_reply_count: int, list_html: string, active_messages_html?: string|null}  $build
     */
    public function jsonPartial(Request $request, callable $build): JsonResponse
    {
        $payload = $build($request);

        return response()->json([
            'list_html' => $payload['list_html'],
            'needs_reply_count' => (int) ($payload['needs_reply_count'] ?? 0),
            'active_messages_html' => $payload['active_messages_html'] ?? null,
        ]);
    }

    public static function formatInboxTime(): \Closure
    {
        return static fn ($at): string => AppDateFormatter::format($at, 'd M, h:i A');
    }

    /**
     * @return array{include: bool, event_thread_key: ?string}
     */
    public static function messagesPartialContext(Request $request, string $openThreadKey): array
    {
        $openThreadKey = trim($openThreadKey);
        if ($openThreadKey === '') {
            return ['include' => false, 'event_thread_key' => null];
        }

        $eventThread = trim((string) $request->header('X-Inbox-Event-Thread', ''));
        $eventThread = $eventThread !== '' ? $eventThread : null;

        $include = $request->boolean('include_messages')
            || ($eventThread !== null && $eventThread === $openThreadKey);

        return ['include' => $include, 'event_thread_key' => $eventThread];
    }
}