<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\CampaignController;
use App\Http\Controllers\DispatchController;
use App\Http\Controllers\DispatchHistoryController;
use App\Http\Controllers\GroupJoinController;
use App\Http\Controllers\Internal\TdlibWebhookController;
use App\Http\Controllers\PreviewController;
use App\Http\Controllers\SavedGroupController;
use App\Http\Controllers\ScheduleController;
use App\Http\Controllers\TagController;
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

    Route::get('/groups', [SavedGroupController::class, 'landing'])->name('groups.landing');

    Route::get('/group-joins', [GroupJoinController::class, 'index'])->name('group-joins.index');
    Route::post('/group-joins', [GroupJoinController::class, 'store'])->name('group-joins.store');
    Route::get('/group-joins/{batch}', [GroupJoinController::class, 'show'])
        ->whereNumber('batch')
        ->name('group-joins.show');
    Route::post('/group-joins/{batch}/cancel-pending', [GroupJoinController::class, 'cancelPending'])
        ->whereNumber('batch')
        ->name('group-joins.cancel-pending');

    Route::get('/previews/{account}/{fileId}', [PreviewController::class, 'draft'])
        ->whereNumber('fileId')
        ->name('previews.draft');
    Route::get('/dispatches/{dispatch}/preview', [PreviewController::class, 'dispatchPreview'])
        ->whereNumber('dispatch')
        ->name('dispatches.preview');

    Route::get('/dispatches/create', [DispatchController::class, 'create'])->name('dispatches.create');
    Route::get('/dispatches/accounts/{account}/messages', [DispatchController::class, 'storeBotMessages'])->name('dispatches.messages');
    Route::post('/dispatches/accounts/{account}/preview-targets', [DispatchController::class, 'previewTargets'])->name('dispatches.preview-targets');
    Route::post('/dispatches', [DispatchController::class, 'store'])->name('dispatches.store');

    Route::get('/campaigns/create', [CampaignController::class, 'create'])->name('campaigns.create');
    Route::post('/campaigns/match-messages', [CampaignController::class, 'matchMessages'])->name('campaigns.match-messages');
    Route::post('/campaigns/preview', [CampaignController::class, 'preview'])->name('campaigns.preview');
    Route::post('/campaigns', [CampaignController::class, 'store'])->name('campaigns.store');

    Route::get('/schedules', [ScheduleController::class, 'index'])->name('schedules.index');
    Route::post('/targets/{target}/cancel', [ScheduleController::class, 'cancelTarget'])
        ->whereNumber('target')
        ->name('targets.cancel');
    Route::post('/dispatches/{dispatch}/cancel-remaining', [ScheduleController::class, 'cancelRemaining'])
        ->whereNumber('dispatch')
        ->name('dispatches.cancel-remaining');

    Route::get('/dispatches', [DispatchHistoryController::class, 'index'])->name('dispatches.index');
    Route::get('/dispatches/{dispatch}', [DispatchHistoryController::class, 'show'])
        ->whereNumber('dispatch')
        ->name('dispatches.show');
    Route::post('/targets/{target}/recheck', [DispatchHistoryController::class, 'recheck'])
        ->whereNumber('target')
        ->name('targets.recheck');
    Route::post('/targets/{target}/resolve', [DispatchHistoryController::class, 'resolve'])
        ->whereNumber('target')
        ->name('targets.resolve');
    Route::post('/dispatches/{dispatch}/retry-failed', [DispatchHistoryController::class, 'retryFailed'])
        ->whereNumber('dispatch')
        ->name('dispatches.retry-failed');

    Route::scopeBindings()->group(function (): void {
        Route::get('/accounts/{account}/groups', [SavedGroupController::class, 'index'])->name('groups.index');
        Route::get('/accounts/{account}/groups/telegram-chats', [SavedGroupController::class, 'telegramChats'])->name('groups.telegram-chats');
        Route::get('/accounts/{account}/groups/telegram-chats/{chatId}/topics', [SavedGroupController::class, 'telegramTopics'])
            ->where('chatId', '-?[0-9]+')
            ->name('groups.telegram-topics');
        Route::post('/accounts/{account}/groups/sync-links', [SavedGroupController::class, 'syncLinks'])->name('groups.sync-links');
        Route::post('/accounts/{account}/groups/check-media', [SavedGroupController::class, 'checkMediaSupport'])->name('groups.check-media');
        Route::post('/accounts/{account}/groups/leave', [SavedGroupController::class, 'leaveChats'])->name('groups.leave');
        Route::post('/accounts/{account}/groups/bulk-destroy', [SavedGroupController::class, 'destroyBulk'])->name('groups.destroy-bulk');
        Route::post('/accounts/{account}/groups/bulk', [SavedGroupController::class, 'storeBulk'])->name('groups.store-bulk');
        Route::post('/accounts/{account}/groups', [SavedGroupController::class, 'store'])->name('groups.store');
        Route::patch('/accounts/{account}/groups/{savedGroup}', [SavedGroupController::class, 'update'])->name('groups.update');
        Route::post('/accounts/{account}/groups/{savedGroup}/toggle', [SavedGroupController::class, 'toggle'])->name('groups.toggle');
        Route::delete('/accounts/{account}/groups/{savedGroup}', [SavedGroupController::class, 'destroy'])->name('groups.destroy');

        Route::post('/accounts/{account}/tags', [TagController::class, 'store'])->name('tags.store');
        Route::delete('/accounts/{account}/tags/{tag}', [TagController::class, 'destroy'])->name('tags.destroy');
    });
});
