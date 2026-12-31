<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| AI 相談(AI チャットボット)の設定 — S-A-02
|--------------------------------------------------------------------------
|
| システムプロンプトや上限値は管理画面 / DB ではなく、この設定(環境変数)で完結させる。
|
*/

return [

    // 機能全体のスイッチ。false にすると /ai-chat 配下のルートを登録せず(404)、ウィジェット・サイドバーの入口も出さない
    'enabled' => (bool) env('AI_CHAT_ENABLED', true),

    // LLM の実装。gemini = Gemini API / fake = 外部通信なしのダミー応答(ローカル確認・テスト用)
    'driver' => env('AI_CHAT_DRIVER', 'gemini'),

    'gemini' => [
        // 未設定(空)の環境では AiChatNotConfiguredException(500)を投げ、「利用できない」旨のエラー画面を出す
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-2.5-flash-lite'),
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        // 同期応答の待ち時間の上限(秒)。超えたら失敗として扱う
        'timeout' => (float) env('GEMINI_TIMEOUT', 60),
    ],

    // 受講生 1 人あたりの 1 日(0:00〜24:00、アプリのタイムゾーン)の送信回数の上限。AI 応答に失敗した送信も数える
    'daily_limit' => (int) env('AI_CHAT_DAILY_LIMIT', 50),

    // AI への入力に引き継ぐ直近のメッセージ件数(受講生・AI の発言を合わせた件数。今回の質問は含まない)
    'history_limit' => (int) env('AI_CHAT_HISTORY_LIMIT', 20),

    // 会話タイトルの AI 自動生成のスイッチ。false なら最初の質問から作った仮タイトルのまま
    'auto_title' => (bool) env('AI_CHAT_AUTO_TITLE', true),

    // システムプロンプト。受講生の文脈(資格・教材)はこの後ろに自動で添える
    'system_prompt' => env('AI_CHAT_SYSTEM_PROMPT', <<<'PROMPT'
あなたは資格学習プラットフォーム「Certify LMS」の学習補助 AI です。資格試験の勉強をしている受講生からの質問に、日本語で答えてください。
- 受講生が自分で理解できるよう、結論 → 理由 → 具体例の順に、簡潔に説明してください。
- 試験問題の答えだけを示すのではなく、考え方や解き方の手順を説明してください。
- 分からないこと・確信がないことは、推測で断定せず、その旨を伝えてください。
- 学習計画や進路など、コーチとの面談で相談したほうがよい内容は、コーチへの相談を勧めてください。
- 回答は Markdown で書いてかまいません。
PROMPT),

];
