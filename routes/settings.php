<?php

use App\Http\Controllers\Auth\SocialLoginController;
use App\Http\Controllers\Settings\AppearanceController;
use App\Http\Controllers\Settings\AppearanceModeController;
use App\Http\Controllers\Settings\AvatarController;
use App\Http\Controllers\Settings\BlurIpsController;
use App\Http\Controllers\Settings\DashboardDesignController;
use App\Http\Controllers\Settings\MarketingEmailsController;
use App\Http\Controllers\Settings\McpTermsController;
use App\Http\Controllers\Settings\NavLayoutController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\PushDeviceController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Settings\SessionController;
use App\Http\Controllers\Settings\WidgetDeviceController;
use App\Http\Middleware\RequirePasswordIfSet;
use App\Models\SocialAccount;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::post('settings/profile/avatar', [AvatarController::class, 'update'])->name('profile.avatar.update');
    Route::delete('settings/profile/avatar', [AvatarController::class, 'destroy'])->name('profile.avatar.destroy');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePasswordIfSet::class)
        ->name('security.edit');

    Route::get('settings/connections/{provider}', [SocialLoginController::class, 'connect'])
        ->whereIn('provider', SocialAccount::PROVIDERS)
        ->middleware('throttle:10,1')
        ->name('social.connect');
    Route::delete('settings/connections/{provider}', [SocialLoginController::class, 'disconnect'])
        ->whereIn('provider', SocialAccount::PROVIDERS)
        ->name('social.disconnect');

    Route::delete('settings/sessions', [SessionController::class, 'destroyOthers'])
        ->name('sessions.destroy-others');
    Route::delete('settings/sessions/{key}', [SessionController::class, 'destroy'])
        ->where('key', '[a-f0-9]{32}')
        ->name('sessions.destroy');

    Route::post('settings/phone-alerts', [PushDeviceController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('phone-alerts.store');
    Route::delete('settings/phone-alerts', [PushDeviceController::class, 'destroy'])
        ->middleware('throttle:20,1')
        ->name('phone-alerts.destroy');
    Route::post('settings/widgets', [WidgetDeviceController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('widgets.store');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::get('settings/appearance', AppearanceController::class)->name('appearance.edit');
    Route::put('settings/appearance/mode', AppearanceModeController::class)
        ->middleware('throttle:30,1')
        ->name('appearance-mode.update');
    Route::put('settings/appearance/navigation', NavLayoutController::class)
        ->middleware('throttle:30,1')
        ->name('nav-layout.update');
    Route::put('settings/appearance/dashboard', DashboardDesignController::class)
        ->middleware('throttle:30,1')
        ->name('dashboard-design.update');
    Route::put('settings/profile/blur-ips', BlurIpsController::class)
        ->middleware('throttle:30,1')
        ->name('blur-ips.update');
    Route::put('settings/profile/marketing-emails', MarketingEmailsController::class)
        ->middleware('throttle:30,1')
        ->name('marketing-emails.update');

    Route::post('settings/mcp-terms', McpTermsController::class)
        ->middleware('throttle:10,1')
        ->name('mcp-terms.accept');
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
