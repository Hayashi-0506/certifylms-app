<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
    | Google カレンダー連携(S-A-01)。コーチ本人の Google アカウントと OAuth 2.0 で連携する。
    | driver: google = 実際の Google API / fake = 外部通信をしないローカル確認・テスト用の実装
    */
    'google_calendar' => [
        'driver' => env('GOOGLE_CALENDAR_DRIVER', 'google'),
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect_uri' => env('GOOGLE_CALENDAR_REDIRECT_URI', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/settings/google-calendar/callback'),
        // Google API 1 回あたりのタイムアウト(秒)。Google 障害時に予約画面が固まらないよう短めに取る
        'timeout' => (float) env('GOOGLE_CALENDAR_TIMEOUT', 5),
        // fake driver で「Google カレンダーに予定がある」とみなす毎日の時間帯(カンマ区切り HH:MM-HH:MM)
        'fake_busy' => env('GOOGLE_CALENDAR_FAKE_BUSY', '20:00-21:00'),
    ],

    /*
    | 追加面談購入(S-A-03)。決済画面は Stripe Checkout に任せ、決済結果は Webhook で受け取る。
    | driver: stripe = 実際の Stripe API / fake = Stripe に接続せず、決済画面を飛ばして完了扱いにするローカル確認・テスト用の実装
    */
    'stripe' => [
        'driver' => env('STRIPE_DRIVER', 'stripe'),
        'secret' => env('STRIPE_SECRET'),
        // Webhook の署名検証に使う署名シークレット(whsec_...)。未設定のときは通知をすべて拒否する
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        // 署名のタイムスタンプの許容誤差(秒)。古い通知の再送(リプレイ)を拒否する
        'webhook_tolerance' => (int) env('STRIPE_WEBHOOK_TOLERANCE', 300),
        // 決済画面の有効期限(分)。Stripe の下限は 30 分。期限が切れた購入は「失敗」になる
        'checkout_expires_minutes' => (int) env('STRIPE_CHECKOUT_EXPIRES_MINUTES', 30),
    ],

];
