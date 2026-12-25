<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class SkdAssessmentVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_dashboard_shows_free_custom_skd_assessment_when_skd_grade_is_enabled(): void
    {
        $tenant = Tenant::factory()->create([
            'name' => 'SMA SKD Test',
            'subdomain' => 'sma-skd-test',
        ]);

        $tenant->setting()->updateOrCreate([], [
            'show_grade_sd' => false,
            'show_grade_smp' => false,
            'show_grade_sma' => true,
            'show_grade_skd' => true,
        ]);

        $student = User::factory()->create([
            'current_tenant_id' => $tenant->id,
            'must_change_password' => false,
        ]);
        $student->tenants()->attach($tenant->id, ['role' => 'U']);

        Assessment::factory()->create([
            'tenant_id' => $tenant->id,
            'title' => 'SKD 2023 [ASLI dan PREDIKSI] GRATIS',
            'type' => 'custom',
            'grade_level' => 'SKD',
            'status' => 'published',
            'price_type' => 'free',
            'price' => 0,
            'is_mandatory' => false,
            'is_global' => false,
        ]);

        TenantScope::clearCache();
        Cache::flush();

        $response = $this->actingAs($student)
            ->get("http://{$tenant->subdomain}.localhost/dashboard");

        $response->assertOk();
        $response->assertSee('SKD 2023 [ASLI dan PREDIKSI] GRATIS');
    }

    public function test_student_dashboard_hides_skd_assessment_when_skd_grade_is_disabled(): void
    {
        $tenant = Tenant::factory()->create([
            'name' => 'SMA Tanpa SKD',
            'subdomain' => 'sma-tanpa-skd',
        ]);

        $tenant->setting()->updateOrCreate([], [
            'show_grade_sd' => false,
            'show_grade_smp' => false,
            'show_grade_sma' => true,
            'show_grade_skd' => false,
        ]);

        $student = User::factory()->create([
            'current_tenant_id' => $tenant->id,
            'must_change_password' => false,
        ]);
        $student->tenants()->attach($tenant->id, ['role' => 'U']);

        Assessment::factory()->create([
            'tenant_id' => $tenant->id,
            'title' => 'SKD 2023 [ASLI dan PREDIKSI] GRATIS',
            'type' => 'custom',
            'grade_level' => 'SKD',
            'status' => 'published',
            'price_type' => 'free',
            'price' => 0,
            'is_mandatory' => false,
            'is_global' => false,
        ]);

        TenantScope::clearCache();
        Cache::flush();

        $response = $this->actingAs($student)
            ->get("http://{$tenant->subdomain}.localhost/dashboard");

        $response->assertOk();
        $response->assertDontSee('SKD 2023 [ASLI dan PREDIKSI] GRATIS');
    }

    public function test_tenant_visibility_respects_skd_toggle_for_owner_curated_assessments(): void
    {
        $sourceTenant = Tenant::factory()->create();
        $receivingTenant = Tenant::factory()->create();

        $assessment = Assessment::factory()->create([
            'tenant_id' => $sourceTenant->id,
            'title' => 'SKD Kurasi Owner',
            'type' => 'custom',
            'grade_level' => 'SKD CPNS & Kedinasan',
            'status' => 'published',
            'price_type' => 'free',
            'price' => 0,
            'is_mandatory' => true,
            'is_global' => true,
        ]);

        $receivingTenant->setting()->updateOrCreate([], ['show_grade_skd' => true]);
        $this->assertTrue($receivingTenant->fresh()->isAssessmentVisible($assessment));

        $receivingTenant->setting()->updateOrCreate([], ['show_grade_skd' => false]);
        $this->assertFalse($receivingTenant->fresh()->isAssessmentVisible($assessment));
    }

    public function test_grouped_assessments_places_skd_grade_level_in_skd_group(): void
    {
        Cache::flush();

        $assessment = Assessment::factory()->create([
            'title' => 'SKD Grade Value',
            'type' => 'custom',
            'grade_level' => 'SKD',
            'status' => 'published',
        ]);

        $groups = Assessment::getGroupedAssessments();

        $this->assertContains($assessment->id, $groups['skd']->pluck('id')->all());
    }
}
