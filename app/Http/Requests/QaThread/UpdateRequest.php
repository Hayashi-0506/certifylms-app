<?php

declare(strict_types=1);

namespace App\Http\Requests\QaThread;

use App\Models\QaThread;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * 質問スレッドの更新リクエスト(投稿者本人のみ)。タイトル・本文のみ更新し、資格は変更できない
 * (rules に certification_id を含めないため、送られても validated() に含まれず無視される)。
 *
 * タイトル・本文は全角・半角の空白(改行を含む)だけの入力を not_regex で拒否する
 * (半角空白は TrimStrings で空になり required で弾かれるが、全角空白は trim されないため)。
 */
class UpdateRequest extends FormRequest
{
    /**
     * Policy の Response をそのまま返し、公開停止中資格のスレッドは 404 / それ以外の拒否は 403 にする。
     */
    public function authorize(): bool|Response
    {
        $thread = $this->route('thread');

        if (! $thread instanceof QaThread) {
            return false;
        }

        return Gate::inspect('update', $thread);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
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
            'title' => 'タイトル',
            'body' => '本文',
        ];
    }
}
