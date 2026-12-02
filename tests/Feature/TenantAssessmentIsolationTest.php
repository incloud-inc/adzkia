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

class TenantAssessmentIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenantA;

    private Tenant $tenantB;

    private User $owner;

    private User $adminA;

    private User $adminB;

    private User $studentA;

    private User $studentB;

    private Assessment $tenantAFreeAssessment;

    private Assessment $tenantAPaidAssessment;

    private Assessment $ownerAssessment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantA = Tenant::factory()->create([
            'name' => 'Tenant Building',
            'subdomain' => 'building',
            'plan' => 'whitelabel',
        ]);

        $this->tenantB = Tenant::factory()->create([
            'name' => 'Tenant Nusantara',
            'subdomain' => 'nusantara',
            'plan' => 'whitelabel',
        ]);

        $this->owner = User::factory()->create(['must_change_password' => false]);
        $this->owner->tenants()->attach([
            $this->tenantA->id => ['role' => 'S'],
            $this->tenantB->id => ['role' => 'S'],
        ]);

        $this->adminA = User::factory()->create([
            'current_tenant_id' => $this->tenantA->id,
            'must_change_password' => false,
        ]);
        $this->adminA->tenants()->attach($this->tenantA->id, ['role' => 'A']);

        $this->adminB = User::factory()->create([
            'current_tenant_id' => $this->tenantB->id,
            'must_change_password' => false,
        ]);
        $this->adminB->tenants()->attach($this->tenantB->id, ['role' => 'A']);

        $this->studentA = User::factory()->create([
            'current_tenant_id' => $this->tenantA->id,
            'must_change_password' => false,
        ]);
        $this->studentA->tenants()->attach($this->tenantA->id, ['role' => 'U']);

        $this->studentB = User::factory()->create([
            'current_tenant_id' => $this->tenantB->id,
            'must_change_password' => false,
        ]);
        $this->studentB->tenants()->attach($this->tenantB->id, ['role' => 'U']);

        $subject = Subject::factory()->create(['name' => 'Teknik Sipil', 'code' => 'SIP']);

        $this->tenantAFreeAssessment = Assessment::create([
            'tenant_id' => $this->tenantA->id,
            'subject_id' => $subject->id,
            'created_by' => $this->adminA->id,
            'title' => 'Asesmen Struktur Tenant A Gratis',
            'type' => 'custom',
            'grade_level' => '12 SMA',
            'duration_minutes' => 60,
            'status' => 'published',
            'price_type' => 'free',
            'price' => 0,
            'is_mandatory' => false,
            'is_global' => false,
        ]);

        $this->tenantAPaidAssessment = Assessment::create([
            'tenant_id' => $this->tenantA->id,
            'subject_id' => $subject->id,
            'created_by' => $this->adminA->id,
            'title' => 'Asesmen Finishing Tenant A Berbayar',
            'type' => 'custom',
            'grade_level' => 'PRO',
            'duration_minutes' => 60,
            'status' => 'published',
            'price_type' => 'paid',
            'price' => 50000,
            'is_mandatory' => false,
            'is_global' => false,
        ]);

        $this->ownerAssessment = Assessment::create([
            'tenant_id' => $this->tenantA->id,
            'subject_id' => $subject->id,
            'created_by' => $this->owner->id,
            'title' => 'Tryout Nasional Kurasi Owner',
            'type' => 'utbk',
            'grade_level' => 'UTBK',
            'duration_minutes' => 90,
            'status' => 'published',
            'price_type' => 'free',
            'price' => 0,
            'is_mandatory' => true,
            'is_global' => true,
        ]);

        TenantScope::clearCache();
        Cache::flush();
    }

    public function test_tenant_created_assessments_only_appear_on_creator_public_portal(): void
    {
        $portalA = $this->get("http://{$this->tenantA->subdomain}.localhost/");
        $portalA->assertOk();
        $portalA->assertSee('Asesmen Struktur Tenant A Gratis');
        $portalA->assertSee('Asesmen Finishing Tenant A Berbayar');
        $portalA->assertSee('Tryout Nasional Kurasi Owner');

        $portalB = $this->get("http://{$this->tenantB->subdomain}.localhost/");
        $portalB->assertOk();
        $portalB->assertDontSee('Asesmen Struktur Tenant A Gratis');
        $portalB->assertDontSee('Asesmen Finishing Tenant A Berbayar');
        $portalB->assertSee('Tryout Nasional Kurasi Owner');
    }

    public function test_tenant_created_assessments_only_appear_on_creator_assessments_index_and_dashboard(): void
    {
        // Tenant A sees its own assessments + Owner curated assessment
        $indexA = $this->actingAs($this->studentA)
            ->get("http://{$this->tenantA->subdomain}.localhost/assessments");
        $indexA->assertOk();
        $indexA->assertSee('Asesmen Struktur Tenant A Gratis');
        $indexA->assertSee('Asesmen Finishing Tenant A Berbayar');
        $indexA->assertSee('Tryout Nasional Kurasi Owner');

        // Tenant B student does NOT see Tenant A's free or paid assessments
        $indexB = $this->actingAs($this->studentB)
            ->get("http://{$this->tenantB->subdomain}.localhost/assessments");
        $indexB->assertOk();
        $indexB->assertDontSee('Asesmen Struktur Tenant A Gratis');
        $indexB->assertDontSee('Asesmen Finishing Tenant A Berbayar');
        $indexB->assertSee('Tryout Nasional Kurasi Owner');

        // Tenant B student dashboard does NOT see Tenant A's assessments
        $dashStudentB = $this->actingAs($this->studentB)
            ->get("http://{$this->tenantB->subdomain}.localhost/dashboard");
        $dashStudentB->assertOk();
        $dashStudentB->assertDontSee('Asesmen Struktur Tenant A Gratis');
        $dashStudentB->assertDontSee('Asesmen Finishing Tenant A Berbayar');
        $dashStudentB->assertSee('Tryout Nasional Kurasi Owner');

        // Tenant B admin dashboard does NOT see Tenant A's assessments
        $dashAdminB = $this->actingAs($this->adminB)
            ->get("http://{$this->tenantB->subdomain}.localhost/dashboard");
        $dashAdminB->assertOk();
        $dashAdminB->assertDontSee('Asesmen Struktur Tenant A Gratis');
        $dashAdminB->assertDontSee('Asesmen Finishing Tenant A Berbayar');
        $dashAdminB->assertSee('Tryout Nasional Kurasi Owner');
    }

    public function test_tenant_branding_page_only_lists_owner_curated_assessments(): void
    {
        $response = $this->actingAs($this->adminB)
            ->get("http://{$this->tenantB->subdomain}.localhost/tenants/{$this->tenantB->id}/branding");

        $response->assertOk();
        $response->assertDontSee('Asesmen Struktur Tenant A Gratis');
        $response->assertDontSee('Asesmen Finishing Tenant A Berbayar');
        $response->assertSee('Tryout Nasional Kurasi Owner');
    }

    public function test_tenant_b_user_cannot_open_tenant_a_assessment_detail_or_exam_gate_directly(): void
    {
        // Student B is allowed on own tenant's Owner assessment
        $this->actingAs($this->studentB)
            ->get("http://{$this->tenantB->subdomain}.localhost/exam/start/{$this->ownerAssessment->token}")
            ->assertOk();

        // Student B cannot open Tenant A's assessment detail or exam gate
        $this->actingAs($this->studentB)
            ->get("http://{$this->tenantB->subdomain}.localhost/assessments/{$this->tenantAFreeAssessment->token}")
            ->assertForbidden();

        $this->actingAs($this->studentB)
            ->get("http://{$this->tenantB->subdomain}.localhost/exam/start/{$this->tenantAFreeAssessment->token}")
            ->assertForbidden();

        // Resolving Tenant A's token as Student B does not redirect to Tenant A's gate
        $resolveResponse = $this->actingAs($this->studentB)
            ->get("http://{$this->tenantB->subdomain}.localhost/exam/{$this->tenantAFreeAssessment->token}");
        $resolveResponse->assertRedirect(route('dashboard'));

        // Student A can access Tenant A's assessment detail and exam gate
        $this->actingAs($this->studentA)
            ->get("http://{$this->tenantA->subdomain}.localhost/assessments/{$this->tenantAFreeAssessment->token}")
            ->assertOk();

        $this->actingAs($this->studentA)
            ->get("http://{$this->tenantA->subdomain}.localhost/exam/start/{$this->tenantAFreeAssessment->token}")
            ->assertOk();
    }
}
