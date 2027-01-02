<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 同じコーチ × 同じ開始時刻の面談を 1 件に制限する UNIQUE 制約。
 *
 * ほぼ同時の予約は、どちらも「空き」と判定してから INSERT するため、アプリ側の空き確認だけでは防げない。
 * 後から INSERT した側が制約違反になり、MeetingController::store が 409(空きコーチなし)へ変換する。
 * 制約は状態を問わず効くので、キャンセル済みの面談がある時刻も、そのコーチには予約できない。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meetings', function (Blueprint $table) {
            $table->unique(['coach_id', 'scheduled_at']);
        });
    }

    public function down(): void
    {
        // coach_id の外部キーが使う INDEX は UNIQUE の追加時に置き換わるため、先に作り直してから UNIQUE を外す
        Schema::table('meetings', function (Blueprint $table) {
            $table->index('coach_id', 'meetings_coach_id_foreign');
        });

        Schema::table('meetings', function (Blueprint $table) {
            $table->dropUnique(['coach_id', 'scheduled_at']);
        });
    }
};
