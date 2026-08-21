<?php

use App\Http\Controllers\IAController;
use App\Http\Controllers\ProduitController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::get('/hello', function(){
    echo('hello');
});

Route::get('/produits', [ProduitController::class, 'index']);

Route::post('/ai', [IAController::class, 'process']);