<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

class NotificationController extends Controller
{
    /**
     * The latest notices for the bell menu. Rows written by 2.x use the same title/body/status keys.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'unread' => $user->unreadNotifications()->count(),
            'notifications' => $user->notifications()->limit(20)->get()->map(function (DatabaseNotification $notification): array {
                $data = (array) $notification->data;
                $translate = (bool) ($data['translate'] ?? false);

                return [
                    'id' => $notification->id,
                    'title' => $translate ? __((string) ($data['title'] ?? '')) : (string) ($data['title'] ?? ''),
                    'body' => isset($data['body']) ? ($translate ? __((string) $data['body']) : (string) $data['body']) : null,
                    'status' => (string) ($data['status'] ?? 'info'),
                    'url' => $data['url'] ?? null,
                    'read' => $notification->read_at !== null,
                    'at' => $notification->created_at?->toIso8601String(),
                ];
            }),
        ]);
    }

    public function read(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->json(['unread' => 0]);
    }
}
