<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\ActivityLabel;
use App\Models\ActivityLabelRating;
use App\Models\AuditLog;
use App\Models\PartnerInstitution;
use App\Models\Project;
use App\Models\User;
use App\Services\LabelingService;
use App\Services\MlExportService;
use Database\Seeders\PartnerInstitutionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Phase 2 A2: pilot activity registration (CLAUDE.md §23 A2, rule 7).
 */
class PilotRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private PartnerInstitution $phei1;
    private User $coordinator;
    private Project $program;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PartnerInstitutionSeeder::class);
        $this->phei1 = PartnerInstitution::where('code', 'PHEI-1')->first();
        $this->coordinator = $this->userWithRole('CESO', ['partner_institution_id' => $this->phei1->id]);
        $this->program = Project::create(['title' => 'Digital literacy for parents', 'description' => 'd', 'conducted_by' => 'CCS',
            'target_audience' => 'Parents', 'start_date' => now(), 'end_date' => now()->addYear(), 'status' => 'Ongoing',
            'partner_institution_id' => $this->phei1->id]);
    }

    private function form(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Basic computer skills workshop',
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => now()->addDays(6)->toDateString(),
            'project_id' => $this->program->id,
            'program_type' => 'Digital Literacy',
            'partner_community_type' => 'Barangay',
            'beneficiary_group' => 'Parents',
            'city' => 'Caloocan',
            'target_participants' => 40,
            'institution_code' => 'SCH-A', // ignored for partner users
        ], $overrides);
    }

    public function test_partner_registration_creates_a_pilot_activity(): void
    {
        $this->actingAs($this->coordinator)->post('/ceso/activities', $this->form())->assertRedirect()->assertSessionHasNoErrors();

        $a = Activity::withoutGlobalScopes()->where('title', 'Basic computer skills workshop')->firstOrFail();
        $this->assertSame('pilot', $a->data_source);
        $this->assertTrue($a->isPilot());
        $this->assertFalse($a->is_synthetic);
        $this->assertSame($this->phei1->id, $a->partner_institution_id);
        $this->assertSame('PHEI-1', $a->institution_code);
        $this->assertNotNull($a->registered_at);
        $this->assertTrue($a->registered_at->lt($a->start_date));
        $this->assertSame(40, strlen($a->feedback_token));
        $this->assertSame(Carbon::parse($a->end_date)->endOfDay()->addDays(14)->toDateTimeString(), $a->feedback_open_until->toDateTimeString());
        $this->assertTrue(AuditLog::where('action', 'pilot.register')->where('subject_id', $a->id)->exists());

        $this->actingAs($this->coordinator)->get("/ceso/activities/{$a->id}")->assertOk()->assertSee('Pilot activity · PHEI-1');
    }

    public function test_registration_after_the_start_date_is_refused(): void
    {
        $this->actingAs($this->coordinator)->post('/ceso/activities', $this->form([
            'start_date' => now()->subDay()->toDateString(), 'end_date' => now()->toDateString(),
        ]))->assertSessionHasErrors('start_date');

        // same day, but the start time has already passed
        Carbon::setTestNow(now()->setTime(14, 0));
        $this->actingAs($this->coordinator)->post('/ceso/activities', $this->form([
            'start_date' => now()->toDateString(), 'end_date' => now()->toDateString(), 'start_time' => '09:00',
        ]))->assertSessionHasErrors('start_time');
        Carbon::setTestNow();

        $this->assertSame(0, Activity::withoutGlobalScopes()->count());
    }

    public function test_required_fields_and_program_of_the_same_institution(): void
    {
        $this->actingAs($this->coordinator)->post('/ceso/activities', $this->form([
            'project_id' => null, 'program_type' => null, 'partner_community_type' => null, 'beneficiary_group' => null,
            'city' => null, 'start_date' => null, 'target_participants' => null,
        ]))->assertSessionHasErrors(['project_id', 'program_type', 'partner_community_type', 'beneficiary_group', 'city',
            'start_date', 'target_participants']);

        $hostProgram = Project::create(['title' => 'Host program', 'description' => 'd', 'conducted_by' => 'x', 'target_audience' => 'x',
            'start_date' => now(), 'end_date' => now(), 'status' => 'Ongoing']);
        $other = PartnerInstitution::where('code', 'PHEI-2')->first();
        $otherProgram = Project::create(['title' => 'Other program', 'description' => 'd', 'conducted_by' => 'x', 'target_audience' => 'x',
            'start_date' => now(), 'end_date' => now(), 'status' => 'Ongoing', 'partner_institution_id' => $other->id]);
        foreach ([$hostProgram, $otherProgram] as $p) {
            $this->actingAs($this->coordinator)->post('/ceso/activities', $this->form(['project_id' => $p->id]))
                ->assertSessionHasErrors('project_id');
        }
        $this->assertSame(0, Activity::withoutGlobalScopes()->count());
    }

    public function test_registration_is_refused_when_the_pilot_is_closed(): void
    {
        config(['ml.pilot_mode' => false]);
        $this->actingAs($this->coordinator)->post('/ceso/activities', $this->form())->assertSessionHasErrors();
        $this->assertSame(0, Activity::withoutGlobalScopes()->count());
    }

    public function test_host_ceso_activity_is_not_a_pilot_activity(): void
    {
        $this->actingAs($this->userWithRole('CESO'))->post('/ceso/activities', ['title' => 'Host outreach',
            'start_date' => now()->subWeek()->toDateString()])->assertRedirect();
        $a = Activity::where('title', 'Host outreach')->firstOrFail();
        $this->assertSame('system', $a->data_source);
        $this->assertNull($a->feedback_token);
        $this->assertNull($a->partner_institution_id);
    }

    public function test_pilot_activity_cannot_move_before_its_registration(): void
    {
        $this->actingAs($this->coordinator)->post('/ceso/activities', $this->form());
        $a = Activity::withoutGlobalScopes()->firstOrFail();
        $this->actingAs($this->coordinator)->put("/ceso/activities/{$a->id}", $this->form([
            'start_date' => now()->subDays(3)->toDateString(), 'end_date' => now()->subDays(2)->toDateString(),
        ]))->assertSessionHasErrors('start_date');

        // a postponement is fine and moves the feedback window
        $this->actingAs($this->coordinator)->put("/ceso/activities/{$a->id}", $this->form([
            'start_date' => now()->addDays(20)->toDateString(), 'end_date' => now()->addDays(20)->toDateString(),
        ]))->assertSessionHasNoErrors();
        $a->refresh();
        $this->assertSame('pilot', $a->data_source);
        $this->assertSame('PHEI-1', $a->institution_code);
        $this->assertSame(now()->addDays(20)->endOfDay()->addDays(14)->toDateTimeString(), $a->feedback_open_until->toDateTimeString());
    }

    public function test_pilot_activities_never_appear_in_a_training_export(): void
    {
        $pilot = Activity::factory()->create(['data_source' => 'pilot', 'partner_institution_id' => $this->phei1->id,
            'institution_code' => 'PHEI-1']);
        $real = Activity::factory()->create();
        $synthetic = Activity::factory()->synthetic()->create();
        foreach ([$pilot, $real, $synthetic] as $a) {
            ActivityLabel::create(['activity_id' => $a->id, 'final_class' => 'HIGH', 'method' => 'agreement', 'rubric_version' => 'v1']);
        }

        $exporter = app(MlExportService::class);
        foreach ([false, true, null] as $selection) {
            $this->assertNotContains($pilot->id, $exporter->trainingActivities($selection)->pluck('id')->all());
        }
        $this->assertContains($real->id, $exporter->trainingActivities(false)->pluck('id')->all());

        // and the training kappa leaves pilot ratings out
        [$r1, $r2] = [$this->userWithRole('CESO'), $this->userWithRole('CESO')];
        foreach ([[$r1, 'HIGH'], [$r2, 'LOW']] as [$rater, $class]) {
            ActivityLabelRating::create(['activity_id' => $pilot->id, 'rater_id' => $rater->id, 'criteria' => [],
                'total_score' => 10, 'class' => $class]);
        }
        $labeling = app(LabelingService::class);
        $this->assertSame(1, $labeling->kappa(false)['n']);
        $this->assertSame(0, $labeling->kappa(false, includePilot: false)['n']);
    }
}
