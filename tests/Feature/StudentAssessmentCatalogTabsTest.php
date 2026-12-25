<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\Scopes\TenantScope;
use App\Models\Subject;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class StudentAssessmentCatalogTabsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: Tenant, 1: User, 2: Subject}
     */
    private function createStudentTenant(string $subdomain = 'katalog-test', string $subjectName = 'Umum'): array
    {
        $tenant = Tenant::factory()->create([
            'name' => 'Katalog Test',
            'subdomain' => $subdomain,
        ]);

        $student = User::factory()->create([
            'current_tenant_id' => $tenant->id,
            'must_change_password' => false,
        ]);
        $student->tenants()->attach($tenant->id, ['role' => 'U']);

        $subject = Subject::create(['name' => $subjectName]);

        TenantScope::clearCache();
        Cache::flush();

        return [$tenant, $student, $subject];
    }

    private function createAssessment(Tenant $tenant, User $student, Subject $subject, array $attributes): Assessment
    {
        return Assessment::create(array_merge([
            'tenant_id' => $tenant->id,
            'subject_id' => $subject->id,
            'created_by' => $student->id,
            'type' => 'custom',
            'duration_minutes' => 60,
            'status' => 'published',
            'price_type' => 'free',
            'price' => 0,
            'is_mandatory' => false,
            'is_global' => false,
        ], $attributes));
    }

    public function test_catalog_renders_all_grade_tabs_and_paginates_highest_class_first(): void
    {
        [$tenant, $student, $subject] = $this->createStudentTenant();

        $assessments = [
            ['title' => 'Asesmen 10 SMA', 'grade_level' => '10 SMA'],
            ['title' => 'Asesmen 12 SMA', 'grade_level' => '12 SMA'],
            ['title' => 'Asesmen 6 SD', 'grade_level' => '6 SD'],
            ['title' => 'Asesmen 1 SD', 'grade_level' => '1 SD'],
            ['title' => 'Asesmen 9 SMP', 'grade_level' => '9 SMP'],
            ['title' => 'Asesmen 7 SMP', 'grade_level' => '7 SMP'],
            ['title' => 'Asesmen SKD', 'grade_level' => 'SKD', 'type' => 'custom'],
            ['title' => 'Asesmen UTBK', 'grade_level' => 'UTBK', 'type' => 'utbk'],
            ['title' => 'Asesmen PRO', 'grade_level' => 'PRO', 'type' => 'custom'],
            ['title' => 'Asesmen TKA SD', 'grade_level' => 'TKASD', 'type' => 'tka'],
            ['title' => 'Asesmen TKA SMP', 'grade_level' => 'TKASMP', 'type' => 'tka'],
            ['title' => 'Asesmen TKA SMA', 'grade_level' => 'TKASMA', 'type' => 'tka'],
        ];

        foreach ($assessments as $assessment) {
            $this->createAssessment($tenant, $student, $subject, $assessment);
        }

        $firstPage = $this->actingAs($student)
            ->get("http://{$tenant->subdomain}.localhost/dashboard");

        $firstPage->assertOk();

        foreach (array_keys(Assessment::gradeTabOptions()) as $tabKey) {
            if ($tabKey !== 'all') {
                $firstPage->assertSee('?tab='.$tabKey, false);
            }
        }

        $firstPage->assertSeeInOrder([
            'Asesmen 12 SMA',
            'Asesmen 10 SMA',
            'Asesmen 9 SMP',
            'Asesmen 7 SMP',
            'Asesmen 6 SD',
            'Asesmen 1 SD',
            'Asesmen TKA SD',
            'Asesmen TKA SMP',
            'Asesmen TKA SMA',
        ]);
        $firstPage->assertDontSee('Asesmen PRO');
        $firstPage->assertDontSee('Asesmen UTBK');
        $firstPage->assertDontSee('Asesmen SKD');
        $firstPage->assertSee('page=2', false);

        $secondPage = $this->actingAs($student)
            ->get("http://{$tenant->subdomain}.localhost/dashboard?page=2");

        $secondPage->assertOk();
        $secondPage->assertSeeInOrder([
            'Asesmen PRO',
            'Asesmen UTBK',
            'Asesmen SKD',
        ]);
        $secondPage->assertDontSee('Asesmen 12 SMA');
    }

    public function test_catalog_tab_filter_limits_results_and_sorts_class_descending(): void
    {
        [$tenant, $student, $subject] = $this->createStudentTenant();

        $this->createAssessment($tenant, $student, $subject, ['title' => 'SD Kelas 1', 'grade_level' => '1 SD']);
        $this->createAssessment($tenant, $student, $subject, ['title' => 'SD Kelas 6', 'grade_level' => '6 SD']);
        $this->createAssessment($tenant, $student, $subject, ['title' => 'SD Kelas 3', 'grade_level' => '3 SD']);
        $this->createAssessment($tenant, $student, $subject, ['title' => 'SMA Kelas 12', 'grade_level' => '12 SMA']);
        $this->createAssessment($tenant, $student, $subject, ['title' => 'TKA SMA Utama', 'grade_level' => 'TKASMA', 'type' => 'tka']);
        $this->createAssessment($tenant, $student, $subject, ['title' => 'SKD Utama', 'grade_level' => 'SKD']);

        $sdResponse = $this->actingAs($student)
            ->get("http://{$tenant->subdomain}.localhost/dashboard?tab=sd");

        $sdResponse->assertOk();
        $sdResponse->assertSeeInOrder([
            'SD Kelas 6',
            'SD Kelas 3',
            'SD Kelas 1',
        ]);
        $sdResponse->assertDontSee('SMA Kelas 12');
        $sdResponse->assertDontSee('TKA SMA Utama');
        $sdResponse->assertDontSee('SKD Utama');

        $smaResponse = $this->actingAs($student)
            ->get("http://{$tenant->subdomain}.localhost/dashboard?tab=sma");

        $smaResponse->assertOk();
        $smaResponse->assertSee('SMA Kelas 12');
        $smaResponse->assertDontSee('TKA SMA Utama');
        $smaResponse->assertDontSee('SD Kelas 6');

        $tkaResponse = $this->actingAs($student)
            ->get("http://{$tenant->subdomain}.localhost/dashboard?tab=tka_sma");

        $tkaResponse->assertOk();
        $tkaResponse->assertSee('TKA SMA Utama');
        $tkaResponse->assertDontSee('SMA Kelas 12');

        $skdResponse = $this->actingAs($student)
            ->get("http://{$tenant->subdomain}.localhost/dashboard?tab=skd");

        $skdResponse->assertOk();
        $skdResponse->assertSee('SKD Utama');
        $skdResponse->assertDontSee('SD Kelas 6');

        $emptyTabResponse = $this->actingAs($student)
            ->get("http://{$tenant->subdomain}.localhost/dashboard?tab=tka_sd");

        $emptyTabResponse->assertOk();
        $emptyTabResponse->assertSee('Belum ada asesmen untuk jenjang TKA SD.');
    }

    public function test_catalog_search_is_case_insensitive_for_title_subject_and_token(): void
    {
        [$tenant, $student, $subject] = $this->createStudentTenant('katalog-search');

        $subjectBiologi = Subject::create(['name' => 'Biologi Molekuler']);
        $subjectFisika = Subject::create(['name' => 'Fisika']);

        $this->createAssessment($tenant, $student, $subjectBiologi, [
            'title' => 'Latihan Biologi Sel',
            'subject_id' => $subjectBiologi->id,
            'grade_level' => '11 SMA',
            'settings' => ['token' => 'ADZ111'],
        ]);

        $this->createAssessment($tenant, $student, $subjectBiologi, [
            'title' => 'Ujian Harian',
            'subject_id' => $subjectBiologi->id,
            'grade_level' => '11 SMA',
            'settings' => ['token' => 'ADZ222'],
        ]);

        $this->createAssessment($tenant, $student, $subjectFisika, [
            'title' => 'Materi Fisika',
            'subject_id' => $subjectFisika->id,
            'grade_level' => '11 SMA',
            'settings' => ['token' => 'ADZ333'],
        ]);

        $dashboardSearch = $this->actingAs($student)
            ->get("http://{$tenant->subdomain}.localhost/dashboard?search=biologi");

        $dashboardSearch->assertOk();
        $dashboardSearch->assertSee('Latihan Biologi Sel');
        $dashboardSearch->assertSee('Ujian Harian');
        $dashboardSearch->assertDontSee('Materi Fisika');

        $tokenSearch = $this->actingAs($student)
            ->get("http://{$tenant->subdomain}.localhost/dashboard?search=adz222");

        $tokenSearch->assertOk();
        $tokenSearch->assertSee('Ujian Harian');
        $tokenSearch->assertDontSee('Latihan Biologi Sel');
        $tokenSearch->assertDontSee('Materi Fisika');

        $assessmentsSearch = $this->actingAs($student)
            ->get("http://{$tenant->subdomain}.localhost/assessments?search=biologi");

        $assessmentsSearch->assertOk();
        $assessmentsSearch->assertSee('Latihan Biologi Sel');
        $assessmentsSearch->assertSee('Ujian Harian');
        $assessmentsSearch->assertDontSee('Materi Fisika');
    }

    public function test_student_catalog_does_not_expose_drafts_or_archived_assessments_via_status_filter(): void
    {
        [$tenant, $student, $subject] = $this->createStudentTenant('katalog-status');

        $this->createAssessment($tenant, $student, $subject, [
            'title' => 'Asesmen Publik',
            'grade_level' => '10 SMA',
            'status' => 'published',
        ]);
        $this->createAssessment($tenant, $student, $subject, [
            'title' => 'Asesmen Draft',
            'grade_level' => '10 SMA',
            'status' => 'draft',
        ]);
        $this->createAssessment($tenant, $student, $subject, [
            'title' => 'Asesmen Arsip',
            'grade_level' => '10 SMA',
            'status' => 'archived',
        ]);

        $draftFilter = $this->actingAs($student)
            ->get("http://{$tenant->subdomain}.localhost/assessments?status=draft");

        $draftFilter->assertOk();
        $draftFilter->assertSee('Asesmen Publik');
        $draftFilter->assertDontSee('Asesmen Draft');
        $draftFilter->assertDontSee('Asesmen Arsip');

        $archivedFilter = $this->actingAs($student)
            ->get("http://{$tenant->subdomain}.localhost/assessments?status=archived");

        $archivedFilter->assertOk();
        $archivedFilter->assertSee('Asesmen Publik');
        $archivedFilter->assertDontSee('Asesmen Draft');
        $archivedFilter->assertDontSee('Asesmen Arsip');
    }

    public function test_student_catalog_grade_filter_accepts_skd_and_lowercase_values(): void
    {
        [$tenant, $student, $subject] = $this->createStudentTenant('katalog-grade');

        $this->createAssessment($tenant, $student, $subject, [
            'title' => 'Asesmen SKD Utama',
            'grade_level' => 'SKD',
            'type' => 'custom',
        ]);
        $this->createAssessment($tenant, $student, $subject, [
            'title' => 'Asesmen SD Lain',
            'grade_level' => '1 SD',
            'type' => 'sumatif',
        ]);

        $response = $this->actingAs($student)
            ->get("http://{$tenant->subdomain}.localhost/assessments?grade_level=skd");

        $response->assertOk();
        $response->assertSee('Asesmen SKD Utama');
        $response->assertDontSee('Asesmen SD Lain');
    }
}
