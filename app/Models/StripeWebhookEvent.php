<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * 処理済みの Stripe イベント(Webhook)。stripe_event_id の一意制約で、同じイベントの再送を 2 回目以降は読み飛ばす。
 */
class StripeWebhookEvent extends Model
{
    use HasUlids;

    protected $fillable = [
        'stripe_event_id',
        'type',
        'processed_at',
    ];

    protected $casts = [
        'processed_at' => 'datetime',
    ];
}
