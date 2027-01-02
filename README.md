# Certify LMS

マルチ資格対応の資格学習プラットフォームです。受講生は資格ごとの教材で学習し、演習問題・模擬試験で理解度を確かめながら、コーチの面談サポートを受けて資格取得を目指せます。

> プロジェクト構造・ドメインモデル・コードの読み進め方は [ONBOARDING.md](./ONBOARDING.md) を参照してください。

## 主な機能

| ロール | 機能 |
|---|---|
| 受講生（student） | 教材閲覧 / 演習問題・苦手分野ドリル / 模擬試験（分野別ヒートマップ・合格可能性スコア）/ 面談予約 / チャット / 学習時間・進捗・ストリーク管理 / 修了証の受領 |
| コーチ（coach） | 教材・演習問題・模試の管理 / 担当受講生の進捗フォロー / 面談対応・面談メモ / チャット |
| 管理者（admin） | ユーザー招待・管理 / 資格・資格分類マスタ管理 / 資格へのコーチ割当 / 面談回数の付与 / 全体ダッシュボード |

## 動作環境

- Docker Desktop / Docker Compose
- 開発環境は Laravel Sail で構築します（PHP コンテナ・MySQL・Mailpit・phpMyAdmin を起動）

## 環境構築手順

### 1. リポジトリの clone

```bash
git clone <このリポジトリの URL>
cd <リポジトリ名>
```

### 2. 環境変数ファイルの作成

```bash
cp .env.example .env
```

`.env.example` は Sail 向けに設定済みのため、コピーするだけでローカル開発を始められます（外部サービス連携のキーは後述）。

### 3. 依存パッケージのインストール（初回のみ）

`vendor/` がまだ無いため、初回のみ Docker 経由で Composer を実行します。

```bash
docker run --rm \
    -u "$(id -u):$(id -g)" \
    -v "$(pwd):/var/www/html" \
    -w /var/www/html \
    laravelsail/php84-composer:latest \
    composer install --ignore-platform-reqs
```

### 4. Sail エイリアスの設定（推奨）

```bash
alias sail='./vendor/bin/sail'
```

以降のコマンドはこのエイリアス前提で記載します（未設定の場合は `./vendor/bin/sail` に読み替えてください）。

### 5. コンテナの起動

```bash
sail up -d
```

