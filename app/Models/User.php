<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EnrollmentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Notifications\Auth\ResetPasswordNotification;
use App\Support\LikePattern;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;

/**
 * プラン受講中のユーザーを表す Model。
 *
 * 関連: Plan / Enrollment / UserStatusLog / UserPlanLog / Invitation / Certificate
 * 主要 Service: UserStatusChangeService(status 遷移ログ) / PlanExpirationService(期限判定)
 */
class User extends Authenticatable
{
    use HasFactory, HasUlids, Notifiable, SoftDeletes;

    /**
     * アイコン画像を保存する public disk 上のディレクトリ。
     */
    public const AVATAR_DIRECTORY = 'avatars';

    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'status',
        'bio',
        'avatar_url',
        'profile_setup_completed',
        'email_verified_at',
        'last_login_at',
        'plan_id',
        'plan_started_at',
        'plan_expires_at',
        'max_meetings',
        'meeting_url',
        'default_enrollment_id',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'last_login_at' => 'datetime',
        'password' => 'hashed',
        'role' => UserRole::class,
        'status' => UserStatus::class,
        'profile_setup_completed' => 'boolean',
        'plan_started_at' => 'datetime',
        'plan_expires_at' => 'datetime',
        'max_meetings' => 'integer',
    ];

    /**
     * アイコン画像の表示用 URL。
     *
     * DB には public disk 上の相対パス(`avatars/{ulid}.{ext}`)を保存し、表示時に公開 URL へ変換する。
     * `http(s)://` で始まる値(外部 URL)はそのまま返す。未設定は null(画面側でイニシャル表示)。
     *
     * @return Attribute<?string, never>
     */
    protected function avatarUrl(): Attribute
    {
        return Attribute::make(
            get: function (?string $value): ?string {
                if ($value === null || $value === '') {
                    return null;
                }

                if (preg_match('#^https?://#i', $value) === 1) {
                    return $value;
                }

                return Storage::disk('public')->url($value);
            },
        );
    }

    /**
     * 本アプリがアップロードで保存したアイコン画像の相対パス。外部 URL や未設定の場合は null。
     * 差し替え / 削除時に古い実ファイルを消す対象を判定するために使う。
     */
    public function storedAvatarPath(): ?string
    {
        $raw = $this->getRawOriginal('avatar_url');

        return is_string($raw) && str_starts_with($raw, self::AVATAR_DIRECTORY.'/') ? $raw : null;
    }

    /**
     * @return HasMany<UserStatusLog, $this>
     */
    public function statusLogs(): HasMany
    {
        return $this->hasMany(UserStatusLog::class, 'user_id');
    }

    /**
     * @return HasMany<UserStatusLog, $this>
     */
    public function statusChanges(): HasMany
    {
        return $this->hasMany(UserStatusLog::class, 'changed_by_user_id');
    }

    /**
     * @return HasMany<Invitation, $this>
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(Invitation::class, 'user_id');
    }

    /**
     * @return HasMany<Invitation, $this>
     */
    public function issuedInvitations(): HasMany
    {
        return $this->hasMany(Invitation::class, 'invited_by_user_id');
    }

    /**
     * @return HasMany<Enrollment, $this>
     */
    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class);
    }

    /**
     * 資格スイッチャー(<x-enrollment-switcher>)に表示する受講中(learning + passed)の受講登録。
     * 資格名表示のため certification を eager load し登録順に並べる。リレーションとして定義することで、
     * 1 リクエスト内でサイドバーとインラインに複数描画されても結果がキャッシュされ再クエリされない。
     *
     * @return HasMany<Enrollment, $this>
     */
    public function switchableEnrollments(): HasMany
    {
        return $this->enrollments()
            ->whereIn('status', [EnrollmentStatus::Learning->value, EnrollmentStatus::Passed->value])
            ->with('certification')
            ->orderBy('created_at');
    }

    /**
     * 受講生が「いつもこの資格を見る」と明示設定したデフォルト資格(受講登録)。
     * サイドバー / 教材 / 模試 / 面談予約画面の自動解決元になる。
     *
     * @return BelongsTo<Enrollment, $this>
     */
    public function defaultEnrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class, 'default_enrollment_id', 'id');
    }

    /**
     * AI 相談の会話(受講生本人のもの、S-A-02)。
     *
     * @return HasMany<AiChatConversation, $this>
     */
    public function aiChatConversations(): HasMany
    {
        return $this->hasMany(AiChatConversation::class);
    }

    /**
     * @return HasMany<Certificate, $this>
     */
    public function certificates(): HasMany
    {
        return $this->hasMany(Certificate::class);
    }

    /**
     * 担当コーチとして割り当てられている資格一覧（active 行のみ、unassigned_at IS NULL で現役判定）。
     *
     * @return BelongsToMany<Certification, $this>
     */
    public function assignedCertifications(): BelongsToMany
    {
        return $this->belongsToMany(
            Certification::class,
            'certification_coach_assignments',
            'user_id',
            'certification_id',
        )
            ->using(CertificationCoachAssignment::class)
            ->withPivot(['id', 'assigned_by_user_id', 'assigned_at', 'unassigned_at'])
            ->withTimestamps()
            ->wherePivot('unassigned_at', null);
    }

    /**
     * コーチが担当する資格 ID のみを配列で返すヘルパ。
     *
     * Policy / IndexAction 等でリレーションオブジェクトではなく ID 配列を必要とする箇所から利用する。
     * 結果が空配列なら未担当 (受講生 / 管理者 は常に空)。
     *
     * @return array<int, string>
     */
    public function coachingCertificationIds(): array
    {
        return $this->assignedCertifications()->pluck('certifications.id')->all();
    }

    /**
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * @return HasMany<UserPlanLog, $this>
     */
    public function planLogs(): HasMany
    {
        return $this->hasMany(UserPlanLog::class);
    }

    /**
     * @return HasMany<MeetingQuotaTransaction, $this>
     */
    public function meetingQuotaTransactions(): HasMany
    {
        return $this->hasMany(MeetingQuotaTransaction::class);
    }

    /**
     * 追加面談パックの購入記録(S-A-03)。
     *
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * @return HasMany<LearningSession, $this>
     */
    public function learningSessions(): HasMany
    {
        return $this->hasMany(LearningSession::class);
    }

    /**
     * @return HasMany<SectionQuestionAnswer, $this>
     */
    public function sectionQuestionAnswers(): HasMany
    {
        return $this->hasMany(SectionQuestionAnswer::class);
    }

    /**
     * @return HasMany<SectionQuestionAttempt, $this>
     */
    public function sectionQuestionAttempts(): HasMany
    {
        return $this->hasMany(SectionQuestionAttempt::class);
    }

    /**
     * 受講生本人の模試受験セッション。enrollment_id 経由で取得可能だが非正規化された user_id を直接参照する。
     *
     * @return HasMany<MockExamSession, $this>
     */
    public function mockExamSessions(): HasMany
    {
        return $this->hasMany(MockExamSession::class, 'user_id');
    }

    /**
     * コーチとして担当する面談予約。受講生の予約に対し自動割当された Meeting のみが入る。
     *
     * @return HasMany<Meeting, $this>
     */
    public function meetingsAsCoach(): HasMany
    {
        return $this->hasMany(Meeting::class, 'coach_id');
    }

    /**
     * 受講生本人の面談予約。enrollment 経由で取得可能だが非正規化された student_id を直接参照する。
     *
     * @return HasMany<Meeting, $this>
     */
    public function meetingsAsStudent(): HasMany
    {
        return $this->hasMany(Meeting::class, 'student_id');
    }

    /**
     * コーチがプロフィール設定で登録した面談可能時間枠。曜日 × 時刻の繰り返し枠で表現される。
     *
     * @return HasMany<CoachAvailability, $this>
     */
    public function coachAvailabilities(): HasMany
    {
        return $this->hasMany(CoachAvailability::class, 'coach_id');
    }

    /**
     * コーチの Google カレンダー連携情報。null = 未連携。
     *
     * @return HasOne<GoogleCalendarCredential, $this>
     */
    public function googleCredential(): HasOne
    {
        return $this->hasOne(GoogleCalendarCredential::class);
    }

    /**
     * 参加している ChatRoom の中間テーブルレコード一覧。
     *
     * @return HasMany<ChatMember, $this>
     */
    public function chatMembers(): HasMany
    {
        return $this->hasMany(ChatMember::class);
    }

    /**
     * 自身が送信した ChatMessage 一覧。
     *
     * @return HasMany<ChatMessage, $this>
     */
    public function sentChatMessages(): HasMany
    {
        return $this->hasMany(ChatMessage::class, 'sender_user_id');
    }

    /**
     * Laravel フレームワーク側のシグナル(`Illuminate\Foundation\Auth\User::sendPasswordResetNotification($token)`)
     * との LSP 整合のため、引数に型宣言を付与しない(親クラスが parameter type なしで宣言しているため)。
     *
     * @param string $token パスワードリセット用の署名付きトークン
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    /**
     * Broadcast 通知をユーザー固有 Private Channel `notifications.{userId}` に流す。
     * routes/channels.php の Broadcast::channel('notifications.{userId}', ...) と対になる。
     */
    public function receivesBroadcastNotificationsOn(): string
    {
        return 'notifications.'.$this->id;
    }

    /**
     * 氏名またはメールアドレスの部分一致で絞り込む。LIKE のワイルドカード(% _)は利用者入力として文字どおりに扱う。
     */
    public function scopeKeyword(Builder $query, string $keyword): Builder
    {
        $pattern = LikePattern::contains($keyword);

        return $query->where(
            fn (Builder $q) => $q
                ->whereRaw("users.name LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("users.email LIKE ? ESCAPE '!'", [$pattern]),
        );
    }

    /**
     * 受講中(in_progress) と 卒業(graduated) を「ログイン可能 = 活動アカウント」として扱うスコープ。
     * Fortify の認証通過判定や、管理画面の active 集計に使う。
     *
     * @param Builder<User> $query
     *
     * @return Builder<User>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', [UserStatus::InProgress, UserStatus::Graduated]);
    }
}
