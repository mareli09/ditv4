<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\ActivityLabel;
use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LabelingTest extends TestCase
{
    use RefreshDatabase;

    private function scores(int $o, int $b, int $i, int $s): array
    {
        return ['criteria' => ['objectives' => $o, 'outcomes' => $b, 'implementation' => $i, 'sustainability' => $s]];
    }

    public function test_two_agreeing_raters_produce_an_agreement_label(): void
    {
        $activity = Activity::factory()->create();
        [$r1, $r2] = [$this->userWithRole('CESO'), $this->userWithRole('CESO')];

        $this->actingAs($r1)->post("/ceso/labeling/{$activity->id}", $this->scores(4, 4, 3, 3))->assertRedirect();
        $this->assertNull($activity->fresh()->label);
        $this->actingAs($r2)->post("/ceso/labeling/{$activity->id}", $this->scores(4, 3, 3, 3))->assertRedirect();

        $label = $activity->fresh()->label;
        $this->assertSame('HIGH', $label->final_class);
        $this->assertSame('agreement', $label->method);
        $this->assertSame('v1', $label->rubric_version);
        $this->assertTrue(AuditLog::where('action', 'label.rate')->exists());
    }

    public function test_disagreement_goes_to_consensus(): void
    {
        $activity = Activity::factory()->create();
        [$r1, $r2, $r3] = [$this->userWithRole('CESO'), $this->userWithRole('CESO'), $this->userWithRole('CESO')];

        $this->actingAs($r1)->post("/ceso/labeling/{$activity->id}", $this->scores(4, 4, 4, 4));
        $this->actingAs($r2)->post("/ceso/labeling/{$activity->id}", $this->scores(2, 2, 2, 2));
        $this->assertNull($activity->fresh()->label);

        // a third rater cannot add another independent rating
        $this->actingAs($r3)->post("/ceso/labeling/{$activity->id}", $this->scores(3, 3, 3, 3))->assertSessionHasErrors();
        $this->actingAs($r3)->get('/ceso/labeling?tab=disagreements')->assertOk()->assertSee($activity->title);

        $this->actingAs($r3)->post("/ceso/labeling/{$activity->id}/consensus", ['final_class' => 'MODERATE'])->assertRedirect();
        $label = $activity->fresh()->label;
        $this->assertSame('MODERATE', $label->final_class);
        $this->assertSame('consensus', $label->method);
        $this->assertSame($r3->id, $label->decided_by);
    }

    public function test_rater_cannot_see_other_rating_until_both_submitted(): void
    {
        $activity = Activity::factory()->create();
        $r1 = $this->userWithRole('CESO');
        $r2 = $this->userWithRole('CESO', ['name' => 'Second Rater']);
        $r1->update(['name' => 'First Rater Person']);

        $this->actingAs($r1)->post("/ceso/labeling/{$activity->id}", $this->scores(1, 1, 2, 1));
        $this->actingAs($r2)->get("/ceso/labeling/{$activity->id}")->assertOk()->assertDontSee('First Rater Person');
        $this->actingAs($r2)->post("/ceso/labeling/{$activity->id}", $this->scores(1, 2, 2, 1));
        $this->actingAs($r2)->get("/ceso/labeling/{$activity->id}")->assertOk()->assertSee('First Rater Person');
        $this->assertSame('LOW', $activity->fresh()->label->final_class);
    }

    public function test_scores_are_validated_and_upcoming_activities_cannot_be_labeled(): void
    {
        $ceso = $this->userWithRole('CESO');
        $activity = Activity::factory()->create();
        $this->actingAs($ceso)->post("/ceso/labeling/{$activity->id}", $this->scores(5, 1, 1, 1))->assertSessionHasErrors('criteria.objectives');

        $upcoming = Activity::factory()->upcoming()->create();
        $this->actingAs($ceso)->post("/ceso/labeling/{$upcoming->id}", $this->scores(3, 3, 3, 3))->assertSessionHasErrors();
        $this->assertSame(0, ActivityLabel::count());
    }

    public function test_labeling_page_does_not_show_ml_prediction(): void
    {
        $activity = Activity::factory()->create();
        $this->actingAs($this->userWithRole('CESO'))->get("/ceso/labeling/{$activity->id}")
            ->assertOk()->assertDontSee('Predicted class')->assertSee('Rubric v1');
    }
}
