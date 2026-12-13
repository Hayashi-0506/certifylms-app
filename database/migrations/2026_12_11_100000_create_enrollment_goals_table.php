<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enrollment_goals', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // 受講登録の物理削除で配下の目標も連動削除する(SoftDelete 時は Enrollment::booted() の deleting フックで削除)
            $table->foreignUlid('enrollment_id')
                ->constrained('enrollments')
                ->cascadeOnDelete();
            $table->string('title', 100);
            $table->text('description')->nullable();
            $table->date('target_date')->nullable();
            // 達成日時。NULL = 未達成(状態遷移履歴は持たず、この 1 カラムで管理する)
            $table->timestamp('achieved_at')->nullable();
            $table->timestamps();

            // 受講登録詳細の一覧: 受講登録単位で達成状況 → 目標期日の順に並べる
            $table->index(['enrollment_id', 'achieved_at', 'target_date'], 'enrollment_goals_display_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enrollment_goals');
    }
};
