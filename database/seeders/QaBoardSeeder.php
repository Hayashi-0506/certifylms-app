<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\CertificationStatus;
use App\Enums\QaThreadStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Certification;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;

/**
 * 開発用 質問掲示板(qa-board)シーダー。
 *
 * **設計思想(Seeder 業界標準: 状態網羅 + 固定アカウント)**:
 *
 * 1. **公開中の資格ごとにスレッドを散布**: 未回答(Open + 回答 0)/ 対応中(Open + 回答あり)/ 解決済 を混在させ、
 *    回答数(0〜3 件)と作成日時(直近 60 日)をばらつかせる。合計が 1 ページ(20 件)を超えるようにし、
 *    絞り込み・新着順・ページネーション・削除の動作を確認できるようにする。
 *
 * 2. **固定 student(`student@certify-lms.test`)を投稿者にしたスレッドを用意**: 未回答(= 削除できる)/
 *    対応中(= 解決済にできる、回答ありのため削除不可)/ 解決済(= 未解決に戻せる)の 3 パターン。
 *
 * 3. **公開停止中(アーカイブ)の資格にも少数投入**: 受講生・コーチからは見えず、管理者モデレーション画面にだけ
 *    表示されることを確認するため。
 *
 * 依存順序: `UserSeeder` → `CertificationSeeder`(担当コーチ割当含む)→ 本 Seeder。
 */
final class QaBoardSeeder extends Seeder
{
    private const THREADS_PER_CERTIFICATION = 6;

    public function run(): void
    {
        $fixedStudent = User::query()->where('email', 'student@certify-lms.test')->first();
        $students = User::query()
            ->where('role', UserRole::Student->value)
            ->where('status', UserStatus::InProgress->value)
            ->get();

        if ($fixedStudent === null || $students->isEmpty()) {
            $this->command?->warn('QaBoardSeeder: 受講生が存在しません。先に UserSeeder を実行してください。');

            return;
        }

        $publishedCerts = Certification::query()
            ->where('status', CertificationStatus::Published->value)
            ->with('coaches')
            ->orderBy('name')
            ->get();

        if ($publishedCerts->isEmpty()) {
            $this->command?->warn('QaBoardSeeder: 公開中の資格が存在しません。先に CertificationSeeder を実行してください。');

            return;
        }

        $otherStudents = $students->reject(fn (User $u) => $u->id === $fixedStudent->id)->values();

        foreach ($publishedCerts as $certification) {
            $this->seedScatteredThreads($certification, $otherStudents->isEmpty() ? $students : $otherStudents, $students);
        }

        $this->seedFixedStudentThreads($fixedStudent, $publishedCerts->first(), $students);
        $this->seedArchivedCertificationThreads($students);
    }

    /**
     * 資格 1 件に状態・回答数・作成日時をばらつかせたスレッドを投入する。
     *
     * @param Collection<int, User> $authors
     * @param Collection<int, User> $students
     */
    private function seedScatteredThreads(Certification $certification, Collection $authors, Collection $students): void
    {
        $topics = $this->topicsFor($certification);

        for ($i = 0; $i < self::THREADS_PER_CERTIFICATION; $i++) {
            $topic = $topics[$i % count($topics)];
            $createdAt = now()->subDays(fake()->numberBetween(1, 60))->subMinutes(fake()->numberBetween(0, 1440));

            // 状態の循環: 未回答 → 対応中 → 解決済 → 対応中 → 未回答 → 解決済
            [$status, $replyCount] = match ($i % 6) {
                0, 4 => [QaThreadStatus::Open, 0],
                1, 3 => [QaThreadStatus::Open, fake()->numberBetween(1, 3)],
                default => [QaThreadStatus::Resolved, fake()->numberBetween(1, 3)],
            };

            $thread = $this->createThread($certification, $authors->random(), $topic, $status, $createdAt);
            $this->createReplies($thread, $certification, $students, $replyCount, $createdAt);
        }
    }

