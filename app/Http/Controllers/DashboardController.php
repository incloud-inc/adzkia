<?php

namespace App\Http\Controllers;

use App\Models\Assessment;
use App\Models\QuestionBank;
use App\Models\Subject;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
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

            $baseQuery = Assessment::where('status', 'published')
                ->select('assessments.id', 'assessments.type', 'assessments.grade_level')
                ->leftJoin('user_assessment_accesses', function ($join) use ($userId) {
                    $join->on('user_assessment_accesses.assessment_id', '=', 'assessments.id')
                        ->where('user_assessment_accesses.user_id', '=', $userId);
                });

            if ($request->filled('search')) {
                $baseQuery->search((string) $request->search);
            }

            if ($request->filled('price_type')) {
                if ($request->price_type === 'free') {
                    $baseQuery->where(function ($q) {
                        $q->where('price_type', 'free')
                            ->orWhereNull('price_type')
                            ->orWhere('price', '<=', 0);
                    });
                } elseif ($request->price_type === 'paid') {
                    $baseQuery->where('price_type', 'paid')
                        ->where('price', '>', 0);
                }
            }

            $matchingAssessments = $baseQuery
                ->orderByRaw('CASE WHEN user_assessment_accesses.id IS NOT NULL THEN 0 ELSE 1 END ASC')
                ->orderByRaw('CASE WHEN user_assessment_accesses.expires_at IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('user_assessment_accesses.expires_at', 'desc')
                ->orderByRaw('(COALESCE(user_assessment_accesses.quota_attempts, 0) - COALESCE(user_assessment_accesses.attempts_used, 0)) DESC')
                ->orderBy('assessments.id', 'desc')
                ->get();

            $classified = $matchingAssessments
                ->values()
                ->map(function (Assessment $assessment, int $index): array {
                    return [
                        'id' => $assessment->id,
                        'tab' => Assessment::resolveGradeTab($assessment->grade_level, $assessment->type),
                        'rank' => Assessment::resolveGradeRank($assessment->grade_level),
                        'order' => $index,
                    ];
                });

            $tabOptions = Assessment::gradeTabOptions();
            $tabOrder = array_flip(array_keys($tabOptions));
            $tabCounts = $classified->countBy('tab');

            $activeTab = (string) $request->query('tab', 'all');
            if (! array_key_exists($activeTab, $tabOptions)) {
                $activeTab = 'all';
            }

            $tabItems = $activeTab === 'all'
                ? $classified
                : $classified->where('tab', $activeTab)->values();

            $sortedItems = $tabItems->sort(function (array $a, array $b) use ($activeTab, $tabOrder): int {
                if ($activeTab === 'all') {
                    $aIsClass = $a['rank'] > 0;
                    $bIsClass = $b['rank'] > 0;

                    if ($aIsClass !== $bIsClass) {
                        return $aIsClass ? -1 : 1;
                    }

                    if ($aIsClass && $a['rank'] !== $b['rank']) {
                        return $b['rank'] <=> $a['rank'];
                    }

                    if (! $aIsClass && ! $bIsClass) {
                        $aTabOrder = $tabOrder[$a['tab']] ?? 99;
                        $bTabOrder = $tabOrder[$b['tab']] ?? 99;

                        if ($aTabOrder !== $bTabOrder) {
                            return $aTabOrder <=> $bTabOrder;
                        }
                    }

                    return $a['order'] <=> $b['order'];
                }

                if ($a['rank'] !== $b['rank']) {
                    return $b['rank'] <=> $a['rank'];
                }

                return $a['order'] <=> $b['order'];
            })->values();

            $perPage = 9;
            $currentPage = max(1, (int) $request->query('page', 1));
            $pageIds = $sortedItems->forPage($currentPage, $perPage)->pluck('id')->all();

            $pageAssessments = Assessment::whereIn('assessments.id', $pageIds)
                ->with([
                    'subject',
                    'creator',
                    'accesses' => fn ($q) => $q->where('user_id', $userId),
                ])
                ->withCount(['sections', 'questions'])
                ->get()
                ->keyBy('id');

            $orderedPageAssessments = collect($pageIds)
                ->map(fn ($id) => $pageAssessments->get($id))
                ->filter()
                ->values();

            $availableAssessments = new LengthAwarePaginator(
                $orderedPageAssessments,
                $sortedItems->count(),
                $perPage,
                $currentPage,
                [
                    'path' => $request->url(),
                    'query' => collect($request->query())->except('page')->all(),
                ]
            );

            $gradeTabs = collect($tabOptions)
                ->map(fn (string $label, string $key): array => [
                    'key' => $key,
                    'label' => $label,
                    'count' => $key === 'all' ? $classified->count() : (int) $tabCounts->get($key, 0),
                ])
                ->values()
                ->all();

            $activeTabLabel = $tabOptions[$activeTab] ?? 'Semua';

            $totalAvailable = Assessment::where('status', 'published')->count();
            $subjectsCount = Subject::count();

            return view('dashboard', [
                'isOwner' => false,
                'role' => 'student',
                'tenant' => $targetTenant,
                'availableAssessments' => $availableAssessments,
                'totalAvailable' => $totalAvailable,
                'subjectsCount' => $subjectsCount,
                'gradeTabs' => $gradeTabs,
                'activeTab' => $activeTab,
                'activeTabLabel' => $activeTabLabel,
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
