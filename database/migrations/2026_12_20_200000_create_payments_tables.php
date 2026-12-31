<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 追加面談購入(S-A-03)の決済テーブル。
 *
 * - payments: 受講生の追加面談パック購入 1 回分。金額と回数は購入時点の値を控えとして持つ(後からマスタを変えても監査できる)
 *   会計監査のため、物理削除せず SoftDelete にする。面談パックなどマスタ系の物理削除とは判断軸が違う
 *   (マスタは「使われていなければ消してよい」、購入記録は「消した事実も含めて残す」)
 * - meeting_quota_transactions.related_payment_id: payments 導入に合わせて FK 制約を付ける
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users')->restrictOnDelete();
            // 購入記録がある面談パックは物理削除させない(MeetingPack の DestroyAction が 409 で断る)
            $table->foreignUlid('meeting_pack_id')->constrained('meeting_packs')->restrictOnDelete();
            // 決済種別。追加面談購入の extra_meeting_quota 固定
            $table->string('type', 50)->default('extra_meeting_quota');
            $table->string('meeting_pack_name', 100);
            $table->unsignedInteger('amount');
            $table->unsignedSmallInteger('quantity');
            $table->string('currency', 3)->default('jpy');
            $table->string('status', 20)->default('pending');
            $table->string('stripe_checkout_session_id', 255)->unique();
            $table->string('stripe_payment_intent_id', 255)->nullable()->unique();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('user_id');
            $table->index(['status', 'paid_at']);
            $table->index('deleted_at');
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

        Schema::dropIfExists('payments');
    }
};
