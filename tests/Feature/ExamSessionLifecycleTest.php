<?php

namespace Tests\Feature;

use App\Jobs\GradeExamSessionJob;
use App\Models\Assessment;
use App\Models\ExamSession;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserAssessmentAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ExamSessionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_exam_query_only_counts_unexpired_sessions_with_recent_activity(): void
    {
        $active = ExamSession::factory()->create([
            'status' => 'in_progress',
            'expires_at' => now()->addMinutes(30),
            'last_activity_at' => now()->subMinutes(2),
        ]);

        $lockedActive = ExamSession::factory()->create([
            'status' => 'interrupted_locked',
            'expires_at' => now()->addMinutes(30),
            'last_activity_at' => now()->subMinutes(2),
        ]);

        // Sesi lama yang ditinggalkan siswa (kasus 351 di produksi)
        ExamSession::factory()->create([
            'status' => 'in_progress',
            'expires_at' => now()->subDay(),
            'last_activity_at' => now()->subDay(),
        ]);

        // Sudah kedaluwarsa walau aktivitas terakhir baru
        ExamSession::factory()->create([
            'status' => 'in_progress',
            'expires_at' => now()->subMinute(),
            'last_activity_at' => now(),
        ]);

        // Belum kedaluwarsa tetapi heartbeat sudah lama berhenti
        ExamSession::factory()->create([
            'status' => 'in_progress',
            'expires_at' => now()->addMinutes(30),
            'last_activity_at' => now()->subMinutes(20),
        ]);

        // Sesi selesai tidak dihitung aktif
        ExamSession::factory()->create([
            'status' => 'completed',
            'completed_at' => now(),
            'expires_at' => now()->addMinutes(30),
            'last_activity_at' => now(),
        ]);

        $activeIds = ExamSession::activeExamQuery()->pluck('id')->all();
        sort($activeIds);

        $expectedIds = [$active->id, $lockedActive->id];
        sort($expectedIds);

        $this->assertSame($expectedIds, $activeIds);
    }

    public function test_sessions_index_and_sidebar_only_count_live_sessions(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->create();
        $owner->tenants()->attach($tenant->id, ['role' => 'S']);
        $assessment = Assessment::factory()->create(['tenant_id' => $tenant->id]);
        $student = User::factory()->create(['current_tenant_id' => $tenant->id]);

        ExamSession::factory()->create([
            'assessment_id' => $assessment->id,
            'user_id' => $student->id,
            'tenant_id' => $tenant->id,
            'status' => 'in_progress',
            'expires_at' => now()->addMinutes(60),
            'last_activity_at' => now()->subMinute(),
        ]);

        // Sesi 351: expired berbulan lalu tidak boleh dihitung live
        ExamSession::factory()->create([
            'assessment_id' => $assessment->id,
            'user_id' => $student->id,
            'tenant_id' => $tenant->id,
            'status' => 'in_progress',
            'expires_at' => now()->subDay(),
            'last_activity_at' => now()->subDay(),
        ]);

        ExamSession::factory()->create([
            'assessment_id' => $assessment->id,
            'user_id' => $student->id,
            'tenant_id' => $tenant->id,
            'status' => 'completed',
            'completed_at' => now()->subHour(),
            'expires_at' => now()->addMinutes(30),
            'last_activity_at' => now()->subHour(),
        ]);

        $response = $this->actingAs($owner)->get(route('assessment-sessions.index'));

        $response->assertOk();
        $this->assertSame(1, $response->viewData('inProgressCount'));
        $this->assertSame(3, $response->viewData('totalSessions'));

        // Badge sidebar BANK SOAL & SESI Asesmen memakai activeExamCount yang sama.
        $response->assertSee('title="1 siswa sedang ujian"', false);
        $response->assertDontSee('title="2 siswa sedang ujian"', false);
        $response->assertDontSee('title="3 siswa sedang ujian"', false);
    }

    public function test_finalize_expired_command_finalizes_sessions_and_dispatches_grading_job(): void
    {
        Queue::fake();

        $tenant = Tenant::factory()->create();
        $student = User::factory()->create(['current_tenant_id' => $tenant->id]);
        $assessment = Assessment::factory()->create(['tenant_id' => $tenant->id]);

        $access = UserAssessmentAccess::create([
            'user_id' => $student->id,
            'assessment_id' => $assessment->id,
            'quota_attempts' => 3,
            'attempts_used' => 1,
            'expires_at' => now()->addDays(30),
        ]);

        $expired = ExamSession::factory()->create([
            'assessment_id' => $assessment->id,
            'user_id' => $student->id,
            'tenant_id' => $tenant->id,
            'status' => 'interrupted_locked',
            'lock_reason' => 'Terkunci pengawas',
            'grading_status' => 'pending',
            'started_at' => now()->subHours(2),
            'expires_at' => now()->subMinutes(5),
            'last_activity_at' => now()->subMinutes(15),
            'meta' => [
                'proctor_action' => 'locked',
                'is_violated_locked' => true,
                'violation_count' => 1,
            ],
        ]);

        $active = ExamSession::factory()->create([
            'assessment_id' => $assessment->id,
            'user_id' => $student->id,
            'tenant_id' => $tenant->id,
            'status' => 'in_progress',
            'grading_status' => 'pending',
            'expires_at' => now()->addMinutes(30),
            'last_activity_at' => now(),
        ]);

        $this->artisan('exam:finalize-expired')->assertSuccessful();

        $expired->refresh();
        $this->assertSame('completed', $expired->status);
        $this->assertNotNull($expired->completed_at);
        $this->assertSame('pending', $expired->grading_status);
        $this->assertNull($expired->lock_reason);
        $this->assertSame('auto_expired', data_get($expired->meta, 'finalize_reason'));
        $this->assertNull(data_get($expired->meta, 'proctor_action'));
        $this->assertFalse((bool) data_get($expired->meta, 'is_violated_locked'));
        $this->assertSame(2, $access->fresh()->attempts_used);

        $this->assertSame('in_progress', $active->fresh()->status);

        Queue::assertPushedOn('grading', GradeExamSessionJob::class, function (GradeExamSessionJob $job) use ($expired) {
            return $job->examSessionId === $expired->id;
        });
        Queue::assertPushed(GradeExamSessionJob::class, 1);

        // Idempotensi: dijalankan ulang tidak mengubah data atau menambah job
        $this->artisan('exam:finalize-expired')->assertSuccessful();
        $this->assertSame(2, $access->fresh()->attempts_used);
        Queue::assertPushed(GradeExamSessionJob::class, 1);
    }

    public function test_finalize_expired_command_keeps_already_graded_session_and_skips_regrading(): void
    {
        Queue::fake();

        $session = ExamSession::factory()->create([
            'status' => 'in_progress',
            'grading_status' => 'completed',
            'score' => 80,
            'expires_at' => now()->subMinutes(10),
            'last_activity_at' => now()->subMinutes(20),
        ]);

        $this->artisan('exam:finalize-expired')->assertSuccessful();

        $session->refresh();
        $this->assertSame('completed', $session->status);
        $this->assertSame('completed', $session->grading_status);
        $this->assertSame('80.00', (string) $session->score);

        Queue::assertNothingPushed();
    }

    public function test_finalize_expired_command_dry_run_does_not_modify_data(): void
    {
        Queue::fake();

        $session = ExamSession::factory()->create([
            'status' => 'in_progress',
            'grading_status' => 'pending',
            'expires_at' => now()->subMinutes(10),
            'last_activity_at' => now()->subMinutes(20),
        ]);

        $this->artisan('exam:finalize-expired', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame('in_progress', $session->fresh()->status);
        $this->assertNull($session->fresh()->completed_at);
        Queue::assertNothingPushed();
    }
}
