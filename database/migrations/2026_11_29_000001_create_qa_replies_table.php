<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('qa_replies', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // スレッドは物理削除のみ(削除履歴は保持しない)。スレッド削除時に配下の回答も DB で連鎖削除する
            $table->foreignUlid('qa_thread_id')
                ->constrained('qa_threads')
                ->cascadeOnDelete();
            $table->foreignUlid('user_id')
                ->constrained('users')
                ->restrictOnDelete();
            $table->text('body');
            $table->timestamps();

            // 詳細: スレッド配下の回答を投稿順に取得 / 一覧: withCount('replies')
            $table->index(['qa_thread_id', 'created_at'], 'qa_replies_thread_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('qa_replies');
    }
};
