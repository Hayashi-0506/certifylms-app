<?php

declare(strict_types=1);

namespace App\Http\Requests\QaThread;

use App\Enums\CertificationStatus;
use App\Models\QaThread;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * 質問スレッドの新規投稿リクエスト(受講生のみ)。
 * 資格は公開中のものに限る(受講登録の有無は問わない)。公開停止中の資格を送られた場合は exists ルールで弾く。
 *
 * タイトル・本文は全角・半角の空白(改行を含む)だけの入力を not_regex で拒否する
 * (半角空白は TrimStrings で空になり required で弾かれるが、全角空白は trim されないため)。
 */
class StoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', QaThread::class) ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'certification_id' => [
                'required',
                'ulid',
                Rule::exists('certifications', 'id')
                    ->where('status', CertificationStatus::Published->value),
            ],
            'title' => ['required', 'string', 'max:200', 'not_regex:/\A[\s\x{3000}]+\z/u'],
            'body' => ['required', 'string', 'max:5000', 'not_regex:/\A[\s\x{3000}]+\z/u'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'certification_id' => '資格',
            'title' => 'タイトル',
            'body' => '本文',
        ];
    }
}
