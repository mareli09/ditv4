<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommunityRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private function form(array $overrides = []): array
    {
        return array_merge([
            'last_name' => 'Dela Cruz',
            'first_name' => 'Ana',
            'address' => '12 Sample St',
            'barangay' => 'San Roque',
            'email' => 'ana@example.com',
            'phone' => '09170000000',
            'password' => 'my-own-secret-42',
            'password_confirmation' => 'my-own-secret-42',
            'privacy' => '1',
        ], $overrides);
    }

    public function test_registered_user_can_log_in_with_the_password_they_chose(): void
    {
        config(['auth.email_verification' => false]);

        $this->get('/community/register')->assertOk()->assertSee('Confirm Password');

        $this->post('/community/register', $this->form())
            ->assertRedirect(route('login'));
        $this->get(route('login'))->assertSee('Registration successful');

        $this->post('/login', ['email' => 'ana@example.com', 'password' => 'my-own-secret-42'])
            ->assertRedirect(route('community.dashboard'));
        $this->assertAuthenticated();
    }

    public function test_optional_fields_can_be_left_out(): void
    {
        $this->post('/community/register', $this->form())->assertSessionHasNoErrors();

        $user = User::where('email', 'ana@example.com')->first();
        $this->assertSame('Community', $user->role);
        $this->assertSame('San Roque', $user->barangay);
        $this->assertEquals(0, $user->previously_joined);
    }

    public function test_password_must_be_confirmed_and_long_enough(): void
    {
        $this->post('/community/register', $this->form(['password_confirmation' => 'different-one']))
            ->assertSessionHasErrors('password');
        $this->post('/community/register', $this->form(['password' => 'short', 'password_confirmation' => 'short']))
            ->assertSessionHasErrors('password');

        $this->assertDatabaseMissing('users', ['email' => 'ana@example.com']);
    }
}
