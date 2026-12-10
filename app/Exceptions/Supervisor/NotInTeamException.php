<?php

namespace App\Exceptions\Supervisor;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Thrown when a supervisor asks for a technician, appointment, payment or ticket outside their team. Answers 404
 * (not 403) so that the existence of other teams' records is not revealed.
 */
class NotInTeamException extends RuntimeException
{
    public function __construct(private readonly string $what = 'Record')
    {
        parent::__construct("{$what} not found in your team.");
    }

    /** Expected refusals are answered, not logged as errors. */
    public function report(): void {}

    public function render(): JsonResponse
    {
        return response()->json(['status' => false, 'message' => $this->getMessage()], 404);
    }
}
