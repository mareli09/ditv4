<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\ActivityFeedback;
use App\Models\ActivityLabelRating;
use App\Models\AuditLog;
use App\Models\MlModel;
use App\Models\MlRun;
use App\Models\PartnerInstitution;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\PartnerInstitutionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 2 A1: partner institutions, institution scoping and the Researcher role (CLAUDE.md §23.1, rule 10).
 */
class PartnerScopingTest extends TestCase
{
    use RefreshDatabase;

    private PartnerInstitution $phei1;
    private PartnerInstitution $phei2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PartnerInstitutionSeeder::class);
        $this->phei1 = PartnerInstitution::where('code', 'PHEI-1')->first();
        $this->phei2 = PartnerInstitution::where('code', 'PHEI-2')->first();
    }

    private function partnerUser(PartnerInstitution $inst, array $attributes = []): User
    {
        return $this->userWithRole('CESO', ['partner_institution_id' => $inst->id] + $attributes);
    }

    private function partnerActivity(PartnerInstitution $inst, array $attributes = []): Activity
    {
        return Activity::factory()->create(['partner_institution_id' => $inst->id, 'institution_code' => $inst->code,
            'data_source' => 'system'] + $attributes);
    }

    public function test_seeder_creates_three_partner_codes(): void
    {
        $this->assertSame(['PHEI-1', 'PHEI-2', 'PHEI-3'], PartnerInstitution::orderBy('code')->pluck('code')->all());
    }

    public function test_partner_user_gets_404_for_another_institutions_activity(): void
    {
        $user = $this->partnerUser($this->phei1);
        $own = $this->partnerActivity($this->phei1, ['title' => 'Own PHEI-1 activity']);
        $other = $this->partnerActivity($this->phei2, ['title' => 'Other PHEI-2 activity']);

        $this->actingAs($user)->get("/ceso/activities/{$own->id}")->assertOk()->assertSee('Own PHEI-1 activity');
        foreach (["/ceso/activities/{$other->id}", "/ceso/activities/{$other->id}/edit", "/ceso/labeling/{$other->id}"] as $uri) {
            $this->actingAs($user)->get($uri)->assertNotFound();
        }
        $this->actingAs($user)->put("/ceso/activities/{$other->id}", ['title' => 'hijack'])->assertNotFound();
        $this->actingAs($user)->post("/ceso/labeling/{$other->id}", ['criteria' => [
            'objectives' => 4, 'outcomes' => 4, 'implementation' => 4, 'sustainability' => 4]])->assertNotFound();
        $this->assertSame('Other PHEI-2 activity', $other->fresh()->title);
        $this->assertSame(0, ActivityLabelRating::withoutGlobalScopes()->count());
    }

    public function test_partner_user_never_sees_synthetic_host_or_other_institution_records(): void
    {
        $user = $this->partnerUser($this->phei1);
        $own = $this->partnerActivity($this->phei1, ['title' => 'Own pilot activity']);
        $synthetic = Activity::factory()->synthetic()->create(['title' => 'Synthetic demo activity']);
        $host = Activity::factory()->create(['title' => 'Host CESO activity']);
        $other = $this->partnerActivity($this->phei2, ['title' => 'Other institution activity']);
        ActivityFeedback::factory()->create(['activity_id' => $own->id]);
        ActivityFeedback::factory()->create(['activity_id' => $synthetic->id, 'is_synthetic' => true]);
        ActivityFeedback::factory()->create(['activity_id' => $other->id]);
        Project::create(['title' => 'Synthetic program SCH-A', 'description' => 'x', 'conducted_by' => 'x',
            'target_audience' => 'x', 'start_date' => now(), 'end_date' => now(), 'status' => 'Ongoing']);

        $this->actingAs($user)->get('/ceso/activities')->assertOk()
            ->assertSee('Own pilot activity')
            ->assertDontSee('Synthetic demo activity')->assertDontSee('Host CESO activity')->assertDontSee('Other institution activity');
        $this->actingAs($user)->get("/ceso/activities/{$synthetic->id}")->assertNotFound();
        $this->actingAs($user)->get("/ceso/activities/{$host->id}")->assertNotFound();
        $this->actingAs($user)->get('/ceso/projects')->assertOk()->assertDontSee('Synthetic program SCH-A');
        $this->actingAs($user)->get('/ceso/activities/create')->assertOk()->assertDontSee('Synthetic program SCH-A');
        $this->actingAs($user)->get('/ceso/dashboard')->assertOk()->assertSee('PHEI-1')
            ->assertDontSee('Synthetic demo activity')->assertDontSee('ML Insights');
        $this->actingAs($user)->get('/ceso/labeling')->assertOk()->assertDontSee('Synthetic demo activity');

        // models reached through an activity are scoped too
        $this->actingAs($user);
        $this->assertSame(1, Activity::count());
        $this->assertSame(1, ActivityFeedback::count());
    }

    public function test_partner_user_cannot_open_ml_cms_announcement_or_it_pages(): void
    {
        $user = $this->partnerUser($this->phei1);
        $run = MlRun::create(['status' => 'succeeded']);
        foreach (['/ceso/ml', "/ceso/ml/runs/{$run->id}/download", '/ceso/ml/predictions', '/ceso/feedback-analysis',
                  '/ceso/website', '/ceso/announcements', '/ceso/announcements/create', '/it/ml', '/it/partners'] as $uri) {
            $this->actingAs($user)->get($uri)->assertForbidden();
        }
        $this->actingAs($user)->post('/ceso/ml/predict')->assertForbidden();
        $this->actingAs($user)->post('/ceso/sentiment-validation')->assertForbidden();
    }

    public function test_partner_activity_and_program_belong_to_the_coordinators_institution(): void
    {
        $user = $this->partnerUser($this->phei1);
        $this->actingAs($user)->post('/ceso/projects', ['title' => 'Digital skills for parents', 'description' => 'd',
            'conducted_by' => 'CCS', 'target_audience' => 'Parents', 'start_date' => now()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(), 'status' => 'Ongoing'])->assertRedirect();
        $project = Project::withoutGlobalScopes()->where('title', 'Digital skills for parents')->first();
        $this->assertSame($this->phei1->id, $project->partner_institution_id);

        // invisible to another institution's coordinator
        $this->actingAs($this->partnerUser($this->phei2))->get("/ceso/projects/{$project->id}")->assertNotFound();
    }

    public function test_researcher_views_ml_pages_but_cannot_activate_models_or_label(): void
    {
        $researcher = $this->userWithRole('Researcher');
        $activity = Activity::factory()->create(['title' => 'Viewable activity']);
        $run = MlRun::create(['status' => 'succeeded']);
        $model = MlModel::create(['ml_run_id' => $run->id, 'algorithm' => 'random_forest', 'version' => '1',
            'artifact_path' => 'ml/models/' . $run->id, 'artifact_sha256' => str_repeat('0', 64)]);

        $this->actingAs($researcher)->get('/ceso/ml')->assertOk();
        $this->actingAs($researcher)->get('/ceso/ml/predictions')->assertOk();
        $this->actingAs($researcher)->get('/ceso/feedback-analysis')->assertOk();
        $this->actingAs($researcher)->get('/ceso/activities')->assertOk()->assertSee('Viewable activity')->assertDontSee('Create Activity');
        $this->actingAs($researcher)->get("/ceso/activities/{$activity->id}")->assertOk();

        $this->actingAs($researcher)->post("/it/ml/models/{$model->id}/activate")->assertForbidden();
        $this->actingAs($researcher)->get('/ceso/labeling')->assertForbidden();
        $this->actingAs($researcher)->post('/ceso/ml/predict')->assertForbidden();
        $this->actingAs($researcher)->get("/ceso/activities/{$activity->id}/edit")->assertForbidden();
        $this->actingAs($researcher)->get('/ceso/website')->assertForbidden();
        $this->assertFalse($model->fresh()->is_active);
    }

    public function test_researcher_login_redirects_to_the_pilot_tracker(): void
    {
        $this->userWithRole('Researcher', ['email' => 'r@example.com', 'password' => 'secret-pass-1']);
        $this->post('/login', ['email' => 'r@example.com', 'password' => 'secret-pass-1'])->assertRedirect(route('research.pilot'));
    }

    public function test_it_manages_partner_institutions_and_accounts_with_audit_log(): void
    {
        $it = $this->userWithRole('IT');

        $this->actingAs($it)->get('/it/partners')->assertOk()->assertSee('PHEI-1');
        $this->actingAs($it)->post('/it/partners', ['code' => 'PHEI-4', 'name' => 'Fourth University'])->assertRedirect();
        $this->actingAs($it)->post('/it/partners', ['code' => 'XYZ', 'name' => 'Bad code'])->assertSessionHasErrors('code');
        $phei4 = PartnerInstitution::where('code', 'PHEI-4')->firstOrFail();

        $this->actingAs($it)->post("/it/partners/{$phei4->id}/accounts", [
            'name' => 'Coordinator Four', 'email' => 'coord4@example.com', 'account_type' => 'coordinator',
            'password' => 'pilotPass2026', 'password_confirmation' => 'pilotPass2026',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $coord = User::where('email', 'coord4@example.com')->firstOrFail();
        $this->assertSame('CESO', $coord->role);
        $this->assertSame($phei4->id, $coord->partner_institution_id);

        $this->actingAs($it)->post("/it/partners/accounts/{$coord->id}/deactivate")->assertRedirect();
        $this->assertFalse((bool) $coord->fresh()->is_active);
        $this->actingAs($it)->put("/it/partners/{$phei4->id}", ['name' => 'Fourth University', 'is_active' => 0])->assertRedirect();
        $this->assertFalse($phei4->fresh()->is_active);

        foreach (['partner.institution.create', 'partner.account.create', 'partner.account.deactivate', 'partner.institution.update'] as $action) {
            $this->assertTrue(AuditLog::where('action', $action)->exists(), $action);
        }
        // the real institution name is never written to the audit log
        $this->assertFalse(AuditLog::where('meta', 'like', '%Fourth University%')->exists());

        // a host CESO user cannot manage partners
        $this->actingAs($this->userWithRole('CESO'))->get('/it/partners')->assertForbidden();
    }

    public function test_accounts_of_an_inactive_institution_cannot_sign_in(): void
    {
        $this->partnerUser($this->phei1, ['email' => 'p1@example.com', 'password' => 'secret-pass-1']);
        $this->phei1->update(['is_active' => false]);

        $this->post('/login', ['email' => 'p1@example.com', 'password' => 'secret-pass-1'])->assertSessionHas('error');
        $this->assertGuest();
    }

    public function test_real_institution_name_is_not_shown_to_partner_users(): void
    {
        $this->phei1->update(['name' => 'Very Real University Name']);
        $user = $this->partnerUser($this->phei1);
        $this->actingAs($user)->get('/ceso/dashboard')->assertOk()->assertSee('PHEI-1')->assertDontSee('Very Real University Name');
    }
}
