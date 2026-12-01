<?php

use App\Http\Controllers\AccountController;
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

    Route::get('/accounts', [AccountController::class, 'index'])->name('accounts.index');
    Route::post('/accounts', [AccountController::class, 'store'])->name('accounts.store');
    Route::get('/accounts/{account}/wizard', [AccountController::class, 'wizard'])->name('accounts.wizard');
    Route::post('/accounts/{account}/auth/phone', [AccountController::class, 'submitPhone'])->name('accounts.auth.phone');
    Route::post('/accounts/{account}/auth/code', [AccountController::class, 'submitCode'])->name('accounts.auth.code');
    Route::post('/accounts/{account}/auth/password', [AccountController::class, 'submitPassword'])->name('accounts.auth.password');
    Route::post('/accounts/{account}/reconnect', [AccountController::class, 'reconnect'])->name('accounts.reconnect');
    Route::post('/accounts/{account}/disconnect', [AccountController::class, 'disconnect'])->name('accounts.disconnect');
    Route::post('/accounts/{account}/logout', [AccountController::class, 'logout'])->name('accounts.logout');
    Route::post('/accounts/{account}/archive', [AccountController::class, 'archive'])->name('accounts.archive');
    Route::post('/accounts/{account}/resolve-store-bot', [AccountController::class, 'resolveStoreBot'])->name('accounts.resolve-store-bot');
    Route::post('/accounts/{account}/resume-queue', [AccountController::class, 'resumeQueue'])->name('accounts.resume-queue');
    Route::post('/accounts/{account}/cancel-queue', [AccountController::class, 'cancelQueue'])->name('accounts.cancel-queue');

    // Placeholder groups route replaced in Task 5
    Route::get('/groups', fn () => redirect()->route('accounts.index'))->name('groups.landing');
    Route::get('/accounts/{account}/groups', fn () => response('Groups Placeholder', 200))->name('groups.index');
});
