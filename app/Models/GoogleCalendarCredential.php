<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\GoogleCalendarCredentialFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * コーチ 1 人分の Google カレンダー連携情報(OAuth トークン)を表す Model。
 *
 * 行が存在する = 連携中。calendar_id は連携した Google アカウントのプライマリカレンダー ID
 * (= Google アカウントのメールアドレス)で、面談設定タブの「連携中: ...」表示に使う。
 *
 * 関連: User(coach)
 */
class GoogleCalendarCredential extends Model
{
    /** @use HasFactory<GoogleCalendarCredentialFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'user_id',
        'calendar_id',
        'access_token',
        'refresh_token',
        'token_expires_at',
        'connected_at',
    ];

    protected $hidden = [
        'access_token',
        'refresh_token',
    ];

    protected $casts = [
        'token_expires_at' => 'datetime',
        'connected_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
