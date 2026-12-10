<?php

namespace App\Services\Supervisor;

use App\Exports\SupervisorTeamKpiExport;
use App\Models\User;
use Carbon\Carbon;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** KPI Excel export (team only) and the daily technician summary. */
class SupervisorReportService
{
    public function __construct(
        private readonly TeamKpiService $kpis,
        private readonly SupervisorAudit $audit,
        private readonly SupervisorNotificationService $notifications,
    ) {}

    public function export(User $supervisor, ?string $from, ?string $to): BinaryFileResponse
    {
        $data = $this->kpis->forSupervisor($supervisor, $from, $to);

        $this->audit->record($supervisor, 'export_kpis', 'Supervisor exported team KPIs', 'تصدير مؤشرات أداء الفريق', [
            'from' => $data['period']['from'], 'to' => $data['period']['to'], 'technicians' => count($data['technicians']),
        ]);

        return Excel::download(new SupervisorTeamKpiExport($data), "team-kpis-{$data['period']['from']}-{$data['period']['to']}.xlsx");
    }

    /** Per-technician KPIs for one Riyadh day (default today). */
    public function dailySummary(User $supervisor, ?string $date = null): array
    {
        $day = $date ? Carbon::parse($date, 'Asia/Riyadh') : now('Asia/Riyadh');

        return $this->kpis->forSupervisor($supervisor, $day->toDateString(), $day->toDateString());
    }

    /** Stores + pushes today's summary once per supervisor per day (dedup key daily_summary:{date}). */
    public function notifyDailySummary(User $supervisor, ?string $date = null): bool
    {
        $summary = $this->dailySummary($supervisor, $date);
        $team = $summary['team'];
        $day = $summary['period']['from'];

        return $this->notifications->notify($supervisor, 'daily_summary', "daily_summary:{$day}",
            "Daily summary {$day}",
            "{$team['appointments']} appointments, {$team['completed']} completed, {$team['failed_completions']} failed; collected {$team['collections_total']}.",
            ['date' => $day, 'team' => $team]);
    }
}
