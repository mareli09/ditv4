<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\MlRun;
use App\Models\PartnerInstitution;
use App\Models\SentimentAnnotationSet;
use App\Services\MlService;
use Database\Seeders\PartnerInstitutionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

/**
 * Phase 2 B5: validation export bundle (CLAUDE.md §23 B5).
 */
class ValidationBundleTest extends TestCase
{
    use RefreshDatabase;

    private const FILES = ['sensitivity.json', 'pilot_results.json', 'test-report.json'];
    private array $backup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PartnerInstitutionSeeder::class);
        $ml = app(MlService::class);
        foreach (self::FILES as $f) {
            $path = $ml->storageRoot($f);
            $this->backup[$path] = File::exists($path) ? File::get($path) : null;
            File::delete($path);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->backup as $path => $content) {
            $content === null ? File::delete($path) : File::put($path, $content);
        }
        parent::tearDown();
    }

    public function test_bundle_contains_the_available_results_and_a_sha256_manifest(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('php-zip not installed');
        }
        $ml = app(MlService::class);
        File::put($ml->storageRoot('sensitivity.json'), '{"results":{"standard":{}}}');
        File::put($ml->storageRoot('test-report.json'), '{"totals":{"passed":1}}');
        MlRun::create(['status' => 'succeeded', 'task' => 'classify', 'uses_synthetic' => true, 'finished_at' => now(),
            'results' => ['selection' => ['best' => 'random_forest']]]);
        $researcher = $this->userWithRole('Researcher');
        SentimentAnnotationSet::create(['name' => 'S', 'sample_size' => 10, 'annotator_1_id' => $researcher->id,
            'annotator_2_id' => $this->userWithRole('CESO')->id]);

        $this->actingAs($researcher)->get('/research/pilot')->assertOk()->assertSee('Download validation bundle');
        $response = $this->actingAs($researcher)->post('/research/pilot/bundle')->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        $this->assertMatchesRegularExpression('/4ceso_validation_\d{8}_\d{6}\.zip$/', $path);

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $manifest = json_decode($zip->getFromName('manifest.json'), true);
        $names = array_column($manifest['files'], 'name');
        sort($names);
        $this->assertSame(['annotation/set_1_items.csv', 'annotation/set_1_report.json', 'classifier_results.json',
            'sensitivity.json', 'test-report.json'], $names);
        $this->assertEqualsCanonicalizing(['forecast_results.json', 'pilot_results.json', 'expert_report.json'], $manifest['missing']);
        foreach ($manifest['files'] as $f) {
            $content = $zip->getFromName($f['name']);
            $this->assertSame($f['sha256'], hash('sha256', $content), $f['name']);
            $this->assertSame($f['bytes'], strlen($content));
        }
        $this->assertSame('{"results":{"standard":{}}}', $zip->getFromName('sensitivity.json'));
        $this->assertSame('random_forest', json_decode($zip->getFromName('classifier_results.json'), true)['selection']['best']);
        $zip->close();
        File::delete($path);

        $log = AuditLog::where('action', 'validation.bundle')->first();
        $this->assertNotNull($log);
        $this->assertSame(5, $log->meta['files']);
    }

    public function test_only_researcher_and_host_it_can_download(): void
    {
        $partner = $this->userWithRole('CESO', ['partner_institution_id' => PartnerInstitution::value('id')]);
        $this->actingAs($partner)->get('/research/pilot')->assertOk()->assertDontSee('Download validation bundle');
        $this->actingAs($partner)->post('/research/pilot/bundle')->assertForbidden();
        foreach (['CESO', 'Community'] as $role) {
            $this->actingAs($this->userWithRole($role))->post('/research/pilot/bundle')->assertForbidden();
        }
        $this->assertFalse(AuditLog::where('action', 'validation.bundle')->exists());
    }
}
