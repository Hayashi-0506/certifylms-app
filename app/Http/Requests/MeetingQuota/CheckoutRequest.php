<?php

declare(strict_types=1);

namespace App\Http\Requests\MeetingQuota;

use App\Enums\MeetingPackStatus;
use App\Models\MeetingPack;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * 追加面談パックの購入(決済画面へ進む)リクエスト。
 *
 * - meeting_pack_id: 購入する面談パック。公開中のものだけ(下書き / アーカイブ / 存在しない ID は不可)
 *
 * 購入画面には項目ごとのエラー表示がないので、エラーは購入画面へ戻してトースト(flash error)で出す。
 * 学習中の受講生かどうかはルートの Middleware(role:student / active-learning)で確かめる。
 */
class CheckoutRequest extends FormRequest
{
    protected $redirectRoute = 'meeting-quota.checkout.select';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'meeting_pack_id' => [
                'required',
                'string',
                Rule::exists('meeting_packs', 'id')->where('status', MeetingPackStatus::Published->value),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'meeting_pack_id.required' => '面談パックを選択してください。',
            'meeting_pack_id.exists' => '選択された面談パックは現在購入できません。',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'meeting_pack_id' => '面談パック',
        ];
    }

    public function meetingPack(): MeetingPack
    {
        return MeetingPack::query()->findOrFail($this->validated('meeting_pack_id'));
    }

    protected function failedValidation(Validator $validator): void
    {
        $this->session()->flash('error', $validator->errors()->first());

        parent::failedValidation($validator);
    }
}
