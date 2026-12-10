<?php

namespace App\Services\Supervisor;

use App\Exceptions\Supervisor\NotInTeamException;
use App\Models\SupervisorNotification;
use App\Models\User;
use App\Notifications\SupervisorAlertPush;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Supervisor alerts: stored list + device push.
 *
 * Deduplication: every alert has a dedup_key naming the exact occurrence (e.g. the appointment and its failure
 * marker, the complete_issue id). supervisor_notifications has UNIQUE(supervisor_id, dedup_key), and rows are
 * written with insertOrIgnore, so a scan that runs every few minutes stores and pushes each occurrence once.
 * A new failure of the same appointment has a new marker timestamp, so it is a new occurrence.
 */
class SupervisorNotificationService
{
    public function __construct(private readonly NeedsAttentionService $needsAttention) {}

    /** Stores and pushes the supervisor's new relevant failures. Returns how many were new. */
    public function scan(User $supervisor): int
    {
        $items = $this->needsAttention->forSupervisor($supervisor, NeedsAttentionService::NOTIFIABLE);
        $new = 0;

        foreach ($items as $item) {
            $new += $this->notify($supervisor, $item['type'], $item['dedup_key'], $item['title'], $item['message'], [
                'severity' => $item['severity'],
                'ref' => $item['ref'],
                'technician_id' => $item['technician']['id'] ?? null,
            ]) ? 1 : 0;
        }

        return $new;
    }

    /** Stores one notification (once per dedup key) and pushes it. True when it was new. */
    public function notify(User $supervisor, string $type, string $dedupKey, string $title, string $body, array $data = []): bool
    {
        $inserted = DB::table('supervisor_notifications')->insertOrIgnore([
            'supervisor_id' => $supervisor->id,
            'type'          => $type,
            'dedup_key'     => mb_substr($dedupKey, 0, 191),
            'title'         => $title,
            'body'          => $body,
            'data'          => json_encode($data),
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        if ($inserted === 0) {
            return false;
        }

        if ($supervisor->fcm_token) {
            try {
                $supervisor->notify(new SupervisorAlertPush($title, $body, $type));
                SupervisorNotification::where('supervisor_id', $supervisor->id)->where('dedup_key', mb_substr($dedupKey, 0, 191))
                    ->update(['pushed_at' => now()]);
            } catch (\Throwable $e) {
                Log::warning('Supervisor push failed', ['supervisor_id' => $supervisor->id, 'type' => $type, 'error' => $e->getMessage()]);
            }
        }

        return true;
    }

    public function paginate(User $supervisor, bool $unreadOnly, int $perPage, int $page): LengthAwarePaginator
    {
        return SupervisorNotification::where('supervisor_id', $supervisor->id)
            ->when($unreadOnly, fn($q) => $q->whereNull('read_at'))
            ->orderByDesc('id')
            ->paginate($perPage, ['id', 'type', 'title', 'body', 'data', 'read_at', 'created_at'], 'page', $page);
    }

    public function unreadCount(User $supervisor): int
    {
        return SupervisorNotification::where('supervisor_id', $supervisor->id)->whereNull('read_at')->count();
    }

    public function markRead(User $supervisor, int $id): void
    {
        $updated = SupervisorNotification::where('supervisor_id', $supervisor->id)->whereKey($id)
            ->update(['read_at' => DB::raw('COALESCE(read_at, CURRENT_TIMESTAMP)')]);

        if ($updated === 0) {
            throw new NotInTeamException('Notification');
        }
    }

    public function markAllRead(User $supervisor): int
    {
        return SupervisorNotification::where('supervisor_id', $supervisor->id)->whereNull('read_at')->update(['read_at' => now()]);
    }

    public function registerDevice(User $supervisor, ?string $token): void
    {
        $supervisor->forceFill(['fcm_token' => $token])->save();
    }
}
