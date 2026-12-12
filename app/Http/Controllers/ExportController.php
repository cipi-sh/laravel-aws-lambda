<?php

namespace App\Http\Controllers;

use App\Models\Visit;
use App\Support\Runtime;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Everything under /exports/ is kept on the Cipi server in primary mode
 * (serverless.primary.routes_vps in cipi.yml): CloudFront sends it to the
 * server over HTTPS instead of to API Gateway. Streamed answers and work
 * longer than 28 seconds belong there.
 */
class ExportController extends Controller
{
    public function visits(): StreamedResponse
    {
        return response()->streamDownload(function (): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['id', 'runtime', 'instance', 'cold_start', 'function_version', 'host', 'path', 'created_at'], ',', '"', '');

            Visit::query()->lazyById(500)->each(function (Visit $visit) use ($out): void {
                fputcsv($out, [
                    $visit->id,
                    $visit->runtime,
                    $visit->instance,
                    $visit->cold_start ? 1 : 0,
                    $visit->function_version,
                    $visit->host,
                    $visit->path,
                    $visit->created_at?->toIso8601String(),
                ], ',', '"', '');
            });

            fclose($out);
        }, 'visits-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=utf-8']);
    }

    /**
     * A streamed answer that lasts longer than API Gateway allows (28 s):
     * fine on the server, impossible on Lambda behind API Gateway.
     */
    public function slow(Request $request): StreamedResponse
    {
        $seconds = min(max((int) $request->query('seconds', 35), 1), 45);
        $where = Runtime::where();

        return response()->stream(function () use ($seconds, $where): void {
            @set_time_limit($seconds + 15);

            for ($i = 1; $i <= $seconds; $i++) {
                echo "{$i}s — streaming from the {$where}\n";
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
                sleep(1);
            }

            echo "Done after {$seconds}s: longer than API Gateway's 28 s, fine on the server.\n";
        }, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Accel-Buffering' => 'no',
        ]);
    }
}
