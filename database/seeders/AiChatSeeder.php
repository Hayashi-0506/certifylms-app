<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\AiChatMessageRole;
use App\Enums\AiChatMessageStatus;
use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use App\Models\Enrollment;
use App\Models\Section;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * AI 相談(S-A-02)のデモデータ。固定の受講生(student@certify-lms.test)に 4 件の会話を入れる。
 *
 * 1. 教材(基本情報「2.1 アルゴリズムの基本」)から始めた会話 — 今日。2 往復
 * 2. 資格(基本情報)についての会話 — 今日。最後の質問への AI 応答がエラー(503)。同じ内容の再送を確認できる
 * 3. 資格によらない全般の会話 — 3 日前(履歴の「過去 7 日」)
 * 4. 教材(基本情報「1.1 2 進数の表現」)から始めた会話 — 12 日前(履歴の「過去 30 日」)
 *
 * ContentSeeder(教材)・EnrollmentSeeder(受講登録)の後に実行する。
 */
final class AiChatSeeder extends Seeder
{
    public function run(): void
    {
        $student = User::query()->where('email', 'student@certify-lms.test')->first();
        if ($student === null) {
            return;
        }

        $algorithm = $this->section('2.1 アルゴリズムの基本');
        $binary = $this->section('1.1 2 進数の表現');
        $kihon = $algorithm !== null ? $this->enrollmentFor($student, $algorithm) : null;

        if ($algorithm !== null) {
            $this->conversation($student, $kihon, $algorithm, '計算量のオーダーと二分探索', Carbon::now()->subMinutes(40), [
                ['user', '二分探索の計算量が O(log n) になる理由を教えてください。'],
                ['assistant', "二分探索は、1 回の比較で探す範囲を **半分** に絞り込みます。\n\n- n 個 → n/2 個 → n/4 個 → … → 1 個\n- 範囲が 1 個になるまでの比較回数を k とすると、n / 2^k = 1 → **k = log₂ n**\n\nそのため、最悪でも約 log₂ n 回の比較で見つかり、計算量は **O(log n)** になります。例えば 1,024 件なら最大 10 回程度です。"],
                ['user', '線形探索と比べると、どれくらい違いますか?'],
                ['assistant', "データ件数 n に対する最大比較回数で比べると、次のようになります。\n\n| n | 線形探索 O(n) | 二分探索 O(log n) |\n|---|---|---|\n| 1,000 | 1,000 回 | 約 10 回 |\n| 1,000,000 | 1,000,000 回 | 約 20 回 |\n\nただし二分探索は **データが整列済み** であることが前提です。試験では「前提条件」もよく問われるので、セットで覚えておきましょう。"],
            ]);
        }

        $this->conversation($student, $kihon, null, '午後試験の時間配分', Carbon::now()->subMinutes(15), [
            ['user', '基本情報の科目 B で、時間が足りなくなります。時間配分のコツはありますか?'],
            ['assistant', "まず **1 問あたりの目安時間** を決めておくのがおすすめです。\n\n1. 全体の時間を問題数で割って、1 問の上限時間を決める\n2. 上限を超えたら印を付けて次へ進み、最後に戻る\n3. 過去問を時間を計って解き、自分が時間を使いすぎる分野を把握する\n\n詳しい学習計画は、コーチとの面談でも相談してみてください。"],
            ['user', 'アルゴリズムの問題で、トレース表を速く書くコツを教えてください。'],
            ['error', 'HTTP 503: The model is overloaded. Please try again later.'],
        ]);

        $this->conversation($student, null, null, '学習習慣を続けるコツ', Carbon::now()->subDays(3), [
            ['user', '毎日勉強を続けるコツはありますか?'],
            ['assistant', "続けるためには、**ハードルを下げる** のが効果的です。\n\n- 「1 日 15 分」など、確実にできる量から始める\n- 勉強する時間と場所を固定する\n- できた日を記録して、連続日数を見える化する\n\nダッシュボードの学習ストリークも活用してみてください。"],
        ]);

        if ($binary !== null) {
            $this->conversation($student, $this->enrollmentFor($student, $binary), $binary, '2 進数と 16 進数の変換', Carbon::now()->subDays(12), [
                ['user', '2 進数を 16 進数に変換する簡単な方法はありますか?'],
                ['assistant', "2 進数を **下位から 4 桁ずつ** 区切り、それぞれを 16 進数の 1 桁に置き換えます。\n\n例: `11001` → `0001 1001` → `1` と `9` → **0x19**\n\n4 桁(4 ビット)は 0〜15 を表せるので、16 進数の 1 桁とちょうど対応します。"],
            ]);
        }
    }

    /**
     * @param list<array{0: 'user'|'assistant'|'error', 1: string}> $script
     */
    private function conversation(User $student, ?Enrollment $enrollment, ?Section $section, string $title, Carbon $lastAt, array $script): void
    {
        $count = count($script);
        $startedAt = $lastAt->copy()->subMinutes(2 * ($count - 1));

        $conversation = AiChatConversation::query()->create([
            'user_id' => $student->id,
            'enrollment_id' => $enrollment?->id,
            'section_id' => $section?->id,
            'title' => $title,
            'last_message_at' => $lastAt,
        ]);
        $conversation->forceFill(['created_at' => $startedAt, 'updated_at' => $lastAt])->save();

        foreach ($script as $i => [$kind, $text]) {
            $at = $startedAt->copy()->addMinutes(2 * $i);
            $message = AiChatMessage::query()->create([
                'ai_chat_conversation_id' => $conversation->id,
                'role' => $kind === 'user' ? AiChatMessageRole::User : AiChatMessageRole::Assistant,
                'content' => $kind === 'error' ? '' : $text,
                'status' => $kind === 'error' ? AiChatMessageStatus::Error : AiChatMessageStatus::Completed,
                'error_detail' => $kind === 'error' ? $text : null,
            ]);
            $message->forceFill(['created_at' => $at, 'updated_at' => $at])->save();
        }
    }

    private function section(string $title): ?Section
    {
        return Section::query()->where('title', $title)->first();
    }

    private function enrollmentFor(User $student, Section $section): ?Enrollment
    {
        $section->loadMissing('chapter.part');

        return Enrollment::query()
            ->where('user_id', $student->id)
            ->where('certification_id', $section->chapter->part->certification_id)
            ->first();
    }
}
