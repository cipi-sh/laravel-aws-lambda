<?php

namespace App\Http\Controllers;

use App\Support\Runtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Limits you can see for yourself. Off with DEMO_LAB=false.
 */
class LabController extends Controller
{
    /**
     * /lab/timeout?seconds=10 answers; ?seconds=30 does not on Lambda in
     * primary mode: API Gateway gives up after about 29 seconds and the
     * function's own timeout is 28. On the server (before the cutover, or
     * after a failback) it answers.
     */
    public function timeout(Request $request): JsonResponse
    {
        abort_unless(config('demo.lab'), 404);

        $seconds = min(max((int) $request->query('seconds', 5), 0), 35);
        $start = microtime(true);

        sleep($seconds);

        return response()->json([
            'slept_seconds' => $seconds,
            'took_ms' => (int) round((microtime(true) - $start) * 1000),
            'runtime' => Runtime::describe(),
        ]);
    }
}
