<?php

declare(strict_types=1);

namespace App\UseCases\MeetingPack;

use App\Enums\MeetingPackStatus;
use App\Models\MeetingPack;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * 面談パックを新規作成するユースケース。必ず下書き(draft)で作成し、admin を created_by / updated_by に記録する。
 */
final class StoreAction
{
    /**
     * @param array{name: string, description?: ?string, meeting_count: int|string, price: int|string, stripe_price_id?: ?string, sort_order?: int|string|null} $validated
     */
    public function __invoke(User $admin, array $validated): MeetingPack
    {
        return DB::transaction(fn () => MeetingPack::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'meeting_count' => (int) $validated['meeting_count'],
            'price' => (int) $validated['price'],
            'stripe_price_id' => $validated['stripe_price_id'] ?? null,
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
            'status' => MeetingPackStatus::Draft->value,
            'created_by_user_id' => $admin->id,
            'updated_by_user_id' => $admin->id,
        ]));
    }
}
