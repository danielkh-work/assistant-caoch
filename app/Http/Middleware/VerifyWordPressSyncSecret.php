<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate for the WordPress subscription-sync endpoint. A shared secret is the
 * simplest thing that satisfies "protect integration endpoints with
 * appropriate authentication" without guessing the still-unconfirmed final
 * scheme (#2 - whether WordPress or this backend verifies Stripe). Swapping
 * to signed webhook verification later only means replacing this one class;
 * the route and controller don't need to change.
 */
class VerifyWordPressSyncSecret
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = config('services.wordpress.sync_secret');

        if (empty($expected) || ! hash_equals($expected, (string) $request->header('X-Integration-Secret'))) {
            return response()->json([
                'status' => STATUS_CODE_NOTAUTHORISED,
                'message' => 'Invalid or missing integration secret.',
            ], STATUS_CODE_NOTAUTHORISED);
        }

        return $next($request);
    }
}
