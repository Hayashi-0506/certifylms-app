<?php

declare(strict_types=1);

namespace App\Http\Requests\GoogleCalendar;

use Illuminate\Foundation\Http\FormRequest;

/**
 * コーチが Google カレンダー連携を始めるリクエスト。
 *
 * `redirect_path` は連携完了後に戻る LMS 内のパス(面談設定タブは `/settings/availability` を渡す)。
 * オープンリダイレクトを防ぐため、`/` で始まる同一オリジンのパスだけを受け付ける(`//` や `/\` で始まる値は不可)。
 * ロールの制限(コーチのみ)はルートの `role:coach` で行う。
 */
class ConnectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'redirect_path' => ['nullable', 'string', 'max:255', 'regex:#^/(?![/\\\\])#'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'redirect_path' => '連携後の戻り先',
        ];
    }

    public function redirectPath(): string
    {
        return $this->validated('redirect_path') ?? route('settings.availability.index', absolute: false);
    }
}
