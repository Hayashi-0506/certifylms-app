<?php

declare(strict_types=1);

namespace Tests\Feature\Http\CertificationCategory;

use App\Models\CertificationCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_category(): void
    {
        $admin = User::factory()->admin()->create();

        $response = $this->actingAs($admin)->post(route('admin.certification-categories.store'), [
            'name' => 'IT 系',
            'slug' => 'tech-cert',
            'sort_order' => 10,
        ]);

        $response->assertRedirect(route('admin.certification-categories.index'));
        $this->assertDatabaseHas('certification_categories', ['slug' => 'tech-cert']);
    }

    public function test_duplicate_slug_returns_error(): void
    {
        $admin = User::factory()->admin()->create();
        CertificationCategory::factory()->create(['slug' => 'tech-cert']);

        $response = $this->actingAs($admin)->post(route('admin.certification-categories.store'), [
            'name' => 'Duplicate',
            'slug' => 'tech-cert',
        ]);

        $response->assertSessionHasErrors('slug');
    }

    public function test_coach_cannot_create(): void
    {
        $coach = User::factory()->coach()->create();

        $response = $this->actingAs($coach)->post(route('admin.certification-categories.store'), [
            'name' => 'Hack',
            'slug' => 'hack',
        ]);

        $response->assertForbidden();
    }

    public function test_sort_order_over_database_limit_is_rejected_on_store_and_update(): void
    {
        $admin = User::factory()->admin()->create();
        $category = CertificationCategory::factory()->create();
        $input = ['name' => '新しい分類', 'slug' => 'new-category', 'sort_order' => 4294967296];

        $this->actingAs($admin)->post(route('admin.certification-categories.store'), $input)
            ->assertSessionHasErrors('sort_order');
        $this->actingAs($admin)->patch(route('admin.certification-categories.update', $category), $input)
            ->assertSessionHasErrors('sort_order');
    }
}
