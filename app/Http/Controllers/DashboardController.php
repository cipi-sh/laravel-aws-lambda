<?php

namespace App\Http\Controllers;

use App\Models\JobRun;
use App\Models\Upload;
use App\Models\Visit;
use App\Support\Backends;
use App\Support\Runtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class DashboardController extends Controller
{
    /**
     * Each piece of the page is read from a store the server and Lambda
     * share: the database (MariaDB on the server, or RDS), the session and
     * the cache (Valkey on the server, or ElastiCache), the files in S3.
     * Reload it before and after the cutover: only the "This request"
     * card changes.
     */
    public function index(Request $request): View
    {
        Visit::record($request);
        Cache::add('demo:hits', 0, now()->addYear());

        return view('dashboard', [
            'runtime' => Runtime::describe(),
            'backends' => Backends::describe(),
            'sessionVisits' => $request->session()->increment('demo.visits'),
            'hits' => Cache::increment('demo:hits'),
            'visits' => Visit::query()->latest('id')->limit(12)->get(),
            'byRuntime' => Visit::query()
                ->selectRaw('runtime, count(*) as total')
                ->groupBy('runtime')
                ->pluck('total', 'runtime'),
            'jobRuns' => JobRun::query()->latest('id')->limit(6)->get(),
            'uploads' => Upload::query()->latest('id')->limit(6)->get(),
            'scheduler' => Cache::get('demo:scheduler'),
            'stores' => [
                'Sessions' => config('session.driver'),
                'Cache' => config('cache.default'),
                'Queue' => config('queue.default'),
                'Files' => config('filesystems.default'),
                'Mail' => config('mail.default'),
                'Database' => config('database.default'),
                'Maintenance' => config('app.maintenance.driver').' ('.config('app.maintenance.store').')',
            ],
        ]);
    }

    /**
     * The "This request" and "Where the state lives" cards, as JSON:
     * `curl …/runtime | jq`.
     */
    public function runtime(): JsonResponse
    {
        return response()->json(Runtime::describe() + ['state' => Backends::describe()]);
    }
}
