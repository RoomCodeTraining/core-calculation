<?php

use App\Enums\PermissionEnum;
use App\Http\Controllers\API\OrderController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->name('orders.')->group(function () {
    Route::get('/', [OrderController::class, 'index'])->name('index')
        ->middleware('can:'.PermissionEnum::VIEW_ORDER->value);
    Route::post('/', [OrderController::class, 'store'])->name('store')
        ->middleware('can:'.PermissionEnum::CREATE_ORDER->value);
    Route::get('/{order}', [OrderController::class, 'show'])->name('show')
        ->middleware('can:'.PermissionEnum::VIEW_ORDER->value);
    Route::put('/{order}', [OrderController::class, 'update'])->name('update')
        ->middleware('can:'.PermissionEnum::UPDATE_ORDER->value);
    Route::put('/{order}/validate', [OrderController::class, 'validate'])->name('validate')
        ->middleware('can:'.PermissionEnum::VALIDATE_ORDER->value);
    Route::put('/{order}/cancel', [OrderController::class, 'cancel'])->name('cancel')
        ->middleware('can:'.PermissionEnum::CANCEL_ORDER->value);
    Route::put('/{order}/reject', [OrderController::class, 'reject'])->name('reject')
        ->middleware('can:'.PermissionEnum::REJECT_ORDER->value);
});