    /**
     * 固定 student の「自分の質問」3 パターン(削除 / 解決マーク / 未解決に戻す の動線確認用)。
     *
     * @param Collection<int, User> $students
     */
    private function seedFixedStudentThreads(User $student, Certification $certification, Collection $students): void
    {
        $topics = $this->topicsFor($certification);

        // 未回答: 投稿者本人が削除できる
        $this->createThread($certification, $student, $topics[0], QaThreadStatus::Open, now()->subHours(3));

        // 対応中: 回答があるため削除不可、解決済にできる
        $answered = $this->createThread($certification, $student, $topics[1], QaThreadStatus::Open, now()->subDays(2));
        $this->createReplies($answered, $certification, $students, 2, now()->subDays(2));

        // 解決済: 未解決に戻せる
        $resolved = $this->createThread($certification, $student, $topics[2], QaThreadStatus::Resolved, now()->subDays(10));
        $this->createReplies($resolved, $certification, $students, 1, now()->subDays(10));
    }

    /**
     * @param Collection<int, User> $students
     */
    private function seedArchivedCertificationThreads(Collection $students): void
    {
        $archived = Certification::query()
            ->where('status', CertificationStatus::Archived->value)
            ->with('coaches')
            ->first();

        if ($archived === null) {
            return;
        }

        $topics = $this->topicsFor($archived);
        $this->createThread($archived, $students->random(), $topics[0], QaThreadStatus::Open, now()->subDays(90));
        $old = $this->createThread($archived, $students->random(), $topics[1], QaThreadStatus::Resolved, now()->subDays(120));
        $this->createReplies($old, $archived, $students, 2, now()->subDays(120));
    }

    /**
     * @param array{title: string, body: string} $topic
     */
    private function createThread(
        Certification $certification,
        User $author,
        array $topic,
        QaThreadStatus $status,
        CarbonInterface $createdAt,
    ): QaThread {
        $thread = new QaThread;
        $thread->forceFill([
            'certification_id' => $certification->id,
            'user_id' => $author->id,
            'title' => $topic['title'],
            'body' => $topic['body'],
            'status' => $status->value,
            'resolved_at' => $status === QaThreadStatus::Resolved ? $createdAt->copy()->addDays(2) : null,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])->save();

        return $thread;
    }

    /**
     * 担当コーチ(いれば優先)と他受講生から回答を作る。回答はスレッド作成後に時系列で並べる。
     *
     * @param Collection<int, User> $students
     */
    private function createReplies(
        QaThread $thread,
        Certification $certification,
        Collection $students,
        int $count,
        CarbonInterface $threadCreatedAt,
    ): void {
        $answerers = $certification->coaches->concat(
            $students->reject(fn (User $u) => $u->id === $thread->user_id),
        )->values();

        if ($answerers->isEmpty() || $count === 0) {
            return;
        }

        $lastAt = $threadCreatedAt->copy();

        for ($i = 0; $i < $count; $i++) {
            // 1 件目は担当コーチがいればコーチ、それ以降はランダム
            $answerer = $i === 0 && $certification->coaches->isNotEmpty()
                ? $certification->coaches->first()
                : $answerers->random();

            $lastAt = $lastAt->copy()->addHours(fake()->numberBetween(1, 20));

            $reply = new QaReply;
            $reply->forceFill([
                'qa_thread_id' => $thread->id,
                'user_id' => $answerer->id,
                'body' => $answerer->role === UserRole::Coach
                    ? '教材の該当 Section を見直すと整理しやすいです。ポイントは「定義 → 具体例 → 過去問での問われ方」の順に確認することです。それでも詰まる箇所があれば、どこまで理解できたかを追記してください。'
                    : '自分も同じところで迷いました。過去問を 3 年分解いてパターンを掴んだら理解が進みました。参考になれば。',
                'created_at' => $lastAt,
                'updated_at' => $lastAt,
            ]);
            // シーダーでは作成日時を明示するため、スレッドの updated_at の自動 touch は使わず手動で揃える
            $reply->saveQuietly();
        }

        $thread->forceFill(['updated_at' => $lastAt])->saveQuietly();
    }

