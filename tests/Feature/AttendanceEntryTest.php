<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\AuditLog;
use App\Models\PartnerInstitution;
use App\Models\Project;
use App\Models\User;
use App\Services\MlExportService;
use Database\Seeders\PartnerInstitutionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Phase 2 A6: attendance entry (CLAUDE.md §23 A6).
 */
class AttendanceEntryTest extends TestCase
{
    use RefreshDatabase;

    private PartnerInstitution $phei1;
    private User $coordinator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PartnerInstitutionSeeder::class);
        $this->phei1 = PartnerInstitution::where('code', 'PHEI-1')->first();
        $this->coordinator = $this->userWithRole('CESO', ['partner_institution_id' => $this->phei1->id]);
    }

    private function pilot(int $daysAgo, array $attributes = []): Activity
    {
        $project = Project::factory()->create(['partner_institution_id' => $this->phei1->id]);

        return Activity::factory()->create(array_merge([
            'project_id' => $project->id, 'partner_institution_id' => $this->phei1->id, 'institution_code' => 'PHEI-1',
            'data_source' => 'pilot', 'registered_at' => now()->subDays($daysAgo + 7), 'target_participants' => 40,
            'start_date' => now()->subDays($daysAgo), 'end_date' => now()->subDays($daysAgo),
        ], $attributes));
    }

    public function test_coordinator_enters_and_corrects_attendance_with_audit(): void
    {
        $a = $this->pilot(1);
        $this->actingAs($this->coordinator)->post("/ceso/activities/{$a->id}/attendance", ['attendance_count' => 35])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $a->refresh();
        $this->assertSame(35, $a->attendance_count);
        $this->assertSame($this->coordinator->id, $a->attendance_entered_by);
        $this->assertNotNull($a->attendance_entered_at);

        $this->actingAs($this->coordinator)->post("/ceso/activities/{$a->id}/attendance", ['attendance_count' => 38]);
        $this->assertSame(38, $a->fresh()->attendance_count);
        $log = AuditLog::where('action', 'pilot.attendance')->latest('id')->first();
        $this->assertSame(['previous' => 35, 'attendance_count' => 38], $log->meta);
        $this->assertSame(2, AuditLog::where('action', 'pilot.attendance')->count());

        $this->actingAs($this->coordinator)->get("/ceso/activities/{$a->id}")->assertOk()->assertSee('Actual participants: <strong>38</strong>', false);
    }

    public function test_attendance_is_refused_before_the_last_day_and_validated(): void
    {
        $upcoming = $this->pilot(-3);
        $this->actingAs($this->coordinator)->post("/ceso/activities/{$upcoming->id}/attendance", ['attendance_count' => 10])
            ->assertSessionHasErrors('attendance_count');
        $this->assertNull($upcoming->fresh()->attendance_count);

        $ended = $this->pilot(1);
        $this->actingAs($this->coordinator)->post("/ceso/activities/{$ended->id}/attendance", ['attendance_count' => -1])->assertSessionHasErrors('attendance_count');
        $this->actingAs($this->coordinator)->post("/ceso/activities/{$ended->id}/attendance", [])->assertSessionHasErrors('attendance_count');

        $other = $this->userWithRole('CESO', ['partner_institution_id' => PartnerInstitution::where('code', 'PHEI-2')->value('id')]);
        $this->actingAs($other)->post("/ceso/activities/{$ended->id}/attendance", ['attendance_count' => 10])->assertNotFound();
        $this->assertNull($ended->fresh()->attendance_count);
    }

    public function test_feature_export_uses_the_attendance_count_when_present(): void
    {
        $a = $this->pilot(2);
        $student = $this->userWithRole('Student');
        $a->participants()->create(['user_id' => $student->id, 'participant_type' => 'student']);

        $read = function () use ($a) {
            $dir = storage_path('framework/testing/att-' . uniqid());
            try {
                app(MlExportService::class)->write($dir, Activity::withoutGlobalScopes()->whereKey($a->id)->get(), false);
                $rows = array_map('str_getcsv', file($dir . '/activities.csv', FILE_IGNORE_NEW_LINES));

                return array_combine($rows[0], $rows[1])['actual_participants'];
            } finally {
                File::deleteDirectory($dir);
            }
        };

        $this->assertSame('1', $read()); // participant table
        $a->forceFill(['attendance_count' => 32])->save();
        $this->assertSame('32', $read()); // coordinator's count overrides it
    }

    public function test_dashboard_reminds_about_missing_and_overdue_attendance(): void
    {
        $overdue = $this->pilot(5, ['title' => 'Overdue literacy session']);
        $due = $this->pilot(1, ['title' => 'Recent livelihood session']);
        $this->pilot(4, ['title' => 'Already entered session', 'attendance_count' => 20]);
        $this->pilot(-2, ['title' => 'Upcoming session']);

        $this->assertTrue($overdue->attendanceOverdue());
        $this->assertFalse($due->attendanceOverdue());

        $page = $this->actingAs($this->coordinator)->get('/ceso/dashboard')->assertOk()
            ->assertSee('Attendance to enter:')->assertSee('2 activities')->assertSee('1 overdue')
            ->assertSee('Overdue literacy session')->assertSee('Recent livelihood session');
        $reminder = str($page->getContent())->after('id="attendance-reminder"')->before('</div>');
        $this->assertStringNotContainsString('Already entered session', (string) $reminder);
        $this->assertStringNotContainsString('Upcoming session', (string) $reminder);
    }
}
