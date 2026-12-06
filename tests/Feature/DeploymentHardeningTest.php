<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\ActivityEvaluationSummary;
use App\Models\ActivityFeedback;
use App\Models\ActivityLabel;
use App\Models\ActivityLabelRating;
use App\Models\AuditLog;
use App\Models\PartnerInstitution;
use App\Models\Project;
use App\Services\OutreachImportService;
use Database\Seeders\PartnerInstitutionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * Phase 2 A9: deployment hardening (CLAUDE.md §23 A9).
 */
class DeploymentHardeningTest extends TestCase
{
    use RefreshDatabase;

    /**
     * ML_ALLOW_SYNTHETIC=true is acceptable on the pilot server only because synthetic records have no
     * partner_institution_id and are therefore invisible to partner users. Uses the real synthetic importer.
     */
    public function test_synthetic_records_are_invisible_to_partner_users(): void
    {
        config(['ml.allow_synthetic' => true]);
        $this->seed(PartnerInstitutionSeeder::class);
        $imported = app(OutreachImportService::class)->importSynthetic();
        $this->assertGreaterThan(500, $imported['activities']);

        $synthetic = Activity::withoutGlobalScopes()->where('is_synthetic', true)->with('project')->first();
        $this->assertNull($synthetic->partner_institution_id);
        $this->assertSame(0, Activity::withoutGlobalScopes()->where('is_synthetic', true)->whereNotNull('partner_institution_id')->count());
        $this->assertSame(0, Project::withoutGlobalScopes()->whereIn('id', Activity::withoutGlobalScopes()->where('is_synthetic', true)->select('project_id'))
            ->whereNotNull('partner_institution_id')->count());

        $phei1 = PartnerInstitution::where('code', 'PHEI-1')->first();
        $partner = $this->userWithRole('CESO', ['partner_institution_id' => $phei1->id]);
        $this->actingAs($partner);

        // model level: nothing synthetic is reachable through any scoped model
        $this->assertSame(0, Activity::count());
        $this->assertSame(0, Project::count());
        $this->assertSame(0, ActivityFeedback::count());
        $this->assertSame(0, ActivityLabel::count());
        $this->assertSame(0, ActivityLabelRating::count());
        $this->assertSame(0, ActivityEvaluationSummary::count());

        // page level
        foreach (['/ceso/dashboard', '/ceso/activities', '/ceso/projects', '/ceso/labeling', '/ceso/labeling?tab=mine',
                  '/ceso/labeling?tab=disagreements', '/research/pilot'] as $url) {
            $this->get($url)->assertOk()
                ->assertDontSee($synthetic->title)
                ->assertDontSee(config('ml.synthetic_banner'))
                ->assertDontSee('SCH-A');
        }
        $this->get("/ceso/activities/{$synthetic->id}")->assertNotFound();
        $this->get("/ceso/labeling/{$synthetic->id}")->assertNotFound();
        $this->get("/ceso/projects/{$synthetic->project_id}")->assertNotFound();
        foreach (['/ceso/ml', '/ceso/ml/predictions', '/ceso/feedback-analysis', '/it/ml'] as $url) {
            $this->get($url)->assertForbidden();
        }
    }

    public function test_login_is_throttled_per_email_and_client(): void
    {
        config(['security.login_max_attempts' => 3]);
        $user = $this->userWithRole('CESO', ['email' => 'coord@example.com', 'password' => bcrypt('Correct-pass-123')]);

        for ($i = 0; $i < 3; $i++) {
            $this->post('/login', ['email' => 'coord@example.com', 'password' => 'wrong'])->assertSessionHas('error', 'Invalid credentials.');
        }
        // locked out even with the right password
        $this->post('/login', ['email' => 'coord@example.com', 'password' => 'Correct-pass-123'])
            ->assertSessionHas('error', fn ($msg) => str_contains($msg, 'Too many login attempts'));
        $this->assertGuest();
        $this->assertTrue(AuditLog::where('action', 'auth.lockout')->exists());
        $this->assertStringNotContainsString('coord@example.com', json_encode(AuditLog::where('action', 'auth.lockout')->first()->meta));

        RateLimiter::clear('login|coord@example.com|127.0.0.1');
        $this->post('/login', ['email' => 'coord@example.com', 'password' => 'Correct-pass-123'])->assertRedirect(route('ceso.dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_password_policy_applies_to_accounts_created_by_it(): void
    {
        $it = $this->userWithRole('IT');
        $base = ['name' => 'Ana Cruz', 'email' => 'ana@example.com', 'role' => 'CESO'];
        foreach (['short1', 'onlyletterslong', '1234567890123'] as $weak) {
            $this->actingAs($it)->post('/it/users', $base + ['password' => $weak, 'password_confirmation' => $weak])
                ->assertSessionHasErrors('password');
        }
        $this->actingAs($it)->post('/it/users', $base + ['password' => 'Strong-pass-2026', 'password_confirmation' => 'Strong-pass-2026'])
            ->assertSessionDoesntHaveErrors('password');
    }

    public function test_https_redirect_hsts_and_security_headers(): void
    {
        $this->get('/login')->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeaderMissing('Strict-Transport-Security');

        config(['security.force_https' => true]);
        $this->get('http://localhost/login')->assertStatus(301)->assertRedirect('https://localhost/login');
        $this->get('https://localhost/login')->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=' . config('security.hsts_max_age') . '; includeSubDomains');
    }

    public function test_queue_retry_after_exceeds_the_longest_ml_job(): void
    {
        $this->assertGreaterThan((int) config('ml.timeout') + 120, (int) config('queue.connections.database.retry_after'));
    }
}
