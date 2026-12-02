<?php

namespace App\Http\Controllers;

use App\Models\Assessment;
use App\Models\QuestionBank;
use App\Models\Subject;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class DashboardController extends Controller
{
    /**
     * Display the main application dashboard.
     */
    public function index(Request $request): View|RedirectResponse
    {
        $user = Auth::user();
        $isOwner = $user->isSuperUser();

        // 1. OWNER / SUPER USER DASHBOARD (Platform-wide mode)
        if ($isOwner && ! $user->current_tenant_id && ! app()->has('currentTenant')) {
            $tenants = Tenant::withCount([
                'users as teachers_count' => fn ($q) => $q->where('role', 'T'),
                'users as students_count' => fn ($q) => $q->where('role', 'U'),
                'users as admins_count' => fn ($q) => $q->where('role', 'A'),
            ])->get();

            $teachers = User::whereHas('tenants', fn ($q) => $q->where('role', 'T'))
                ->with(['tenants' => fn ($q) => $q->where('role', 'T')])
                ->get();

            $students = User::whereHas('tenants', fn ($q) => $q->where('role', 'U'))
                ->with(['tenants' => fn ($q) => $q->where('role', 'U')])
                ->get();

            $admins = User::whereHas('tenants', fn ($q) => $q->where('role', 'A'))
                ->with(['tenants' => fn ($q) => $q->where('role', 'A')])
                ->get();

            $stats = [
                'total_tenants' => $tenants->count(),
                'total_teachers' => $teachers->count(),
                'total_students' => $students->count(),
                'total_admins' => $admins->count(),
            ];

            return view('dashboard', compact('isOwner', 'tenants', 'teachers', 'students', 'admins', 'stats'));
        }

        // 2. TENANT-BOUND DASHBOARD (Student, Teacher, or Tenant Admin)
        if (app()->has('currentTenant')) {
            $domainTenant = app('currentTenant');
            $hasDomainAccess = $isOwner || $user->tenants()->where('tenant_id', $domainTenant->id)->exists();

            if (! $hasDomainAccess) {
                $userTenant = $user->currentTenant ?? $user->tenants()->first();
                if ($userTenant) {
                    return redirect()->to($userTenant->getPortalUrl())->with('error', 'Akun Anda tidak terdaftar pada institusi '.$domainTenant->name.'.');
                }
                abort(403, 'Anda tidak memiliki akses ke institusi ini.');
            }

            $tenant = $domainTenant;
            if ($user->current_tenant_id !== $tenant->id) {
                $user->switchTenant($tenant->id);
            }
        } else {
            $tenant = $user->currentTenant ?? $user->tenants()->first();
            if (! $user->current_tenant_id && $tenant) {
                $user->update(['current_tenant_id' => $tenant->id]);
            }
        }

        $isTeacher = $user->isTeacher();
        $isAdmin = $user->isAdmin() || $isOwner;
        $isStudent = (! $isTeacher && ! $isAdmin);

        // B2B2C Rule: Hanya Owner yang boleh berada di domain utama adzkia.
        // Admin, Guru, dan Murid yang mengakses dashboard dari luar host tenant miliknya
        // (misalnya dari domain utama adzkia) HARUS dialihkan ke portal/host tenant miliknya.
        if (! $isOwner) {
            $targetTenant = $tenant ?? Tenant::first();
            if ($targetTenant) {
                $targetHost = $targetTenant->getPrimaryHost();
                if ($targetHost && $request->getHost() !== $targetHost) {
                    return redirect()->to($targetTenant->generateSsoLoginUrl($user, '/dashboard'));
                }
            }
        }

        // A. SISI MURID / SISWA
        if ($isStudent) {
            $targetTenant = $tenant ?? Tenant::first();

            $userId = $user->id;
            $assessmentsQuery = Assessment::where('status', 'published')
                ->select('assessments.*')
                ->with([
                    'subject',
                    'creator',
                    'accesses' => fn ($q) => $q->where('user_id', $userId),
                ])
                ->leftJoin('user_assessment_accesses', function ($join) use ($userId) {
                    $join->on('user_assessment_accesses.assessment_id', '=', 'assessments.id')
                        ->where('user_assessment_accesses.user_id', '=', $userId);
                })
                ->withCount(['sections', 'questions']);

            if ($request->filled('search')) {
                $search = trim((string) $request->search);
                $assessmentsQuery->where(function ($q) use ($search) {
                    $q->where('title', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%")
                        ->orWhere('settings->token', 'like', "%{$search}%")
                        ->orWhere('settings', 'like', '%"token":"%'.$search.'%"%')
                        ->orWhereHas('subject', fn ($sq) => $sq->where('name', 'like', "%{$search}%"));
                });
            }

            if ($request->filled('price_type')) {
                if ($request->price_type === 'free') {
                    $assessmentsQuery->where(function ($q) {
                        $q->where('price_type', 'free')
                            ->orWhereNull('price_type')
                            ->orWhere('price', '<=', 0);
                    });
                } elseif ($request->price_type === 'paid') {
                    $assessmentsQuery->where('price_type', 'paid')
                        ->where('price', '>', 0);
                }
            }

            $availableAssessments = $assessmentsQuery
                ->orderByRaw('CASE WHEN user_assessment_accesses.id IS NOT NULL THEN 0 ELSE 1 END ASC')
                ->orderByRaw('CASE WHEN user_assessment_accesses.expires_at IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('user_assessment_accesses.expires_at', 'desc')
                ->orderByRaw('(COALESCE(user_assessment_accesses.quota_attempts, 0) - COALESCE(user_assessment_accesses.attempts_used, 0)) DESC')
                ->orderBy('assessments.id', 'desc')
                ->paginate(9)
                ->withQueryString();

            $totalAvailable = Assessment::where('status', 'published')->count();
            $subjectsCount = Subject::count();

            return view('dashboard', [
                'isOwner' => false,
                'role' => 'student',
                'tenant' => $targetTenant,
                'availableAssessments' => $availableAssessments,
                'totalAvailable' => $totalAvailable,
                'subjectsCount' => $subjectsCount,
            ]);
        }

        // B. SISI GURU / TENAGA PENDIDIK
        if ($isTeacher) {
            $myAssessments = Assessment::where('created_by', $user->id)
                ->with(['subject'])
                ->withCount(['sections', 'questions'])
                ->latest()
                ->take(6)
                ->get();

            $totalMyAssessments = Assessment::where('created_by', $user->id)->count();
            $questionBanksCount = QuestionBank::count();
            $studentsCount = $tenant ? $tenant->users()->wherePivot('role', 'U')->count() : 0;
            $allTenantAssessments = Assessment::with(['subject', 'creator'])->latest()->take(5)->get();

            return view('dashboard', [
                'isOwner' => false,
                'role' => 'teacher',
                'tenant' => $tenant,
                'myAssessments' => $myAssessments,
                'totalMyAssessments' => $totalMyAssessments,
                'questionBanksCount' => $questionBanksCount,
                'studentsCount' => $studentsCount,
                'allTenantAssessments' => $allTenantAssessments,
            ]);
        }

        // C. SISI ADMINISTRATOR TENANT
        $teachers = $tenant ? $tenant->users()->wherePivot('role', 'T')->get() : collect();
        $students = $tenant ? $tenant->users()->wherePivot('role', 'U')->get() : collect();
        $admins = $tenant ? $tenant->users()->wherePivot('role', 'A')->get() : collect();
        $teachersCount = $teachers->count();
        $studentsCount = $students->count();

        $allAssessments = Assessment::withoutGlobalScopes()
            ->with(['subject', 'creator.tenants'])
            ->withCount(['sections', 'questions'])
            ->latest()
            ->get();

        $visibleAssessments = $tenant
            ? $allAssessments->filter(fn ($item) => $tenant->isAssessmentVisible($item))
            : $allAssessments;

        $paidAssessments = $visibleAssessments->filter(fn ($item) => $item->price_type === 'paid' && (float) $item->price > 0)->values();
        $assessmentsCount = $visibleAssessments->count();
        $recentAssessments = $visibleAssessments->take(10);
        $questionBanksCount = QuestionBank::count();

        $allTenants = Tenant::all();

        return view('dashboard', [
            'isOwner' => false,
            'role' => 'admin',
            'tenant' => $tenant,
            'tenants' => $allTenants,
            'teachers' => $teachers,
            'students' => $students,
            'admins' => $admins,
            'teachersCount' => $teachersCount,
            'studentsCount' => $studentsCount,
            'assessmentsCount' => $assessmentsCount,
            'questionBanksCount' => $questionBanksCount,
            'recentAssessments' => $recentAssessments,
            'visibleAssessments' => $visibleAssessments,
            'paidAssessments' => $paidAssessments,
        ]);
    }
}
