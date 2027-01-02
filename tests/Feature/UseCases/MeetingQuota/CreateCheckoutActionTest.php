<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\MeetingQuota;

use App\Exceptions\MeetingQuota\MeetingPackNotPublishedException;
use App\Exceptions\MeetingQuota\UserNotInProgressException;
use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use App\UseCases\MeetingQuota\CreateCheckoutAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\StripeTestHelpers;
use Tests\TestCase;

/**
 * CreateCheckoutAction が、CheckoutRequest の検証を通らなくても自分で状態を確かめること(二重防御)を検証する。
 */
#[Group('external-api')]
class CreateCheckoutActionTest extends TestCase
{
    use RefreshDatabase, StripeTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFakeStripe();
    }

    public function test_unpublished_pack_is_rejected_with_422(): void
    {
        $student = $this->learningStudent();

        foreach ([MeetingPack::factory()->draft()->create(), MeetingPack::factory()->archived()->create()] as $pack) {
            try {
                app(CreateCheckoutAction::class)($student, $pack);
                $this->fail('MeetingPackNotPublishedException was not thrown.');
            } catch (MeetingPackNotPublishedException $e) {
                $this->assertSame(422, $e->getStatusCode());
            }
        }

        $this->assertNothingRecorded();
    }

    public function test_not_learning_student_is_rejected_with_403(): void
    {
        $student = User::factory()->student()->graduated()->create();

        try {
            app(CreateCheckoutAction::class)($student, $this->publishedPack());
            $this->fail('UserNotInProgressException was not thrown.');
        } catch (UserNotInProgressException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertNothingRecorded();
    }

    private function assertNothingRecorded(): void
    {
        $this->assertSame(0, Payment::query()->count());
        $this->assertSame([], $this->stripe->created);
    }
}
