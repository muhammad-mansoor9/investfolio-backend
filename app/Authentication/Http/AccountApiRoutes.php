<?php

namespace App\Authentication\Http;

use Illuminate\Support\Facades\Route;

// The account API's routes, under config authentication.api.prefix (default api/auth/v1), registered by the
// provider when authentication.api.enabled. Public routes are rate limited (auth-login, auth-password, auth-otp);
// the others need config authentication.api.auth_middleware (the app's guard for its tokens, e.g. auth:sanctum).
class AccountApiRoutes
{
    public static function register(): void
    {
        $api = (array) config('authentication.api', []);

        Route::prefix($api['prefix'] ?? 'api/auth/v1')
            ->middleware($api['middleware'] ?? ['api'])
            ->name('authentication.api.')
            ->group(function () use ($api) {
                Route::get('options', [AccountApiController::class, 'options'])->name('options');

                Route::middleware('throttle:auth-login')->group(function () {
                    Route::post('register', [AccountApiController::class, 'register'])->name('register');
                    Route::post('login', [AccountApiController::class, 'login'])->name('login');
                    Route::post('otp/login', [AccountApiController::class, 'loginWithCode'])->name('otp.login');
                    Route::post('google', [AccountApiController::class, 'google'])->name('google');
                });

                Route::post('otp/request', [AccountApiController::class, 'requestCode'])->middleware('throttle:auth-otp')->name('otp.request');

                Route::middleware('throttle:auth-password')->group(function () {
                    Route::post('password/forgot', [AccountApiController::class, 'forgotPassword'])->name('password.forgot');
                    Route::post('password/reset', [AccountApiController::class, 'resetPassword'])->name('password.reset');
                });

                Route::middleware((array) ($api['auth_middleware'] ?? ['auth:sanctum']))->group(function () {
                    Route::get('me', [AccountApiController::class, 'me'])->name('me');
                    Route::post('logout', [AccountApiController::class, 'logout'])->name('logout');
                    Route::post('password/change', [AccountApiController::class, 'changePassword'])->middleware('throttle:auth-password')->name('password.change');
                    Route::post('email/verify', [AccountApiController::class, 'verifyEmail'])->middleware('throttle:auth-verify')->name('email.verify');
                    Route::post('email/resend', [AccountApiController::class, 'resendEmailVerification'])->middleware('throttle:auth-verify')->name('email.resend');
                    Route::post('phone/request', [AccountApiController::class, 'requestPhoneVerification'])->middleware('throttle:auth-otp')->name('phone.request');
                    Route::post('phone/verify', [AccountApiController::class, 'verifyPhone'])->middleware('throttle:auth-verify')->name('phone.verify');
                });
            });
    }
}
