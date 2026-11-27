<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * @group Health
 */
class HealthController extends Controller
{
    /**
     * Liveness check
     *
     * Returns 200 while the application is running. Does not check dependencies.
     *
     * @unauthenticated
     *
     * @response 200 {"data": {"status": "ok", "time": "2026-10-23T03:00:00Z"}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'data' => [
                'status' => 'ok',
                'time' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            ],
        ]);
    }
}
