<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\LabController;
use App\Http\Controllers\MailController;
use App\Http\Controllers\UploadController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| On AWS Lambda after the cutover (primary mode)
|--------------------------------------------------------------------------
|
| CloudFront sends these to API Gateway, then to the function cipi-shop-web
| on its alias "live". Before the cutover, and after a failback, the server
| serves the very same routes from the very same release.
|
*/

Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
Route::get('/runtime', [DashboardController::class, 'runtime'])->name('runtime');

Route::post('/uploads', [UploadController::class, 'store'])
    ->middleware('throttle:uploads')
    ->name('uploads.store');

Route::post('/mail', [MailController::class, 'store'])
    ->middleware('throttle:mail')
    ->name('mail.store');

Route::get('/lab/timeout', [LabController::class, 'timeout'])
    ->middleware('throttle:lab')
    ->name('lab.timeout');

/*
|--------------------------------------------------------------------------
| Always on the Cipi server (serverless.primary.routes_vps: [/exports/])
|--------------------------------------------------------------------------
|
| CloudFront sends /exports/ to the server over HTTPS: streamed answers and
| work longer than API Gateway's 28 seconds.
|
*/

Route::get('/exports/visits.csv', [ExportController::class, 'visits'])->name('exports.visits');
Route::get('/exports/slow', [ExportController::class, 'slow'])
    ->middleware('throttle:lab')
    ->name('exports.slow');
