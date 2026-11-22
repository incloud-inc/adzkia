<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TenantRoleConstraintTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenantA;

    protected Tenant $tenantB;

    protected User $adminA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantA = Tenant::create([
            'name' => 'SMKN 1 Sedayu',
            'subdomain' => 'skasada',
            'plan' => 'enterprise',
        ]);

        $this->tenantB = Tenant::create([
            'name' => 'Bimbel Adzkia',
            'subdomain' => 'bimbel',
            'plan' => 'premium',
        ]);

        $this->adminA = User::factory()->create([
            'current_tenant_id' => $this->tenantA->id,
        ]);
        $this->adminA->tenants()->attach($this->tenantA->id, ['role' => 'A']);
    }

    public function test_teacher_role_cannot_be_added_if_user_already_belongs_to_another_tenant(): void
    {
        // Existing user in Tenant B (e.g. student or teacher)
        $existingUser = User::factory()->create([
            'email' => 'guru.existing@example.com',
            'current_tenant_id' => $this->tenantB->id,
        ]);
        $existingUser->tenants()->attach($this->tenantB->id, ['role' => 'U']);

        // Admin of Tenant A attempts to add existingUser as Teacher ('T') in Tenant A
        $response = $this->actingAs($this->adminA)->post(route('dashboard.users.store'), [
            'name' => 'Guru Existing',
            'email' => 'guru.existing@example.com',
            'role' => 'T',
            'tenant_id' => $this->tenantA->id,
        ]);

        $response->assertSessionHasErrors(['email']);
        $this->assertFalse($existingUser->tenants()->where('tenant_id', $this->tenantA->id)->exists());
    }

    public function test_admin_role_cannot_be_added_if_user_already_belongs_to_another_tenant(): void
    {
        // Existing user in Tenant B
        $existingUser = User::factory()->create([
            'email' => 'admin.other@example.com',
            'current_tenant_id' => $this->tenantB->id,
        ]);
        $existingUser->tenants()->attach($this->tenantB->id, ['role' => 'U']);

        // Admin of Tenant A attempts to add existingUser as Admin ('A') in Tenant A
        $response = $this->actingAs($this->adminA)->post(route('dashboard.users.store'), [
            'name' => 'Admin Other',
            'email' => 'admin.other@example.com',
            'role' => 'A',
            'tenant_id' => $this->tenantA->id,
        ]);

        $response->assertSessionHasErrors(['email']);
        $this->assertFalse($existingUser->tenants()->where('tenant_id', $this->tenantA->id)->exists());
    }

    public function test_student_role_can_belong_to_multiple_tenants(): void
    {
        // Student in Tenant B (e.g. Bimbel)
        $student = User::factory()->create([
            'name' => 'Siswa Multi',
            'email' => 'siswa.multi@example.com',
            'current_tenant_id' => $this->tenantB->id,
        ]);
        $student->tenants()->attach($this->tenantB->id, ['role' => 'U']);

        // Admin of Tenant A (e.g. School) adds the same student
        $response = $this->actingAs($this->adminA)->post(route('dashboard.users.store'), [
            'name' => 'Siswa Multi',
            'email' => 'siswa.multi@example.com',
            'role' => 'U',
            'tenant_id' => $this->tenantA->id,
        ]);

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('success');

        // Verify student is now enrolled in BOTH Tenant A and Tenant B
        $this->assertEquals(2, $student->fresh()->tenants()->count());
        $this->assertTrue($student->tenants()->where('tenant_id', $this->tenantA->id)->exists());
        $this->assertTrue($student->tenants()->where('tenant_id', $this->tenantB->id)->exists());
    }

    public function test_updating_user_to_staff_role_fails_if_user_belongs_to_multiple_tenants(): void
    {
        // Student enrolled in both Tenant A and Tenant B
        $multiStudent = User::factory()->create([
            'name' => 'Siswa Berbakat',
            'email' => 'siswa.berbakat@example.com',
            'current_tenant_id' => $this->tenantA->id,
        ]);
        $multiStudent->tenants()->attach($this->tenantA->id, ['role' => 'U']);
        $multiStudent->tenants()->attach($this->tenantB->id, ['role' => 'U']);

        // Admin of Tenant A attempts to promote multi-tenant student to Teacher ('T') in Tenant A
        $response = $this->actingAs($this->adminA)->put(route('dashboard.users.update', $multiStudent), [
            'name' => 'Siswa Berbakat',
            'email' => 'siswa.berbakat@example.com',
            'role' => 'T',
        ]);

        $response->assertSessionHasErrors(['role']);
        $this->assertEquals('U', $multiStudent->fresh()->currentRole());
    }

    public function test_bulk_add_skips_users_violating_single_tenant_staff_rule(): void
    {
        // Existing user in Tenant B
        $existing = User::factory()->create([
            'email' => 'guru.kembar@example.com',
            'current_tenant_id' => $this->tenantB->id,
        ]);
        $existing->tenants()->attach($this->tenantB->id, ['role' => 'U']);

        // Bulk add Teachers in Tenant A
        $response = $this->actingAs($this->adminA)->post(route('dashboard.users.store'), [
            'add_type' => 'bulk',
            'bulk_emails' => 'guru.kembar@example.com, guru.baru@example.com',
            'role' => 'T',
            'tenant_id' => $this->tenantA->id,
        ]);

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('success');

        // Existing user was skipped
        $this->assertFalse($existing->tenants()->where('tenant_id', $this->tenantA->id)->exists());

        // New user was created
        $newUser = User::where('email', 'guru.baru@example.com')->first();
        $this->assertNotNull($newUser);
        $this->assertTrue($newUser->tenants()->where('tenant_id', $this->tenantA->id)->exists());
        $this->assertEquals('T', $newUser->currentRole());
    }

    public function test_self_registration_allows_student_to_join_additional_tenant_with_password(): void
    {
        // Student in Tenant B
        $student = User::factory()->create([
            'name' => 'Siswa Mandiri',
            'email' => 'siswa.mandiri@example.com',
            'password' => Hash::make('PasswordAman123!'),
            'current_tenant_id' => $this->tenantB->id,
        ]);
        $student->tenants()->attach($this->tenantB->id, ['role' => 'U']);

        // Student self-registers on Tenant A's subdomain
        $response = $this->post('http://skasada.adzkia.test/register', [
            'name' => 'Siswa Mandiri',
            'email' => 'siswa.mandiri@example.com',
            'password' => 'PasswordAman123!',
            'password_confirmation' => 'PasswordAman123!',
        ]);

        $response->assertRedirect('http://skasada.adzkia.test/dashboard');
        $this->assertAuthenticatedAs($student);

        // Student now belongs to both tenants
        $this->assertEquals(2, $student->fresh()->tenants()->count());
        $this->assertTrue($student->tenants()->where('tenant_id', $this->tenantA->id)->exists());
    }
}