    /**
     * 資格名に応じた質問サンプル。該当なしは汎用の学習相談。
     *
     * @return array<int, array{title: string, body: string}>
     */
    private function topicsFor(Certification $certification): array
    {
        $name = $certification->name;

        if (str_contains($name, '情報')) {
            return [
                ['title' => '2 分探索木の平均比較回数がイメージできません', 'body' => "教材の探索アルゴリズムの Section で、2 分探索木の平均比較回数が O(log n) になる理由がイメージできません。\n線形探索との違いは分かるのですが、木が偏った場合との違いも含めて教えてください。"],
                ['title' => 'サブネットマスクの計算で毎回つまずきます', 'body' => "/26 のときに使えるホスト数を求める問題で、2 の何乗から 2 を引くのかが混乱します。\nブロードキャストアドレスを引く理由も含めて整理したいです。"],
                ['title' => '正規化(第 3 正規形)の判断基準について', 'body' => '推移的関数従属があるかどうかの見分け方がよく分かりません。過去問の表で練習しても毎回迷います。'],
                ['title' => '稼働率の直列・並列の計算方法', 'body' => '並列構成の稼働率を 1 - (1 - a)(1 - b) で求める理由が腑に落ちません。直感的な説明があれば知りたいです。'],
                ['title' => '午後問題の時間配分のコツ', 'body' => '模試で午後問題が最後まで解けませんでした。皆さんはどの順番で、何分ずつ配分していますか？'],
            ];
        }

        if (str_contains($name, '簿記')) {
            return [
                ['title' => '連結会計の非支配株主持分の計算が合いません', 'body' => '子会社の利益剰余金のうち非支配株主に按分する額の計算で、毎回金額がずれます。どこで間違えやすいでしょうか。'],
                ['title' => '有価証券の評価替えの仕訳について', 'body' => 'その他有価証券の評価差額を翌期首に振り戻す理由が分かりません。'],
                ['title' => '工業簿記の差異分析(価格差異・数量差異)', 'body' => 'シュラッター図を書いても、どちらが価格差異でどちらが数量差異か混乱します。'],
            ];
        }

        if (str_contains($name, 'TOEIC')) {
            return [
                ['title' => 'Part 7 で時間が足りません', 'body' => 'ダブルパッセージ以降で毎回時間切れになります。設問を先に読むべきか、本文から読むべきか迷っています。'],
                ['title' => 'Part 3 の先読みのコツ', 'body' => '設問の先読みをすると音声を聞き逃してしまいます。先読みはどこまでやるのが良いでしょうか。'],
                ['title' => '語彙の覚え方について', 'body' => '単語帳を 1 周しても定着しません。おすすめの復習サイクルがあれば教えてください。'],
            ];
        }

        if (str_contains($name, 'PMP')) {
            return [
                ['title' => 'EVM の CPI と SPI の使い分け', 'body' => 'CPI と SPI が両方 1 未満のとき、どちらを優先して対策すべきか判断できません。'],
                ['title' => 'アジャイルとウォーターフォールの問題の見分け方', 'body' => '状況設問でどちらのアプローチを前提にするべきか読み取れずに間違えます。'],
                ['title' => 'リスク対応戦略(回避・転嫁・軽減・受容)の区別', 'body' => '保険をかけるのは転嫁、という以外の例が曖昧です。具体例があると助かります。'],
            ];
        }

        return [
            ['title' => '学習計画の立て方について', 'body' => '試験日まで 3 か月です。教材を一通り終えるのと模試を始めるタイミングのバランスに悩んでいます。'],
            ['title' => '模試の復習方法', 'body' => '模試で間違えた問題の復習をどこまでやるべきか迷っています。皆さんの復習方法を教えてください。'],
            ['title' => '苦手分野の克服方法', 'body' => '分野別ヒートマップで特定分野だけ正答率が低いです。効率的な克服方法はありますか？'],
        ];
    }
}
