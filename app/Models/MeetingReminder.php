<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MeetingReminderWindow;
use Database\Factories\MeetingReminderFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 面談リマインダーの配信記録。1 件 = 1 面談 × 1 タイミング(前日 / 1 時間前)を配信済みにしたマーク。
 *
 * 重複配信防止のためだけに持つ記録で、画面からは参照しない。作成後に更新・削除はしない。
 * (meeting_id, window) の UNIQUE 制約で二重作成を DB レベルで防ぐ。
 *
 * 関連: Meeting(meeting_id)
 */
class MeetingReminder extends Model
{
    /** @use HasFactory<MeetingReminderFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'meeting_id',
        'window',
        'sent_at',
    ];

    protected $casts = [
        'window' => MeetingReminderWindow::class,
        'sent_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Meeting, $this>
     */
    public function meeting(): BelongsTo
    {
        return $this->belongsTo(Meeting::class);
    }
}
