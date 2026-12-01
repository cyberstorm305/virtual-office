<?php

use App\Http\Controllers\Api\PairController;
use App\Http\Controllers\Api\ReportController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('pair', [PairController::class, 'store'])->middleware('throttle:pair');
    Route::post('report', [ReportController::class, 'store'])->middleware(['auth:sanctum', 'abilities:report', 'throttle:report']);
});
