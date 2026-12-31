<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    protected $model = Payment::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory()->student()->inProgress(),
            'meeting_pack_id' => MeetingPack::factory()->published(),
            'type' => PaymentType::ExtraMeetingQuota->value,
            'meeting_pack_name' => fn (array $attributes) => MeetingPack::query()->find($attributes['meeting_pack_id'])?->name ?? '5 回パック',
            'amount' => fn (array $attributes) => MeetingPack::query()->find($attributes['meeting_pack_id'])?->price ?? 12000,
            'quantity' => fn (array $attributes) => MeetingPack::query()->find($attributes['meeting_pack_id'])?->meeting_count ?? 5,
            'currency' => Payment::CURRENCY,
            'status' => PaymentStatus::Pending->value,
            'stripe_checkout_session_id' => fn () => 'cs_test_'.Str::lower((string) Str::ulid()),
            'stripe_payment_intent_id' => null,
            'paid_at' => null,
            'failed_at' => null,
        ];
    }

    /**
     * 指定した面談パックの購入にする(金額・回数・パック名を購入時点の控えとしてコピー)。
     */
    public function forPack(MeetingPack $pack): static
    {
        return $this->state(fn () => [
            'meeting_pack_id' => $pack->id,
            'meeting_pack_name' => $pack->name,
            'amount' => $pack->price,
            'quantity' => $pack->meeting_count,
        ]);
    }

    public function pending(): static
    {
        return $this->state(fn () => [
            'status' => PaymentStatus::Pending->value,
            'paid_at' => null,
            'failed_at' => null,
        ]);
    }

    public function succeeded(): static
    {
        return $this->state(fn () => [
            'status' => PaymentStatus::Succeeded->value,
            'stripe_payment_intent_id' => 'pi_test_'.Str::lower(Str::random(24)),
            'paid_at' => now(),
            'failed_at' => null,
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn () => [
            'status' => PaymentStatus::Failed->value,
            'paid_at' => null,
            'failed_at' => now(),
        ]);
    }
}
