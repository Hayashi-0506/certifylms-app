<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 管理者お知らせ(運営から受講生集合への一斉配信)の配信履歴。
 * 配信は不可逆(編集 / 取消 / 再配信なし)のため、1 行 = 1 回の配信実績として作成後は更新しない。
 * 受講生ごとの受信は既存の notifications テーブル(AdminAnnouncementNotification)に記録する。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('title', 200);
            $table->text('body');
            $table->string('target_type', 20);
            // 資格指定のときのみ設定。資格が物理削除されても配信履歴は残し、対象を NULL にする
            $table->foreignUlid('target_certification_id')
                ->nullable()
                ->constrained('certifications')
                ->nullOnDelete();
            // ユーザー指定のときのみ設定。ユーザーが物理削除されても配信履歴は残し、対象を NULL にする
            $table->foreignUlid('target_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            // 対象が 0 人の配信も 0 件の履歴として残す(誤操作の証跡)
            $table->unsignedInteger('dispatched_count')->default(0);
            $table->timestamp('dispatched_at');
            // 配信した管理者(監査用。配信履歴が残る限りユーザーの物理削除を禁止する)
            $table->foreignUlid('created_by_user_id')
                ->constrained('users')
                ->restrictOnDelete();
            $table->timestamps();

            // 配信対象タイプ別に、配信日時順で履歴を引くための複合インデックス
            $table->index(['target_type', 'dispatched_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcements');
    }
};
