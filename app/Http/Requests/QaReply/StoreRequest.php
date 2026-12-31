<?php

declare(strict_types=1);

namespace App\Http\Requests\QaReply;

use App\Models\QaReply;
use App\Models\QaThread;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * 質問スレッドへの回答投稿リクエスト(受講生 / 担当コーチのみ、管理者は不可)。
 *
 * 回答本文は全角・半角の空白(改行を含む)だけの入力を not_regex で拒否する
 * (半角空白は TrimStrings で空になり required で弾かれるが、全角空白は trim されないため)。
 */
class StoreRequest extends FormRequest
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

        return Gate::inspect('create', [QaReply::class, $thread]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:5000', 'not_regex:/\A[\s\x{3000}]+\z/u'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'body' => '回答本文',
        ];
    }
}
