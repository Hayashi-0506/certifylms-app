<?php

declare(strict_types=1);

namespace App\Http\Requests\QaThread;

use App\Enums\CertificationStatus;
use App\Enums\UserRole;
use App\Models\QaThread;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * 質問掲示板一覧(公開 / 管理者モデレーション共通)の絞り込み入力。
 *
 * - status: '' = すべて / unresolved = 未解決 / resolved = 解決済
 * - certification_id: 資格の絞り込み
 *   - 存在しない資格 → バリデーションエラー。受講生・コーチには公開停止中の資格も「存在しない」扱い(資格自体を見せない)
 *   - コーチが担当外の資格を指定 → 403(担当外資格の ID を列挙・探索させないため、0 件表示ではなく拒否する)
 * - keyword: タイトル・本文・配下の回答本文の部分一致(OR)。status / certification_id とは AND で結合する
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
            'certification_id' => ['nullable', 'ulid', $this->certificationExistsRule()],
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
     * コーチが担当外の資格で絞り込もうとした場合を検出する。
     * バリデーション済(= 存在する公開中資格)の certification_id に対してのみ判定する。
     */
    public function targetsUnassignedCertification(): bool
    {
        $user = $this->user();
        $certificationId = (string) $this->validated('certification_id', '');

        if ($user?->role !== UserRole::Coach || $certificationId === '') {
            return false;
        }

        return ! in_array($certificationId, $user->coachingCertificationIds(), true);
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

    /**
     * 担当外資格の指定はバリデーション通過後に 403 で拒否する(authorize() の時点では入力が未検証のため)。
     */
    protected function passedValidation(): void
    {
        if ($this->targetsUnassignedCertification()) {
            $this->failedAuthorization();
        }
    }

    /**
     * 管理者は公開停止中を含む全資格、受講生・コーチは公開中の資格のみを「存在する」とみなす。
     */
    private function certificationExistsRule(): Exists
    {
        $rule = Rule::exists('certifications', 'id');

        return $this->user()?->role === UserRole::Admin
            ? $rule
            : $rule->where('status', CertificationStatus::Published->value);
    }
}
