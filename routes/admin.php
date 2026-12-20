<?php

use App\Http\Controllers\Web\AdminAiCallingCreditsWebController;
use App\Http\Controllers\Web\AdminAiCallingNumbersWebController;
use App\Http\Controllers\Web\AdminAiCallingSettingsWebController;
use App\Http\Controllers\Web\AdminAiErrorLogsWebController;
use App\Http\Controllers\Web\AdminDomainsWebController;
use App\Http\Controllers\Web\AdminErrorLogWebController;
use App\Http\Controllers\Web\AdminProviderHealthWebController;
use App\Http\Controllers\Web\AdminUsersWebController;
use App\Http\Controllers\Web\AdminWebhookEventsWebController;
use App\Http\Controllers\Web\FeatureRequestWebController;
use App\Http\Controllers\Web\ResellerUsersWebController;
use App\Http\Controllers\Web\WhiteLabelWebController;
use Illuminate\Support\Facades\Route;

Route::get('brand-assets/{whiteLabel}/{kind}', [WhiteLabelWebController::class, 'asset'])
    ->whereNumber('whiteLabel')->whereIn('kind', ['logo', 'favicon'])->name('brand-assets');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('admin/stop-impersonating', [AdminUsersWebController::class, 'stopImpersonating'])
        ->name('admin.stop-impersonating');

    Route::middleware('platform.admin')->prefix('admin')->group(function () {
        Route::get('users', [AdminUsersWebController::class, 'index'])->name('admin.users');
        Route::post('users', [AdminUsersWebController::class, 'store'])->name('admin.users.store');
        Route::put('users/{id}', [AdminUsersWebController::class, 'update'])->whereNumber('id')->name('admin.users.update');
        Route::delete('users/{id}', [AdminUsersWebController::class, 'destroy'])->whereNumber('id')->name('admin.users.destroy');
        Route::put('users/entitlements', [AdminUsersWebController::class, 'assignEntitlements'])->name('admin.users.entitlements');
        Route::put('users/licenses', [AdminUsersWebController::class, 'setLicense'])->name('admin.users.licenses');
        Route::get('users/{id}/permissions', [AdminUsersWebController::class, 'permissions'])->whereNumber('id')->name('admin.users.permissions');
        Route::post('users/{id}/impersonate', [AdminUsersWebController::class, 'impersonate'])->whereNumber('id')->name('admin.users.impersonate');

        Route::get('domains', [AdminDomainsWebController::class, 'index'])->name('admin.domains');
        Route::post('domains/{whiteLabel}/check', [AdminDomainsWebController::class, 'check'])->whereNumber('whiteLabel')->name('admin.domains.check');
        Route::delete('domains/{whiteLabel}', [AdminDomainsWebController::class, 'destroy'])->whereNumber('whiteLabel')->name('admin.domains.destroy');
        Route::delete('domains/unlinked/{hostnameId}', [AdminDomainsWebController::class, 'destroyUnlinked'])->name('admin.domains.unlinked');

        Route::get('feature-requests', [FeatureRequestWebController::class, 'index'])->name('admin.feature-requests');

        Route::get('ai-calling-settings', [AdminAiCallingSettingsWebController::class, 'index'])->name('admin.ai-calling-settings');
        Route::put('ai-calling-settings', [AdminAiCallingSettingsWebController::class, 'update'])->name('admin.ai-calling-settings.update');
        Route::put('ai-calling-settings/organization', [AdminAiCallingSettingsWebController::class, 'updateOrganization'])->name('admin.ai-calling-settings.organization');
        Route::get('ai-calling-credits', [AdminAiCallingCreditsWebController::class, 'index'])->name('admin.ai-calling-credits');
        Route::post('ai-calling-credits', [AdminAiCallingCreditsWebController::class, 'grant'])->name('admin.ai-calling-credits.grant');

        Route::get('ai-calling-numbers', [AdminAiCallingNumbersWebController::class, 'index'])->name('admin.ai-calling-numbers');
        Route::put('ai-calling-numbers/mode', [AdminAiCallingNumbersWebController::class, 'toggle'])->name('admin.ai-calling-numbers.mode');
        Route::get('ai-calling-numbers/search', [AdminAiCallingNumbersWebController::class, 'search'])->name('admin.ai-calling-numbers.search');
        Route::post('ai-calling-numbers/connect', [AdminAiCallingNumbersWebController::class, 'connect'])->middleware('throttle:10,1')->name('admin.ai-calling-numbers.connect');
        Route::post('ai-calling-numbers/buy', [AdminAiCallingNumbersWebController::class, 'buy'])->middleware('throttle:10,1')->name('admin.ai-calling-numbers.buy');
        Route::post('ai-calling-numbers/id-check', [AdminAiCallingNumbersWebController::class, 'idCheck'])->name('admin.ai-calling-numbers.id-check');
        Route::delete('ai-calling-numbers/{id}', [AdminAiCallingNumbersWebController::class, 'destroy'])->whereNumber('id')->name('admin.ai-calling-numbers.destroy');
        Route::put('ai-calling-numbers/{id}/forward', [AdminAiCallingNumbersWebController::class, 'forward'])->whereNumber('id')->name('admin.ai-calling-numbers.forward');

        Route::get('ai-errors', [AdminAiErrorLogsWebController::class, 'index'])->name('admin.ai-errors');
        Route::get('error-log', [AdminErrorLogWebController::class, 'index'])->name('admin.error-log');
        Route::get('provider-health', [AdminProviderHealthWebController::class, 'index'])->name('admin.provider-health');
        Route::post('provider-health/resolve-all', [AdminProviderHealthWebController::class, 'resolveAll'])->name('admin.provider-health.resolve-all');
        Route::delete('provider-health/history', [AdminProviderHealthWebController::class, 'clearHistory'])->name('admin.provider-health.clear-history');
        Route::post('provider-health/{id}/resolve', [AdminProviderHealthWebController::class, 'resolve'])->whereNumber('id')->name('admin.provider-health.resolve');
        Route::get('webhook-events', [AdminWebhookEventsWebController::class, 'index'])->name('admin.webhook-events');
        Route::delete('error-log', [AdminErrorLogWebController::class, 'destroy'])->name('admin.error-log.clear');
    });

    Route::middleware('reseller')->prefix('reseller')->group(function () {
        Route::get('users', [ResellerUsersWebController::class, 'index'])->name('reseller.users');
        Route::post('users', [ResellerUsersWebController::class, 'store'])->name('reseller.users.store');
        Route::put('users/{id}', [ResellerUsersWebController::class, 'update'])->whereNumber('id')->name('reseller.users.update');
        Route::delete('users/{id}', [ResellerUsersWebController::class, 'destroy'])->whereNumber('id')->name('reseller.users.destroy');
    });

    // Not part of the reseller group: white label is its own per-account switch.
    Route::middleware('entitlement:WhiteLabel')->prefix('reseller')->group(function () {
        Route::get('white-label', [WhiteLabelWebController::class, 'edit'])->name('reseller.white-label');
        Route::post('white-label', [WhiteLabelWebController::class, 'update'])->name('reseller.white-label.update');
        Route::post('white-label/domain', [WhiteLabelWebController::class, 'storeDomain'])->middleware('throttle:10,1')->name('reseller.white-label.domain');
        Route::post('white-label/domain/check', [WhiteLabelWebController::class, 'checkDomain'])->middleware('throttle:10,1')->name('reseller.white-label.domain.check');
        Route::delete('white-label/domain', [WhiteLabelWebController::class, 'destroyDomain'])->name('reseller.white-label.domain.destroy');
    });
});
