<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Internal\TdlibWebhookController;
use App\Http\Middleware\VerifyTdlibWebhook;
use Illuminate\Support\Facades\Route;

Route::post('/internal/tdlib/events', [TdlibWebhookController::class, 'handle'])
    ->middleware(VerifyTdlibWebhook::class)
    ->name('internal.tdlib.events');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');
});

Route::middleware('auth')->group(function (): void {
    Route::get('/', fn () => redirect()->route('accounts.index'));
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    // Placeholder routes replaced by AccountController & SavedGroupController in Tasks 4 & 5
    Route::get('/accounts', fn () => response('Accounts Dashboard', 200))->name('accounts.index');
    Route::get('/groups', fn () => redirect()->route('accounts.index'))->name('groups.landing');
});
