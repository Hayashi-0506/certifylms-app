<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * 追加面談パックの購入 1 回分(Stripe Checkout Session 1 つに対応)。
 *
 * amount(円) / quantity(面談回数) / meeting_pack_name は購入時点の控え。面談パックのマスタを後から変更・削除しても、
 * 過去の購入の金額と回数を監査できる。
 * 残面談回数は succeeded になった時点で MeetingQuotaTransaction(type = purchased)を 1 件作って加算する。
 *
 * 関連: User(購入者) / MeetingPack(購入した面談パック、削除済みなら null) / MeetingQuotaTransaction(加算記録)
 */
class Payment extends Model
{
    use HasFactory, HasUlids;

    public const CURRENCY = 'jpy';

    protected $fillable = [
        'user_id',
        'meeting_pack_id',
        'meeting_pack_name',
        'amount',
        'quantity',
        'currency',
        'status',
        'stripe_checkout_session_id',
        'stripe_payment_intent_id',
        'paid_at',
        'failed_at',
    ];

    protected $casts = [
        'status' => PaymentStatus::class,
        'amount' => 'integer',
        'quantity' => 'integer',
        'paid_at' => 'datetime',
        'failed_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<MeetingPack, $this>
     */
    public function meetingPack(): BelongsTo
    {
        return $this->belongsTo(MeetingPack::class);
    }

    /**
     * @return HasOne<MeetingQuotaTransaction, $this>
     */
    public function quotaTransaction(): HasOne
    {
        return $this->hasOne(MeetingQuotaTransaction::class, 'related_payment_id');
    }
}
