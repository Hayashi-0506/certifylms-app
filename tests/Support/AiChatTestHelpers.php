<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Chapter;
use App\Models\Enrollment;
use App\Models\Part;
use App\Models\Section;
use App\Models\User;
use App\Services\AiChat\AiChatLlmClient;
use App\Services\AiChat\FakeAiChatClient;

/**
 * AI 相談(S-A-02)のテスト用ヘルパ。
 */
trait AiChatTestHelpers
{
    protected FakeAiChatClient $ai;

    protected function useFakeAi(): FakeAiChatClient
    {
        $this->ai = new FakeAiChatClient;
        $this->app->instance(AiChatLlmClient::class, $this->ai);

        return $this->ai;
    }

    protected function learningStudent(): User
    {
        return User::factory()->student()->inProgress()->create();
    }

    /**
     * 受講生の受講登録(学習中)を作り、既定の資格にする。
     */
    protected function enrollAsDefault(User $student): Enrollment
    {
        $enrollment = Enrollment::factory()->learning()->create(['user_id' => $student->id]);
        $student->forceFill(['default_enrollment_id' => $enrollment->id])->save();

        return $enrollment;
    }

    /**
     * 受講登録の資格に、受講生に公開中の Section を作る。
     */
    protected function publishedSection(Enrollment $enrollment, string $title = '2.1 アルゴリズムの基本', string $body = '## 計算量'): Section
    {
        $part = Part::factory()->forCertification($enrollment->certification)->published()->create(['title' => '第1部 基礎理論']);
        $chapter = Chapter::factory()->forPart($part)->published()->create(['title' => '第2章 アルゴリズム']);

        return Section::factory()->forChapter($chapter)->published()->withBody($body)->create(['title' => $title]);
    }
}
