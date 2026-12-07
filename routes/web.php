<?php

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/', function (Request $request): JsonResponse|RedirectResponse {
    if (! $request->expectsJson()) {
        return redirect()->away('https://insamu.mdonihue.cl');
    }

    try {
        DB::connection()->getPdo();
        $isOperational = true;
    } catch (Throwable) {
        $isOperational = false;
    }

    return response()->json([
        'status' => $isOperational ? 'operativa' : 'no operativa',
        'version' => (string) config('app.version', '1.0.0'),
    ], $isOperational ? 200 : 503);
});
