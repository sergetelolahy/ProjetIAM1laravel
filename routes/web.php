<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\IAController;

Route::get('/', function () {
    return response()
        ->view('welcome')
        ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
        ->header('Pragma', 'no-cache')
        ->header('Expires', '0');
});

Route::post('/ai', [IAController::class, 'process'])->name('ai.process');
Route::post('/api/ai', [IAController::class, 'process'])->name('ai.process.api');
