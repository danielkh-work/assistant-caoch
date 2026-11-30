<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Thrown when something tries to put an admin allow-listed address on an
 * account that is not the administrator.
 *
 * Rendered as a plain 422 so the ordinary "this email is taken" path in the
 * UI covers it, rather than leaking that the address is special.
 */
class AdminEmailAssignmentException extends RuntimeException
{
    public function render($request): JsonResponse
    {
        return response()->json([
            'status' => 422,
            'message' => 'That email address is not available.',
        ], 422);
    }
}
