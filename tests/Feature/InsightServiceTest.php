<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\ActivityEvaluationSummary;
use App\Models\ActivityFeedback;
use App\Models\ActivityLabel;
use App\Models\FeedbackSentiment;
use App\Models\NlpTopic;
use App\Models\NlpTopicSet;
use App\Services\InsightService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class InsightServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function labeled(string $class, array $attrs = []): Activity
    {
        $a = Activity::factory()->create($attrs);
        ActivityLabel::create(['activity_id' => $a->id, 'final_class' => $class, 'method' => 'agreement']);

        return $a;
    }

    private function comment(Activity $a, string $label, ?NlpTopic $topic = null, float $compound = 0.0): void
    {
        $fb = ActivityFeedback::factory()->consented()->create(['activity_id' => $a->id]);
        FeedbackSentiment::create(['activity_feedback_id' => $fb->id, 'compound' => $compound, 'label' => $label,
            'nlp_topic_id' => $topic?->id, 'lexicon_version' => 'test', 'analyzed_at' => now()]);
    }

    private function topic(string $category): NlpTopic
    {
        $set = NlpTopicSet::latestAnalysis() ?? NlpTopicSet::create(['k' => 6]);

        return NlpTopic::create(['nlp_topic_set_id' => $set->id, 'topic_index' => NlpTopic::count(), 'top_terms' => [$category],
            'concern_category' => $category]);
    }

    public function test_returns_the_dashboard_keys(): void
    {
        $this->assertSame(['summary', 'alerts', 'highlights', 'improvements', 'suggestions', 'nextSteps'],
            array_keys(app(InsightService::class)->generate()));
    }

    public function test_executive_summary(): void
    {
        $a = $this->labeled('HIGH');
        $this->labeled('LOW');
        $this->comment($a, 'positive', null, 0.5);
        $summary = app(InsightService::class)->summary();
        $this->assertStringContainsString('2 activities analysed; 50% HIGH, 0% MODERATE, 50% LOW.', $summary);
        $this->assertStringContainsString('Average sentiment +0.50.', $summary);
        $this->assertStringContainsString('No active model.', $summary);
    }

    public function test_alert_for_recent_low_activities_only(): void
    {
        $this->labeled('LOW', ['title' => 'Recent low', 'start_date' => now()->subDays(10), 'end_date' => now()->subDays(10)]);
        $this->labeled('LOW', ['title' => 'Old low', 'start_date' => now()->subDays(200), 'end_date' => now()->subDays(200)]);
        $alerts = implode(' ', app(InsightService::class)->alerts());
        $this->assertStringContainsString('Recent low', $alerts);
        $this->assertStringNotContainsString('Old low', $alerts);
    }

    public function test_alert_for_low_response_rate(): void
    {
        $a = Activity::factory()->create(['title' => 'Few answers']);
        ActivityEvaluationSummary::create(['activity_id' => $a->id, 'actual_participants' => 50, 'evaluation_responses' => 5,
            'rating_scale_max' => 5, 'mean_rating' => 4]);
        $alerts = implode(' ', app(InsightService::class)->alerts());
        $this->assertStringContainsString('response rate below 30%', $alerts);
        $this->assertStringContainsString('Few answers', $alerts);
    }

    public function test_alert_when_concern_negative_share_rises_ten_points(): void
    {
        $venue = $this->topic('venue');
        $prev = Activity::factory()->create(['start_date' => now()->subQuarterNoOverflow()->startOfQuarter()->addDays(5)]);
        $curr = Activity::factory()->create(['start_date' => now()->startOfQuarter()->addDay()]);
        foreach (range(1, 10) as $i) {
            $this->comment($prev, $i <= 2 ? 'negative' : 'positive', $venue);
            $this->comment($curr, $i <= 6 ? 'negative' : 'positive', $venue);
        }
        $alerts = implode(' ', app(InsightService::class)->alerts());
        $this->assertStringContainsString('Concern "venue": negative share rose from 20% to 60%', $alerts);
    }

    public function test_highlight_program_type_with_highest_high_rate(): void
    {
        foreach (range(1, 5) as $i) {
            $this->labeled($i <= 4 ? 'HIGH' : 'LOW', ['program_type' => 'Literacy']);
            $this->labeled($i <= 1 ? 'HIGH' : 'MODERATE', ['program_type' => 'Health']);
        }
        $this->labeled('HIGH', ['program_type' => 'Environment']); // fewer than 5 activities: ignored
        $highlights = app(InsightService::class)->highlights();
        $this->assertStringContainsString('Literacy programs have the highest HIGH rate: 80% of 5 activities.', $highlights[0]);
        $this->assertStringNotContainsString('Environment', implode(' ', $highlights));
    }

    public function test_recommendation_maps_most_negative_concern(): void
    {
        $materials = $this->topic('materials');
        $time = $this->topic('time');
        $a = $this->labeled('LOW', ['title' => 'Short of modules']);
        $this->comment($a, 'negative', $materials);
        $this->comment($a, 'negative', $materials);
        $this->comment($a, 'negative', $time);
        $this->labeled('HIGH'); // HIGH activities get no recommendation
        $recs = app(InsightService::class)->recommendations();
        $this->assertCount(1, $recs);
        $this->assertStringStartsWith('Prepare materials for 110% of target participants', $recs[0]);
        $this->assertStringContainsString('Short of modules', $recs[0]);
    }

    public function test_next_steps(): void
    {
        Activity::factory()->count(3)->create();
        $this->labeled('HIGH');
        NlpTopic::create(['nlp_topic_set_id' => NlpTopicSet::create(['k' => 6])->id, 'topic_index' => 0, 'top_terms' => ['x']]);
        $steps = implode(' ', app(InsightService::class)->nextSteps());
        $this->assertStringContainsString('3 completed activities need labels', $steps);
        $this->assertStringContainsString('1 new labels since the last training — retrain recommended (IT)', $steps);
        $this->assertStringContainsString('Name 1 unnamed NLP topics', $steps);
    }
}
