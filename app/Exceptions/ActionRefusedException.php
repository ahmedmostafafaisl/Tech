<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** An action refused for a business reason (wrong state, not eligible, already running...). Rendered as JSON. */
class ActionRefusedException extends RuntimeException
{
    public function __construct(string $message, private readonly int $status = 422, private readonly array $extra = [])
    {
        parent::__construct($message);
    }

    /** Expected refusals are answered, not logged as errors. */
    public function report(): void {}

    public function render(): JsonResponse
    {
        return response()->json(['status' => false, 'message' => $this->getMessage()] + $this->extra, $this->status);
    }
}
