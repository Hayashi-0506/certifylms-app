<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\CertificationStatus;
use App\Enums\EnrollmentStatus;
use App\Enums\TermType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Certificate;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use App\Models\EnrollmentNote;
use App\Models\EnrollmentStatusLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * 開発用 受講登録シーダー。
 *
 * **設計思想(Seeder 業界標準: 状態網羅 + 固定アカウント、派生・運用系)**:
 *
 * 1. **固定アカウント**(deterministic): 動作確認・スクショ撮影で安定して参照できる「決まったユーザー」の受講登録を生成する。
 *    - `student@certify-lms.test` を CertificationSeeder 投入の published 資格 4 件に learning で登録(ダッシュボードの合格可能性バンド safe / warning / danger / データ不足 を 1 画面で網羅するため)
 *    - 1 件目に達成済 / 未達成の個人目標を混在させて 5 件、2 件目に未達成 1 件を追加
 *      (達成 / 未達成の視覚区別・表示順・達成マーク / 解除・編集 / 削除の即時確認用)
 *    - coach@(`coach1`) / coach2@ / admin@ が固定 student の Enrollment にコーチメモを残す
 *      (1 件目: coach1 + admin / 3 件目: coach1 + coach2 が混在 / 4 件目: coach2 のみ = coach1 の担当外。
 *       編集・削除の出し分け、管理者の越境操作、担当外の閲覧拒否、受講生本人には見えないことの確認用)
 *
 * 2. **状態網羅 demo データ**(Factory + state + count): 一覧 / フィルタ / 状態遷移ボタン / 認可境界が各 status で動くことを実機確認する。
 *    - learning(基礎ターム)/ learning(実践ターム)/ passed / failed / learning(試験日未設定) の 5 パターンを demo student に循環配分
 *    - passed Enrollment には Certificate(`certificates`)を INSERT し、PDF 実体も生成(修了済み → PDF DL の実機確認用)
 *    - 担当 coach が割り当てられている資格 Enrollment にはコーチメモを 1-2 件散らす(coach 動線の即時確認用)
 *    - demo student の Enrollment に個人目標を 0〜3 件散らす(担当コーチ / 管理者の閲覧、他受講生の拒否の確認用)
 *
 * 依存順序: `UserSeeder` → `CertificationSeeder`(担当 coach 割当含む)→ 本 Seeder。
 */
final class EnrollmentSeeder extends Seeder
{
    public function run(): void
    {
        $publishedCertifications = Certification::query()
            ->where('status', CertificationStatus::Published->value)
            ->orderBy('created_at')
            ->get();

        if ($publishedCertifications->isEmpty()) {
            $this->command?->warn('EnrollmentSeeder: 公開済資格がありません。先に CertificationSeeder を実行してください。');

            return;
        }

        $fixedStudent = User::query()->where('email', 'student@certify-lms.test')->first();
        // UserSeeder で投入される in_progress 受講生 demo の件数(8 件)に合わせて取得。
        // 固定 student と面談残数 0 の固定 student は別ハンドリングするので whereNotIn で除外し、残り 8 件を循環パターンに割当てる。
        $demoStudents = User::query()
            ->where('role', UserRole::Student->value)
            ->where('status', UserStatus::InProgress->value)
            ->whereNotIn('email', ['student@certify-lms.test', 'student-noquota@certify-lms.test'])
            ->limit(8)
            ->get();

        if ($fixedStudent === null && $demoStudents->isEmpty()) {
            $this->command?->warn('EnrollmentSeeder: 受講生が存在しません。先に UserSeeder を実行してください。');

            return;
        }

        $admin = User::query()->where('role', UserRole::Admin->value)->orderBy('created_at')->first();

        if ($fixedStudent !== null) {
            $this->enrollFixedStudent($fixedStudent, $publishedCertifications, $admin);
        }

        $this->enrollDemoStudents($demoStudents, $publishedCertifications, $admin);
        $this->enrollNoQuotaStudent($publishedCertifications);
    }

