<?php

namespace Tests\Feature;

use App\Models\Division;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_root_sends_guests_to_the_login_page(): void
    {
        $this->get('/')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_root_sends_an_administrator_to_the_dashboard(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->get('/')->assertRedirect(route('admin.dashboard'));
    }

    public function test_root_sends_a_mentor_to_the_dashboard(): void
    {
        $mentor = User::factory()->create([
            'role' => 'supervisor',
            'division_id' => Division::factory()->create()->id,
        ]);

        $this->actingAs($mentor)->get('/')->assertRedirect(route('admin.dashboard'));
    }
}
