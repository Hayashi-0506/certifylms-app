<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 面談リマインダーの配信記録。1 行 = 1 面談 × 1 タイミング(前日 / 1 時間前)の配信済みマーク。
 *
 * (meeting_id, window) の UNIQUE で、リマインダー処理が重複起動・再実行されても
 * 同じ面談・同じタイミングの通知を 2 回送らないことを DB レベルで保証する。
 * 受信者ごとの通知本体は既存の notifications テーブル(MeetingReminderNotification)に記録される。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meeting_reminders', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('meeting_id')->constrained('meetings')->cascadeOnDelete();
            $table->string('window', 20);
            $table->timestamp('sent_at');
            $table->timestamps();

            $table->unique(['meeting_id', 'window']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meeting_reminders');
    }
};
