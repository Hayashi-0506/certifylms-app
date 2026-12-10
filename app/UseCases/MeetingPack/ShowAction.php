<?php

declare(strict_types=1);

namespace App\UseCases\MeetingPack;

use App\Models\MeetingPack;

/**
 * 面談パック詳細表示用に、メタ情報(作成者 / 最終更新者)を読み込むユースケース。
 *
 * 購入履歴(Payment)は追加面談購入動線のチケットで導入されるため本チケットでは読み込まない。
 * 画面側は `class_exists(Payment::class)` で判定し、未導入の間は「購入はまだありません」を表示する。
 */
final class ShowAction
{
    public function __invoke(MeetingPack $plan): MeetingPack
    {
        return $plan->load(['createdBy', 'updatedBy']);
    }
}
