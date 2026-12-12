<?php

namespace App\Http\Controllers;

use App\Support\Notifications\NotificationCategoryMapper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class NotificationController extends Controller
{
    public function index(Request $request): View
    {
        $categoryMapper = new NotificationCategoryMapper();
        $category = (string) $request->query('category', 'all');
        if (! in_array($category, NotificationCategoryMapper::filterableCategories(), true)) {
            $category = 'all';
        }

        $unreadOnly = $request->boolean('unread');

        $query = $request->user()->notifications()->latest();

        if ($unreadOnly) {
            $query->whereNull('read_at');
        }

        if ($category === NotificationCategoryMapper::CATEGORY_OTHER) {
            $query->whereNotIn('type', $categoryMapper->allCategorizedTypes());
        } elseif ($category !== 'all') {
            $query->whereIn('type', $categoryMapper->typesForCategory($category));
        }

        $notifications = $query->paginate(20)->withQueryString();
        $unreadCount = $request->user()->unreadNotifications()->count();

        $unreadCountsByType = $request->user()
            ->unreadNotifications()
            ->selectRaw('type, COUNT(*) as aggregate')
            ->groupBy('type')
            ->pluck('aggregate', 'type');

        $categoryUnreadCounts = [
            'all' => $unreadCount,
            'action_needed' => 0,
            'cases_inbox' => 0,
            'other' => 0,
        ];

        foreach ($unreadCountsByType as $type => $count) {
            $mappedCategory = $categoryMapper->categoryForType((string) $type);
            if (isset($categoryUnreadCounts[$mappedCategory])) {
                $categoryUnreadCounts[$mappedCategory] += (int) $count;
            }
        }

        return view('notifications.index', [
            'notifications' => $notifications,
            'unreadCount' => $unreadCount,
            'categoryUnreadCounts' => $categoryUnreadCounts,
            'category' => $category,
            'unreadOnly' => $unreadOnly,
            'categoryMapper' => $categoryMapper,
        ]);
    }

    public function show(Request $request, string $notification): RedirectResponse
    {
        $databaseNotification = $request->user()
            ->notifications()
            ->where('id', $notification)
            ->firstOrFail();

        if ($databaseNotification->read_at === null) {
            $databaseNotification->markAsRead();
        }

        $url = $databaseNotification->data['url'] ?? route('dashboard');

        return redirect()->to($url);
    }

    public function markAsRead(Request $request, string $notification): JsonResponse|RedirectResponse
    {
        $databaseNotification = $request->user()
            ->notifications()
            ->where('id', $notification)
            ->firstOrFail();

        if ($databaseNotification->read_at === null) {
            $databaseNotification->markAsRead();
        }

        return $this->respondMarkedRead($request);
    }

    public function markAllAsRead(Request $request): JsonResponse|RedirectResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return $this->respondMarkedRead($request, 'notifications-read-all');
    }

    private function respondMarkedRead(Request $request, ?string $flashStatus = 'notification-read'): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'unread_count' => $request->user()->unreadNotifications()->count(),
            ]);
        }

        return redirect()
            ->route('notifications.index')
            ->with('status', $flashStatus);
    }
}