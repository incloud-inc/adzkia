<?php

namespace App\Models;

use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

#[ScopedBy([TenantScope::class])]
class Assessment extends Model
{
    use HasFactory;

    protected $appends = [
        'token',
    ];

    protected static function booted(): void
    {
        static::creating(function (Assessment $assessment) {
            $settings = (array) ($assessment->settings ?? []);
            if (empty($settings['token'])) {
                $settings['token'] = self::generateUniqueToken();
                $assessment->settings = $settings;
            }
        });

        static::saved(function (Assessment $assessment) {
            $assessment->clearPackageCache();
        });

        static::deleted(function (Assessment $assessment) {
            $assessment->clearPackageCache();
        });
    }

    /**
     * Bersihkan cache struktur paket soal asesmen di Redis.
     */
    public function clearPackageCache(): void
    {
        $updatedTimestamp = $this->updated_at?->timestamp ?? 0;
        Cache::forget("assessment_package_base:{$this->id}:{$updatedTimestamp}");
    }

    /**
     * Generate token unik untuk asesmen (format: ADZ + 3 digit angka).
     */
    public static function generateUniqueToken(): string
    {
        for ($i = 0; $i < 10; $i++) {
            $token = 'ADZ'.mt_rand(100, 999);
            $exists = self::withoutGlobalScopes()
                ->where(function ($q) use ($token) {
                    $q->where('settings->token', $token)
                        ->orWhere('settings', 'like', '%"token":"'.$token.'"%');
                })
                ->exists();

            if (! $exists) {
                return $token;
            }
        }

        return 'ADZ'.mt_rand(1000, 9999);
    }

    /**
     * Get the route key for the model.
     * Menggunakan Token CBT sebagai slug URL publik untuk keamanan & penyamaran ID database.
     */
    public function getRouteKey(): mixed
    {
        $token = data_get($this->settings, 'token');
        if (! empty($token)) {
            return strtoupper((string) $token);
        }

        return 'ADZ'.str_pad((string) $this->id, 3, '0', STR_PAD_LEFT);
    }

    /**
     * Retrieve the model for a bound value.
     * Mendukung pencarian via Token CBT (e.g. ADZ123) dan fallback ke numeric ID.
     */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        if ($field && $field !== 'token') {
            return parent::resolveRouteBinding($value, $field);
        }

        $upper = strtoupper(trim((string) $value));

        // 1. Cari berdasarkan settings->token
        $assessment = self::withoutGlobalScopes()
            ->where(function ($q) use ($upper) {
                $q->where('settings->token', $upper)
                    ->orWhere('settings', 'like', '%"token":"'.$upper.'"%');
            })
            ->first();

        if ($assessment) {
            return $assessment;
        }

        // 2. Jika format ADZ001, coba ekstrak ID numerik
        if (preg_match('/^ADZ(\d+)$/', $upper, $matches)) {
            $fallbackId = (int) $matches[1];
            $found = self::withoutGlobalScopes()->find($fallbackId);
            if ($found) {
                return $found;
            }
        }

        // 3. Fallback: jika berupa numeric ID murni (backward compatibility)
        if (is_numeric($value)) {
            return self::withoutGlobalScopes()->find($value);
        }

