<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\NotificationController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| JSON API のルート定義。
|
*/

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

// 通知 JSON API(TopBar の通知ポップオーバー用)。
// Sanctum SPA Cookie 認証(stateful ドメインからのリクエストはセッション + CSRF トークンで検証)。
// 受講生 / コーチのみ(管理者は通知の受信側ではないため対象外)。本人宛の通知のみ NotificationPolicy で制御。
Route::prefix('v1')
    ->name('api.v1.')
    ->middleware(['auth:sanctum', 'role:student,coach'])
    ->group(function () {
        Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
        Route::post('notifications/read-all', [NotificationController::class, 'markAllAsRead'])->name('notifications.readAll');
        Route::post('notifications/{notification}/read', [NotificationController::class, 'markAsRead'])->name('notifications.read');
    });
