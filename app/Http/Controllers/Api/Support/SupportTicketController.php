<?php

namespace App\Http\Controllers\Api\Support;

use App\Http\Controllers\Api\Supervisor\PaginatesForSupervisor;
use App\Http\Controllers\Controller;
use App\Http\Requests\Supervisor\ListTicketsRequest;
use App\Http\Requests\Supervisor\TicketMessageRequest;
use App\Http\Requests\Support\AssignTicketRequest;
use App\Http\Requests\Support\TicketStatusRequest;
use App\Services\Tickets\SupportTicketService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Support panel — supervisor tickets queue: assign, work, reply, resolve; response-time metrics. */
class SupportTicketController extends Controller
{
    use PaginatesForSupervisor;

    public function __construct(private readonly SupportTicketService $tickets) {}

    public function index(ListTicketsRequest $request): JsonResponse
    {
        $page = $this->tickets->queue($request->user(), $request->validated());
        $page->setCollection($page->getCollection()->map(fn($t) => $this->tickets->present($t)));

        return $this->paginated($page);
    }

    public function show(int $ticketId): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->tickets->present($this->tickets->find($ticketId), true)]);
    }

    public function assign(AssignTicketRequest $request, int $ticketId): JsonResponse
    {
        $ticket = $this->tickets->assign($request->user(), $ticketId, $request->validated()['user_id'] ?? null);

        return response()->json(['status' => true, 'data' => $this->tickets->present($this->tickets->find($ticket->id))]);
    }

    public function status(TicketStatusRequest $request, int $ticketId): JsonResponse
    {
        $ticket = $this->tickets->supportStatus($request->user(), $ticketId, $request->validated()['status']);

        return response()->json(['status' => true, 'data' => $this->tickets->present($this->tickets->find($ticket->id))]);
    }

    public function reply(TicketMessageRequest $request, int $ticketId): JsonResponse
    {
        $this->tickets->supportReply($request->user(), $ticketId, $request->validated()['body']);

        return response()->json(['status' => true, 'data' => $this->tickets->present($this->tickets->find($ticketId), true)], 201);
    }

    public function metrics(Request $request): JsonResponse
    {
        $request->validate(['days' => 'nullable|integer|min:1|max:365']);

        return response()->json(['status' => true, 'data' => $this->tickets->metrics((int) ($request->days ?: 30))]);
    }
}
