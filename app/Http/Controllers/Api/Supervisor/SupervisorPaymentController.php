<?php

namespace App\Http\Controllers\Api\Supervisor;

use App\Http\Controllers\Controller;
use App\Http\Requests\Supervisor\ListTeamPaymentsRequest;
use App\Services\Supervisor\SupervisorPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Supervisor panel — team payments: list / search by reference id, view, sync a pending payment.
 * Logic: SupervisorPaymentService.
 */
class SupervisorPaymentController extends Controller
{
    use PaginatesForSupervisor;

    public function __construct(private readonly SupervisorPaymentService $payments) {}

    public function index(ListTeamPaymentsRequest $request): JsonResponse
    {
        return $this->paginated($this->payments->paginate($request->user(), $request->validated()));
    }

    public function show(Request $request, int $paymentId): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->payments->show($request->user(), $paymentId)]);
    }

    public function sync(Request $request, int $paymentId): JsonResponse
    {
        return $this->payments->sync($request->user(), $paymentId);
    }
}
