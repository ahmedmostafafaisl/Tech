<?php

namespace App\Services\Supervisor;

use App\Models\User;
use App\Repositories\Interfaces\SupervisorRepositoryInterface;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Team KPIs — approved definitions. Period = Riyadh calendar dates [from, to], by appointment creation date.
 *
 * Population: the team's direct appointments created in the period, EXCLUDING cancelled ones (status
 * cancelled/canceled, any case). Deleted appointments no longer exist and are therefore excluded.
 *
 * | KPI                                 | Rule                                                                       |
 * |-------------------------------------|----------------------------------------------------------------------------|
 * | appointments                        | count of the population                                                     |
 * | completed                           | DY365 completion done (complete_v2_calling "done:…" or complete_flag = 1)   |
 * | completion_rate                     | completed ÷ appointments × 100 (null when 0 appointments)                   |
 * | failed_completions                  | completion currently failed or exception                                    |
 * | retries                             | completion re-sends logged by supervisors or Support on those appointments  |
 * | payment_failure_rate                | gateway payments failed ÷ (paid + failed) × 100; gateways: TABI, TAMARA,    |
 * |                                     | E-Commerce, ALINMAPAY, NEARPAY; pending/reversed/refunded not counted       |
 * | collections                         | sum of PAID payments by payment_type (all types)                            |
 * | avg_creation_to_completion_minutes  | mean of (done-marker time − appointment created_at) over completed ones     |
 * |                                     | that carry a done timestamp                                                 |
 */
class TeamKpiService
{
    public const GATEWAY_TYPES = ['TABI', 'TAMARA', 'E-Commerce', 'ALINMAPAY', 'NEARPAY'];
    public const MAX_DAYS = 92;
    private const RETRY_ACTIONS = ['supervisor_retry_completion', 'support_resend_completion'];

    public function __construct(private readonly SupervisorScope $scope, private readonly SupervisorRepositoryInterface $repository) {}

    /** @return array{period: array, team: array, technicians: list<array>} */
    public function forSupervisor(User $supervisor, ?string $from, ?string $to, ?int $technicianId = null): array
    {
        [$fromDate, $toDate] = self::period($from, $to);

        $technicians = $technicianId !== null
            ? collect([$this->scope->technicianOrFail($supervisor, $technicianId)])
            : SupervisorTeam::technicians($supervisor)->orderBy('username')->get(['id', 'username', 'tech_id', 'status']);

        $rows = $technicians->map(fn($t) => ['technician' => $t->only(['id', 'username', 'tech_id', 'status'])]
            + $this->compute(collect([(string) $t->tech_id]), $fromDate, $toDate))->values();

        return [
            'period'      => ['from' => $fromDate->toDateString(), 'to' => $toDate->toDateString(), 'timezone' => 'Asia/Riyadh'],
            'team'        => $this->compute($technicians->pluck('tech_id')->filter()->map(fn($v) => (string) $v)->values(), $fromDate, $toDate),
            'technicians' => $rows->all(),
        ];
    }

    /** [from, to] as Riyadh dates; defaults to the last 30 days; at most MAX_DAYS. */
    public static function period(?string $from, ?string $to): array
    {
        $toDate = $to ? Carbon::parse($to, 'Asia/Riyadh')->endOfDay() : now('Asia/Riyadh')->endOfDay();
        $fromDate = $from ? Carbon::parse($from, 'Asia/Riyadh')->startOfDay() : $toDate->copy()->subDays(29)->startOfDay();

        if ($fromDate->gt($toDate)) {
            [$fromDate, $toDate] = [$toDate->copy()->startOfDay(), $fromDate->copy()->endOfDay()];
        }

        if ($fromDate->diffInDays($toDate) >= self::MAX_DAYS) {
            $fromDate = $toDate->copy()->subDays(self::MAX_DAYS - 1)->startOfDay();
        }

        return [$fromDate, $toDate];
    }

    public function compute(Collection $techIds, Carbon $from, Carbon $to): array
    {
        $appointments = $techIds->isEmpty() ? collect() : $this->repository->teamAppointments($techIds)
            // timestamps are stored in the app timezone, so compare in it
            ->whereBetween('created_at', [$from->copy()->setTimezone(config('app.timezone')), $to->copy()->setTimezone(config('app.timezone'))])
            ->where(fn($q) => $q->whereNull('status')->orWhereRaw('LOWER(status) NOT IN (?, ?)', ['cancelled', 'canceled']))
            ->get(['id', 'created_at', 'complete_v2_calling', 'complete_flag']);

        $total = $appointments->count();
        $completedMinutes = [];
        $completed = 0;
        $failed = 0;

        foreach ($appointments as $a) {
            $marker = (string) $a->complete_v2_calling;

            if (str_starts_with($marker, 'done:') || (int) $a->complete_flag === 1) {
                $completed++;
                if (str_starts_with($marker, 'done:')) {
                    try {
                        $completedMinutes[] = max(0, $a->created_at->diffInMinutes(Carbon::parse(trim(substr($marker, 5))), false));
                    } catch (\Throwable) {
                    }
                }
            } elseif (str_starts_with($marker, 'failed:') || str_starts_with($marker, 'exception:')) {
                $failed++;
            }
        }

        $ids = $appointments->pluck('id');

        $payments = $ids->isEmpty() ? collect() : DB::table('direct_appointment_payments')
            ->whereIn('direct_appointment_id', $ids)
            ->select('payment_type', 'status', DB::raw('COUNT(*) as n'), DB::raw('SUM(price) as amount'))
            ->groupBy('payment_type', 'status')
            ->get();

        $gateway = $payments->filter(fn($p) => in_array($p->payment_type, self::GATEWAY_TYPES, true));
        $gatewayPaid = (int) $gateway->where('status', 'paid')->sum('n');
        $gatewayFailed = (int) $gateway->where('status', 'failed')->sum('n');

        $collections = $payments->where('status', 'paid')
            ->groupBy(fn($p) => (string) $p->payment_type)
            ->map(fn($g) => round((float) $g->sum('amount'), 2))
            ->sortKeys()
            ->all();

        $retries = $ids->isEmpty() ? 0 : DB::table('user_logs')
            ->whereIn('action', self::RETRY_ACTIONS)
            ->whereIn(DB::raw("JSON_UNQUOTE(JSON_EXTRACT(body, '$.appointment_id'))"), $ids->map(fn($v) => (string) $v)->all())
            ->count();

        return [
            'appointments'                       => $total,
            'completed'                          => $completed,
            'completion_rate'                    => $total > 0 ? round($completed / $total * 100, 1) : null,
            'failed_completions'                 => $failed,
            'retries'                            => $retries,
            'payment_failure_rate'               => ($gatewayPaid + $gatewayFailed) > 0 ? round($gatewayFailed / ($gatewayPaid + $gatewayFailed) * 100, 1) : null,
            'gateway_payments_paid'              => $gatewayPaid,
            'gateway_payments_failed'            => $gatewayFailed,
            'collections'                        => $collections,
            'collections_total'                  => round(array_sum($collections), 2),
            'avg_creation_to_completion_minutes' => $completedMinutes ? (int) round(array_sum($completedMinutes) / count($completedMinutes)) : null,
        ];
    }
}