    /**
     * 面談残数 0 の受講生を公開資格 1 件に learning で登録する。
     *
     * 面談予約画面は学習中の受講登録を前提とするため、残数 0 での予約拒否を実機確認できるよう
     * 受講登録を 1 件用意する(面談回数の消化は MentoringSeeder が行う)。
     *
     * @param Collection<int, Certification> $publishedCerts
     */
    private function enrollNoQuotaStudent($publishedCerts): void
    {
        $student = User::query()->where('email', 'student-noquota@certify-lms.test')->first();
        $certification = $publishedCerts->first();

        if ($student === null || $certification === null) {
            return;
        }

        $enrollment = Enrollment::firstOrCreate(
            [
                'user_id' => $student->id,
                'certification_id' => $certification->id,
            ],
            [
                'status' => EnrollmentStatus::Learning->value,
                'current_term' => TermType::BasicLearning->value,
                'exam_date' => now()->addMonths(2)->toDateString(),
                'passed_at' => null,
            ],
        );

        EnrollmentStatusLog::firstOrCreate(
            ['enrollment_id' => $enrollment->id, 'to_status' => EnrollmentStatus::Learning->value],
            [
                'from_status' => null,
                'changed_by_user_id' => $student->id,
                'changed_at' => now()->subDays(20),
                'changed_reason' => '新規登録',
            ],
        );
    }

    /**
     * 固定 student に published 資格 4 件を learning で登録し、1 件目に個人目標 + 各件にコーチメモを添える。
     *
     * 4 件にするのは、ダッシュボードの合格可能性バンド(safe / warning / danger / データ不足)を 1 画面で
     * 網羅させるため(各 Enrollment の模試スコアは MockExamSeeder が帯ごとに作り分ける)。
     *
     * @param Collection<int, Certification> $publishedCerts
     */
    private function enrollFixedStudent(User $student, $publishedCerts, ?User $admin): void
    {
        $targets = $publishedCerts->take(4);

        foreach ($targets as $index => $certification) {
            $enrollment = Enrollment::firstOrCreate(
                [
                    'user_id' => $student->id,
                    'certification_id' => $certification->id,
                ],
                [
                    'status' => EnrollmentStatus::Learning->value,
                    'current_term' => TermType::BasicLearning->value,
                    'exam_date' => now()->addMonths(2 + $index)->toDateString(),
                    'passed_at' => null,
                ],
            );

            EnrollmentStatusLog::firstOrCreate(
                ['enrollment_id' => $enrollment->id, 'to_status' => EnrollmentStatus::Learning->value],
                [
                    'from_status' => null,
                    'changed_by_user_id' => $student->id,
                    'changed_at' => now()->subDays(30 - $index * 10),
                    'changed_reason' => '新規登録',
                ],
            );

            if ($index <= 1) {
                $this->seedFixedStudentGoals($enrollment, $index);
            }

            $this->seedFixedStudentNotes($enrollment, $index, $admin);
        }
    }

