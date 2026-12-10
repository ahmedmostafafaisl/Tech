<?php

namespace App\Http\Controllers\Api\Supervisor;

use App\Http\Controllers\Controller;
use App\Http\Requests\Supervisor\ListTicketsRequest;
use App\Http\Requests\Supervisor\StoreTicketRequest;
use App\Http\Requests\Supervisor\TicketMessageRequest;
use App\Services\Tickets\SupportTicketService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Supervisor panel — the supervisor's own support tickets. */
class SupervisorTicketController extends Controller
{
    use PaginatesForSupervisor;

    public function __construct(private readonly SupportTicketService $tickets) {}

    public function index(ListTicketsRequest $request): JsonResponse
    {
        $page = $this->tickets->supervisorTickets($request->user(), $request->validated());
        $page->setCollection($page->getCollection()->map(fn($t) => $this->tickets->present($t)));

        return $this->paginated($page);
    }

    public function store(StoreTicketRequest $request): JsonResponse
    {
        $ticket = $this->tickets->create($request->user(), $request->validated());

        return response()->json(['status' => true, 'data' => $this->tickets->present($ticket->fresh())], 201);
    }

    public function show(Request $request, int $ticketId): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->tickets->present($this->tickets->supervisorTicket($request->user(), $ticketId), true)]);
    }

    public function reply(TicketMessageRequest $request, int $ticketId): JsonResponse
    {
        $this->tickets->supervisorReply($request->user(), $ticketId, $request->validated()['body']);

        return response()->json(['status' => true, 'data' => $this->tickets->present($this->tickets->supervisorTicket($request->user(), $ticketId), true)], 201);
    }

    public function close(Request $request, int $ticketId): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->tickets->present($this->tickets->supervisorClose($request->user(), $ticketId))]);
    }

    public function reopen(Request $request, int $ticketId): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->tickets->present($this->tickets->supervisorReopen($request->user(), $ticketId))]);
    }
}
