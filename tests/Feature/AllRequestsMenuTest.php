<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** "All Requests" in the sidebar is for super admins; everyone else keeps the rest of the menu. */
class AllRequestsMenuTest extends TestCase
{
    use RefreshDatabase;

    private function user(bool $admin): User
    {
        return User::create(['name' => $admin ? 'Admin' : 'Member', 'email' => ($admin ? 'a' : 'm') . '@example.test',
            'password' => 'password', 'is_active' => true, 'perm_product_request' => true,
            'is_super_admin' => $admin, 'pcr_role' => 'ecommerce']);
    }

    public function test_a_super_admin_sees_all_requests(): void
    {
        $this->actingAs($this->user(true))->get(route('product-requests.index'))
            ->assertOk()->assertSee('All Requests')->assertSee('Assigned to Me');
    }

    public function test_anyone_else_does_not_see_all_requests_in_the_menu(): void
    {
        $this->actingAs($this->user(false))->get(route('product-requests.index'))
            ->assertOk()
            ->assertDontSee('All Requests')
            ->assertSee('Assigned to Me')
            ->assertSee('Photoshoot Schedule');
    }
}
