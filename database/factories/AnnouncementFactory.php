<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AnnouncementTargetType;
use App\Models\Announcement;
use App\Models\Certification;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Announcement>
 */
class AnnouncementFactory extends Factory
{
    protected $model = Announcement::class;

    /**
     * 既定は全受講生向けに配信済みのお知らせ。
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => fake()->randomElement([
                '年末年始の運営休止について',
                'システムメンテナンスのお知らせ',
                '学習キャンペーン開催のお知らせ',
            ]),
            'body' => "いつも Certify LMS をご利用いただきありがとうございます。\n詳細は本文をご確認ください。",
            'target_type' => AnnouncementTargetType::AllStudents->value,
            'target_certification_id' => null,
            'target_user_id' => null,
            'dispatched_count' => 0,
            'dispatched_at' => now(),
            'created_by_user_id' => User::factory()->admin(),
        ];
    }

    public function forCertification(Certification $certification): static
    {
        return $this->state(fn () => [
            'target_type' => AnnouncementTargetType::Certification->value,
            'target_certification_id' => $certification->id,
        ]);
    }

    public function forUser(User $user): static
    {
        return $this->state(fn () => [
            'target_type' => AnnouncementTargetType::User->value,
            'target_user_id' => $user->id,
        ]);
    }

    public function createdBy(User $admin): static
    {
        return $this->state(fn () => ['created_by_user_id' => $admin->id]);
    }
}
