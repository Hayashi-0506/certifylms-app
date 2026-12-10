<?php

declare(strict_types=1);

namespace App\Http\Requests\QaThread;

use App\Models\QaThread;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * 質問掲示板一覧(公開 / 管理者モデレーション共通)の絞り込み入力。
 *
 * - status: '' = すべて / unresolved = 未解決 / resolved = 解決済
 * - certification_id: 資格の絞り込み(閲覧可能範囲外の資格を指定しても QaThread::scopeVisibleTo で 0 件になる)
 * - keyword: タイトル・本文の部分一致
 */
class IndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', QaThread::class) ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['nullable', 'string', Rule::in(['unresolved', 'resolved'])],
            'certification_id' => ['nullable', 'ulid', 'exists:certifications,id'],
            'keyword' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'status' => '解決状態',
            'certification_id' => '資格',
            'keyword' => 'キーワード',
        ];
    }

    /**
     * Blade(qa-thread/_filter)が文字列比較するため、未指定は空文字に正規化して返す。
     *
     * @return array{status: string, certification_id: string, keyword: string}
     */
    public function filters(): array
    {
        return [
            'status' => (string) $this->validated('status', ''),
            'certification_id' => (string) $this->validated('certification_id', ''),
            'keyword' => trim((string) $this->validated('keyword', '')),
        ];
    }
}
