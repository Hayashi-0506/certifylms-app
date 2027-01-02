<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Stripe\ApiRequestor;
use Tests\Support\PreventsExternalRequests;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication, PreventsExternalRequests;

    protected function setUp(): void
    {
        parent::setUp();

        $this->preventExternalRequests();
    }

    protected function assertPostConditions(): void
    {
        parent::assertPostConditions();

        $this->assertNoStrayExternalRequests();
    }

    protected function tearDown(): void
    {
        // stripe-php の HTTP クライアントは static なので、次のテストへ持ち越さない
        ApiRequestor::setHttpClient(null);

        parent::tearDown();
    }
}
