<?php

namespace Tests\Feature;

use App\Models\WebsiteContent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ThemeTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_page_has_the_emblem_and_default_palette(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('images/4ceso-icon-192.png', false)
            ->assertSee('favicon.ico', false)
            ->assertSee('--t-accent: #ffcc00', false);
        $this->get('/login')->assertOk()->assertSee('images/4ceso-icon-192.png', false);
        $this->actingAs($this->userWithRole('CESO'))->get('/ceso/dashboard')->assertOk()
            ->assertSee('class="brand-logo"', false);
    }

    public function test_cms_site_palette_applies_to_landing_and_users_without_a_choice(): void
    {
        $ceso = $this->userWithRole('CESO');
        $this->actingAs($ceso)->put('/ceso/website/theme', ['theme' => 'teal_navy'])->assertRedirect('/ceso/website');
        $this->assertSame('teal_navy', WebsiteContent::where('key', 'site_theme')->value('value'));

        $this->get('/')->assertSee('--t-accent: #22b8c9', false);
        $this->actingAs($this->userWithRole('Student'))->get('/student/profile')->assertOk()->assertSee('--t-accent: #22b8c9', false);
    }

    public function test_personal_palette_overrides_site_palette_for_every_role(): void
    {
        WebsiteContent::create(['key' => 'site_theme', 'value' => 'teal_navy']);
        foreach (['CESO' => '/ceso/profile', 'IT' => '/it/profile', 'Community' => '/community/profile',
                  'Student' => '/student/profile', 'Faculty' => '/faculty/profile', 'Staff' => '/staff/profile'] as $role => $page) {
            $user = $this->userWithRole($role);
            $this->actingAs($user)->get($page)->assertOk()->assertSee('Color palette');
            $this->actingAs($user)->put('/profile/theme', ['theme' => 'maroon_gold'])->assertSessionHasNoErrors();
            $this->assertSame('maroon_gold', $user->fresh()->theme);
            $this->actingAs($user)->get($page)->assertSee('--t-accent: #f2b632', false);

            // back to the site default
            $this->actingAs($user)->put('/profile/theme', ['theme' => ''])->assertSessionHasNoErrors();
            $this->assertNull($user->fresh()->theme);
        }
    }

    public function test_palette_input_is_validated_and_site_palette_is_ceso_only(): void
    {
        $this->put('/profile/theme', ['theme' => 'teal_navy'])->assertRedirect('/login');
        $student = $this->userWithRole('Student');
        $this->actingAs($student)->put('/profile/theme', ['theme' => 'neon_pink'])->assertSessionHasErrors('theme');
        $this->actingAs($student)->put('/ceso/website/theme', ['theme' => 'teal_navy'])->assertForbidden();
        $this->actingAs($this->userWithRole('CESO'))->put('/ceso/website/theme', ['theme' => '</style>'])->assertSessionHasErrors('theme');
    }
}
