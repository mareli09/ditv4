<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeFeedbackSentimentJob;
use App\Models\Activity;
use App\Models\ActivityFeedback;
use App\Models\AuditLog;
use App\Models\PartnerInstitution;
use App\Models\Project;
use App\Services\MlExportService;
use Database\Seeders\PartnerInstitutionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Phase 2 A4: public QR/link feedback form (CLAUDE.md §23 A4, rule 9).
 */
class PublicFeedbackTest extends TestCase
{
    use RefreshDatabase;

    private PartnerInstitution $phei1;
    private Activity $activity;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ml.pilot_mode' => true, 'ml.feedback_rate_limit' => 10]);
        $this->seed(PartnerInstitutionSeeder::class);
        $this->phei1 = PartnerInstitution::where('code', 'PHEI-1')->first();
        $this->activity = $this->pilot();
    }

    private function pilot(array $attributes = []): Activity
    {
        $project = Project::factory()->create(['partner_institution_id' => $this->phei1->id]);

        return Activity::factory()->create(array_merge([
            'title' => 'Barangay health literacy session',
            'project_id' => $project->id, 'partner_institution_id' => $this->phei1->id, 'institution_code' => 'PHEI-1',
            'data_source' => 'pilot', 'registered_at' => now()->subDays(3),
            'start_date' => now()->subDay(), 'end_date' => now()->subDay(),
            'feedback_token' => Activity::generateFeedbackToken(),
            'feedback_open_until' => now()->subDay()->endOfDay()->addDays(14),
        ], $attributes));
    }

    private function url(?Activity $activity = null): string
    {
        return '/f/' . ($activity ?? $this->activity)->feedback_token;
    }

    public function test_form_opens_without_login_with_both_boxes_unchecked_and_no_institution_name(): void
    {
        $response = $this->get($this->url())->assertOk()
            ->assertSee('Barangay health literacy session')
            ->assertSee(__('pilot.consent.age'))
            ->assertSee(__('pilot.consent.research'))
            ->assertSee('Do not write your name')
            ->assertDontSee($this->phei1->name)
            ->assertDontSee('PHEI-1');

        $html = $response->getContent();
        foreach (['age_confirmed_18', 'consent_research'] as $box) {
            $this->assertMatchesRegularExpression('/<input[^>]*name="' . $box . '"[^>]*>/', $html);
            preg_match('/<input[^>]*name="' . $box . '"[^>]*>/', $html, $m);
            $this->assertStringNotContainsString('checked', $m[0], "{$box} must be unchecked by default");
        }
    }

    public function test_feedback_without_the_boxes_is_accepted_but_not_research_eligible(): void
    {
        Bus::fake([AnalyzeFeedbackSentimentJob::class]);

        $this->post($this->url(), ['rating' => 4, 'comment' => 'Maganda ang session, very useful'])
            ->assertRedirect($this->url());
        $this->get($this->url())->assertOk()->assertSee(__('pilot.form.thanks_title'));

        $fb = ActivityFeedback::withoutGlobalScopes()->sole();
        $this->assertSame('qr', $fb->source);
        $this->assertNull($fb->user_id);
        $this->assertFalse($fb->consent_research);
        $this->assertFalse($fb->age_confirmed_18);
        $this->assertFalse($fb->isResearchEligible());
        Bus::assertNotDispatched(AnalyzeFeedbackSentimentJob::class);
    }

    public function test_only_consented_adult_feedback_is_dispatched_and_exported(): void
    {
        Bus::fake([AnalyzeFeedbackSentimentJob::class]);
        $this->post($this->url(), ['rating' => 5, 'comment' => 'Consent only, no age', 'consent_research' => '1']);
        $this->post($this->url(), ['rating' => 2, 'comment' => 'Age only, no consent', 'age_confirmed_18' => '1']);
        $this->post($this->url(), ['rating' => 3, 'comment' => 'Both boxes ticked here', 'consent_research' => '1', 'age_confirmed_18' => '1']);

        $eligible = ActivityFeedback::withoutGlobalScopes()->where('comment', 'Both boxes ticked here')->sole();
        Bus::assertDispatchedTimes(AnalyzeFeedbackSentimentJob::class, 1);
        Bus::assertDispatched(AnalyzeFeedbackSentimentJob::class, fn ($job) => in_array($eligible->id, $this->jobIds($job), true));

        $dir = storage_path('framework/testing/export-' . uniqid());
        try {
            app(MlExportService::class)->write($dir, Activity::withoutGlobalScopes()->whereKey($this->activity->id)->get(), false);
            $comments = File::get($dir . '/comments.csv');
            $this->assertStringContainsString('Both boxes ticked here', $comments);
            $this->assertStringNotContainsString('Consent only', $comments);
            $this->assertStringNotContainsString('Age only', $comments);
            $activities = array_map('str_getcsv', file($dir . '/activities.csv', FILE_IGNORE_NEW_LINES));
            $row = array_combine($activities[0], $activities[1]);
            $this->assertSame('1', $row['evaluation_responses'], 'only eligible feedback counts in exported aggregates');
            $this->assertEquals(3.0, (float) $row['mean_rating']);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    private function jobIds(AnalyzeFeedbackSentimentJob $job): array
    {
        foreach ((new \ReflectionObject($job))->getProperties() as $p) {
            $v = $p->getValue($job);
            if (is_array($v)) {
                return $v;
            }
        }

        return [];
    }

    public function test_no_ip_address_or_user_agent_is_stored_and_nothing_is_audit_logged(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77', 'HTTP_USER_AGENT' => 'PilotPhone/1.0'])
            ->post($this->url(), ['rating' => 5, 'comment' => 'ok', 'consent_research' => '1', 'age_confirmed_18' => '1']);

        $columns = Schema::getColumnListing('activity_feedback');
        foreach (['ip', 'ip_address', 'user_agent'] as $col) {
            $this->assertNotContains($col, $columns);
        }
        $row = json_encode(\DB::table('activity_feedback')->first());
        $this->assertStringNotContainsString('203.0.113.77', $row);
        $this->assertStringNotContainsString('PilotPhone', $row);
        $this->assertSame(0, AuditLog::where('ip', '203.0.113.77')->count());
    }

    public function test_closed_and_unknown_links_show_the_same_friendly_page(): void
    {
        $closed = $this->pilot(['feedback_open_until' => now()->subMinute()]);
        $closedPage = $this->get($this->url($closed))->assertNotFound()->assertSee(__('pilot.form.unavailable'));
        $this->assertStringNotContainsString($closed->title, $closedPage->getContent());
        $this->get('/f/' . str_repeat('x', 40))->assertNotFound()->assertSee(__('pilot.form.unavailable'));
        $this->get('/f/short')->assertNotFound()->assertSee(__('pilot.form.unavailable'));

        $this->post($this->url($closed), ['rating' => 5])->assertNotFound();
        $this->assertSame(0, ActivityFeedback::withoutGlobalScopes()->count());

        config(['ml.pilot_mode' => false]);
        $this->get($this->url())->assertNotFound();
    }

    public function test_form_is_not_open_before_the_activity_day(): void
    {
        $future = $this->pilot(['start_date' => now()->addDays(4), 'end_date' => now()->addDays(4),
            'feedback_open_until' => now()->addDays(18)]);
        $this->get($this->url($future))->assertOk()->assertSee(__('pilot.form.not_yet'))->assertDontSee('name="rating"', false);
        $this->post($this->url($future), ['rating' => 5]);
        $this->assertSame(0, ActivityFeedback::withoutGlobalScopes()->count());
    }

    public function test_rate_limit_honeypot_and_comment_length(): void
    {
        config(['ml.feedback_rate_limit' => 3]);
        for ($i = 0; $i < 3; $i++) {
            $this->post($this->url(), ['rating' => 4])->assertRedirect();
        }
        $this->post($this->url(), ['rating' => 4])->assertStatus(429);
        $this->assertSame(3, ActivityFeedback::withoutGlobalScopes()->count());

        \Illuminate\Support\Facades\RateLimiter::clear('public-feedback');
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9']);
        $this->post($this->url(), ['rating' => 4, 'comment' => str_repeat('a', 2001)])->assertSessionHasErrors('comment');
        $this->post($this->url(), ['rating' => 9])->assertSessionHasErrors('rating');
        $this->post($this->url(), ['rating' => 4, 'website' => 'http://spam.example'])->assertRedirect();
        $this->assertSame(3, ActivityFeedback::withoutGlobalScopes()->count(), 'honeypot/invalid submissions are not stored');
    }

    public function test_coordinator_gets_qr_poster_and_other_institutions_get_404(): void
    {
        Process::fake(function (PendingProcess $process) {
            $cmd = $process->command;
            File::put($cmd[array_search('--out', $cmd, true) + 1], '<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0h1v1H0z"/></svg>');

            return Process::result();
        });
        $coordinator = $this->userWithRole('CESO', ['partner_institution_id' => $this->phei1->id]);

        $this->actingAs($coordinator)->get("/ceso/activities/{$this->activity->id}/qr")->assertOk()
            ->assertSee('data:image/svg+xml;base64,', false)
            ->assertSee(route('public.feedback.show', $this->activity->feedback_token))
            ->assertSee('size: A5', false);
        Process::assertRan(fn ($process) => in_array('qr.py', $process->command, true));

        $phei2 = PartnerInstitution::where('code', 'PHEI-2')->first();
        $other = $this->userWithRole('CESO', ['partner_institution_id' => $phei2->id]);
        $this->actingAs($other)->get("/ceso/activities/{$this->activity->id}/qr")->assertNotFound();
        $this->actingAs($this->userWithRole('Community'))->get("/ceso/activities/{$this->activity->id}/qr")->assertForbidden();

        File::deleteDirectory(storage_path('app/ml/qr'));
    }

    public function test_logged_in_feedback_forms_record_the_age_confirmation(): void
    {
        $html = $this->actingAs($this->userWithRole('Community'))->get('/community/feedback')->getContent();
        $this->assertStringContainsString('name="age_confirmed_18"', $html);
    }
}
