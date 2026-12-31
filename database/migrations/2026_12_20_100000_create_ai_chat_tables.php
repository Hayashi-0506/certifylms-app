<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI 相談(S-A-02)の 2 テーブル。
 *
 * - ai_chat_conversations: 受講生 1 人の会話 1 件。教材から始めた会話は section_id、資格の文脈は enrollment_id を持つ
 *   (どちらも無ければ「全般相談」)。title_edited_at が入った会話は AI による自動タイトル付けをしない
 * - ai_chat_messages: 会話内の発言(受講生の質問 / AI の応答)。AI 応答の失敗は status = error と error_detail で残す。
 *   AI 応答の運用観測メタデータ(model / input_tokens / output_tokens / response_time_ms)も同じ行に持つ(受講生には表示しない)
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
            $table->string('model', 100)->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('response_time_ms')->nullable();
            $table->string('error_detail', 500)->nullable();
            $table->timestamps();

            $table->index(['ai_chat_conversation_id', 'created_at']);
            $table->index(['role', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_chat_messages');
        Schema::dropIfExists('ai_chat_conversations');
    }
};
