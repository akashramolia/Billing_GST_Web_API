<?php

declare(strict_types=1);

use App\Http\Controllers\Web\AccountLinksController;
use App\Http\Controllers\Web\ExportDownloadController;
use App\Http\Controllers\Web\ImpersonationController;
use App\Http\Controllers\Web\PayPageController;
use App\Http\Controllers\Web\PublicPagesController;
use App\Http\Controllers\Web\SharedVoucherController;
use Illuminate\Support\Facades\Route;

// Public pages (landing, store-required privacy/terms/delete-account URLs).
Route::get('/', [PublicPagesController::class, 'home'])->name('public.home');
Route::get('privacy', [PublicPagesController::class, 'privacy'])->name('public.privacy');
Route::get('terms', [PublicPagesController::class, 'terms'])->name('public.terms');
Route::get('delete-account', [PublicPagesController::class, 'deleteAccountForm'])->name('public.delete-account');
Route::post('delete-account', [PublicPagesController::class, 'deleteAccount'])->middleware('throttle:5,1')->name('public.delete-account.submit');

// Public shared invoice link (module 19). Token is random, expiring and revocable.
Route::get('s/{token}', SharedVoucherController::class)->middleware('throttle:60,1')->name('share.show');
// Pay page of a bill, linked from WhatsApp reminders and chat replies (module 33). Same token as the share link.
Route::get('pay/{token}', PayPageController::class)->middleware('throttle:60,1')->name('pay.show');

// Company data ZIP (module 20): a signed link that expires with the file (24 hours), shown in the app and the web panel.
Route::get('exports/{export}/download', ExportDownloadController::class)->middleware(['signed', 'throttle:20,1'])->whereNumber('export')->name('export.download');

// Links sent by email (verify, reset password). Used by web and app users.
Route::get('email/verify/{id}/{hash}', [AccountLinksController::class, 'verify'])->middleware(['signed', 'throttle:6,1'])->name('verification.verify');
Route::get('reset-password/{token}', [AccountLinksController::class, 'showReset'])->name('password.reset');
Route::post('reset-password', [AccountLinksController::class, 'reset'])->middleware('throttle:6,1')->name('password.update');

// Admin impersonation of a subscriber (module 02, T-047/T-048). Started from the admin panel.
Route::middleware(['auth', 'throttle:30,1'])->prefix('impersonation')->name('impersonation.')->group(function () {
    Route::post('stop', [ImpersonationController::class, 'stop'])->name('stop');
    Route::post('switch', [ImpersonationController::class, 'switch'])->name('switch');
});