        return null;
    }

    /**
     * Accessor untuk token asesmen yang aman dan konsisten.
     */
    public function getTokenAttribute(): string
    {
        $token = data_get($this->settings, 'token');
        if (! empty($token)) {
            return strtoupper((string) $token);
        }

        return 'ADZ'.str_pad((string) $this->id, 3, '0', STR_PAD_LEFT);
    }

    protected $fillable = [
        'tenant_id',
        'subject_id',
        'created_by',
        'title',
        'type',
        'grade_level',
        'description',
        'duration_minutes',
        'max_attempts',
        'access_validity_days',
        'scoring_type',
        'status',
        'is_mandatory',
        'is_global',
        'settings',
        'price_type',
        'price',
        'revenue_share_tenant_pct',
        'revenue_share_platform_pct',
    ];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'duration_minutes' => 'integer',
            'max_attempts' => 'integer',
            'access_validity_days' => 'integer',
            'is_mandatory' => 'boolean',
            'is_global' => 'boolean',
            'price' => 'decimal:2',
            'revenue_share_tenant_pct' => 'integer',
            'revenue_share_platform_pct' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function sections(): HasMany
    {
        return $this->hasMany(AssessmentSection::class)->orderBy('order');
    }

    public function packages(): HasMany
    {
        return $this->hasMany(AssessmentPackage::class)->orderBy('sort_order');
    }

    public function accesses(): HasMany
    {
        return $this->hasMany(UserAssessmentAccess::class);
    }

    public function questions(): HasManyThrough
    {
        return $this->hasManyThrough(Question::class, AssessmentSection::class);
    }

    public function examSessions(): HasMany
    {
        return $this->hasMany(ExamSession::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Scope untuk asesmen wajib tayang nasional dari Owner.
     */
    public function scopeMandatory(Builder $query): Builder
    {
        return $query->where('is_mandatory', true);
    }

    /**
     * Scope untuk asesmen kurasi platform ADZKIA.
     */
    public function scopeGlobalAdzkia(Builder $query): Builder
    {
        return $query->where('is_global', true);
    }

    /**
     * Cek apakah asesmen ini merupakan buatan Owner ADZKIA (Super User / Kurasi Platform).
     */
    public function isOwnerCreated(): bool
    {
        // 1. Asesmen tanpa tenant_id adalah kurasi platform nasional milik Owner
        if (is_null($this->tenant_id)) {
            return true;
        }

        // 2. Asesmen tanpa pencatat creator (seeder / migrasi sistem awal)
        if (is_null($this->created_by)) {
            return true;
        }

        // 3. Asesmen yang dibuat oleh Super User (Owner)
        $creator = $this->relationLoaded('creator') ? $this->creator : User::find($this->created_by);

        return (bool) $creator?->isSuperUser();
    }

    /**
     * Cek apakah asesmen merupakan kurasi platform ADZKIA yang boleh tayang lintas tenant.
     */
    public function isPlatformCurated(): bool
    {
        return $this->isOwnerCreated() || (bool) $this->is_mandatory || (bool) $this->is_global;
    }

    /**
     * Scope pencarian asesmen yang tidak membedakan huruf besar/kecil.
     */
    public function scopeSearch(Builder $query, ?string $search): Builder
    {
        $search = trim((string) $search);

        if ($search === '') {
            return $query;
        }

        $pattern = "%{$search}%";

        return $query->where(function (Builder $query) use ($pattern, $search): void {
            $query->whereLike('title', $pattern, caseSensitive: false)
                ->orWhereLike('description', $pattern, caseSensitive: false)
                ->orWhereLike('settings->token', $pattern, caseSensitive: false)
                ->orWhere('settings', 'like', '%"token":"%'.$search.'%"%')
                ->orWhereHas('subject', fn (Builder $subjectQuery) => $subjectQuery->whereLike('name', $pattern, caseSensitive: false));
        });
    }

    /**
     * Daftar tab filter jenjang pada katalog murid.
     *
     * @return array<string, string>
     */
    public static function gradeTabOptions(): array
    {
        return [
            'all' => 'Semua',
            'sd' => 'SD',
            'smp' => 'SMP',
            'sma' => 'SMA',
            'tka_sd' => 'TKA SD',
            'tka_smp' => 'TKA SMP',
            'tka_sma' => 'TKA SMA',
            'pro' => 'PRO',
            'utbk' => 'UTBK',
            'skd' => 'SKD',
        ];
    }

    /**
     * Tentukan tab jenjang untuk sebuah asesmen.
     */
    public static function resolveGradeTab(?string $gradeLevel, ?string $type = null): string
    {
        $grade = strtoupper(trim((string) $gradeLevel));
        $type = strtolower(trim((string) $type));

        $hasTka = $type === 'tka' || str_contains($grade, 'TKA');

        if ($hasTka) {
            if (str_contains($grade, 'SD') || str_contains($grade, 'MI') || in_array($grade, ['1', '2', '3', '4', '5', '6'], true)) {
                return 'tka_sd';
            }

            if (str_contains($grade, 'SMP') || str_contains($grade, 'MTS') || in_array($grade, ['7', '8', '9'], true)) {
                return 'tka_smp';
            }

            return 'tka_sma';
        }

        if ($type === 'skd' || str_contains($grade, 'SKD') || str_contains($grade, 'CPNS') || str_contains($grade, 'KEDINASAN')) {
            return 'skd';
        }

        if ($type === 'utbk' || str_contains($grade, 'UTBK')) {
            return 'utbk';
        }

        if (in_array($type, ['pro', 'toeic', 'toefl', 'ielts'], true) || str_contains($grade, 'PRO')) {
            return 'pro';
        }

        if (str_contains($grade, 'SMP') || str_contains($grade, 'MTS') || in_array($grade, ['7', '8', '9'], true)) {
            return 'smp';
        }

        if (str_contains($grade, 'SMA') || str_contains($grade, 'SMK') || str_contains($grade, 'MA') || in_array($grade, ['10', '11', '12'], true)) {
            return 'sma';
        }

        if (str_contains($grade, 'SD') || str_contains($grade, 'MI') || in_array($grade, ['1', '2', '3', '4', '5', '6'], true)) {
            return 'sd';
        }

        return 'pro';
    }

    /**
     * Urutan kelas dari kelas tertinggi (12 SMA) sampai terendah (1 SD).
     */
    public static function resolveGradeRank(?string $gradeLevel): int
    {
        $grade = trim((string) $gradeLevel);

        if (preg_match('/^\s*(1[0-2]|[1-9])(?:\s|$)/', $grade, $matches) === 1) {
            return (int) $matches[1];
        }

        return 0;
    }

    /**
     * Ambil asesmen dan kelompokkan ke UMUM (Card 4), SD, SMP, SMA.
     *
     * @return array{umum: Collection, sd: Collection, smp: Collection, sma: Collection}
     */
    public static function getGroupedAssessments(?Tenant $tenant = null): array
    {
        $tenantId = $tenant?->id ?? 'global';
        $cacheKey = "assessments_grouped:{$tenantId}";

        return Cache::remember($cacheKey, 180, function () use ($tenant) {
            try {
                $query = self::withoutGlobalScopes()
                    ->whereIn('status', ['published', 'active'])
                    ->with(['subject', 'creator.tenants'])
                    ->withCount(['sections', 'questions'])
                    ->orderBy('id', 'desc');

                $all = $query->get();
            } catch (\Throwable $e) {
                $all = collect();
            }

            // Terapkan filter visibilitas jika ada tenant tertentu (khusus Level 3 Enterprise ON/OFF, kecuali is_mandatory)
            if ($tenant) {
                $all = $all->filter(fn ($item) => $tenant->isAssessmentVisible($item));
            }

            $formatItem = function ($item) {
                return [
                    'id' => $item->id,
                    'token' => $item->token,
                    'title' => $item->title,
                    'subject' => $item->subject?->name ?? 'Umum',
                    'grade_level' => $item->grade_level ?: 'Umum',
                    'sections_count' => (int) ($item->sections_count ?? 1),
                    'questions_count' => (int) ($item->questions_count ?? 20),
                    'duration_minutes' => (int) ($item->duration_minutes ?? 60),
                    'is_mandatory' => (bool) $item->is_mandatory,
                    'is_global' => (bool) $item->is_global,
                    'url' => route('assessments.show', $item->id),
                    'gate_url' => route('exam.gate.show', ['assessment' => $item->token]),
                ];
            };

            // 1. Asesmen PRO & Try Out Terbuka (semua kelompok PRO + umum + tryout)
            $umum = $all->filter(function ($item) {
                $grade = trim((string) $item->grade_level);

                return empty($grade)
                    || stripos($grade, 'umum') !== false
                    || stripos($grade, 'pro') !== false
                    || in_array($item->type, ['custom', 'umum', 'tryout', 'to', 'tka', 'utbk', 'skd'])
                    || stripos($grade, 'TKA SD') !== false
                    || stripos($grade, 'TKA SMP') !== false
                    || stripos($grade, 'TKA SMA') !== false
                    || stripos($grade, 'UTBK SNBT') !== false
                    || stripos($grade, 'SKD CPNS & Kedinasan') !== false
                    || stripos($grade, 'SKD Kedinasan & CPNS') !== false;
            });

            // 2. Asesmen SD
            $sd = $all->filter(function ($item) {
                $grade = strtoupper((string) $item->grade_level);

                return str_contains($grade, 'SD') || str_contains($grade, 'MI') || in_array($grade, ['1', '2', '3', '4', '5', '6']);
            });

            // 3. Asesmen SMP
            $smp = $all->filter(function ($item) {
                $grade = strtoupper((string) $item->grade_level);

                return str_contains($grade, 'SMP') || str_contains($grade, 'MTS') || in_array($grade, ['7', '8', '9']);
            });

            // 4. Asesmen SMA
            $sma = $all->filter(function ($item) {
                $grade = strtoupper((string) $item->grade_level);

                return str_contains($grade, 'SMA') || str_contains($grade, 'SMK') || str_contains($grade, 'MA') || in_array($grade, ['10', '11', '12']);
            });

            // 5. Asesmen TKA SD
            $tka_sd = $all->filter(function ($item) {
                $grade = trim((string) $item->grade_level);

                return strcasecmp($grade, 'TKA SD') === 0
                    || ($item->type === 'tka' && str_contains(strtoupper($grade), 'SD'));
            });

            // 6. Asesmen TKA SMP
            $tka_smp = $all->filter(function ($item) {
                $grade = trim((string) $item->grade_level);

                return strcasecmp($grade, 'TKA SMP') === 0
                    || ($item->type === 'tka' && str_contains(strtoupper($grade), 'SMP'));
            });

            // 7. Asesmen TKA SMA
            $tka_sma = $all->filter(function ($item) {
                $grade = trim((string) $item->grade_level);

                return strcasecmp($grade, 'TKA SMA') === 0
                    || ($item->type === 'tka' && (str_contains(strtoupper($grade), 'SMA') || empty($grade)));
            });

            // 8. Asesmen UTBK SNBT
            $utbk = $all->filter(function ($item) {
                $grade = trim((string) $item->grade_level);

                return strcasecmp($grade, 'UTBK SNBT') === 0
                    || $item->type === 'utbk';
            });

            // 9. Asesmen SKD CPNS & Kedinasan (dukung nilai grade SKD dan label lama untuk kompatibilitas)
            $skd = $all->filter(function ($item) {
                $grade = trim((string) $item->grade_level);

                return strcasecmp($grade, 'SKD') === 0
                    || stripos($grade, 'SKD') !== false
                    || stripos($grade, 'CPNS') !== false
                    || stripos($grade, 'Kedinasan') !== false
                    || $item->type === 'skd';
            });

            return [
                'umum' => $umum->values(),
                'sd' => $sd->map($formatItem)->values(),
                'smp' => $smp->map($formatItem)->values(),
                'sma' => $sma->map($formatItem)->values(),
                'tka_sd' => $tka_sd->map($formatItem)->values(),
                'tka_smp' => $tka_smp->map($formatItem)->values(),
                'tka_sma' => $tka_sma->map($formatItem)->values(),
                'utbk' => $utbk->map($formatItem)->values(),
                'skd' => $skd->map($formatItem)->values(),
            ];
        });
    }

    /**
     * Cek apakah asesmen ini memiliki butir soal bertipe essay / uraian.
     */
    public function hasEssayQuestions(): bool
    {
        return Question::query()
            ->where(function ($query) {
                $query->whereHas('assessmentSection', fn ($q) => $q->where('assessment_id', $this->id))
                    ->orWhereHas('questionGroup.assessmentSection', fn ($q) => $q->where('assessment_id', $this->id));
            })
            ->where('type', 'essay')
            ->exists();
    }

    /**
     * Periksa apakah asesmen ini merupakan English Test (TOEIC, TOEFL, IELTS, dsb.).
     */
    public function isEnglishTest(): bool
    {
        $type = strtolower(trim((string) $this->type));
        $scoringType = strtolower(trim((string) $this->scoring_type));
        $settings = (array) ($this->settings ?? []);
        $template = strtolower(trim((string) ($settings['scoring_template'] ?? '')));
        $title = strtolower(trim((string) $this->title));

        // 1. Tipe asesmen spesifik
        if (in_array($type, ['toeic', 'toefl', 'ielts', 'english', 'duolingo', 'efset', 'cefr'], true)) {
            return true;
        }

        // 2. Tipe penilaian / template
        if (in_array($scoringType, ['toeic', 'toefl', 'ielts', 'toeic_scale', 'toefl_scale'], true)) {
            return true;
        }
        if (in_array($template, ['toeic', 'toefl', 'ielts'], true)) {
            return true;
        }

        // 3. Judul asesmen memuat kata kunci English Test
        if (str_contains($title, 'toeic')
            || str_contains($title, 'toefl')
            || str_contains($title, 'ielts')
            || str_contains($title, 'english test')
            || str_contains($title, 'english proficiency')
            || str_contains($title, 'bahasa inggris')
            || str_contains($title, 'duolingo english')) {
            return true;
        }

        // 4. Relasi Mata Pelajaran (Subject)
        $subject = $this->relationLoaded('subject') ? $this->subject : $this->subject()->first();
        if ($subject) {
            $subjCode = strtoupper(trim((string) $subject->code));
            $subjName = strtolower(trim((string) $subject->name));

            if (in_array($subjCode, ['ENG', 'BING', 'BINGG', 'ENGL', 'ENGLISH'], true)) {
                return true;
            }
            if (str_contains($subjName, 'english') || str_contains($subjName, 'bahasa inggris')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Cek apakah asesmen ini berbayar.
     */
    public function isPaid(): bool
    {
        return $this->price_type === 'paid' && (float) $this->price > 0;
    }

    /**
     * Cek apakah asesmen ini gratis.
     */
    public function isFree(): bool
    {
        return ! $this->isPaid();
    }

    /**
     * Format harga asesmen (Gratis atau Rp [nominal]).
     */
    public function getFormattedPriceAttribute(): string
    {
        if ($this->isFree()) {
            return 'Gratis';
        }

        return 'Rp '.number_format((float) $this->price, 0, ',', '.');
    }

    /**
     * Accessor jumlah total soal (fallback aman jika withCount tidak disertakan).
     */
    public function getQuestionsCountAttribute(): int
    {
        if (array_key_exists('questions_count', $this->attributes) && $this->attributes['questions_count'] !== null) {
            return (int) $this->attributes['questions_count'];
        }

        if ($this->relationLoaded('questions')) {
            return $this->questions->count();
        }

        return $this->questions()->count();
    }

    /**
     * Payload terstruktur untuk keperluan pembagian link WhatsApp di sisi tenant.
     *
     * @return array<string, mixed>
     */
    public function toWhatsAppPayload(?Tenant $tenant = null): array
    {
        $tenantObj = $tenant ?? $this->tenant;
        $tenantName = $tenantObj?->name ?? config('app.name', 'ADZKIA CBT');
        $tenantLogo = $tenantObj?->logo_path ? $tenantObj->logo_url : null;
        $subjectName = $this->subject?->name ?? 'Umum';
        $grade = $this->grade_level ? "Kelas {$this->grade_level}" : 'Semua Jenjang';
        $token = $this->token;
        $url = url('/exam/'.$token);

        return [
            'id' => $this->id,
            'title' => $this->title,
            'tenant_name' => $tenantName,
            'tenant_logo' => $tenantLogo,
            'subject' => $subjectName,
            'grade' => $grade,
            'duration' => (int) ($this->duration_minutes ?: 60),
            'questions_count' => $this->questions_count,
            'token' => $token,
            'url' => $url,
            'price_formatted' => $this->formatted_price,
        ];
    }
}
