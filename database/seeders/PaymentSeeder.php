<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\MeetingPack;
use App\Models\MeetingQuotaTransaction;
use App\Models\Payment;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * 開発用 追加面談購入(S-A-03)の購入記録シーダー。
 *
 * **設計思想(状態網羅 + 固定アカウント)**:
 *
 * 1. 固定の受講生 student@certify-lms.test に「完了 / 決済待ち / 失敗」を 1 件ずつ投入する。
 *    完了の分だけ残面談回数に加算され(面談回数履歴に「購入」行が出る)、決済待ち・失敗は加算されないことを確認できる。
 * 2. 面談残数 0 の受講生 student-noquota@certify-lms.test には「失敗」だけを投入する。
 *    残数 0 のまま購入画面から買い直す流れを試せる。
 * 3. デモ受講生(学習中)3 名に、完了(販売終了したパックを含む)/ 失敗を投入する。
 *    管理者の面談パック詳細画面で、購入記録が状態ごとのバッジで並ぶことを確認できる。
 *
 * MeetingPackSeeder / UserSeeder の後に実行する。
 */
class PaymentSeeder extends Seeder
{
    public function run(): void
    {
        $packs = MeetingPack::query()->get()->keyBy('name');
        $one = $packs->get('1 回パック');
        $five = $packs->get('5 回パック');
        $ten = $packs->get('10 回パック');
        $legacy = $packs->get('20 回パック(旧)');

        if ($one === null || $five === null || $ten === null || $legacy === null) {
            $this->command?->warn('PaymentSeeder: 面談パックが存在しません。先に MeetingPackSeeder を実行してください。');

            return;
        }

        $student = User::query()->where('email', 'student@certify-lms.test')->first();
        if ($student !== null) {
            $this->purchase($student, $five, PaymentStatus::Succeeded, now()->subDays(10));
            $this->purchase($student, $ten, PaymentStatus::Failed, now()->subDays(3));
            $this->purchase($student, $one, PaymentStatus::Pending, now()->subMinutes(10));
        }

        $noQuota = User::query()->where('email', 'student-noquota@certify-lms.test')->first();
        if ($noQuota !== null) {
            $this->purchase($noQuota, $one, PaymentStatus::Failed, now()->subDays(2));
        }

        $demoStudents = User::query()
            ->where('role', UserRole::Student->value)
            ->where('status', UserStatus::InProgress->value)
            ->where('email', 'not like', 'student%@certify-lms.test')
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(3)
            ->get();

        $demoPurchases = [
            [$legacy, PaymentStatus::Succeeded, now()->subDays(60)],
            [$one, PaymentStatus::Succeeded, now()->subDays(5)],
            [$five, PaymentStatus::Failed, now()->subDays(1)],
        ];

        foreach ($demoStudents as $i => $demo) {
            [$pack, $status, $at] = $demoPurchases[$i];
            $this->purchase($demo, $pack, $status, $at);
        }
    }

    private function purchase(User $student, MeetingPack $pack, PaymentStatus $status, CarbonInterface $at): Payment
    {
        $payment = Payment::factory()
            ->forPack($pack)
            ->create([
                'user_id' => $student->id,
                'status' => $status->value,
                'stripe_checkout_session_id' => 'cs_test_seed_'.Str::lower((string) Str::ulid()),
                'stripe_payment_intent_id' => $status === PaymentStatus::Succeeded ? 'pi_test_seed_'.Str::lower(Str::random(16)) : null,
                'paid_at' => $status === PaymentStatus::Succeeded ? $at : null,
                'failed_at' => $status === PaymentStatus::Failed ? $at->copy()->addMinutes(30) : null,
                'created_at' => $at,
                'updated_at' => $at,
            ]);

        // 完了した購入だけ残面談回数に加算する(本番と同じく purchased のトランザクションを 1 件)
        if ($status === PaymentStatus::Succeeded) {
            MeetingQuotaTransaction::create([
                'user_id' => $student->id,
                'type' => MeetingQuotaTransactionType::Purchased,
                'amount' => $payment->quantity,
                'related_payment_id' => $payment->id,
                'note' => $payment->meeting_pack_name,
                'occurred_at' => $at,
            ]);
        }

        return $payment;
    }
}
