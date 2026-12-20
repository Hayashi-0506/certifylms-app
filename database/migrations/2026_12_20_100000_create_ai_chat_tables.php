<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI 相談(S-A-02)の 3 テーブル。
 *
 * - ai_chat_conversations: 受講生 1 人の会話 1 件。教材から始めた会話は section_id、資格の文脈は enrollment_id を持つ
 *   (どちらも無ければ「全般相談」)。title_edited_at が入った会話は AI による自動タイトル付けをしない
 * - ai_chat_messages: 会話内の発言(受講生の質問 / AI の応答)。AI 応答の失敗は status = error と error_detail で残す
 * - ai_chat_message_metrics: AI 応答 1 回分の運用観測メタデータ(モデル名 / トークン数 / 応答時間 等)。
 *   受講生には表示しない内部記録のため、メッセージ本体とは別テーブルに置く
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_chat_conversations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('enrollment_id')->nullable()->constrained('enrollments')->nullOnDelete();
            $table->foreignUlid('section_id')->nullable()->constrained('sections')->nullOnDelete();
            $table->string('title', 100);
            $table->dateTime('title_edited_at')->nullable();
            $table->dateTime('last_message_at');
            $table->timestamps();

            $table->index(['user_id', 'last_message_at']);
            $table->index(['user_id', 'section_id']);
        });

        Schema::create('ai_chat_messages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('ai_chat_conversation_id')->constrained('ai_chat_conversations')->cascadeOnDelete();
            $table->string('role', 20);
            $table->text('content');
            $table->string('status', 20);
            $table->string('error_detail', 500)->nullable();
            $table->timestamps();

            $table->index(['ai_chat_conversation_id', 'created_at']);
            $table->index(['role', 'created_at']);
        });

        Schema::create('ai_chat_message_metrics', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('ai_chat_message_id')->unique()->constrained('ai_chat_messages')->cascadeOnDelete();
            $table->string('model', 100);
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('total_tokens')->nullable();
            $table->unsignedInteger('response_time_ms');
            $table->string('finish_reason', 50)->nullable();
            $table->unsignedSmallInteger('upstream_status')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_chat_message_metrics');
        Schema::dropIfExists('ai_chat_messages');
        Schema::dropIfExists('ai_chat_conversations');
    }
};
