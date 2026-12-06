<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\MlModel;
use App\Models\MlRun;
use App\Models\NlpTopic;
use App\Models\NlpTopicSet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class MlAccessTest extends TestCase
{
    use RefreshDatabase;

    private function protectedRoutes(): array
    {
        $activity = Activity::factory()->create();
        $run = MlRun::create(['status' => 'succeeded']);
        $model = MlModel::create(['ml_run_id' => $run->id, 'algorithm' => 'random_forest', 'version' => '1',
            'artifact_path' => 'ml/models/' . $run->id, 'artifact_sha256' => str_repeat('0', 64)]);
        $topic = NlpTopic::create(['nlp_topic_set_id' => NlpTopicSet::create(['k' => 6])->id, 'topic_index' => 0, 'top_terms' => ['venue']]);

        return [
            ['get', '/ceso/ml'],
            ['get', "/ceso/ml/runs/{$run->id}/download"],
            ['get', '/ceso/ml/predictions'],
            ['post', '/ceso/ml/predict'],
            ['get', '/ceso/labeling'],
            ['get', "/ceso/labeling/{$activity->id}"],
            ['post', "/ceso/labeling/{$activity->id}"],
            ['post', "/ceso/labeling/{$activity->id}/consensus"],
            ['get', '/ceso/feedback-analysis'],
            ['put', "/ceso/nlp-topics/{$topic->id}"],
            ['post', '/ceso/sentiment-validation'],
            ['get', '/it/ml'],
            ['post', '/it/ml/import'],
            ['post', '/it/ml/synthetic'],
            ['delete', '/it/ml/synthetic'],
            ['post', '/it/ml/analyze-feedback'],
            ['post', '/it/ml/train'],
            ['get', "/it/ml/runs/{$run->id}/status"],
            ['post', "/it/ml/models/{$model->id}/activate"],
            ['get', '/it/ml/health'],
            ['get', '/it/dashboard'],
            ['get', '/it/users'],
        ];
    }

    public function test_community_users_cannot_open_ml_labeling_or_it_routes(): void
    {
        $community = $this->userWithRole('Community');
        foreach ($this->protectedRoutes() as [$method, $uri]) {
            $this->actingAs($community)->{$method}($uri)->assertForbidden();
        }
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get('/ceso/ml')->assertRedirect('/login');
        $this->get('/it/ml')->assertRedirect('/login');
    }

    public function test_ceso_cannot_use_it_ml_routes_and_it_cannot_label(): void
    {
        $ceso = $this->userWithRole('CESO');
        $it = $this->userWithRole('IT');
        $activity = Activity::factory()->create();

        $this->actingAs($ceso)->get('/it/ml')->assertForbidden();
        $this->actingAs($ceso)->post('/it/ml/train', ['data' => 'synthetic'])->assertForbidden();
        $this->actingAs($it)->get('/ceso/labeling')->assertForbidden();
        $this->actingAs($it)->get("/ceso/labeling/{$activity->id}")->assertForbidden();
    }

    public function test_empty_states_render_for_ceso_and_it(): void
    {
        Cache::put('ml.health', ['ok' => false, 'error' => 'Python interpreter not found'], 60);
        $ceso = $this->userWithRole('CESO');
        $it = $this->userWithRole('IT');

        $this->actingAs($ceso)->get('/ceso/ml')->assertOk()->assertSee('No trained model yet — ask IT to train one.')
            ->assertSee(config('ml.disclaimer'));
        $this->actingAs($ceso)->get('/ceso/ml/predictions')->assertOk()->assertSee(config('ml.disclaimer'));
        $this->actingAs($ceso)->get('/ceso/labeling')->assertOk();
        $this->actingAs($ceso)->get('/ceso/feedback-analysis')->assertOk();
        $this->actingAs($ceso)->get('/ceso/dashboard')->assertOk()->assertSee('ML Insights');
        $this->actingAs($it)->get('/it/ml')->assertOk()->assertSee('Python not ready');
        $this->actingAs($it)->get('/ceso/ml')->assertOk();
    }
}
