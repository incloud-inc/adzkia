<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\GradeLevel;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class SkdGradeLevelLabelTest extends TestCase
{
    use RefreshDatabase;

    public function test_grade_levels_page_displays_updated_skd_name(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->create();
        $owner->tenants()->attach($tenant->id, ['role' => 'S']);

        GradeLevel::create([
            'group' => 'PRO',
            'name' => 'SKD CPNS & Kedinasan',
            'value' => 'SKD',
            'order' => 18,
            'is_active' => true,
        ]);

        $response = $this->actingAs($owner)->get(route('grade-levels.index'));

        $response->assertOk();
        $response->assertSee('SKD CPNS &amp; Kedinasan', false);
        $response->assertDontSee('SKD Kedinasan &amp; CPNS', false);
    }

    public function test_skd_assessments_are_grouped_for_new_and_legacy_grade_labels(): void
    {
        Cache::flush();

        $newAssessment = Assessment::factory()->create([
            'title' => 'SKD Label Baru',
            'grade_level' => 'SKD CPNS & Kedinasan',
            'status' => 'published',
        ]);

        $legacyAssessment = Assessment::factory()->create([
            'title' => 'SKD Label Lama',
            'grade_level' => 'SKD Kedinasan & CPNS',
            'status' => 'published',
        ]);

        $groups = Assessment::getGroupedAssessments();
        $skdIds = $groups['skd']->pluck('id')->all();

        $this->assertContains($newAssessment->id, $skdIds);
        $this->assertContains($legacyAssessment->id, $skdIds);
    }
}
