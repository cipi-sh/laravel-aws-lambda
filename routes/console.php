<?php

use App\Support\Runtime;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

/*
| The scheduler keeps running on the server's cron (schedule: true in
| cipi.yml), whatever serves the web requests. The dashboard shows the
| last heartbeat, and where it ran.
*/
Schedule::call(function (): void {
    Cache::forever('demo:scheduler', [
        'where' => Runtime::where(),
        'host' => gethostname() ?: '?',
        'at' => now()->toIso8601String(),
    ]);
})->everyMinute()->name('demo:heartbeat')->withoutOverlapping();

/*
| Compare:
|   sudo cipi app artisan shop demo:whereami              → on the server
|   sudo cipi serverless run shop -- demo:whereami        → on Lambda (cipi-shop-artisan)
*/
Artisan::command('demo:whereami', function (): void {
    $rows = collect(Runtime::describe())
        ->map(fn ($value, $key) => [$key, is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value])
        ->values()
        ->all();

    $this->table(['', 'value'], $rows);
})->purpose('Print where this artisan command runs: the Cipi server or AWS Lambda');
