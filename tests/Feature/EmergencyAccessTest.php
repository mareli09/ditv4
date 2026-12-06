<?php

namespace Tests\Feature;

use App\Mail\EmergencyAccessMail;
use App\Models\User;
use App\Services\EmergencyAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class EmergencyAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.recovery.email' => 'maintainer.person@example.org']);
    }

    public function test_address_is_masked_on_the_page(): void
    {
        $this->get('/emergency-access')
            ->assertOk()
            ->assertSee('m•••••n@example.org')
            ->assertDontSee('maintainer.person');
    }

    public function test_link_goes_only_to_the_maintainer_and_works_once(): void
    {
        Mail::fake();
        $this->post('/emergency-access')->assertSessionHas('success');

        $url = null;
        Mail::assertSent(EmergencyAccessMail::class, function ($mail) use (&$url) {
            $url = $mail->resetUrl;
            return $mail->hasTo('maintainer.person@example.org');
        });
        Mail::assertSentCount(1);

        $path = parse_url($url, PHP_URL_PATH);
        $this->get($path)->assertOk();
        $this->post($path, ['password' => 'a-strong-pass-123', 'password_confirmation' => 'a-strong-pass-123'])
            ->assertRedirect(route('login'));

        $user = User::where('email', config('auth.recovery.account'))->firstOrFail();
        $this->assertSame('IT', $user->role);
        $this->assertTrue(Hash::check('a-strong-pass-123', $user->password));
        $this->assertNotNull($user->email_verified_at);

        // single use
        $this->get($path)->assertForbidden();
    }

    public function test_wrong_token_is_rejected(): void
    {
        $this->get('/emergency-access/' . str_repeat('x', 64))->assertForbidden();
    }

    public function test_not_configured_shows_the_console_fallback(): void
    {
        config(['auth.recovery.email' => null]);
        $this->get('/emergency-access')->assertOk()->assertSee('access:recover');
        $this->post('/emergency-access')->assertSessionHasErrors('recovery');
    }

    public function test_console_command_restores_the_account(): void
    {
        $this->artisan('access:recover')->assertSuccessful();
        $this->assertTrue(User::where('email', config('auth.recovery.account'))->where('is_active', 1)->exists());
    }

    public function test_mask_helper(): void
    {
        $this->assertSame('a•••••z@x.com', EmergencyAccessService::mask('abcz@x.com'));
        $this->assertSame('not configured', EmergencyAccessService::mask(null));
    }

    public function test_login_skips_verification_when_disabled(): void
    {
        config(['auth.email_verification' => false]);
        $user = User::factory()->unverified()->create(['role' => 'IT', 'is_active' => 1, 'password' => Hash::make('secret-pass-1')]);

        $this->post('/login', ['email' => $user->email, 'password' => 'secret-pass-1'])
            ->assertRedirect(route('it.dashboard'));
    }
}
