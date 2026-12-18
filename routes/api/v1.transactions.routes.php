<?php

use App\Http\Controllers\API\TransactionController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->name('transactions.')->group(function () {
    Route::get('/', [TransactionController::class, 'index'])->name('transactions.index');
    Route::post('/', [TransactionController::class, 'store'])->name('transactions.store');
    Route::get('/{transaction}', [TransactionController::class, 'show'])->name('transactions.show');
    Route::get('/{transaction}/status', [TransactionController::class, 'status'])->name('transactions.status');
    Route::put('/{transaction}', [TransactionController::class, 'update'])->name('transactions.update');
    Route::delete('/{transaction}', [TransactionController::class, 'destroy'])->name('transactions.destroy');
    Route::put('/{transaction}/cancel', [TransactionController::class, 'cancel'])->name('transactions.cancel');
    Route::put('/{transaction}/validate', [TransactionController::class, 'validate'])->name('transactions.validate');
    Route::put('/{transaction}/reject', [TransactionController::class, 'reject'])->name('transactions.reject');
    Route::get('/credits/all', [TransactionController::class, 'creditsAll'])->name('transactions.creditsAll');
}); 