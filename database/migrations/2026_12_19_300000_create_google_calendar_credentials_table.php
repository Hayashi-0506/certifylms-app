<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * コーチの Google カレンダー連携情報。1 行 = 1 コーチの連携(UNIQUE(user_id) で 1 コーチ 1 連携)。
 *
 * 行がある = 連携中、行がない = 未連携。連携解除は行の削除で表す。
 * access_token は約 1 時間で失効するため、refresh_token で更新し token_expires_at を書き換える。
 * トークンは平文で保存する(本チケットのスコープ外。本番運用では暗号化を推奨 → README 参照)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('google_calendar_credentials', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('calendar_id');
            $table->text('access_token');
            $table->text('refresh_token');
            $table->dateTime('token_expires_at');
            $table->dateTime('connected_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_calendar_credentials');
    }
};
