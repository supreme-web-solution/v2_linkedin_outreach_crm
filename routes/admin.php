<?php

use App\Http\Controllers\Web\AdminAiCallingCreditsWebController;
use App\Http\Controllers\Web\AdminAiCallingSettingsWebController;
use App\Http\Controllers\Web\AdminAiErrorLogsWebController;
use App\Http\Controllers\Web\AdminErrorLogWebController;
use App\Http\Controllers\Web\AdminUsersWebController;
use App\Http\Controllers\Web\AdminWebhookEventsWebController;
use App\Http\Controllers\Web\ResellerUsersWebController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('admin/stop-impersonating', [AdminUsersWebController::class, 'stopImpersonating'])
        ->name('admin.stop-impersonating');

    Route::middleware('platform.admin')->prefix('admin')->group(function () {
        Route::get('users', [AdminUsersWebController::class, 'index'])->name('admin.users');
        Route::post('users', [AdminUsersWebController::class, 'store'])->name('admin.users.store');
        Route::put('users/{id}', [AdminUsersWebController::class, 'update'])->whereNumber('id')->name('admin.users.update');
        Route::delete('users/{id}', [AdminUsersWebController::class, 'destroy'])->whereNumber('id')->name('admin.users.destroy');
        Route::put('users/entitlements', [AdminUsersWebController::class, 'assignEntitlements'])->name('admin.users.entitlements');
        Route::get('users/{id}/permissions', [AdminUsersWebController::class, 'permissions'])->whereNumber('id')->name('admin.users.permissions');
        Route::post('users/{id}/impersonate', [AdminUsersWebController::class, 'impersonate'])->whereNumber('id')->name('admin.users.impersonate');

        Route::get('ai-calling-settings', [AdminAiCallingSettingsWebController::class, 'index'])->name('admin.ai-calling-settings');
        Route::put('ai-calling-settings', [AdminAiCallingSettingsWebController::class, 'update'])->name('admin.ai-calling-settings.update');
        Route::put('ai-calling-settings/organization', [AdminAiCallingSettingsWebController::class, 'updateOrganization'])->name('admin.ai-calling-settings.organization');
        Route::get('ai-calling-credits', [AdminAiCallingCreditsWebController::class, 'index'])->name('admin.ai-calling-credits');
        Route::post('ai-calling-credits', [AdminAiCallingCreditsWebController::class, 'grant'])->name('admin.ai-calling-credits.grant');

        Route::get('ai-errors', [AdminAiErrorLogsWebController::class, 'index'])->name('admin.ai-errors');
        Route::get('error-log', [AdminErrorLogWebController::class, 'index'])->name('admin.error-log');
        Route::get('webhook-events', [AdminWebhookEventsWebController::class, 'index'])->name('admin.webhook-events');
        Route::delete('error-log', [AdminErrorLogWebController::class, 'destroy'])->name('admin.error-log.clear');
    });

    Route::middleware('reseller')->prefix('reseller')->group(function () {
        Route::get('users', [ResellerUsersWebController::class, 'index'])->name('reseller.users');
        Route::post('users', [ResellerUsersWebController::class, 'store'])->name('reseller.users.store');
        Route::put('users/{id}', [ResellerUsersWebController::class, 'update'])->whereNumber('id')->name('reseller.users.update');
        Route::delete('users/{id}', [ResellerUsersWebController::class, 'destroy'])->whereNumber('id')->name('reseller.users.destroy');
    });
});
