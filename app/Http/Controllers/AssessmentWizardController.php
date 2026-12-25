<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateAssessmentExplanationsJob;
use App\Models\Assessment;
use App\Models\AssessmentSection;
use App\Models\DichotomyPreset;
use App\Models\ExamSession;
use App\Models\GradeLevel;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\QuestionOption;
use App\Models\Subject;
use App\Models\Tenant;
use App\Services\WordQuestionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AssessmentWizardController extends Controller
{
    /**
     * Display a listing of assessments.
     */
    public function index(Request $request): View
    {
        $query = Assessment::select('assessments.*')
            ->with(['subject', 'creator']);

        $user = Auth::user();
        $isStaff = $user && ($user->isTeacher() || $user->isAdmin() || $user->isSuperUser());
        $currentTenant = $user?->currentTenant;

        if ($user) {
            $query->with(['accesses' => fn ($q) => $q->where('user_id', $user->id)]);
        }

        if ($request->filled('search')) {
            $query->search((string) $request->search);
        }

        if ($request->filled('subject_id')) {
            $query->where('subject_id', $request->subject_id);
        } elseif ($request->filled('subject')) {
            $subjectVal = trim((string) $request->subject);
            if (is_numeric($subjectVal)) {
                $query->where('subject_id', (int) $subjectVal);
            } else {
                $query->whereHas('subject', function ($sq) use ($subjectVal) {
                    $sq->where('name', 'like', "%{$subjectVal}%")
                        ->orWhere('code', 'like', "%{$subjectVal}%");
                });
            }
        }

        if ($isStaff) {
            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }
        } else {
            $query->where('status', 'published');
        }

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        if ($request->filled('price_type')) {
            if ($request->price_type === 'free') {
                $query->where(function ($q) {
                    $q->where('price_type', 'free')
                        ->orWhereNull('price_type')
                        ->orWhere('price', '<=', 0);
                });
            } elseif ($request->price_type === 'paid') {
                $query->where('price_type', 'paid')
                    ->where('price', '>', 0);
            }
        }

        if ($request->filled('grade_level')) {
            $lowerGrade = strtolower(trim((string) $request->grade_level));

            $query->where(function ($q) use ($lowerGrade) {
                if ($lowerGrade === 'sd') {
                    $q->whereLike('grade_level', '%SD%', caseSensitive: false)
                        ->orWhereLike('grade_level', '%MI%', caseSensitive: false);
                } elseif ($lowerGrade === 'smp') {
                    $q->whereLike('grade_level', '%SMP%', caseSensitive: false)
                        ->orWhereLike('grade_level', '%MTS%', caseSensitive: false);
                } elseif ($lowerGrade === 'sma') {
                    $q->whereLike('grade_level', '%SMA%', caseSensitive: false)
                        ->orWhereLike('grade_level', '%SMK%', caseSensitive: false)
                        ->orWhereLike('grade_level', '%MA%', caseSensitive: false);
                } elseif (in_array($lowerGrade, ['tka_sd', 'tkasd'], true)) {
                    $q->whereLike('grade_level', '%TKA SD%', caseSensitive: false)
                        ->orWhereLike('grade_level', 'TKASD', caseSensitive: false);
                } elseif (in_array($lowerGrade, ['tka_smp', 'tkasmp'], true)) {
                    $q->whereLike('grade_level', '%TKA SMP%', caseSensitive: false)
                        ->orWhereLike('grade_level', 'TKASMP', caseSensitive: false);
                } elseif (in_array($lowerGrade, ['tka_sma', 'tkasma'], true)) {
                    $q->whereLike('grade_level', '%TKA SMA%', caseSensitive: false)
                        ->orWhereLike('grade_level', 'TKASMA', caseSensitive: false);
                } elseif ($lowerGrade === 'utbk') {
                    $q->whereLike('grade_level', '%UTBK%', caseSensitive: false)
                        ->orWhere('type', 'utbk');
                } elseif (in_array($lowerGrade, ['skd', 'cpns'], true)) {
                    $q->whereLike('grade_level', '%SKD%', caseSensitive: false)
                        ->orWhereLike('grade_level', '%CPNS%', caseSensitive: false)
                        ->orWhereLike('grade_level', '%KEDINASAN%', caseSensitive: false)
                        ->orWhere('type', 'skd');
                } elseif ($lowerGrade === 'pro') {
                    $q->whereLike('grade_level', '%PRO%', caseSensitive: false)
                        ->orWhereIn('type', ['pro', 'toeic', 'toefl', 'ielts']);
                } else {
                    $q->whereRaw('LOWER(grade_level) = ?', [$lowerGrade]);
                }
            });
        }

        if ($user && ! $isStaff) {
            $userId = $user->id;
            $query->leftJoin('user_assessment_accesses', function ($join) use ($userId) {
                $join->on('user_assessment_accesses.assessment_id', '=', 'assessments.id')
                    ->where('user_assessment_accesses.user_id', '=', $userId);
            })
                ->orderByRaw('CASE WHEN user_assessment_accesses.id IS NOT NULL THEN 0 ELSE 1 END ASC')
                ->orderByRaw('CASE WHEN user_assessment_accesses.expires_at IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('user_assessment_accesses.expires_at', 'desc')
                ->orderByRaw('(COALESCE(user_assessment_accesses.quota_attempts, 0) - COALESCE(user_assessment_accesses.attempts_used, 0)) DESC')
                ->orderBy('assessments.id', 'desc');
        } else {
            $query->latest('assessments.id');
        }

        $assessments = $query->withCount(['sections', 'questions'])
            ->paginate(15)
            ->withQueryString();
        $subjects = Subject::orderBy('name')->get();
        $gradeLevels = GradeLevel::orderBy('order')->get();

        $pendingGradingPerAssessment = [];
        if ($isStaff) {
            $assessmentIds = $assessments->pluck('id')->all();
            if (! empty($assessmentIds)) {
                $tenantId = $user->current_tenant_id ?? $currentTenant?->id ?? $user->tenants()->first()?->id;

                $pendingGradingPerAssessment = ExamSession::pendingManualGradingQuery($tenantId, $user)
                    ->whereIn('assessment_id', $assessmentIds)
                    ->selectRaw('assessment_id, count(*) as total')
                    ->groupBy('assessment_id')
                    ->pluck('total', 'assessment_id')
                    ->all();
            }
        }

        return view('assessments.index', compact('assessments', 'subjects', 'gradeLevels', 'pendingGradingPerAssessment'));
    }

    /**
     * Authorize that the user's tenant has permission to create assessments (ENTERPRISE only).
     */
    protected function authorizeEnterpriseTenantAccess(): void
    {
        $user = Auth::user();
        if (! $user) {
            abort(401);
        }

        if ($user->isStudent() || ! $user->canManageAssessments()) {
            abort(403, 'Akses ditolak: Siswa tidak diizinkan membuat atau mengelola asesmen.');
        }

        if ($user->isSuperUser()) {
            return;
        }

        $currentTenant = $user->currentTenant ?? $user->tenants()->first();
        if (! $currentTenant || ! $currentTenant->canCreateAssessments()) {
            abort(403, 'Akses ditolak: Pembuatan asesmen mandiri hanya tersedia untuk tenant level ENTERPRISE.');
        }
    }

    /**
     * Show the 8-Step Wizard form for creating an assessment.
     */
    public function saveDraft(Request $request): JsonResponse
    {
        $this->authorizeEnterpriseTenantAccess();

        $key = 'assessment_draft_'.(Auth::user()->current_tenant_id ?? Auth::id());
        Cache::put($key, $request->all(), now()->addDays(7));

        return response()->json(['success' => true, 'message' => 'Draft saved to cloud.']);
    }

    /**
     * Clear / discard saved draft from cache.
     */
    public function clearDraft(Request $request): JsonResponse
    {
        $this->authorizeEnterpriseTenantAccess();

        $user = Auth::user();
        if ($user) {
            if ($user->current_tenant_id) {
                Cache::forget('assessment_draft_'.$user->current_tenant_id);
            }
            Cache::forget('assessment_draft_'.$user->id);
        }

        return response()->json([
            'success' => true,
            'message' => 'Draft ujian berhasil dihapus.',
        ]);
    }

    public function create(): View|RedirectResponse
    {
        $user = Auth::user();
        if (! $user || $user->isStudent() || ! $user->canManageAssessments()) {
            abort(403, 'Akses ditolak: Siswa tidak memiliki izin untuk membuat asesmen.');
        }

        $draft = Cache::get('assessment_draft_'.($user->current_tenant_id ?? $user->id));
        $currentTenant = $user?->currentTenant ?? $user?->tenants()->first();
        if (! $user->isSuperUser() && (! $currentTenant || ! $currentTenant->canCreateAssessments())) {
            $tierName = $currentTenant?->level_label ?? 'STARTER';

            return redirect()->route('assessments.index')->with('error', "Institusi Anda berada pada paket {$tierName}. Guru pada paket ini berfokus sebagai Pengawas Ujian kurasi ADZKIA. Fasilitas pembuatan asesmen mandiri hanya tersedia untuk tenant level ENTERPRISE.");
        }

        $subjects = Subject::orderBy('name')->get();

        // Preset templates for Step 1
        $assessmentTypes = [
            [
                'id' => 'sumatif',
                'name' => 'Asesmen Sumatif',
                'desc' => 'Asesmen kurikulum terpadu (AS, ASTS, ASAS, ASAT, ASAJ) dengan 3 bagian soal otomatis.',
                'badge' => 'Kurikulum Merdeka',
                'icon' => 'badge',
            ],
            [
                'id' => 'tka',
                'name' => 'TKA (Tes Kemampuan Akademik)',
                'desc' => 'Ujian TKA dengan standar UTBK, menguji pemahaman materi akademik secara mendalam.',
                'badge' => 'Seleksi',
                'icon' => 'bar-chart',
            ],
            [
                'id' => 'utbk',
                'name' => 'UTBK SNBT',
                'desc' => 'Ujian TPS dan Literasi berbasis bobot butir Item Response Theory (IRT).',
                'badge' => 'Seleksi',
                'icon' => 'bar-chart',
            ],
            [
                'id' => 'toeic',
                'name' => 'TOEIC',
                'desc' => 'Test of English for International Communication standar industri global.',
                'badge' => 'Standar',
                'icon' => 'backpack',
            ],
            [
                'id' => 'toefl',
                'name' => 'TOEFL',
                'desc' => 'Listening, Structure & Reading dengan konversi skala nilai standar 310-677.',
                'badge' => 'Standar',
                'icon' => 'backpack',
            ],
            [
                'id' => 'ielts',
                'name' => 'IELTS',
                'desc' => 'International English Language Testing System (coming soon).',
                'badge' => 'Standar',
                'icon' => 'backpack',
            ],
            [
                'id' => 'custom',
                'name' => 'Ujian Kustom Fleksibel',
                'desc' => 'Struktur bebas dengan konfigurasi pembobotan dan tipe soal mandiri.',
                'badge' => 'Kustom',
                'icon' => 'gear',
            ],
        ];

        // Question types for Step 4
        $questionTypes = [
            ['id' => 'mcq_single', 'name' => 'Pilihan Ganda (Single Choice)', 'icon' => 'check-circled'],
            ['id' => 'mcq_multiple', 'name' => 'Pilihan Ganda Multiple Answer (Checkbox)', 'icon' => 'checkbox'],
            ['id' => 'mcq_weighted', 'name' => 'Pilihan Ganda Berbobot (Skala Likert / TKP)', 'icon' => 'slider'],
            ['id' => 'binary_matrix', 'name' => 'Tabel Dikotomi / Benar-Salah Fleksibel', 'icon' => 'table'],
            ['id' => 'matching', 'name' => 'Menjodohkan (Matching Pairs)', 'icon' => 'link-2'],
            ['id' => 'ordering', 'name' => 'Mengurutkan (Sequencing)', 'icon' => 'rows'],
            ['id' => 'short_answer', 'name' => 'Isian Singkat / Numerik', 'icon' => 'text'],
            ['id' => 'essay', 'name' => 'Essay / Uraian Bebas', 'icon' => 'file-text'],
        ];

        // Presets for Binary Matrix from Database
        $binaryMatrixPresets = DichotomyPreset::where('is_active', true)->orderBy('order')->get()->map(function ($preset) {
            return [
                'label_a' => $preset->label_a,
                'label_b' => $preset->label_b,
            ];
        })->toArray();

        // Grade Levels grouped by group from Database
        $gradeLevels = GradeLevel::where('is_active', true)->orderBy('order')->get()->groupBy('group');

        $wizardPrefill = session()->pull('wizard_prefill');

        return view('assessments.wizard', compact('subjects', 'assessmentTypes', 'questionTypes', 'binaryMatrixPresets', 'gradeLevels', 'wizardPrefill', 'draft'));
    }

    /**
     * Store the complete assessment built from the 8-step wizard.
     */
    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeEnterpriseTenantAccess();

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'subject_id' => 'required|exists:subjects,id',
            'type' => 'required|string|max:50',
            'grade_level' => 'nullable|string|max:50',
            'description' => 'nullable|string',
            'duration_minutes' => 'nullable|integer|min:1',
            'scoring_type' => 'nullable|string|max:50',
            'status' => 'nullable|string|in:draft,published,archived',
            'settings' => 'nullable|array',
            'price_type' => 'nullable|string|in:free,paid',
            'price' => 'nullable|numeric|min:0',
            'max_attempts' => 'nullable|integer|min:1',
            'access_validity_days' => 'nullable|integer|min:1',
            'packages' => 'nullable|array',
            'packages.*.name' => 'required|string|max:100',
            'packages.*.price' => 'required|numeric|min:0',
            'packages.*.attempts' => 'required|integer|min:1',
            'packages.*.validity_days' => 'nullable|integer|min:1',
            'sections' => 'required|array|min:1',
            'sections.*.id' => 'nullable',
            'sections.*.title' => 'required|string|max:255',
            'sections.*.instructions' => 'nullable|string',
            'sections.*.order' => 'nullable|integer',
            'sections.*.duration_minutes' => 'nullable|numeric|min:0.1',
            'sections.*.items' => 'nullable|array',
        ]);

        $tenantId = Auth::user()->current_tenant_id ?? Auth::user()->tenants()->first()?->id;

        $assessment = DB::transaction(function () use ($validated, $tenantId) {
            $revenueSharePlatform = 100;
            $revenueShareTenant = 0;

            $priceType = $validated['price_type'] ?? 'free';
            $price = $validated['price'] ?? 0;

            if ($priceType === 'paid') {
                $tenant = $tenantId ? Tenant::find($tenantId) : null;
                $revenueSharePlatform = $tenant ? $tenant->getRevenueSharePlatformPct() : 50;
                $revenueShareTenant = $tenant ? $tenant->getRevenueShareTenantPct() : 50;

                if (! empty($validated['packages'])) {
                    $minPrice = collect($validated['packages'])->min('price');
                    if ($minPrice !== null && (float) $price <= 0) {
                        $price = (float) $minPrice;
                    }
                }
            }

            // 1. Create Assessment
            $assessment = Assessment::create([
                'tenant_id' => $tenantId,
                'subject_id' => $validated['subject_id'],
                'created_by' => Auth::id(),
                'title' => $validated['title'],
                'type' => $validated['type'],
                'grade_level' => $validated['grade_level'] ?? null,
                'description' => $validated['description'] ?? null,
                'duration_minutes' => $validated['duration_minutes'] ?? 90,
                'scoring_type' => $validated['scoring_type'] ?? 'standard',
                'status' => $validated['status'] ?? 'published',
                'settings' => array_merge([
                    'randomize_questions' => true,
                    'randomize_options' => true,
                ], $validated['settings'] ?? []),
                'price_type' => $priceType,
                'price' => $price,
                'max_attempts' => ! empty($validated['max_attempts']) ? (int) $validated['max_attempts'] : null,
                'access_validity_days' => ! empty($validated['access_validity_days']) ? (int) $validated['access_validity_days'] : 35,
                'revenue_share_tenant_pct' => $revenueShareTenant,
                'revenue_share_platform_pct' => $revenueSharePlatform,
                'is_mandatory' => Auth::user()?->isSuperUser() ?? false,
                'is_global' => Auth::user()?->isSuperUser() ?? false,
            ]);

            // Create assessment packages if paid
            if ($priceType === 'paid' && ! empty($validated['packages'])) {
                foreach ($validated['packages'] as $pkgIdx => $pkgData) {
                    $assessment->packages()->create([
                        'name' => $pkgData['name'],
                        'price' => (float) $pkgData['price'],
                        'attempts' => (int) $pkgData['attempts'],
                        'validity_days' => ! empty($pkgData['validity_days']) ? (int) $pkgData['validity_days'] : 35,
                        'is_active' => true,
                        'sort_order' => $pkgIdx + 1,
                    ]);
                }
            }

            // 2. Iterate Sections
            $createdSections = [];
            foreach ($validated['sections'] as $sIndex => $secData) {
                $section = AssessmentSection::create([
                    'assessment_id' => $assessment->id,
                    'title' => $secData['title'],
                    'instructions' => $secData['instructions'] ?? null,
                    'order' => $secData['order'] ?? ($sIndex + 1),
                    'duration_minutes' => ! empty($secData['duration_minutes']) ? (float) $secData['duration_minutes'] : null,
                ]);
                $createdSections[$sIndex] = $section;

                if (! empty($secData['items']) && is_array($secData['items'])) {
                    foreach ($secData['items'] as $itemIndex => $item) {
                        // Case A: Item is QuestionGroup (Stimulus / Narasi Berseri)
                        if (! empty($item['is_group']) && $item['is_group']) {
                            $group = QuestionGroup::create([
                                'assessment_section_id' => $section->id,
                                'title' => $item['title'] ?? 'Stimulus Narasi',
                                'stimulus_type' => $item['stimulus_type'] ?? 'text',
                                'stimulus_content' => $item['stimulus_content'] ?? '',
                                'order' => $itemIndex + 1,
                            ]);

                            if (! empty($item['questions']) && is_array($item['questions'])) {
                                foreach ($item['questions'] as $qIndex => $qData) {
                                    $this->createQuestionRecord($section->id, $group->id, $qData, $qIndex + 1);
                                }
                            }
                        } else {
                            // Case B: Item is a Standalone Question (Soal Tunggal)
                            $this->createQuestionRecord($section->id, null, $item, $itemIndex + 1);
                        }
                    }
                }
            }

            // Petakan section_weights jika formula pembobotan persentase dipilih
            if (! empty($validated['settings']['formula_type']) && $validated['settings']['formula_type'] === 'weighted_percentage') {
                $rawWeights = (array) ($validated['settings']['section_weights'] ?? []);
                $mappedWeights = [];

                foreach ($validated['sections'] as $sIndex => $secData) {
                    $realSec = $createdSections[$sIndex] ?? null;
                    if (! $realSec) {
                        continue;
                    }
                    $clientSecId = $secData['id'] ?? null;
                    $weight = $rawWeights[$clientSecId] ?? $rawWeights[$sIndex] ?? null;
                    if ($weight !== null) {
                        $mappedWeights[$realSec->id] = (int) $weight;
                    }
                }

                if (! empty($mappedWeights)) {
                    $curSettings = (array) ($assessment->settings ?? []);
                    $curSettings['section_weights'] = $mappedWeights;
                    $assessment->forceFill(['settings' => $curSettings])->save();
                }
            }

            return $assessment;
        });

        Cache::forget('assessment_draft_'.(Auth::user()->current_tenant_id ?? Auth::id()));

        // Trigger AI Explanation generation automatically when assessment is created
        if (config('services.deepseek.auto_on_create', true)) {
            GenerateAssessmentExplanationsJob::dispatch($assessment->id)
                ->onQueue(config('services.deepseek.queue', 'default'));
        }

        if ($request->wantsJson()) {
            return response()->json([
                'status' => 'success',
                'message' => "Assessment {$assessment->title} berhasil disimpan!",
                'assessment_id' => $assessment->id,
                'redirect_url' => route('assessments.show', $assessment),
            ]);
        }

        return redirect()->route('assessments.show', $assessment)
            ->with('success', "Assessment {$assessment->title} berhasil dibuat dan disimpan.");
    }

    /**
     * Helper to create Question and QuestionOptions records.
     */
    private function createQuestionRecord(int $sectionId, ?int $groupId, array $qData, int $order): Question
    {
        $question = Question::create([
            'assessment_section_id' => $sectionId,
            'question_group_id' => $groupId,
            'type' => $qData['type'] ?? 'mcq_single',
            'prompt' => $qData['prompt'] ?? '',
            'explanation' => $qData['explanation'] ?? null,
            'points' => $qData['points'] ?? 1.00,
            'settings' => $qData['settings'] ?? null,
            'order' => $order,
        ]);

        if (! empty($qData['options']) && is_array($qData['options'])) {
            $singleCorrectIdx = null;
            if ($question->type === 'mcq_single') {
                foreach ($qData['options'] as $idx => $optData) {
                    if (! empty($optData['is_correct'])) {
                        $singleCorrectIdx = $idx;
                        break;
                    }
                }
                if ($singleCorrectIdx === null && count($qData['options']) > 0) {
                    $singleCorrectIdx = 0;
                }
            }

            foreach ($qData['options'] as $optIndex => $optData) {
                $isCorrect = $singleCorrectIdx !== null
                    ? ($optIndex === $singleCorrectIdx)
                    : (bool) ($optData['is_correct'] ?? false);
                $optScore = $question->type === 'mcq_single'
                    ? ($isCorrect ? (float) ($question->points ?? 1.00) : 0.00)
                    : ($optData['score'] ?? 0.00);

                QuestionOption::create([
                    'question_id' => $question->id,
                    'label' => $optData['label'] ?? null,
                    'option_text' => $optData['option_text'] ?? '',
                    'is_correct' => $isCorrect,
                    'score' => $optScore,
                    'match_key' => $optData['match_key'] ?? null,
                    'order' => $optIndex + 1,
                ]);
            }
        }

        return $question;
    }

    /**
     * Display the specified assessment details.
     */
    public function show(Assessment $assessment): View
    {
        $user = Auth::user();
        if ($user && ! $user->isSuperUser() && ! $assessment->isPlatformCurated()) {
            $activeTenantId = app()->has('currentTenant')
                ? (int) app('currentTenant')->id
                : (int) ($user->current_tenant_id ?? $user->tenants()->first()?->id ?? 0);

            if ($assessment->tenant_id && $activeTenantId && (int) $assessment->tenant_id !== $activeTenantId) {
                abort(403, 'Akses ditolak: Asesmen ini hanya tersedia di institusi/tenant pembuatnya.');
            }
        }

        if ($user && $user->isSuperUser()) {
            $assessment->load([
                'subject',
                'creator',
                'sections.questionGroups.questions.options',
                'sections.questions' => fn ($q) => $q->whereNull('question_group_id')->with('options'),
            ]);
        } else {
            $assessment->load([
                'subject',
                'creator',
                'sections',
            ]);
        }

        // Leaderboard lintas tenant: diaktifkan jika asesmen sudah dikerjakan minimal 10 kali
        $completedSessionsQuery = ExamSession::query()
            ->where('assessment_id', $assessment->id)
            ->where('status', 'completed')
            ->whereNotNull('score')
            ->with(['user', 'tenant'])
            ->orderByDesc('score')
            ->orderBy('completed_at');

        $totalCompletedCount = (clone $completedSessionsQuery)->count();
        $isLeaderboardActive = $totalCompletedCount >= 10;

        $top10Sessions = collect();
        $remainingSessions = collect();

        if ($isLeaderboardActive) {
            $top10Sessions = (clone $completedSessionsQuery)->limit(10)->get();
            $remainingSessions = (clone $completedSessionsQuery)->skip(10)->take(100)->get();
        }

        return view('assessments.show', compact(
            'assessment',
            'isLeaderboardActive',
            'totalCompletedCount',
            'top10Sessions',
            'remainingSessions'
        ));
    }

    /**
     * Update the specified assessment details (Judul dan Deskripsi / Petunjuk Ujian).
     */
    public function update(Request $request, Assessment $assessment): JsonResponse|RedirectResponse
    {
        $user = Auth::user();
        if (! $user || (! $user->isTeacher() && ! $user->isAdmin() && ! $user->isSuperUser())) {
            abort(403, 'Akses ditolak: Anda tidak memiliki wewenang untuk mengubah data asesmen.');
        }

        if (! $user->isSuperUser()) {
            $userTenantIds = $user->tenants->pluck('id')->all();
            if ($assessment->isOwnerCreated() || ! in_array($assessment->tenant_id, $userTenantIds, true)) {
                abort(403, 'Akses ditolak: Asesmen kurasi ADZKIA (Owner) atau milik institusi lain tidak dapat diedit oleh tenant.');
            }
        }

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);

        $assessment->update([
            'title' => trim($validated['title']),
            'description' => $validated['description'] ?? null,
        ]);

        $msg = "Judul dan deskripsi asesmen '{$assessment->title}' berhasil diperbarui.";

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $msg,
                'title' => $assessment->title,
                'description' => $assessment->description,
            ]);
        }

        return redirect()->route('assessments.show', $assessment)
            ->with('success', $msg);
    }

    /**
     * Download sample Microsoft Word (.docx) or Markdown (.md) question template.
     */
    public function downloadTemplate(Request $request, WordQuestionService $service): BinaryFileResponse
    {
        $this->authorizeEnterpriseTenantAccess();

        $format = strtolower((string) $request->query('format', 'docx'));

        if (in_array($format, ['md', 'markdown'], true)) {
            $tmp = tempnam(sys_get_temp_dir(), 'md_tpl_');
            $filePath = $tmp.'.md';
            @unlink($tmp);

            file_put_contents($filePath, $service->generateMarkdownTemplate());

            return response()->download($filePath, 'Template_Soal_CBT_ADZKIA.md', [
                'Content-Type' => 'text/markdown; charset=UTF-8',
            ])->deleteFileAfterSend(true);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'docx_tpl_');
        $filePath = $tmp.'.docx';
        @unlink($tmp);

        $service->generateTemplate($filePath);

        return response()->download($filePath, 'Template_Soal_CBT_ADZKIA.docx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ])->deleteFileAfterSend(true);
    }

    /**
     * Import questions from uploaded Microsoft Word (.docx) or Markdown (.md) document.
     */
    public function importWord(Request $request, WordQuestionService $service): JsonResponse
    {
        $this->authorizeEnterpriseTenantAccess();
        $request->validate([
            'word_file' => 'required|file|max:30720',
        ]);

        try {
            $file = $request->file('word_file');
            $ext = strtolower($file->getClientOriginalExtension());
            $mime = (string) $file->getClientMimeType();

            if (in_array($ext, ['md', 'markdown'], true) || str_contains($mime, 'markdown')) {
                $items = $service->parseMarkdown($file->getRealPath());
                $docType = 'Markdown (.md)';
            } else {
                $items = $service->parseDocx($file->getRealPath());
                $docType = 'Word (.docx)';
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Berhasil mengimpor '.count($items).' butir soal/stimulus dari dokumen '.$docType.'.',
                'items' => $items,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal membaca dokumen: '.$e->getMessage(),
            ], 422);
        }
    }

    /**
     * Display the post-exam completion and result simulation view.
     */
    public function resultPreview(Assessment $assessment): View
    {
        $assessment->load([
            'subject',
            'creator',
            'sections.questionGroups.questions',
            'sections.questions',
        ]);

        $settings = $assessment->settings ?? [];
        $passingGradeSettings = $settings['passing_grade'] ?? [
            'enabled' => true,
            'min_score' => 75,
            'pass_label' => 'Lulus / Tuntas',
            'fail_label' => 'Belum Tuntas (Remedial)',
        ];

        $postExamPolicy = $settings['post_exam_policy'] ?? [
            'teacher_review_required' => true,
            'show_breakdown' => true,
            'show_ranking' => false,
            'release_mode' => 'teacher_review',
        ];

        $hasEssayOverall = false;
        $sectionsData = [];
        $totalQuestionsOverall = 0;
        $totalCorrectOverall = 0;
        $totalIncorrectOverall = 0;
        $totalUnansweredOverall = 0;
        $totalPointsOverall = 0.0;
        $earnedPointsOverall = 0.0;

        foreach ($assessment->sections as $section) {
            $questions = collect();
            foreach ($section->questions as $q) {
                $questions->push($q);
            }
            foreach ($section->questionGroups as $grp) {
                foreach ($grp->questions as $gq) {
                    $questions->push($gq);
                }
            }

            $count = $questions->count();
            $essayCount = $questions->where('type', 'essay')->count();
            if ($essayCount > 0) {
                $hasEssayOverall = true;
            }

            // Realistic simulation numbers for preview:
            $objectiveCount = $count - $essayCount;
            $correct = $objectiveCount > 0 ? (int) round($objectiveCount * 0.75) : 0;
            $incorrect = $objectiveCount > 0 ? (int) round($objectiveCount * 0.15) : 0;
            $unanswered = max(0, $objectiveCount - $correct - $incorrect);

            $sectionPoints = (float) $questions->sum('points');
            $earnedPoints = $objectiveCount > 0 && $count > 0 ? ($sectionPoints * ($correct / $count)) : 0;

            $totalQuestionsOverall += $count;
            $totalCorrectOverall += $correct;
            $totalIncorrectOverall += $incorrect;
            $totalUnansweredOverall += $unanswered;
            $totalPointsOverall += $sectionPoints;
            $earnedPointsOverall += $earnedPoints;

            $sectionsData[] = [
                'id' => $section->id,
                'title' => $section->title,
                'instructions' => $section->instructions,
                'total_questions' => $count,
                'objective_count' => $objectiveCount,
                'essay_count' => $essayCount,
                'correct' => $correct,
                'incorrect' => $incorrect,
                'unanswered' => $unanswered,
                'total_points' => $sectionPoints,
                'earned_points' => round($earnedPoints, 1),
                'score_percentage' => $sectionPoints > 0 ? round(($earnedPoints / $sectionPoints) * 100, 1) : 0,
            ];
        }

        // Calculate final score percentage
        $finalScore = $totalPointsOverall > 0 ? round(($earnedPointsOverall / $totalPointsOverall) * 100, 1) : 0;
        $isPassed = ($passingGradeSettings['enabled'] ?? true) ? ($finalScore >= ($passingGradeSettings['min_score'] ?? 75)) : true;

        $summary = [
            'total_questions' => $totalQuestionsOverall,
            'total_correct' => $totalCorrectOverall,
            'total_incorrect' => $totalIncorrectOverall,
            'total_unanswered' => $totalUnansweredOverall,
            'total_points' => $totalPointsOverall,
            'earned_points' => round($earnedPointsOverall, 1),
            'final_score' => $finalScore,
            'has_essay' => $hasEssayOverall,
            'teacher_review_required' => $hasEssayOverall || ($postExamPolicy['teacher_review_required'] ?? true),
            'passing_grade' => $passingGradeSettings,
            'is_passed' => $isPassed,
            'post_exam_policy' => $postExamPolicy,
            'ranking' => 3,
            'total_participants' => 45,
            'percentile' => 93.3,
        ];

        return view('assessments.result', compact('assessment', 'sectionsData', 'summary'));
    }

    /**
     * Remove the specified assessment from storage.
     */
    public function destroy(Assessment $assessment): RedirectResponse
    {
        $user = Auth::user();
        if (! $user || $user->isStudent() || ! $user->canManageAssessments()) {
            abort(403, 'Akses ditolak: Anda tidak memiliki wewenang untuk menghapus asesmen.');
        }

        // Jika bukan Super User, tenant tidak diizinkan menghapus asesmen kurasi Owner ADZKIA atau milik institusi lain
        if (! $user->isSuperUser()) {
            $userTenantIds = $user->tenants->pluck('id')->all();
            if ($assessment->isOwnerCreated() || ! in_array($assessment->tenant_id, $userTenantIds, true)) {
                abort(403, 'Akses ditolak: Asesmen kurasi ADZKIA (Owner) tidak dapat dihapus oleh tenant.');
            }
        }

        $title = $assessment->title;
        $assessment->delete();

        return redirect()->route('assessments.index')
            ->with('success', "Assessment {$title} berhasil dihapus.");
    }

    /**
     * Toggle status wajib tayang nasional (Hak Prerogatif Owner).
     */
    public function toggleMandatory(Request $request, Assessment $assessment): RedirectResponse
    {
        if (! Auth::user()->isSuperUser()) {
            abort(403, 'Hanya Owner ADZKIA yang memiliki hak prerogatif menetapkan asesmen wajib tayang.');
        }

        $newStatus = $request->has('is_mandatory')
            ? (bool) $request->input('is_mandatory')
            : ! $assessment->is_mandatory;

        $assessment->update([
            'is_mandatory' => $newStatus,
            'is_global' => true,
        ]);

        $statusMsg = $newStatus
            ? "Asesmen '{$assessment->title}' telah ditetapkan sebagai WAJIB TAYANG NASIONAL. Seluruh tenant dipaksa menayangkan ujian ini."
            : "Asesmen '{$assessment->title}' kini berstatus PILIHAN. Tenant Enterprise bebas mengaktifkan atau menonaktifkannya.";

        return redirect()->back()->with('success', $statusMsg);
    }

    /**
     * Upload assessment media (image, audio, video) to Cloudflare R2 bucket in folder 'asesmen'.
     */
    public function uploadMedia(Request $request): JsonResponse
    {
        $this->authorizeEnterpriseTenantAccess();

        $request->validate([
            'media' => 'nullable|file|mimes:jpeg,png,jpg,gif,svg,webp,mp3,wav,ogg,m4a,aac,mp4,webm,ogv,mov|max:51200',
            'image' => 'nullable|file|mimes:jpeg,png,jpg,gif,svg,webp,mp3,wav,ogg,m4a,aac,mp4,webm,ogv,mov|max:51200',
            'file' => 'nullable|file|mimes:jpeg,png,jpg,gif,svg,webp,mp3,wav,ogg,m4a,aac,mp4,webm,ogv,mov|max:51200',
        ]);

        $file = $request->file('media') ?? $request->file('image') ?? $request->file('file');
        if (! $file) {
            return response()->json([
                'success' => false,
                'message' => 'Berkas media tidak ditemukan.',
            ], 422);
        }

        $disk = config('filesystems.upload_disk', 'r2');

        $mime = strtolower((string) $file->getMimeType());
        $ext = strtolower($file->getClientOriginalExtension());

        $type = 'image';
        if (str_starts_with($mime, 'audio/') || in_array($ext, ['mp3', 'wav', 'ogg', 'm4a', 'aac'], true)) {
            $type = 'audio';
        } elseif (str_starts_with($mime, 'video/') || in_array($ext, ['mp4', 'webm', 'ogv', 'mov'], true)) {
            $type = 'video';
        }

        // Automatic compression & resize if GD is available on the server and file is an image
        if ($type === 'image' && extension_loaded('gd') && in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            $optimizedPath = $this->optimizeAndStoreImage($file, $disk);
            if ($optimizedPath) {
                $url = Storage::disk($disk)->url($optimizedPath);
                if (str_contains($url, '.r2.dev/') || str_contains($url, 'localhost') || str_contains($url, '127.0.0.1')) {
                    $url = '/media/r2/'.$optimizedPath;
                }

                return response()->json([
                    'success' => true,
                    'url' => $url,
                    'type' => 'image',
                    'filename' => $file->getClientOriginalName(),
                ]);
            }
        }

        $usedDisk = $disk;
        try {
            $path = $file->store('asesmen', $disk);
        } catch (\Throwable $e) {
            report($e);
            if ($disk === 'r2') {
                $path = $file->store('asesmen', 'public');
                $usedDisk = 'public';
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'Gagal mengunggah berkas: '.$e->getMessage(),
                ], 500);
            }
        }

        $url = Storage::disk($usedDisk)->url($path);
        if (str_contains($url, '.r2.dev/') || str_contains($url, 'localhost') || str_contains($url, '127.0.0.1')) {
            $url = '/media/r2/'.$path;
        }

        return response()->json([
            'success' => true,
            'url' => $url,
            'type' => $type,
            'filename' => $file->getClientOriginalName(),
        ]);
    }

    /**
     * Resize and compress image using GD before storing.
     */
    protected function optimizeAndStoreImage($file, string $disk): ?string
    {
        try {
            $srcPath = $file->getRealPath();
            $mime = (string) $file->getMimeType();

            $img = match ($mime) {
                'image/jpeg' => imagecreatefromjpeg($srcPath),
                'image/png' => imagecreatefrompng($srcPath),
                'image/webp' => function_exists('imagecreatefromwebp') ? imagecreatefromwebp($srcPath) : false,
                default => false,
            };

            if (! $img) {
                return null;
            }

            $w = imagesx($img);
            $h = imagesy($img);
            $maxDim = 1200;

            if ($w > $maxDim || $h > $maxDim) {
                $ratio = min($maxDim / $w, $maxDim / $h);
                $nw = (int) round($w * $ratio);
                $nh = (int) round($h * $ratio);

                $dst = imagecreatetruecolor($nw, $nh);
                imagealphablending($dst, false);
                imagesavealpha($dst, true);
                imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
                imagedestroy($img);
                $img = $dst;
            }

            $tmpFile = tempnam(sys_get_temp_dir(), 'img_opt_');
            if (function_exists('imagewebp')) {
                imagewebp($img, $tmpFile, 82);
                $storedExt = 'webp';
            } else {
                imagejpeg($img, $tmpFile, 82);
                $storedExt = 'jpg';
            }
            imagedestroy($img);

            $targetName = 'asesmen/'.Str::uuid().'.'.$storedExt;
            Storage::disk($disk)->put($targetName, file_get_contents($tmpFile));
            @unlink($tmpFile);

            return $targetName;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Alias for backward compatibility.
     */
    public function uploadImage(Request $request): JsonResponse
    {
        return $this->uploadMedia($request);
    }

    /**
     * Toggle status aktif (published) / nonaktif (draft) asesmen dari halaman detail asesmen.
     */
    public function toggleStatus(Request $request, Assessment $assessment): RedirectResponse|JsonResponse
    {
        $user = Auth::user();
        if (! $user || (! $user->isTeacher() && ! $user->isAdmin() && ! $user->isSuperUser())) {
            abort(403, 'Akses ditolak: Anda tidak memiliki wewenang untuk mengubah status asesmen.');
        }

        if (! $user->isSuperUser()) {
            $userTenantIds = $user->tenants->pluck('id')->all();
            if ($assessment->isOwnerCreated() || ! in_array($assessment->tenant_id, $userTenantIds, true)) {
                abort(403, 'Akses ditolak: Status tayang asesmen kurasi ADZKIA (Owner) tidak dapat diubah oleh tenant.');
            }
        }

        $newStatus = $request->input('status');
        if (! in_array($newStatus, ['published', 'draft', 'archived'], true)) {
            $newStatus = ($assessment->status === 'published') ? 'draft' : 'published';
        }

        $assessment->update(['status' => $newStatus]);

        $label = $newStatus === 'published' ? 'diaktifkan (tayang)' : 'dinonaktifkan (draf)';
        $msg = "Status asesmen '{$assessment->title}' berhasil {$label}.";

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'status' => $newStatus,
                'message' => $msg,
            ]);
        }

        return redirect()->back()->with('success', $msg);
    }
}
