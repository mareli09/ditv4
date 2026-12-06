<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeFeedbackSentimentJob;
use App\Models\Activity;
use App\Models\ActivityFeedback;
use App\Models\ActivityLabel;
use App\Models\AuditLog;
use App\Services\LabelingService;
use App\Services\MlExportService;
use App\Services\OutreachImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class OutreachDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_synthetic_import_and_purge(): void
    {
        Queue::fake();
        $import = app(OutreachImportService::class);
        $r = $import->importSynthetic();

        $this->assertSame(520, $r['activities']);
        $this->assertSame(520, Activity::where('is_synthetic', true)->where('data_source', 'synthetic')->count());
        $this->assertSame(520, ActivityLabel::count());
        $this->assertGreaterThan(6000, ActivityFeedback::where('is_synthetic', true)->whereNull('user_id')->where('consent_research', true)->count());
        $this->assertSame(['HIGH' => 242, 'MODERATE' => 158, 'LOW' => 120],
            collect(['HIGH', 'MODERATE', 'LOW'])->mapWithKeys(fn ($c) => [$c => ActivityLabel::where('final_class', $c)->count()])->all());
        $kappa = app(LabelingService::class)->kappa(true);
        $this->assertEqualsWithDelta(0.69, $kappa['kappa'], 0.02);
        $this->assertSame('substantial', $kappa['band']);
        Queue::assertNotPushed(AnalyzeFeedbackSentimentJob::class); // bulk rows do not trigger per-comment jobs

        $this->expectsReload($import);
        $import->purgeSynthetic();
        $this->assertSame(0, Activity::where('is_synthetic', true)->count());
        $this->assertSame(0, ActivityFeedback::where('is_synthetic', true)->count());
        $this->assertTrue(AuditLog::where('action', 'synthetic.purge')->exists());
    }

    private function expectsReload(OutreachImportService $import): void
    {
        try {
            $import->importSynthetic();
            $this->fail('A second synthetic import must be refused.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('already loaded', $e->getMessage());
        }
    }

    public function test_synthetic_import_blocked_when_disabled(): void
    {
        config(['ml.allow_synthetic' => false]);
        $this->expectException(\RuntimeException::class);
        app(OutreachImportService::class)->importSynthetic();
    }

    public function test_historical_csv_validation_reports_row_errors_and_rejects_labels(): void
    {
        $dir = storage_path('framework/testing/import');
        File::ensureDirectoryExists($dir);
        $header = implode(',', OutreachImportService::ACTIVITY_HEADERS);
        File::put("$dir/ok.csv", $header . "\nX-1,SCH-A,College,Lit Prog,Literacy,2024-2025,8,2024,Barangay,Manila,Youth,40,30,20,4,3.5,3.2,Fully\n");
        File::put("$dir/bad.csv", $header . "\nX-2,SCH-A,College,Lit Prog,Cooking,2024,13,2024,Barangay,12 Rizal St,Youth,40,30,35,5,6,3,Maybe\n");
        File::put("$dir/labels.csv", $header . ",effectiveness_class\nX-3,SCH-A,C,P,Literacy,2024-2025,8,2024,Barangay,Manila,Youth,40,30,20,5,4,4,Fully,HIGH\n");
        File::put("$dir/comments.csv", "activity_code,comment\nX-1,Very helpful po\nZZ,orphan\n");
        $svc = app(OutreachImportService::class);

        $ok = $svc->validate("$dir/ok.csv", null);
        $this->assertSame([], $ok['errors']);
        $bad = implode(' ', $svc->validate("$dir/bad.csv", null)['errors'][2]);
        foreach (['program_type', 'academic_year', 'month', 'evaluation_responses cannot exceed', 'mean_rating', 'city', 'objectives_achieved'] as $needle) {
            $this->assertStringContainsString($needle, $bad);
        }
        $this->assertNotEmpty($svc->validate("$dir/labels.csv", null)['header_errors']);
        $withComments = $svc->validate("$dir/ok.csv", "$dir/comments.csv");
        $this->assertArrayHasKey(3, $withComments['comment_errors']);

        // commit the valid file: real import, no labels, approved-import comments
        Queue::fake();
        $result = $svc->commit($svc->validate("$dir/ok.csv", null));
        $this->assertSame(1, $result['activities']);
        $a = Activity::where('activity_code', 'X-1')->sole();
        $this->assertSame('import', $a->data_source);
        $this->assertFalse($a->is_synthetic);
        $this->assertNull($a->label);
        $this->assertSame(4, $a->evaluationSummary->rating_scale_max);
        File::deleteDirectory($dir);
    }

    public function test_it_upload_shows_preview_before_import(): void
    {
        $it = $this->userWithRole('IT');
        $csv = implode(',', OutreachImportService::ACTIVITY_HEADERS) . "\nX-9,SCH-B,College,Health Prog,Health,2024-2025,3,2025,Parish,Pasay City,Women,30,25,20,5,4.1,4.0,Partly\n";
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('activities.csv', $csv);
        $response = $this->actingAs($it)->post('/it/ml/import', ['activities_csv' => $file])->assertOk()->assertSee('All rows passed validation');
        $this->assertSame(0, Activity::where('activity_code', 'X-9')->count());
        $token = $response->viewData('token');
        $this->actingAs($it)->post("/it/ml/import/{$token}/commit")->assertRedirect('/it/ml');
        $this->assertSame(1, Activity::where('activity_code', 'X-9')->count());
    }

    public function test_export_is_anonymized_and_harmonizes_previous_class(): void
    {
        Queue::fake();
        $project = \App\Models\Project::factory()->create();
        $first = Activity::factory()->create(['project_id' => $project->id, 'title' => 'Secret Title', 'start_date' => now()->subMonths(3), 'end_date' => now()->subMonths(3)]);
        $second = Activity::factory()->create(['project_id' => $project->id, 'start_date' => now()->subMonth(), 'end_date' => now()->subMonth()]);
        ActivityLabel::create(['activity_id' => $first->id, 'final_class' => 'LOW', 'method' => 'agreement']);
        ActivityLabel::create(['activity_id' => $second->id, 'final_class' => 'HIGH', 'method' => 'agreement']);
        $user = $this->userWithRole('Community', ['email' => 'juan@example.com', 'name' => 'Juan Dela Cruz']);
        ActivityFeedback::factory()->consented()->create(['activity_id' => $first->id, 'user_id' => $user->id,
            'comment' => 'Contact me at juan@example.com or 0917 123 4567']);
        ActivityFeedback::factory()->create(['activity_id' => $first->id, 'comment' => 'no consent given']);

        $dir = storage_path('framework/testing/export');
        $summary = app(MlExportService::class)->write($dir, app(MlExportService::class)->trainingActivities(false), true);
        $activities = File::get("$dir/activities.csv");
        $comments = File::get("$dir/comments.csv");

        $this->assertSame(2, $summary['n']);
        $this->assertStringNotContainsString('Secret Title', $activities);
        $this->assertStringNotContainsString('objectives_achieved', $activities);
        $this->assertStringContainsString("A{$second->id},SCH-A,2025-2026,", $activities);
        $this->assertMatchesRegularExpression("/A{$second->id},[^\\n]*,LOW,1,/", $activities); // previous run was LOW
        $this->assertStringNotContainsString('juan@example.com', $comments);
        $this->assertStringNotContainsString('0917', $comments);
        $this->assertStringNotContainsString('Juan', $comments . $activities);
        $this->assertStringNotContainsString('no consent given', $comments);
        File::deleteDirectory($dir);
    }

    public function test_feedback_consent_is_opt_in_and_only_consented_comments_are_analysed(): void
    {
        Queue::fake();
        $student = $this->userWithRole('Student');
        $a = Activity::factory()->create();
        $b = Activity::factory()->create();

        foreach ([$a, $b] as $activity) {
            $activity->participants()->create(['user_id' => $student->id, 'participant_type' => 'student']);
        }

        $this->actingAs($student)->post("/student/activities/{$a->id}/feedback", ['rating' => 4, 'comment' => 'Nice'])->assertRedirect();
        $this->assertFalse(ActivityFeedback::where('activity_id', $a->id)->sole()->consent_research);
        Queue::assertNotPushed(AnalyzeFeedbackSentimentJob::class);

        // rule 9: consent alone is not enough, the respondent must also confirm age 18+
        $this->actingAs($student)->post("/student/activities/{$b->id}/feedback", ['rating' => 5, 'comment' => 'Maganda', 'consent_research' => '1']);
        $this->assertTrue(ActivityFeedback::where('activity_id', $b->id)->sole()->consent_research);
        Queue::assertNotPushed(AnalyzeFeedbackSentimentJob::class);

        $c = Activity::factory()->create();
        $c->participants()->create(['user_id' => $student->id, 'participant_type' => 'student']);
        $this->actingAs($student)->post("/student/activities/{$c->id}/feedback",
            ['rating' => 5, 'comment' => 'Very helpful', 'consent_research' => '1', 'age_confirmed_18' => '1']);
        $this->assertTrue(ActivityFeedback::where('activity_id', $c->id)->sole()->isResearchEligible());
        Queue::assertPushed(AnalyzeFeedbackSentimentJob::class);
    }

    public function test_feedback_forms_show_unchecked_consent_checkbox(): void
    {
        $community = $this->userWithRole('Community');
        $a = Activity::factory()->create();
        $a->participants()->create(['user_id' => $community->id, 'participant_type' => 'community']);
        $this->actingAs($community)->get("/community/activities/{$a->id}")->assertOk()
            ->assertSee('name="consent_research"', false)->assertDontSee('name="consent_research" value="1" checked', false)
            ->assertSee('name="age_confirmed_18"', false)->assertDontSee('name="age_confirmed_18" value="1" checked', false);
    }
}
