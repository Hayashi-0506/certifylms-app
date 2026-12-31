<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Laravel 標準の Database 通知チャネル用テーブル(`php artisan notifications:table` 相当)。
 * 主キーは他テーブルと同じ ULID(26 文字)。採番は NotificationDispatcher が行う。
 * 通知先(notifiable)の User も ULID 主キー。ulidMorphs は (notifiable_type, notifiable_id) の INDEX を
 * 自動で追加し、下の複合 INDEX の先頭 2 列と重複するため、カラムを個別に定義する。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('type');
            $table->string('notifiable_type');
            $table->ulid('notifiable_id');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            // 本人宛の絞り込み・未読件数(read_at IS NULL)
            $table->index(['notifiable_type', 'notifiable_id', 'read_at'], 'notifications_notifiable_read_idx');
            // 新しい順の並び替え
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
