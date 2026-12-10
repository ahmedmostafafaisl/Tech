<?php

namespace App\Http\Controllers\Api\Supervisor;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;

/** The panel's paginated response shape: { status, data: { items, pagination } }. */
trait PaginatesForSupervisor
{
    protected function paginated(LengthAwarePaginator $paginator, array $extra = []): JsonResponse
    {
        return response()->json([
            'status' => true,
            'data' => [
                'items' => collect($paginator->items())->values(),
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'total_pages'  => $paginator->lastPage(),
                    'per_page'     => $paginator->perPage(),
                    'total_items'  => $paginator->total(),
                ],
            ] + $extra,
        ]);
    }
}
