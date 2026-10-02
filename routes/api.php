<?php

use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => ApiResponse::success(
    ['app' => config('app.name'), 'timezone' => config('app.timezone'), 'locale' => config('app.locale')],
    'JaMeja API is running'
));

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');