    /**
     * demo 受講生に対し各 status を網羅した受講登録を投入する(admin の status フィルタ・状態遷移ボタンの実機確認用)。
     *
     * @param Collection<int, User> $demoStudents
     * @param Collection<int, Certification> $publishedCerts
     */
    private function enrollDemoStudents($demoStudents, $publishedCerts, ?User $admin): void
    {
        $patterns = [
            ['state' => 'learning', 'examDays' => 60],
            ['state' => 'learning', 'examDays' => 14, 'mockPractice' => true],
            ['state' => 'passed', 'examDays' => -10],
            ['state' => 'failed', 'examDays' => -3],
            ['state' => 'learning', 'examDays' => null],
        ];

        foreach ($demoStudents as $i => $student) {
            $pattern = $patterns[$i % count($patterns)];
            $certification = $publishedCerts->get($i % $publishedCerts->count());
            if ($certification === null) {
                continue;
            }

            $factory = Enrollment::factory()->for($student)->for($certification);
            $factory = match ($pattern['state']) {
                'learning' => $factory->learning(),
                'passed' => $factory->passed(),
                'failed' => $factory->failed(),
            };
            if (! empty($pattern['mockPractice'])) {
                $factory = $factory->mockPractice();
            }
            if ($pattern['examDays'] === null) {
                $factory = $factory->withoutExamDate();
            }

            $passedAt = $pattern['state'] === 'passed' ? now()->subDays(7) : null;

            $enrollment = $factory->create([
                'exam_date' => $pattern['examDays'] === null
                    ? null
                    : now()->addDays($pattern['examDays'])->toDateString(),
                'passed_at' => $passedAt,
            ]);

            $this->seedStatusLogs($enrollment, $pattern['state'], $student);
            $this->seedDemoGoals($enrollment, $i);
            $this->seedDemoNotes($enrollment, $i);

            if ($pattern['state'] === 'passed') {
                $this->issueCertificate($enrollment, $passedAt);
            }
        }
    }

    private function seedStatusLogs(Enrollment $enrollment, string $finalState, User $student): void
    {
        EnrollmentStatusLog::factory()->for($enrollment)->create([
            'from_status' => null,
            'to_status' => EnrollmentStatus::Learning->value,
            'changed_by_user_id' => $student->id,
            'changed_at' => $enrollment->created_at,
            'changed_reason' => '新規登録',
        ]);

        if ($finalState === 'passed') {
            EnrollmentStatusLog::factory()->for($enrollment)->create([
                'from_status' => EnrollmentStatus::Learning->value,
                'to_status' => EnrollmentStatus::Passed->value,
                'changed_by_user_id' => $student->id,
                'changed_at' => $enrollment->passed_at ?? now(),
                'changed_reason' => '受講生による修了証受領',
            ]);
        }

        if ($finalState === 'failed') {
            EnrollmentStatusLog::factory()->for($enrollment)->create([
                'from_status' => EnrollmentStatus::Learning->value,
                'to_status' => EnrollmentStatus::Failed->value,
                'changed_by_user_id' => null,
                'changed_at' => now()->subDay(),
                'changed_reason' => '試験日超過による自動失敗',
            ]);
        }
    }

    /**
     * passed Enrollment に対し、修了証(`certificates`)行を INSERT し PDF 実体も生成する。
     *
     * 受講生 enrollments.show の「修了済み → PDF DL リンク」と修了証 DL の実機確認用。
     */
    private function issueCertificate(Enrollment $enrollment, ?Carbon $passedAt): void
    {
        if (Certificate::query()->where('enrollment_id', $enrollment->id)->exists()) {
            return;
        }

        $certificate = Certificate::factory()
            ->forEnrollment($enrollment)
            ->create([
                'issued_at' => $passedAt ?? now(),
            ]);
    }

    /**
     * 固定 student の個人目標。1 件目の受講登録に達成済 2 件 + 未達成 3 件(期日あり / 期限切れ / 期日なし)、
     * 2 件目に未達成 1 件を投入する。タイトルで firstOrCreate し、再実行しても重複させない。
     */
    private function seedFixedStudentGoals(Enrollment $enrollment, int $index): void
    {
        $goals = $index === 0
            ? [
                ['title' => '過去問 5 年分を解き終える', 'description' => '午前・午後とも 1 年分ずつ時間を計って解く。', 'target_date' => now()->addDays(21), 'achieved_at' => null],
                ['title' => '模試で合格点を超える', 'description' => null, 'target_date' => now()->addDays(45), 'achieved_at' => null],
                ['title' => '苦手分野(ネットワーク)の Section を読み終える', 'description' => '期日を過ぎたので来週までに巻き返す。', 'target_date' => now()->subDays(3), 'achieved_at' => null],
                ['title' => '毎日 30 分の学習を 2 週間続ける', 'description' => null, 'target_date' => now()->subDays(5), 'achieved_at' => now()->subDays(6)],
                ['title' => '基礎ターム教材を一通り読む', 'description' => '用語集も合わせて確認した。', 'target_date' => null, 'achieved_at' => now()->subDays(12)],
            ]
            : [
                ['title' => '学習計画を立てる', 'description' => null, 'target_date' => null, 'achieved_at' => null],
            ];

        foreach ($goals as $goal) {
            EnrollmentGoal::firstOrCreate(
                ['enrollment_id' => $enrollment->id, 'title' => $goal['title']],
                [
                    'description' => $goal['description'],
                    'target_date' => $goal['target_date']?->toDateString(),
                    'achieved_at' => $goal['achieved_at'],
                ],
            );
        }
    }

