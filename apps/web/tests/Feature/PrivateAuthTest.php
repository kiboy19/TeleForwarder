<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PrivateAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_registration_route_does_not_exist_and_guests_redirect_to_login(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register', ['email' => 'x@example.com', 'password' => 'secret123'])->assertNotFound();
        $this->get('/accounts')->assertRedirect('/login');
    }

    public function test_create_owner_command_and_login_logout_flow(): void
    {
        $this->artisan('rajahemat:create-owner', [
            'email' => 'owner@rajahemat.id',
            '--password' => 'StrongPass123!',
        ])->assertExitCode(0);

        $this->assertDatabaseHas('users', ['email' => 'owner@rajahemat.id']);

        $this->post('/login', [
            'email' => 'owner@rajahemat.id',
            'password' => 'StrongPass123!',
        ])->assertRedirect('/accounts');

        $this->assertAuthenticatedAs(User::where('email', 'owner@rajahemat.id')->first());

        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_login_is_rate_limited_after_five_attempts_per_minute(): void
    {
        User::factory()->create([
            'email' => 'owner@rajahemat.id',
            'password' => bcrypt('StrongPass123!'),
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', [
                'email' => 'owner@rajahemat.id',
                'password' => 'wrong-password',
            ])->assertSessionHasErrors('email');
        }

        $this->post('/login', [
            'email' => 'owner@rajahemat.id',
            'password' => 'wrong-password',
        ])->assertStatus(429);
    }
}
