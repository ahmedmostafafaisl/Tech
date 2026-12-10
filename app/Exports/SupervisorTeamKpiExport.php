<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;

/** One row per team technician + a team total row. Technician data and KPIs only — no customer data. */
class SupervisorTeamKpiExport implements FromArray, WithHeadings, WithTitle, ShouldAutoSize
{
    public function __construct(private readonly array $kpis) {}

    public function headings(): array
    {
        return [
            'Technician', 'Tech ID', 'Status', 'Appointments', 'Completed', 'Completion rate %', 'Failed completions',
            'Retries', 'Payment failure rate %', 'Collections total', 'Collections by type', 'Avg creation→completion (min)',
        ];
    }

    public function array(): array
    {
        $row = fn(string $name, ?string $techId, ?string $status, array $k) => [
            $name, $techId, $status, $k['appointments'], $k['completed'], $k['completion_rate'], $k['failed_completions'],
            $k['retries'], $k['payment_failure_rate'], $k['collections_total'],
            collect($k['collections'])->map(fn($v, $t) => "{$t}: {$v}")->implode('; '),
            $k['avg_creation_to_completion_minutes'],
        ];

        $rows = array_map(fn($t) => $row($t['technician']['username'], (string) $t['technician']['tech_id'], $t['technician']['status'], $t), $this->kpis['technicians']);
        $rows[] = $row('TEAM TOTAL', null, null, $this->kpis['team']);

        return $rows;
    }

    public function title(): string
    {
        return "KPIs {$this->kpis['period']['from']} to {$this->kpis['period']['to']}";
    }
}
