<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 追加面談購入(S-A-03)の決済テーブル。
 *
 * - payments: 受講生の追加面談パック購入 1 回分。金額と回数は購入時点の値を控えとして持つ(後からマスタを変えても監査できる)
 * - stripe_webhook_events: 処理済みの Stripe イベント ID。同じイベントの再送を 2 回目以降は読み飛ばす
 * - meeting_quota_transactions.related_payment_id: payments 導入に合わせて FK 制約を付ける
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users')->restrictOnDelete();
            // 面談パックを物理削除しても購入記録は残す(金額・回数は控えのカラムで監査できる)
            $table->foreignUlid('meeting_pack_id')->nullable()->constrained('meeting_packs')->nullOnDelete();
            $table->string('meeting_pack_name', 100);
            $table->unsignedInteger('amount');
            $table->unsignedSmallInteger('quantity');
            $table->string('currency', 3)->default('jpy');
            $table->string('status', 20)->default('pending');
            $table->string('stripe_checkout_session_id', 255)->unique();
            $table->string('stripe_payment_intent_id', 255)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index(['meeting_pack_id', 'created_at']);
            $table->index('status');
        });

        Schema::create('stripe_webhook_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('stripe_event_id', 255)->unique();
            $table->string('type', 100);
            $table->timestamp('processed_at');
            $table->timestamps();
        });

        Schema::table('meeting_quota_transactions', function (Blueprint $table) {
            $table->foreign('related_payment_id')->references('id')->on('payments')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('meeting_quota_transactions', function (Blueprint $table) {
            $table->dropForeign(['related_payment_id']);
        });

        Schema::dropIfExists('stripe_webhook_events');
        Schema::dropIfExists('payments');
    }
};
