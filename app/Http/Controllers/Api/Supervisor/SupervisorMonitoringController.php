<?php

namespace App\Http\Controllers\Api\Supervisor;

use App\Http\Controllers\Controller;
use App\Http\Requests\Supervisor\ListNotificationsRequest;
use App\Http\Requests\Supervisor\RegisterDeviceRequest;
use App\Services\Supervisor\NeedsAttentionService;
use App\Services\Supervisor\SupervisorNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Supervisor panel — Needs Attention list and notifications. */
class SupervisorMonitoringController extends Controller
{
    use PaginatesForSupervisor;

    public function __construct(
        private readonly NeedsAttentionService $needsAttention,
        private readonly SupervisorNotificationService $notifications,
    ) {}

    public function needsAttention(Request $request): JsonResponse
    {
        $types = ['failed_completion', 'stuck_completion', 'amount_mismatch', 'pending_payment', 'no_login', 'status_mismatch', 'transfer_pending'];
        $request->validate(['type' => ['nullable', Rule::in($types)]]);

        $items = $this->needsAttention->forSupervisor($request->user(), $request->filled('type') ? [$request->type] : null)
            ->map(fn($i) => collect($i)->except('dedup_key')->all());

        return response()->json([
            'status' => true,
            'data' => [
                'items'  => $items->values(),
                'counts' => $items->countBy('severity')->all() + ['total' => $items->count()],
            ],
        ]);
    }

    public function notifications(ListNotificationsRequest $request): JsonResponse
    {
        $user = $request->user();

        return $this->paginated(
            $this->notifications->paginate($user, $request->boolean('unread'), (int) ($request->per_page ?: 20), (int) ($request->page ?: 1)),
            ['unread_count' => $this->notifications->unreadCount($user)]
        );
    }

    public function markRead(Request $request, int $notificationId): JsonResponse
    {
        $this->notifications->markRead($request->user(), $notificationId);

        return response()->json(['status' => true]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        return response()->json(['status' => true, 'data' => ['marked' => $this->notifications->markAllRead($request->user())]]);
    }

    public function registerDevice(RegisterDeviceRequest $request): JsonResponse
    {
        $this->notifications->registerDevice($request->user(), $request->validated()['fcm_token']);

        return response()->json(['status' => true, 'message' => 'Device registered for push notifications.']);
    }
}
