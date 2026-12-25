<?php

use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\PublicSharePreviewController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/', static function () {
    return response()->json([
        'success' => true,
        'service' => 'raven23-api',
    ]);
});

Route::get('/ready', [HealthController::class, 'readiness'])
    // Readiness must remain reachable when PostgreSQL is unavailable; the
    // production session store is database-backed and must not run first.
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
    ]);


// Server-rendered Open Graph pages for WhatsApp and other link-preview crawlers.
Route::get('/share/m/{movieId}', [PublicSharePreviewController::class, 'movie'])
    ->whereNumber('movieId')
    ->middleware('throttle:30,1')
    ->name('share-preview.movie');

Route::get('/share/t/{shareId}', [PublicSharePreviewController::class, 'tv'])
    ->where('shareId', '[0-9]{1,12}(?:\.[0-9]{1,3}(?:\.[0-9]{1,4})?)?')
    ->middleware('throttle:30,1')
    ->name('share-preview.tv');