    /**
     * demo student の受講登録に個人目標を 0〜3 件(達成済を含む)散らす。
     */
    private function seedDemoGoals(Enrollment $enrollment, int $i): void
    {
        $count = $i % 4;

        for ($n = 0; $n < $count; $n++) {
            $factory = EnrollmentGoal::factory()->forEnrollment($enrollment);
            $factory = $n === 0 && $count >= 2 ? $factory->achieved() : $factory;

            $factory->create();
        }
    }

    /**
     * 固定 student の受講登録にコーチメモを投入する。資格の担当割当(CertificationSeeder)に合わせて作成者を分ける:
     * - 1 件目(coach1 担当): coach1 × 2 + admin × 1
     * - 3 件目(coach1 / coach2 両担当): coach1 × 1 + coach2 × 1
     * - 4 件目(coach2 担当 = coach1 の担当外): coach2 × 1
     * 本文で firstOrCreate し、再実行しても重複させない。
     */
    private function seedFixedStudentNotes(Enrollment $enrollment, int $index, ?User $admin): void
    {
        $coach1 = User::query()->where('email', 'coach@certify-lms.test')->first();
        $coach2 = User::query()->where('email', 'coach2@certify-lms.test')->first();

        $notes = match ($index) {
            0 => [
                [$coach1, 'Q&A でサブネット計算に躓いていた。演習問題の解説ページを案内済み。', 10],
                [$coach1, '最近 chat の応答が遅れている。次回面談で学習時間の確保状況を確認したい。', 4],
                [$admin, '運営メモ: 受験日の変更希望あり。次回面談で本人の意向を確認してください。', 2],
            ],
            2 => [
                [$coach1, 'リスニングの Part 3 で失点が多い。シャドーイング教材を紹介した。', 6],
                [$coach2, '(申し送り) 次回面談では模試の結果を一緒に振り返る予定です。', 1],
            ],
            3 => [
                [$coach2, '仕訳の基本は定着している。次は精算表の演習に進む。', 3],
            ],
            default => [],
        };

        foreach ($notes as [$author, $body, $daysAgo]) {
            if ($author === null) {
                continue;
            }

            $note = EnrollmentNote::firstOrCreate(
                ['enrollment_id' => $enrollment->id, 'body' => $body],
                ['author_id' => $author->id],
            );

            if ($note->wasRecentlyCreated) {
                $note->forceFill(['created_at' => now()->subDays($daysAgo), 'updated_at' => now()->subDays($daysAgo)])->save();
            }
        }
    }

    /**
     * demo student の受講登録に、担当コーチ(複数なら交互)のメモを 1〜2 件散らす。担当コーチがいない資格には投入しない。
     */
    private function seedDemoNotes(Enrollment $enrollment, int $i): void
    {
        $coaches = $enrollment->certification()->first()?->coaches()->orderBy('email')->get() ?? collect();

        if ($coaches->isEmpty()) {
            return;
        }

        $count = 1 + $i % 2;

        for ($n = 0; $n < $count; $n++) {
            EnrollmentNote::factory()
                ->forEnrollment($enrollment)
                ->byAuthor($coaches->get(($i + $n) % $coaches->count()))
                ->create(['created_at' => now()->subDays(($n + 1) * 3)]);
        }
    }
}
