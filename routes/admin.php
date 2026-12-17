<?php

use App\Http\Controllers\Admin\AccountController;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\LogController;
use Illuminate\Support\Facades\Route;

// 관리자 화면 라우트. bootstrap/app.php 에서 /admin 으로 불러온다.
Route::prefix('admin')->name('admin.')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.store');

    Route::middleware('admin.auth')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
        Route::get('/', [DashboardController::class, 'index'])->name('home');

        Route::get('/me', [AccountController::class, 'me'])->name('me');
        Route::post('/me/password', [AccountController::class, 'changeOwnPassword'])->name('me.password');
        Route::post('/me/logout-others', [AccountController::class, 'logoutOthers'])->name('me.logout-others');
    });

    Route::middleware('admin.auth:accounts')->group(function () {
        Route::get('/accounts', [AccountController::class, 'index'])->name('accounts');
        Route::post('/accounts', [AccountController::class, 'store'])->name('accounts.store');
        Route::post('/accounts/{account}', [AccountController::class, 'update'])->name('accounts.update');
        Route::post('/accounts/{account}/password', [AccountController::class, 'password'])->name('accounts.password');
        Route::post('/accounts/{account}/lock', [AccountController::class, 'lock'])->name('accounts.lock');
        Route::post('/accounts/{account}/unlock', [AccountController::class, 'unlock'])->name('accounts.unlock');
        Route::post('/accounts/{account}/delete', [AccountController::class, 'destroy'])->name('accounts.destroy');
        Route::get('/logs', [LogController::class, 'index'])->name('logs');
        Route::get('/logs/export', [LogController::class, 'export'])->name('logs.export');
    });
});
