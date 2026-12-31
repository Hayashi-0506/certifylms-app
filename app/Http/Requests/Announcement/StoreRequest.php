<?php

declare(strict_types=1);

namespace App\Http\Requests\Announcement;

use App\Enums\AnnouncementTargetType;
use App\Enums\CertificationStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Announcement;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * 管理者お知らせの配信リクエスト(管理者のみ)。
 *
 * 入力範囲は画面の maxlength と DB 定義に合わせる:
 * - title: 必須・200 文字以内(announcements.title = varchar(200))
 * - body: 必須・5000 文字以内(画面の maxlength。DB は text)
 * - target_type: 必須・AnnouncementTargetType のいずれか
 * - target_certification_id: 「資格指定」のときのみ必須。下書き以外の資格(配信フォームの選択肢と同じ範囲)
 * - target_user_id: 「ユーザー指定」のときのみ必須。受講中の受講生(配信フォームの選択肢と同じ範囲)
 *
 * 選んだタイプに対応しない欄は指定不可(prohibited_unless)。値が送られたら入力エラーにして配信しない(未選択・空は可)。
 */
class StoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Announcement::class) ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:5000'],
            'target_type' => ['required', Rule::enum(AnnouncementTargetType::class)],
            'target_certification_id' => [
                'required_if:target_type,'.AnnouncementTargetType::Certification->value,
                'prohibited_unless:target_type,'.AnnouncementTargetType::Certification->value,
                'nullable',
                'ulid',
                Rule::exists('certifications', 'id')
                    ->whereNot('status', CertificationStatus::Draft->value),
            ],
            'target_user_id' => [
                'required_if:target_type,'.AnnouncementTargetType::User->value,
                'prohibited_unless:target_type,'.AnnouncementTargetType::User->value,
                'nullable',
                'ulid',
                Rule::exists('users', 'id')
                    ->where('role', UserRole::Student->value)
                    ->where('status', UserStatus::InProgress->value)
                    ->whereNull('deleted_at'),
            ],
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
            'target_type' => '配信対象',
            'target_certification_id' => '対象資格',
            'target_user_id' => '対象受講生',
        ];
    }
}
