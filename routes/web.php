<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\LabelCropperController;
use App\Http\Controllers\LabelHistoryController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function (): void {
    Route::get('login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('login', [AuthController::class, 'login'])
        ->middleware('throttle:20,1')
        ->name('login.store');

    Route::get('register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('register', [AuthController::class, 'register'])
        ->middleware('throttle:20,1')
        ->name('register.store');
});

Route::middleware('auth')->group(function (): void {
    Route::post('logout', [AuthController::class, 'logout'])->name('logout');

    Route::get('/', [LabelCropperController::class, 'index'])->name('labels.index');

    Route::prefix('labels/batches')->name('labels.batches.')->group(function (): void {
        Route::post('/', [LabelCropperController::class, 'createBatch'])
            ->middleware('throttle:60,1')
            ->name('store');

        Route::post('{batchId}/files', [LabelCropperController::class, 'uploadFile'])
            ->whereUuid('batchId')
            ->name('files.store');

        Route::post('{batchId}/merge', [LabelCropperController::class, 'merge'])
            ->whereUuid('batchId')
            ->middleware('throttle:60,1')
            ->name('merge');

        Route::get('{batchId}/download', [LabelCropperController::class, 'download'])
            ->whereUuid('batchId')
            ->middleware('throttle:60,1')
            ->name('download');

        Route::delete('{batchId}', [LabelCropperController::class, 'destroy'])
            ->whereUuid('batchId')
            ->middleware('throttle:60,1')
            ->name('destroy');
    });

    Route::prefix('labels/history')->name('labels.history.')->group(function (): void {
        Route::get('/', [LabelHistoryController::class, 'index'])->name('index');
        Route::delete('{batchId}', [LabelHistoryController::class, 'destroy'])
            ->whereUuid('batchId')
            ->name('destroy');
    });
});
