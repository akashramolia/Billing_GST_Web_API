<?php

declare(strict_types=1);

use App\Http\Controllers\Web\AccountLinksController;
use App\Http\Controllers\Web\SharedVoucherController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Public shared invoice link (module 19). Token is random, expiring and revocable.
Route::get('s/{token}', SharedVoucherController::class)->middleware('throttle:60,1')->name('share.show');

// Links sent by email (verify, reset password). Used by web and app users.
Route::get('email/verify/{id}/{hash}', [AccountLinksController::class, 'verify'])->middleware(['signed', 'throttle:6,1'])->name('verification.verify');
Route::get('reset-password/{token}', [AccountLinksController::class, 'showReset'])->name('password.reset');
Route::post('reset-password', [AccountLinksController::class, 'reset'])->middleware('throttle:6,1')->name('password.update');
