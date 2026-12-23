<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BudgetController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\DraftController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\EmailVerificationController;
use App\Http\Controllers\PasswordController;
use App\Http\Controllers\PdfController;
use Illuminate\Support\Facades\Route;

// Без входа. Число попыток ограничено.
Route::middleware('throttle:auth')->group(function (): void {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/forgot-password', [PasswordController::class, 'forgot']);
    Route::post('/reset-password', [PasswordController::class, 'reset']);
});
Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
    ->middleware('throttle:auth')
    ->name('verification.verify');

// После входа, в том числе до подтверждения email.
Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/email/verification-notification', [EmailVerificationController::class, 'resend'])
        ->middleware('throttle:mail');
    Route::put('/password', [PasswordController::class, 'change'])->middleware('throttle:auth');
    // Удаление аккаунта доступно и до подтверждения адреса. Число попыток с паролем ограничено.
    Route::delete('/account', [AccountController::class, 'destroy'])->middleware('throttle:auth');
});

// Данные бюджета: только после входа и подтверждения email. Тест перечисляет все маршруты
// с префиксом budget и требует обе проверки на каждом.
Route::middleware(['auth:sanctum', 'verified'])->prefix('budget')->group(function (): void {
    Route::get('/', [BudgetController::class, 'show']);
    Route::put('/settings', [BudgetController::class, 'updateSettings']);
    Route::put('/tree', [BudgetController::class, 'updateTree']);

    Route::get('/documents', [DocumentController::class, 'index']);
    Route::post('/documents/preview', [DocumentController::class, 'preview']);
    Route::post('/documents', [DocumentController::class, 'store']);
    Route::get('/documents/{number}', [DocumentController::class, 'show'])->whereNumber('number');
    Route::put('/documents/{number}', [DocumentController::class, 'update'])->whereNumber('number');
    Route::delete('/documents/{number}', [DocumentController::class, 'destroy'])->whereNumber('number');

    Route::get('/dashboard', [ReportController::class, 'dashboard']);
    Route::get('/digest', [ReportController::class, 'digest']);

    // PDF собирается на лету и нигде не хранится. Сборка дорогая, поэтому число запросов ограничено.
    Route::middleware('throttle:pdf')->group(function (): void {
        Route::get('/documents/{number}/pdf', [PdfController::class, 'sheet'])->whereNumber('number');
        Route::get('/digest/pdf', [PdfController::class, 'digest']);
        Route::get('/blank/pdf', [PdfController::class, 'blank']);
    });

    Route::get('/draft', [DraftController::class, 'show']);
    Route::put('/draft', [DraftController::class, 'update']);
    Route::delete('/draft', [DraftController::class, 'destroy']);
});
