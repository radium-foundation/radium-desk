<?php

namespace App\Http\Controllers;

use App\Support\Notifications\NotificationBellPreview;
use App\Support\Notifications\NotificationCategoryMapper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationPollController extends Controller
{
    public function poll(Request $request): JsonResponse
    {
        $user = $request->user();
        $unreadCount = $user->unreadNotifications()->count();

        $badge = match (true) {
            $unreadCount <= 0 => null,
            $unreadCount > 99 => '99+',
            default => (string) $unreadCount,
        };

        $latestNotifications = NotificationBellPreview::latestForUser($user);
        $categoryMapper = new NotificationCategoryMapper();

        $since = $request->query('since');
        $newNotifications = $latestNotifications
            ->filter(function ($notification) use ($since) {
                if ($notification->read_at !== null) {
                    return false;
                }

                if ($since === null || $since === '') {
                    return false;
                }

                return $notification->created_at?->toIso8601String() > $since;
            })
            ->take(5)
            ->map(function ($notification) use ($categoryMapper) {
                $item = [
                    'id' => $notification->id,
                    'title' => $notification->data['title'] ?? 'Notification',
                    'message' => $notification->data['message'] ?? '',
                    'url' => $notification->data['url'] ?? route('notifications.index'),
                    'created_at' => $notification->created_at?->toIso8601String(),
                    'category' => $categoryMapper->categoryForType((string) $notification->type),
                ];

                if (isset($notification->data['interaction'])) {
                    $item['interaction'] = $notification->data['interaction'];
                }

                return $item;
            })
            ->values();

        return response()->json([
            'unread_count' => $unreadCount,
            'badge' => $badge,
            'bell_html' => view('layouts.partials.notification-bell', [
                'notificationUnreadCount' => $unreadCount,
                'notificationUnreadBadge' => $badge,
                'latestNotifications' => $latestNotifications,
                'categoryMapper' => $categoryMapper,
            ])->render(),
            'new_notifications' => $newNotifications,
        ]);
    }
}
