<?php

use Features\Auth\Passkeys\Application\AssertionOptionsController;
use Features\Auth\Passkeys\Application\PasskeyLoginController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/auth/passkeys')
    ->middleware(['api', 'throttle:auth'])
    ->name('api.v1.auth.passkeys.')
    ->group(function () {
        Route::post('/assertion-options', AssertionOptionsController::class)->name('assertion-options');
        Route::post('/login', PasskeyLoginController::class)->name('login');
    });
