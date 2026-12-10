<?php

namespace App\Console\Commands\Supervisor;

use App\Models\User;
use App\Services\Supervisor\SupervisorNotificationService;
use Illuminate\Console\Command;

/** Stores + pushes new relevant failures for every active supervisor. Safe to run often (deduplicated). */
class ScanSupervisorAlertsCommand extends Command
{
    protected $signature = 'supervisors:scan-alerts';

    protected $description = 'Create supervisor notifications (deduplicated) for failed/stuck completions and amount mismatches';

    public function handle(SupervisorNotificationService $notifications): int
    {
        $total = 0;

        User::role('supervisor')->where('status', 'active')->chunkById(100, function ($supervisors) use ($notifications, &$total) {
            foreach ($supervisors as $supervisor) {
                $total += $notifications->scan($supervisor);
            }
        });

        $this->info("New supervisor notifications: {$total}");

        return self::SUCCESS;
    }
}
