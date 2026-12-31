<?php

declare(strict_types=1);

namespace App\Services\GoogleCalendar;

/**
 * OAuth の state パラメータ。連携を始めたコーチの ID と連携後の戻り先を JSON で持ち回る(セッションには保存しない)。
 *
 * 形式: {"coach_id":"…","redirect_path":"/…","signature":"…"}
 *
 * coach_id は秘密の値ではないため、JSON だけでは第三者が他のコーチの state を作れてしまう
 * (攻撃者の Google アカウントを他のコーチに連携させる CSRF)。APP_KEY による署名を付け、LMS が発行した state だけを受け付ける。
 */
final class GoogleOAuthState
{
    public function __construct(
        public readonly string $coachId,
        public readonly string $redirectPath,
    ) {}

    public function toJson(): string
    {
        return json_encode([
            'coach_id' => $this->coachId,
            'redirect_path' => $this->redirectPath,
            'signature' => $this->signature(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * callback で受け取った値を読み取る。JSON として読めない・項目が足りない・署名が合わない場合は null。
     */
    public static function fromJson(mixed $json): ?self
    {
        $data = is_string($json) ? json_decode($json, true) : null;
        if (! is_array($data)) {
            return null;
        }

        foreach (['coach_id', 'redirect_path', 'signature'] as $key) {
            if (! is_string($data[$key] ?? null)) {
                return null;
            }
        }

        $state = new self($data['coach_id'], $data['redirect_path']);

        return hash_equals($state->signature(), $data['signature']) ? $state : null;
    }

    private function signature(): string
    {
        $payload = json_encode(['google-oauth-state', $this->coachId, $this->redirectPath], JSON_THROW_ON_ERROR);

        return hash_hmac('sha256', $payload, (string) config('app.key'));
    }
}
