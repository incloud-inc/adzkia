<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\TenantInvitation;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class RegisterController extends Controller
{
    /**
     * Show the registration form.
     */
    public function create(Request $request): View|RedirectResponse
    {
        $token = $request->query('invite');

        if (is_string($token) && $token !== '') {
            $invitation = TenantInvitation::query()
                ->with('tenant')
                ->where('token', $token)
                ->first();

            if (! $invitation || ! $invitation->isPending()) {
                return redirect()
                    ->route('login')
                    ->with('error', 'Undangan tidak valid atau sudah kedaluwarsa.');
            }

            return view('auth.register', [
                'invitation' => $invitation,
                'inviteToken' => $invitation->token,
                'email' => $invitation->email,
                'tenant' => $invitation->tenant,
                'tenantName' => $invitation->tenant?->name,
                'role' => $invitation->role,
            ]);
        }

        // Pendaftaran mandiri siswa terbuka untuk seluruh tenant
        $targetTenant = $this->resolveTenant($request);

        return view('auth.register', [
            'invitation' => null,
            'inviteToken' => null,
            'email' => old('email', ''),
            'tenant' => $targetTenant,
            'tenantName' => $targetTenant?->name ?? config('app.name', 'ADZKIA'),
            'role' => 'U', // Siswa / Murid
        ]);
    }

    /**
     * Handle a registration request.
     */
    public function store(Request $request): RedirectResponse
    {
        // 1. Jika pendaftaran lewat token undangan
        if ($request->filled('invite_token')) {
            $validated = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
                'password' => ['required', 'string', 'min:8', 'confirmed'],
                'invite_token' => ['required', 'string'],
            ]);

            $invitation = TenantInvitation::query()
                ->with('tenant')
                ->where('token', $validated['invite_token'])
                ->first();

            if (! $invitation || ! $invitation->isPending()) {
                throw ValidationException::withMessages([
                    'invite_token' => 'Undangan tidak valid atau sudah kedaluwarsa.',
                ]);
            }

            $user = DB::transaction(function () use ($validated, $invitation): User {
                $user = User::create([
                    'name' => $validated['name'],
                    'email' => $validated['email'],
                    'password' => Hash::make($validated['password']),
                    'email_verified_at' => now(),
                    'must_change_password' => false,
                    'current_tenant_id' => $invitation->tenant_id,
                ]);

                $user->tenants()->attach($invitation->tenant_id, [
                    'role' => $invitation->role,
                ]);

                $invitation->forceFill([
                    'accepted_at' => now(),
                ])->save();

                return $user;
            });

            $user->switchTenant($invitation->tenant_id);

            Auth::login($user);

            $request->session()->regenerate();

            return redirect()->route('dashboard');
        }

        // 2. Pendaftaran mandiri siswa untuk semua Tenant
        $targetTenant = $this->resolveTenant($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $existingUser = User::where('email', $validated['email'])->first();

        if ($existingUser) {
            // Jika akun sudah terdaftar, verifikasi password untuk login langsung & tautkan ke tenant ini jika belum
            if (Hash::check($validated['password'], $existingUser->password)) {
                if ($targetTenant && ! $existingUser->tenants()->where('tenant_id', $targetTenant->id)->exists()) {
                    if (! $existingUser->canJoinTenantAs($targetTenant->id, 'U')) {
                        throw ValidationException::withMessages([
                            'email' => 'Akun staf (Guru/Admin) hanya diperbolehkan berada dalam 1 tenant. Silakan gunakan email khusus siswa untuk mendaftar di institusi ini.',
                        ]);
                    }

                    $existingUser->tenants()->attach($targetTenant->id, [
                        'role' => 'U',
                    ]);
                }

                if ($targetTenant) {
                    $existingUser->switchTenant($targetTenant->id);
                }

                Auth::login($existingUser);
                $request->session()->regenerate();

                return redirect()->route('dashboard');
            }

            throw ValidationException::withMessages([
                'email' => 'Email ini sudah terdaftar. Silakan masukkan password akun Anda yang benar atau masuk lewat halaman Login.',
            ]);
        }

        // Buat user baru
        $user = DB::transaction(function () use ($validated, $targetTenant): User {
            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => Hash::make($validated['password']),
                'email_verified_at' => now(),
                'must_change_password' => false,
                'current_tenant_id' => $targetTenant?->id,
            ]);

            if ($targetTenant) {
                $user->tenants()->attach($targetTenant->id, [
                    'role' => 'U', // Siswa / Murid
                ]);
            }

            return $user;
        });

        if ($targetTenant) {
            $user->switchTenant($targetTenant->id);
        }

        Auth::login($user);

        $request->session()->regenerate();

        return redirect()->route('dashboard');
    }

    /**
     * Resolve target tenant from domain, subdomain, route, or request input.
     */
    protected function resolveTenant(Request $request): ?Tenant
    {
        // 1. Current tenant resolved by IdentifyTenantByDomain middleware
        if (app()->has('currentTenant')) {
            return app('currentTenant');
        }

        // 2. Query param or form input 'tenant' or 'tenant_id'
        $tenantParam = $request->input('tenant') ?? $request->query('tenant') ?? $request->input('tenant_id');
        if (! empty($tenantParam)) {
            $tenant = Tenant::query()
                ->where('subdomain', $tenantParam)
                ->orWhere('id', is_numeric($tenantParam) ? (int) $tenantParam : 0)
                ->first();
            if ($tenant) {
                return $tenant;
            }
        }

        // 3. Fallback: Check host domain or subdomain
        $host = $request->getHost();
        $centralDomains = ['adzkia.test', 'adzkia.id', 'localhost', '127.0.0.1'];
        $baseDomain = config('app.url_base_domain', 'localhost');
        if (! in_array($baseDomain, $centralDomains, true)) {
            $centralDomains[] = $baseDomain;
        }

        if (! in_array($host, $centralDomains, true)) {
            $tenantDomain = TenantDomain::where('domain', $host)->first();
            if ($tenantDomain?->tenant) {
                return $tenantDomain->tenant;
            }

            $tenant = Tenant::where('domain', $host)->first();
            if ($tenant) {
                return $tenant;
            }

            $parts = explode('.', $host);
            if (count($parts) >= 2) {
                $tenant = Tenant::where('subdomain', $parts[0])->first();
                if ($tenant) {
                    return $tenant;
                }
            }
        }

        // 4. Default portal tenant if accessed directly on central domain
        return Tenant::find(1) ?? Tenant::first();
    }
}
