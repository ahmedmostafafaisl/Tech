<?php

namespace App\Console\Commands\Supervisor;

use App\Models\User;
use App\Services\Supervisor\SupervisorReportService;
use Illuminate\Console\Command;

class SupervisorDailySummaryCommand extends Command
{
    protected $signature = 'supervisors:daily-summary {--date= : Riyadh date, default today}';

    protected $description = "Send each active supervisor the day's team summary (once per day)";

    public function handle(SupervisorReportService $reports): int
    {
        $sent = 0;

        User::role('supervisor')->where('status', 'active')->chunkById(100, function ($supervisors) use ($reports, &$sent) {
            foreach ($supervisors as $supervisor) {
                $sent += $reports->notifyDailySummary($supervisor, $this->option('date')) ? 1 : 0;
            }
        });

        $this->info("Daily summaries sent: {$sent}");

        return self::SUCCESS;
    }
}
