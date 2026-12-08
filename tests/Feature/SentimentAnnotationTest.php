<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\ActivityFeedback;
use App\Models\AuditLog;
use App\Models\FeedbackSentiment;
use App\Models\PartnerInstitution;
use App\Models\SentimentAnnotation;
use App\Models\SentimentAnnotationItem;
use App\Models\SentimentAnnotationSet;
use App\Models\User;
use App\Services\AnnotationService;
use Database\Seeders\PartnerInstitutionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Phase 2 B2: sentiment annotation module (CLAUDE.md §23 B2).
 */
class SentimentAnnotationTest extends TestCase
{
    use RefreshDatabase;

    private User $researcher;
    private User $a1;
    private User $a2;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->seed(PartnerInstitutionSeeder::class);
        $this->researcher = $this->userWithRole('Researcher');
        $this->a1 = $this->userWithRole('CESO');
        $this->a2 = $this->userWithRole('Researcher');
    }

    /** $perInstitution: [code => number of eligible comments]; also adds ineligible and non-pilot comments. */
    private function pilotComments(array $perInstitution): void
    {
        $labels = ['positive', 'neutral', 'negative'];
        foreach ($perInstitution as $code => $n) {
            $inst = PartnerInstitution::where('code', $code)->first();
            $a = Activity::factory()->create(['partner_institution_id' => $inst->id, 'institution_code' => $code, 'data_source' => 'pilot']);
            for ($i = 0; $i < $n; $i++) {
                $fb = ActivityFeedback::create(['activity_id' => $a->id, 'rating' => 4, 'comment' => "Comment {$code} {$i} email me at a@b.com",
                    'consent_research' => true, 'age_confirmed_18' => true, 'source' => 'public']);
                FeedbackSentiment::create(['activity_feedback_id' => $fb->id, 'compound' => 0.5, 'label' => $labels[$i % 3],
                    'lexicon_version' => 'vader+tl-1', 'analyzed_at' => now()]);
            }
            // never sampled: no consent, under 18 not confirmed, empty comment
            ActivityFeedback::create(['activity_id' => $a->id, 'rating' => 3, 'comment' => 'no consent', 'consent_research' => false, 'age_confirmed_18' => true]);
            ActivityFeedback::create(['activity_id' => $a->id, 'rating' => 3, 'comment' => 'no age', 'consent_research' => true, 'age_confirmed_18' => false]);
            ActivityFeedback::create(['activity_id' => $a->id, 'rating' => 3, 'comment' => '', 'consent_research' => true, 'age_confirmed_18' => true]);
        }
        $host = Activity::factory()->create(['data_source' => 'system']);
        ActivityFeedback::create(['activity_id' => $host->id, 'rating' => 5, 'comment' => 'not pilot', 'consent_research' => true, 'age_confirmed_18' => true]);
    }

    private function syntheticComments(int $n): void
    {
        $a = Activity::factory()->synthetic()->create();
        for ($i = 0; $i < $n; $i++) {
            $fb = ActivityFeedback::create(['activity_id' => $a->id, 'rating' => 4, 'comment' => "Synthetic {$i}", 'consent_research' => true,
                'age_confirmed_18' => true, 'is_synthetic' => true, 'source' => 'import']);
            FeedbackSentiment::create(['activity_feedback_id' => $fb->id, 'compound' => 0.5, 'label' => 'positive',
                'lexicon_version' => 'vader+tl-1', 'analyzed_at' => now()]);
        }
    }

    private function createSet(int $size, bool $topup = false)
    {
        return $this->actingAs($this->researcher)->post('/research/annotation', ['name' => 'Set A', 'sample_size' => $size,
            'annotator_1_id' => $this->a1->id, 'annotator_2_id' => $this->a2->id, 'topup' => $topup ? '1' : null]);
    }

    public function test_sample_is_stratified_by_institution_eligible_only_and_seeded(): void
    {
        $this->pilotComments(['PHEI-1' => 60, 'PHEI-2' => 30, 'PHEI-3' => 10]);
        $this->createSet(50)->assertRedirect();

        $set = SentimentAnnotationSet::firstOrFail();
        $this->assertSame(50, $set->n_real);
        $this->assertSame(0, $set->n_synthetic);
        $items = $set->items()->with('feedback')->get();
        $this->assertSame(['PHEI-1' => 30, 'PHEI-2' => 15, 'PHEI-3' => 5], $items->countBy('stratum')->sortKeys()->all());
        foreach ($items as $item) {
            $this->assertTrue($item->feedback->isResearchEligible());
            $this->assertStringStartsWith('Comment PHEI-', $item->feedback->comment);
        }
        $this->assertSame(range(1, 50), $items->pluck('position')->all());
        $this->assertTrue(AuditLog::where('action', 'annotation.set_created')->exists());

        // same seed, same sample and order
        $again = app(AnnotationService::class)->create(['name' => 'B', 'sample_size' => 50,
            'annotator_1_id' => $this->a1->id, 'annotator_2_id' => $this->a2->id]);
        $this->assertSame($items->pluck('activity_feedback_id')->all(), $again->items()->pluck('activity_feedback_id')->all());
    }

    public function test_synthetic_top_up_is_flagged_and_only_when_requested(): void
    {
        $this->pilotComments(['PHEI-1' => 8]);
        $this->syntheticComments(30);

        $this->createSet(20);
        $this->assertSame([8, 0], [SentimentAnnotationSet::first()->n_real, SentimentAnnotationSet::first()->n_synthetic]);

        $this->createSet(20, true);
        $set = SentimentAnnotationSet::latest('id')->first();
        $this->assertSame([8, 12], [$set->n_real, $set->n_synthetic]);
        $this->assertSame(12, $set->items()->where('is_synthetic', true)->where('stratum', 'synthetic')->count());

        $this->actingAs($this->researcher)->get('/research/annotation?set=' . $set->id)->assertOk()
            ->assertSee('Demonstration results')->assertSee('Synthetic comments (top-up)');
    }

    public function test_no_eligible_comments_gives_a_clear_message(): void
    {
        $this->createSet(20)->assertSessionHas('error', fn ($m) => str_contains($m, 'No research-eligible pilot comments'));
        $this->assertSame(0, SentimentAnnotationSet::count());
        $this->actingAs($this->researcher)->post('/research/annotation', ['name' => 'x', 'sample_size' => 20,
            'annotator_1_id' => $this->a1->id, 'annotator_2_id' => $this->a1->id])->assertSessionHasErrors('annotator_2_id');
        $partner = $this->userWithRole('CESO', ['partner_institution_id' => PartnerInstitution::value('id')]);
        $this->pilotComments(['PHEI-1' => 5]);
        $this->actingAs($this->researcher)->post('/research/annotation', ['name' => 'x', 'sample_size' => 20,
            'annotator_1_id' => $this->a1->id, 'annotator_2_id' => $partner->id])->assertSessionHas('error');
    }

    public function test_labeling_is_blind_and_limited_to_assigned_annotators(): void
    {
        $this->pilotComments(['PHEI-1' => 12]);
        $this->createSet(12);
        $set = SentimentAnnotationSet::first();

        $page = $this->actingAs($this->a1)->get("/research/annotation/{$set->id}/label")->assertOk()->getContent();
        $this->assertStringContainsString('id="annotation-comment"', $page);
        $this->assertStringNotContainsString('a@b.com', $page);                      // PII stripped
        foreach (['stratum', 'synthetic', 'vader', 'compound', 'Lexicon'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $page);
        }

        $item = $set->items()->first();
        $this->actingAs($this->a1)->post("/research/annotation/{$set->id}/label/{$item->id}", ['label' => 'positive'])
            ->assertRedirect("/research/annotation/{$set->id}/label");
        $this->actingAs($this->a1)->post("/research/annotation/{$set->id}/label/{$item->id}", ['label' => 'bad'])->assertSessionHasErrors('label');
        $this->assertSame(1, SentimentAnnotation::count());

        // the other annotator does not see the first one's label; the next item for a1 has moved on
        $this->actingAs($this->a2)->get("/research/annotation/{$set->id}/label")->assertOk()->assertDontSee('positive</');
        $this->assertNotSame($item->id, app(AnnotationService::class)->nextFor($set, $this->a1)->id);

        $outsider = $this->userWithRole('CESO');
        $this->actingAs($outsider)->get("/research/annotation/{$set->id}/label")->assertForbidden();
        $this->actingAs($outsider)->post("/research/annotation/{$set->id}/label/{$item->id}", ['label' => 'neutral'])->assertForbidden();
        $this->actingAs($this->a1)->get('/research/annotate')->assertOk()->assertSee('Set A');
        $this->actingAs($this->a1)->get('/research/annotation')->assertForbidden();   // CESO annotators cannot manage sets

        $set->update(['closed_at' => now()]);
        $this->actingAs($this->a2)->post("/research/annotation/{$set->id}/label/{$item->id}", ['label' => 'neutral'])->assertStatus(409);
    }

    public function test_consensus_and_report_kappa_and_lexicon_accuracy_by_group(): void
    {
        $this->pilotComments(['PHEI-1' => 9]);
        $this->syntheticComments(3);
        $this->createSet(12, true);
        $set = SentimentAnnotationSet::first();
        $service = app(AnnotationService::class);

        // annotator 1 copies the lexicon label; annotator 2 disagrees on 3 real comments
        $disagreeIds = [];
        foreach ($set->items()->with('feedback.sentiment')->get() as $item) {
            $lex = $item->feedback->sentiment->label;
            $service->label($set, $item, $this->a1, $lex);
            $other = $lex;
            if (!$item->is_synthetic && count($disagreeIds) < 3) {
                $other = $lex === 'negative' ? 'positive' : 'negative';
                $disagreeIds[] = $item->id;
            }
            $service->label($set, $item, $this->a2, $other);
        }

        $r = $service->report($set);
        $real = $r['groups']['real'];
        $this->assertSame(9, $real['n_double_labeled']);
        $this->assertSame(3, $real['n_disagreements']);
        $this->assertSame(3, $real['n_consensus_pending']);
        $this->assertSame(6, $real['n_final']);
        $this->assertSame(1.0, $real['lexicon_vs_final']['accuracy']);
        $this->assertLessThan(1.0, $real['annotator_kappa']);
        $this->assertSame(3, $r['groups']['synthetic']['n_items']);
        $this->assertSame(1.0, $r['groups']['synthetic']['lexicon_vs_final']['accuracy']);
        $this->assertNotEmpty($r['warnings']);

        $page = $this->actingAs($this->researcher)->get("/research/annotation/{$set->id}/consensus")->assertOk()->getContent();
        $this->assertSame(3, substr_count($page, 'consensus" method') + substr_count($page, '/consensus" class'));
        $this->assertStringNotContainsString('vader', $page);

        // consensus on all three: the annotator-2 label wins -> lexicon now wrong on those 3
        foreach ($disagreeIds as $id) {
            $item = SentimentAnnotationItem::find($id);
            $label = $set->items()->find($id)->annotations()->where('annotator_id', $this->a2->id)->value('label');
            $this->actingAs($this->researcher)->post("/research/annotation/{$set->id}/items/{$id}/consensus", ['label' => $label])
                ->assertSessionHas('success');
        }
        $real = $service->report($set->fresh())['groups']['real'];
        $this->assertSame(0, $real['n_consensus_pending']);
        $this->assertSame(9, $real['lexicon_vs_final']['n']);
        $this->assertEqualsWithDelta(6 / 9, $real['lexicon_vs_final']['accuracy'], 0.0001);
        $this->assertTrue(AuditLog::where('action', 'annotation.consensus')->count() === 3);

        // consensus refused for items both annotators agreed on
        $agreed = $set->items()->whereNotIn('id', $disagreeIds)->first();
        $this->actingAs($this->researcher)->post("/research/annotation/{$set->id}/items/{$agreed->id}/consensus", ['label' => 'neutral'])
            ->assertStatus(422);

        $this->actingAs($this->researcher)->get("/research/annotation?set={$set->id}")->assertOk()
            ->assertSee('id="group-real"', false)->assertSee('66.7%');
        $json = json_decode($this->actingAs($this->researcher)->get("/research/annotation/{$set->id}/download?format=json")->streamedContent(), true);
        $this->assertSame(9, $json['groups']['real']['lexicon_vs_final']['n']);
        $csv = $this->actingAs($this->researcher)->get("/research/annotation/{$set->id}/download?format=csv")->streamedContent();
        $this->assertStringContainsString('position,type,stratum,comment,annotator_1,annotator_2,consensus,final,lexicon,compound', $csv);
        $this->assertStringNotContainsString('a@b.com', $csv);
        $this->assertSame(13, count(array_filter(explode("\n", trim($csv)))));
    }

    public function test_management_access_is_researcher_and_host_it_only(): void
    {
        $this->actingAs($this->userWithRole('IT'))->get('/research/annotation')->assertOk();
        $this->actingAs($this->researcher)->get('/research/annotation')->assertOk()->assertSee('New annotation set');
        foreach (['CESO', 'Community', 'User'] as $role) {
            $this->actingAs($this->userWithRole($role))->get('/research/annotation')->assertForbidden();
        }
        $partnerIt = $this->userWithRole('IT', ['partner_institution_id' => PartnerInstitution::value('id')]);
        $this->actingAs($partnerIt)->get('/research/annotation')->assertForbidden();
        $this->actingAs($this->userWithRole('Community'))->get('/research/annotate')->assertForbidden();
    }
}