キューの worker（`queue` コンテナ）も一緒に起動します。通知とメールは worker が送ります（[キュー](#キュー通知メールの送信)を参照）。

### 6. アプリケーションの初期化

```bash
sail artisan key:generate
sail artisan storage:link
sail artisan migrate:fresh --seed
```

`storage:link` は教材画像・プロフィール画像の配信に必要です。`migrate:fresh --seed` でテーブル作成とデモデータ投入が行われます（いつでも再実行してデータを初期状態に戻せます）。

### 7. フロントエンドのビルド

```bash
sail npm install
sail npm run build
```

Blade / CSS / JS を編集しながら開発する場合は、`build` の代わりに `sail npm run dev` を起動したままにしてください（Vite のホットリロードが効きます）。

### 8. 動作確認

http://localhost:8000 にアクセスし、下記の[ログインアカウント](#ログインアカウント)でログインできればセットアップ完了です。

## 開発環境 URL

| 用途 | URL |
|---|---|
| アプリケーション | http://localhost:8000 |
| phpMyAdmin（DB 確認） | http://localhost:8080 |
| Mailpit（メール確認） | http://localhost:8025 |

アプリケーションが送信するメール（招待メールなど）はすべて Mailpit に届きます。実際のメールは送信されません。

## ログインアカウント

`migrate:fresh --seed` 後、以下の固定アカウントが使えます（パスワードはすべて `password`）。

| ロール | メールアドレス | 備考 |
|---|---|---|
| 管理者 | admin@certify-lms.test | 全機能にアクセス可能 |
| コーチ | coach@certify-lms.test | IT 系資格の担当 |
| コーチ | coach2@certify-lms.test | ビジネス系資格の担当 |
| 受講生 | student@certify-lms.test | 受講中の資格・学習履歴・面談などのデモデータ付き |

このほか、ライフサイクル（招待中 / 受講中 / 卒業 / 退会）を網羅したデモユーザーが投入されます。

### 修了証 PDF

受講生が受講登録詳細で「修了証を受け取る」を押すと、その場で日本語の修了証 PDF（A4 横）を生成し、`storage/app/private/certificates/` に保存します。公開ディレクトリには置かないので、ダウンロードは `GET /certificates/{certificate}/download` からだけ行えます（受講生は本人分、コーチは担当資格分、管理者は全件）。日本語フォントは mPDF 同梱の Sun-ExtA を使うため、追加のフォントや設定は要りません。

`migrate:fresh --seed` で、発行済みの修了証すべてに PDF 実体が作られます。たとえば次の組み合わせで動作を確認できます。

| ログイン | 確認できること |
|---|---|
| student-graduated@certify-lms.test（卒業） | ダッシュボードから本人の修了証をダウンロードできる |
| coach@certify-lms.test | 担当資格（基本情報技術者試験など）の資格詳細「直近の修了証」からダウンロードできる |
| coach2@certify-lms.test | 担当外の基本情報技術者試験の修了証 URL を開くと 403 になる |
| admin@certify-lms.test | どの資格の修了証もダウンロードできる |

### 通知ポップオーバー（通知 JSON API）

受講生とコーチは、TopBar のベルを押すとその場で最新の通知（20 件）をポップオーバーで確認できます。行を押すと既読になって該当画面へ移動し、「全件既読」で未読をまとめて既読にできます。すべての通知は「すべての通知を見る」から一覧ページ（`/notifications`）で見られます。管理者は対象外で、ベルを押すと従来どおり一覧ページへ移動します（API を呼んだ場合は 0 件を返します）。

ポップオーバーは通知 JSON API（`/api/v1/notifications`）を Sanctum の SPA Cookie 認証で呼び出します。ログイン中のセッション Cookie と CSRF トークン（`GET /sanctum/csrf-cookie` で受け取る `XSRF-TOKEN` Cookie を `X-XSRF-TOKEN` ヘッダで返す）の両方がそろったリクエストだけが通ります。

| HTTP | パス | 内容 |
|---|---|---|
| GET | `/api/v1/notifications?tab=all\|unread` | 本人宛の通知（新しい順。`per_page` で 1〜50 件、省略時 20 件）と未読件数。遷移先のルート名とパラメータ（`link_route` / `link_params`）を含む |
| POST | `/api/v1/notifications/{notification}/read` | 1 件を既読化し、遷移先と未読件数を返す（他人の通知は 403） |
| POST | `/api/v1/notifications/read-all` | 本人宛の未読をまとめて既読化 |

`migrate:fresh --seed` で、student@certify-lms.test と coach@certify-lms.test に既読・未読が混ざった通知が 26 件ずつ入ります。

- 同一オリジン（`http://localhost:8000`）で動かす場合、追加の設定は要りません
- フロントエンドを別オリジンに置く場合は、`.env` の `SANCTUM_STATEFUL_DOMAINS` に FE のホスト（ポート込み）、`CORS_ALLOWED_ORIGINS` に FE のオリジンを追加し、`SESSION_DOMAIN` を共通の親ドメインにします

> 本サービスは**招待制**です。公開の会員登録画面はありません。新規ユーザーを作るには、管理者でログイン → ユーザー管理から招待 → Mailpit で招待メールの URL を開く → オンボーディング登録、という流れになります。

## キュー（通知・メールの送信）

通知（アプリ内 / メール）・招待メール・パスワード再設定メールは、リクエストの中では送らず `jobs` テーブルに積みます。送るのは worker です。**worker が動いていないと、通知もメールも届きません。**

### worker の起動

`sail up -d` で `queue` コンテナが起動し、`jobs` テーブルができしだい処理を始めます。

```bash
sail ps queue                 # 動いているか確認
sail logs -f queue            # 処理の様子を見る
sail artisan queue:restart    # コードや .env を変えたら実行（worker は起動時のコードを使い続けるため）
```

コンテナを使わずに動かす場合は、`sail artisan queue:work --tries=3 --backoff=10` を起動したままにします。

既存の環境に反映するときは、`.env` を `QUEUE_CONNECTION=database` に変え、`sail artisan migrate` と `sail up -d` を実行してください。

### 送信に失敗したとき

30 秒 → 2 分 → 10 分と間隔を空けて再試行します（初回を含めて 4 回）。それでも失敗したものは `failed_jobs` テーブルに残ります。原因を直してから再投入してください。

```bash
sail artisan queue:failed          # 失敗したジョブの一覧
sail artisan queue:retry <ID>      # 1 件だけ再投入（ID は一覧に表示される）
sail artisan queue:retry all       # すべて再投入
sail artisan queue:forget <ID>     # 再投入せずに削除
```

再投入しても、次の人・通知には送りません（ジョブは完了扱いになります）。

- 待っている間に退会・卒業した人への通知
- キャンセルされた面談や、時機を逃した面談のリマインダー

### 本番運用での注意

- worker は Supervisor などで常駐させ、異常終了したら再起動するようにします。デプロイのたびに `php artisan queue:restart` を実行してください
- メール内のリンクは worker が組み立てるため、`APP_URL` に公開 URL を設定してください
- 1 回の送信は 60 秒で打ち切ります。`config/queue.php` の `retry_after`（90 秒）は、必ずこれより長くします

## 管理者ダッシュボードの集計キャッシュ

全体 KPI と資格別修了率の集計結果を、既定のキャッシュ（`CACHE_DRIVER`）に保存します。

- 受講登録・合格・学習中止・再挑戦・受講解除があると、キャッシュを破棄し、次の表示で集計し直します
- 資格名の変更など、それ以外の変化は、保存時間が切れると反映されます
- 保存時間は `.env` の `DASHBOARD_ADMIN_CACHE_TTL`（秒、既定は 300）で変えられます。`0` にするとキャッシュしません
- DB を直接変更したときや `migrate:fresh --seed` の後は、`sail artisan cache:clear` で破棄してください

## テスト

```bash
sail artisan test                  # 全テスト実行
sail artisan test --filter=Xxx    # クラス名・メソッド名で絞り込み
sail artisan test --group=external-api            # 外部 API 連携（Google カレンダー / Gemini / Stripe）のテストだけ実行
sail artisan test --exclude-group=external-api    # 外部 API 連携のテストを除いて実行
```

テスト中は、外部 API へ実際に通信しません。モックしていない通信が起きると、送信の直前で止めてテストを失敗させます（`tests/Support/PreventsExternalRequests.php`）。外部 API 連携のテストを追加するときは、クラスに `#[Group('external-api')]` を付けてください。

| 連携 | 通信部分のテスト | 利用する側のテスト |
|---|---|---|
| Google カレンダー | Guzzle の `MockHandler` | `GoogleCalendarClient` を `FakeGoogleCalendarClient` か Mockery で差し替え |
| Gemini | `Http::fake()` | `AiChatLlmClient` を `FakeAiChatClient` で差し替え |
| Stripe の通知 | `StripeTestHelpers` で署名を付けて送信 | 同左 |

## コード整形

Laravel Pint を使用しています。コミット前に実行してください。

```bash
sail bin pint --dirty    # 変更ファイルのみ整形
sail bin pint --test     # 整形漏れの確認（CI 相当のチェック）
```

## 使用技術

- PHP 8.5 / Laravel 10
- MySQL 8.4
- Laravel Fortify（認証）/ Laravel Sanctum（API 認証）
- Blade + Tailwind CSS + Vite（JavaScript は素の JS、フレームワーク不使用）
- PHPUnit / Laravel Pint
- league/commonmark（教材本文の Markdown レンダリング）
- Pusher（チャットのリアルタイム配信）
- Docker（Laravel Sail）

## 環境変数

`.env.example` をコピーするだけで、すべての機能がローカルで動作します（メールは Mailpit に配信されます）。

- `QUEUE_CONNECTION` — 既定の `database` では worker が通知・メールを送ります（[キュー](#キュー通知メールの送信)を参照）。`sync` にすると、リクエストの中で同期送信します
- `PUSHER_*` — チャットのリアルタイム配信に使用します。有効にする場合は Pusher のキーを取得して設定し、`BROADCAST_DRIVER=pusher` に変更してください。未設定（既定の `BROADCAST_DRIVER=log`）でもメッセージの送受信自体は動作し、相手画面へのリアルタイム反映のみ行われません
- `GOOGLE_CALENDAR_*` / `GOOGLE_CLIENT_*` — コーチの Google カレンダー連携に使用します（下記）
- `AI_CHAT_*` / `GEMINI_*` — 受講生の AI 相談（Gemini）に使用します（下記）
- `STRIPE_*` — 受講生の追加面談購入（Stripe 決済）に使用します（下記）

### Google カレンダー連携

コーチは「設定 > 面談設定」から自分の Google アカウントを連携できます。連携すると、Google カレンダーに予定がある時刻が受講生の予約画面の空き枠から外れ、予約が成立した面談はコーチの Google カレンダー（プライマリカレンダー）に登録され、キャンセルされると削除されます。

- **ローカル（既定）**: `.env.example` は `GOOGLE_CALENDAR_DRIVER=fake` です。Google には接続せず、「連携する」を押すとそのまま連携済みになります。連携済みのコーチは毎日 `GOOGLE_CALENDAR_FAKE_BUSY`（既定 `20:00-21:00`）に Google の予定があるものとして扱われます。初期データでは、コーチ太郎（coach@certify-lms.test）が連携済み、コーチ花子（coach2@certify-lms.test）が未連携です
- **実際の Google と連携する場合**:
  1. Google Cloud Console でプロジェクトを作り、Google Calendar API を有効にする
  2. OAuth 同意画面を設定し、スコープ `openid` / `email` / `.../auth/calendar.events` / `.../auth/calendar.freebusy` を追加する（テスト中はテストユーザーに自分のアカウントを追加）
  3. 認証情報で「OAuth クライアント ID（ウェブアプリケーション）」を作り、承認済みのリダイレクト URI に `http://localhost:8000/settings/google-calendar/callback`（`GOOGLE_CALENDAR_REDIRECT_URI` と同じ値）を登録する
  4. `.env` を `GOOGLE_CALENDAR_DRIVER=google` にし、`GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET` を設定する
- Google との通信に失敗しても、空き枠の表示・予約・キャンセルは止まりません（その時点では Google の予定を考慮せず、予定の登録・削除も行わずに続行し、失敗はログに記録します）

> **本番運用での注意**: 連携のアクセストークン・リフレッシュトークンは `google_calendar_credentials` テーブルに**平文**で保存しています。本番環境では、Eloquent の `encrypted` キャスト等でトークンを暗号化して保存することを推奨します。

### AI 相談（Gemini）

学習中の受講生は、全画面右下のボタン（フローティングウィジェット）とサイドバーの「AI 相談」から、生成 AI（Gemini）に学習相談ができます。教材画面から開くとその教材の見出し（Part / Chapter / Section）と資格名を、それ以外では受講生の既定の資格を踏まえて回答します。

- **ローカル（既定）**: `.env.example` は `AI_CHAT_DRIVER=fake` です。Gemini には接続せず、ダミーの応答を返します。初期データでは、受講生（student@certify-lms.test）に 4 件の会話（教材から始めた会話・AI 応答がエラーの会話を含む）が入っています
- **実際の Gemini を使う場合**:
  1. [Google AI Studio](https://aistudio.google.com/apikey) で API キーを発行する
  2. `.env` を `AI_CHAT_DRIVER=gemini` にし、`GEMINI_API_KEY` を設定する（モデルは `GEMINI_MODEL`、既定 `gemini-2.5-flash-lite`）
  3. `sail artisan config:clear`
- `AI_CHAT_DRIVER=gemini` で `GEMINI_API_KEY` が空のときは、`/ai-chat` 配下が 500 になり、「利用できない」旨のエラー画面を表示します（`AiChatNotConfiguredException`）
- その他の設定（`config/ai-chat.php`）

| 環境変数 | 既定値 | 内容 |
|---|---|---|
| `AI_CHAT_ENABLED` | `true` | `false` で機能全体を無効化（`/ai-chat` 配下のルートを登録せず 404。ウィジェット・サイドバーの入口も出ない） |
| `AI_CHAT_DAILY_LIMIT` | `50` | 受講生 1 人あたりの 1 日（0:00〜24:00）の送信回数の上限。AI 応答に失敗した送信も数える |
| `AI_CHAT_HISTORY_LIMIT` | `20` | AI への入力に引き継ぐ直近のメッセージ件数 |
| `AI_CHAT_AUTO_TITLE` | `true` | `false` で会話タイトルの AI 自動生成を止める |
| `AI_CHAT_SYSTEM_PROMPT` | （config に記載） | システムプロンプト |
| `GEMINI_TIMEOUT` | `60` | Gemini の応答を待つ上限（秒） |

- AI 応答のモデル名・トークン数・応答時間は `ai_chat_messages` テーブルと `storage/logs/ai-chat-*.log` に記録します（受講生には表示しません）。ログに質問・回答の本文は残しません
- `AI_CHAT_ENABLED` を切り替えたら `sail artisan optimize:clear` を実行してください（ルートの登録を切り替えるため、`route:cache` を使う環境ではキャッシュの作り直しが必要です）
- 教材の本文は AI に渡しません（RAG・本文埋め込みは見送り）

### 追加面談購入（Stripe）

学習中の受講生は、ダッシュボード・面談予約画面・面談回数履歴の「追加面談を購入」から面談パックを選び、Stripe の決済画面（Stripe Checkout）で支払います。決済が完了すると、購入した回数が残面談回数に加算されます。カード情報は Stripe の画面で入力し、本アプリには届きません。

- **ローカル（既定）**: `.env.example` は `STRIPE_DRIVER=fake` です。Stripe には接続せず、「このパックを購入」を押すと決済画面を飛ばして完了画面に進みます。Stripe からの通知が届かないため、購入は「決済待ち」のままで残面談回数も増えません。加算まで試すときは、下の「通知をローカルで再現する手順」を実行してください
- **初期データ**: 受講生（student@certify-lms.test）に購入記録が 3 件（完了 / 決済待ち / 失敗）あり、完了の 5 回分だけが残面談回数に入っています。面談残数なしの受講生（student-noquota@certify-lms.test）には失敗が 1 件あり、残数 0 のまま購入を試せます。管理者の「面談パック」詳細画面で、パックごとの購入記録を状態つきで確認できます
- **加算の仕組み**: 決済結果は Stripe からの通知（Webhook、`POST /webhooks/stripe`）で受け取ります。通知は署名（`Stripe-Signature` ヘッダ）を `STRIPE_WEBHOOK_SECRET` で検証し、検証できないものは 400 で拒否します。加算は通知の受信時だけに行い、同じ通知が何度届いても 1 回だけです。通知より先に完了画面に戻ってきた場合は「決済待ち」と表示され、通知が届くと反映されます
- **受け付けるイベント**: `checkout.session.completed`（完了）/ `checkout.session.expired`・`payment_intent.payment_failed`（失敗）の 3 つです。Stripe ダッシュボードで Webhook を登録するときは、この 3 つを選んでください。カードを拒否されて「失敗」になっても、同じ決済画面で別のカードを使って支払えば「完了」に変わり、残数が加算されます

#### 通知をローカルで再現する手順（`STRIPE_DRIVER=fake`）

1. `.env` に `STRIPE_WEBHOOK_SECRET=whsec_local_test` を設定し、`sail artisan config:clear` する
2. 受講生で「このパックを購入」を押す（完了画面に「決済待ち」と出る）
3. 次のコマンドで、最後の「決済待ち」の購入に、署名つきの完了通知を送る（1 行目の `$type` を変えると、失敗の通知も試せる）

    ```bash
    sail artisan tinker --execute '
    $type = "checkout.session.completed"; // または checkout.session.expired / payment_intent.payment_failed
    $p = App\Models\Payment::where("status", "pending")->latest()->latest("id")->firstOrFail();
    $object = $type === "payment_intent.payment_failed"
        ? ["id" => "pi_$p->id", "object" => "payment_intent", "metadata" => ["payment_id" => $p->id]]
        : ["id" => $p->stripe_checkout_session_id, "object" => "checkout.session", "payment_status" => $type === "checkout.session.completed" ? "paid" : "unpaid",
           "amount_total" => $p->amount, "currency" => "jpy", "client_reference_id" => $p->id, "payment_intent" => "pi_$p->id"];
    $payload = json_encode(["id" => "evt_local", "object" => "event", "type" => $type, "data" => ["object" => $object]]);
    $t = time();
    $sig = hash_hmac("sha256", "$t.$payload", config("services.stripe.webhook_secret"));
    $res = app()->handle(Illuminate\Http\Request::create("/webhooks/stripe", "POST", [], [], [], ["HTTP_STRIPE_SIGNATURE" => "t=$t,v1=$sig"], $payload));
    echo $res->getStatusCode()." ".$res->getContent().PHP_EOL;'
    ```

4. `200 {"received":true,"outcome":"processed"}` と出たら、完了画面を再読み込みすると「完了」になり、残面談回数が増えている

#### Stripe のテストモードで通知の受信を試す手順

1. [Stripe ダッシュボード](https://dashboard.stripe.com/test/apikeys)（テストモード）でシークレットキー（`sk_test_...`）を確認する
2. [Stripe CLI](https://docs.stripe.com/stripe-cli) をインストールし、`stripe login` する
3. 通知をローカルへ転送する（表示される署名シークレット `whsec_...` を控える）

    ```bash
    stripe listen --forward-to localhost:8000/webhooks/stripe
    ```

4. `.env` を次のように設定し、`sail artisan config:clear` する

    ```dotenv
    STRIPE_DRIVER=stripe
    STRIPE_SECRET=sk_test_...
    STRIPE_WEBHOOK_SECRET=whsec_...   # 手順 3 で表示された値
    ```

5. 受講生でログインし、「追加面談を購入」からパックを選ぶ。Stripe の決済画面でテストカード `4242 4242 4242 4242`（有効期限は未来の日付、CVC は任意の 3 桁）を入力して支払う
6. `stripe listen` の画面に `checkout.session.completed` が `[200]` で届き、完了画面を再読み込みすると「完了」になって、面談回数履歴に「購入」行が増えることを確認する。決済画面で「戻る」を押した場合はダッシュボードに戻り、残数は変わりません。30 分後に Stripe から `checkout.session.expired` が届いて購入記録が「失敗」になります
7. 同じ通知の再送は `stripe events resend <イベント ID>` で試せます（残数は増えません）

| 環境変数 | 既定値 | 内容 |
|---|---|---|
| `STRIPE_DRIVER` | `stripe`（`.env.example` は `fake`） | `stripe` = 実際の Stripe / `fake` = Stripe に接続しないローカル確認用 |
| `STRIPE_SECRET` | （空） | Stripe のシークレットキー。`stripe` のときに必須 |
| `STRIPE_WEBHOOK_SECRET` | （空） | Webhook の署名シークレット。未設定のときは通知をすべて拒否します（`fake` でも同じ） |
| `STRIPE_WEBHOOK_TOLERANCE` | `300` | 署名のタイムスタンプの許容誤差（秒）。これより古い通知は拒否します |
| `STRIPE_CHECKOUT_EXPIRES_MINUTES` | `30` | 決済画面の有効期限（分、Stripe の下限は 30） |

- 通貨は円のみ、都度購入のみです。返金は Stripe ダッシュボードから手動で行います（本アプリの残数・購入記録は自動では変わりません）
- 通知の受信結果・残数の加算・異常（署名不正、金額の不一致など）は `storage/logs/stripe-*.log` に記録します

新しい環境変数やセットアップ手順を追加した場合は、`.env.example` と本 README に追記し、チームの誰でも環境を再現できる状態を保ってください。
