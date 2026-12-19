<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enrollment_notes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // 受講登録の物理削除で配下のメモも連動削除する(SoftDelete 時はメモを残し、一覧・操作の対象から外す)
            $table->foreignUlid('enrollment_id')
                ->constrained('enrollments')
                ->cascadeOnDelete();
            // 作成者(コーチ / 管理者)。ユーザーが物理削除された場合もメモは残し、作成者を NULL にする
            $table->foreignUlid('author_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->text('body');
            $table->timestamps();

            // 受講登録詳細の一覧: 受講登録単位で作成日時の新しい順に並べる
            $table->index(['enrollment_id', 'created_at'], 'enrollment_notes_timeline_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enrollment_notes');
    }
};
