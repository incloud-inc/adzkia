<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;

#[Fillable([
    'name', 'email', 'email_verified_at', 'password', 'must_change_password', 'current_tenant_id',
    'username', 'whatsapp_number', 'whatsapp_verified_at',
    'postal_code', 'address', 'profile_photo_path', 'cover_photo_path', 'bio', 'biolink_settings',
    'google_id', 'avatar_url',
])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::creating(function (User $user) {
            if (blank($user->username)) {
                $source = $user->email ? explode('@', (string) $user->email)[0] : (string) $user->name;
                $user->username = static::generateUniqueUsername((string) $source);
            }
        });
    }

    /**
     * Generate a unique, URL-safe username from a given source string.
     */
    public static function generateUniqueUsername(string $source, ?int $ignoreId = null): string
    {
        $raw = ltrim(trim($source), '@');
        $raw = str_replace(' ', '_', $raw);
        $clean = strtolower(preg_replace('/[^a-zA-Z0-9._-]/', '', $raw) ?? '');

        if (strlen($clean) < 3) {
            $clean = $clean === '' ? 'user' : str_pad($clean, 3, '0');
        }

        $base = substr($clean, 0, 40);
        $candidate = $base;
        $counter = 1;

        while (static::where('username', $candidate)
            ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->exists()) {
            $candidate = $base.'_'.$counter;
            $counter++;
        }

        return $candidate;
    }

    /**
     * Fitur verifikasi email dinonaktifkan: seluruh user otomatis terverifikasi.
     */
    public function hasVerifiedEmail(): bool
    {
        return true;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'whatsapp_verified_at' => 'datetime',
            'password' => 'hashed',
            'must_change_password' => 'boolean',
            'biolink_settings' => 'array',
        ];
    }

    /**
     * Get the URL to the user's profile photo.
    /**
     * Resolve asset URL with fast local check and zero remote latency fallback to R2.
     */
    public static function getStorageUrl(?string $path, string $default): string
    {
        if (! $path) {
            return $default;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            if (str_contains($path, '.r2.dev/') || preg_match('/^https?:\/\/(?:localhost|127\.0\.0\.1)(?::\d+)?\/media\/r2\/(.+)$/i', $path, $m)) {
                $subPath = ! empty($m[1]) ? $m[1] : preg_replace('/^https?:\/\/[^\/]+\//', '', $path);
                $subPath = ltrim(preg_replace('/^media\/r2\//', '', $subPath), '/');

                return function_exists('url') ? url('/media/r2/'.$subPath) : '/media/r2/'.$subPath;
            }

            return $path;
        }

        $cleanPath = ltrim(str_replace('\\', '/', $path), '/');

        if (file_exists(storage_path('app/public/'.$cleanPath))) {
            return Storage::disk('public')->url($cleanPath);
        }

        $r2Url = trim((string) config('filesystems.disks.r2.url', env('CLOUDFLARE_R2_URL', '')), "\"' ");
        if (! empty($r2Url) && ! str_contains($r2Url, 'localhost') && ! str_contains($r2Url, '127.0.0.1')) {
            if (str_contains($r2Url, '.r2.dev')) {
                return function_exists('url') ? url('/media/r2/'.$cleanPath) : '/media/r2/'.$cleanPath;
            }

            return rtrim($r2Url, '/').'/'.$cleanPath;
        }

        $disk = config('filesystems.upload_disk', 'public');
        if ($disk === 'r2') {
            $r2DiskUrl = trim((string) config('filesystems.disks.r2.url', ''), "\"' ");
            if (! empty($r2DiskUrl)) {
                return rtrim($r2DiskUrl, '/').'/'.$cleanPath;
            }
        }

        $url = Storage::disk($disk)->url($cleanPath);
        if (str_contains($url, '.r2.dev/')) {
            return function_exists('url') ? url('/media/r2/'.$cleanPath) : '/media/r2/'.$cleanPath;
        }

        return $url;
    }

    /**
     * Get the URL to the user's profile photo.
     */
    protected function profilePhotoUrl(): Attribute
    {
        return Attribute::make(
            get: fn () => self::getStorageUrl(
                $this->profile_photo_path ?: $this->avatar_url,
                'https://ui-avatars.com/api/?name='.urlencode($this->name ?: 'User').'&color=2563EB&background=DBEAFE&size=256'
            )
        );
    }

    /**
     * Get the URL to the user's cover photo.
     */
    protected function coverPhotoUrl(): Attribute
    {
        return Attribute::make(
            get: fn () => self::getStorageUrl(
                $this->cover_photo_path,
                'https://images.unsplash.com/photo-1579546929518-9e396f3cc809?auto=format&fit=crop&q=80&w=1200'
            )
        );
    }

    /**
     * Check if user's WhatsApp is verified.
     */
    public function isWhatsappVerified(): bool
    {
        return ! is_null($this->whatsapp_verified_at);
    }

    /**
     * Get the current active tenant that the user is viewing.
     *
     * @return BelongsTo<Tenant, $this>
     */
    public function currentTenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'current_tenant_id');
    }

    /**
     * Get all tenants the user belongs to.
     *
     * @return BelongsToMany<Tenant, $this>
     */
    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class)
            ->withPivot('role')
            ->withTimestamps();
    }

    /**
     * Switch current tenant context.
     */
    public function switchTenant(Tenant|int $tenant): void
    {
        $tenantId = $tenant instanceof Tenant ? $tenant->id : $tenant;

        $this->update(['current_tenant_id' => $tenantId]);
    }

    /**
     * Get the user's role in the current tenant.
     * S = Super User, A = Admin, T = Teacher, U = User/Student
     */
    public function currentRole(): ?string
    {
        if (! $this->current_tenant_id) {
            return null;
        }

        return $this->tenants()->where('tenant_id', $this->current_tenant_id)->first()?->pivot?->role;
    }

    /**
     * Check if user is Super User (Owner).
     */
    public function isSuperUser(): bool
    {
        if ($this->relationLoaded('tenants')) {
            return $this->tenants->contains(fn (Tenant $tenant): bool => $tenant->pivot?->role === 'S');
        }

        return $this->tenants()->wherePivot('role', 'S')->exists();
    }

    /**
     * Check if user is Admin in current tenant.
     */
    public function isAdmin(): bool
    {
        if ($this->current_tenant_id) {
            return $this->currentRole() === 'A';
        }

        return $this->tenants()->wherePivot('role', 'A')->exists();
    }

    /**
     * Check if user is Teacher in current tenant.
     */
    public function isTeacher(): bool
    {
        if ($this->current_tenant_id) {
            return $this->currentRole() === 'T';
        }

        return $this->tenants()->wherePivot('role', 'T')->exists();
    }

    /**
     * Check if user is regular User / Student in current tenant.
     */
    public function isUser(): bool
    {
        if ($this->current_tenant_id) {
            return $this->currentRole() === 'U';
        }

        return $this->tenants()->wherePivot('role', 'U')->exists();
    }

    /**
     * Alias for isUser / Student.
     */
    public function isStudent(): bool
    {
        if ($this->current_tenant_id) {
            return $this->currentRole() === 'U';
        }

        return ! $this->isSuperUser() && ! $this->isAdmin() && ! $this->isTeacher();
    }

    /**
     * Check if user is staff (Owner, Admin, or Teacher).
     */
    public function isStaff(): bool
    {
        return $this->isSuperUser() || $this->isAdmin() || $this->isTeacher();
    }

    /**
     * Determine if this user can join or update role in the given tenant.
     * Admin ('A') and Teacher ('T') roles are strictly restricted to exactly 1 tenant across the platform.
     * Student ('U') role allows multi-tenant membership, provided the user is not an Admin or Teacher elsewhere.
     */
    public function canJoinTenantAs(int $tenantId, string $role): bool
    {
        if ($this->isSuperUser()) {
            return true;
        }

        // Admin ('A') and Teacher ('T') cannot belong to any other tenant
        if (in_array($role, ['A', 'T'], true)) {
            return ! $this->tenants()->where('tenant_id', '!=', $tenantId)->exists();
        }

        // Student ('U') can join multiple tenants as long as they are not staff (Admin or Teacher) anywhere
        if ($this->isAdmin() || $this->isTeacher()) {
            return $this->tenants()->where('tenant_id', $tenantId)->exists();
        }

        return true;
    }

    /**
     * Check if user has permission to manage assessments and questions.
     */
    public function canManageAssessments(): bool
    {
        return $this->isStaff();
    }

    /**
     * Check if user has a public profile page (@username).
     * Only Teachers and Students have public profiles.
     * Admin and Owner profiles are disabled.
     */
    public function hasPublicProfile(): bool
    {
        if ($this->isSuperUser()) {
            return false;
        }

        if ($this->isTeacher()) {
            return true;
        }

        if ($this->isAdmin()) {
            return false;
        }

        return true;
    }

    /**
     * Get assessments created by the user.
     *
     * @return HasMany<Assessment, $this>
     */
    public function assessments(): HasMany
    {
        return $this->hasMany(Assessment::class, 'created_by');
    }

    /**
     * Get exam sessions of the user.
     *
     * @return HasMany<ExamSession, $this>
     */
    public function examSessions(): HasMany
    {
        return $this->hasMany(ExamSession::class);
    }

    /**
     * Get orders placed by the user.
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Get assessment access records for this user.
     */
    public function assessmentAccesses(): HasMany
    {
        return $this->hasMany(UserAssessmentAccess::class);
    }

    /**
     * Get the user's access record for a specific assessment.
     */
    public function getAssessmentAccess(Assessment|int $assessment): ?UserAssessmentAccess
    {
        $assessmentId = $assessment instanceof Assessment ? $assessment->id : $assessment;

        return $this->assessmentAccesses()
            ->where('assessment_id', $assessmentId)
            ->first();
    }

    /**
     * Check if user has active, valid access with remaining attempts for the assessment.
     */
    public function hasPurchasedAssessment(Assessment|int $assessment): bool
    {
        $access = $this->getAssessmentAccess($assessment);
        if ($access) {
            return $access->isValid();
        }

        $assessmentId = $assessment instanceof Assessment ? $assessment->id : $assessment;

        return $this->orders()
            ->where('assessment_id', $assessmentId)
            ->where('status', 'settled')
            ->exists();
    }

    /**
     * Dapatkan tema aktif biolink siswa (14 palet Open Color).
     */
    public function getBiolinkTheme(): string
    {
        return $this->biolink_settings['theme'] ?? 'teal';
    }

    /**
     * Dapatkan konfigurasi tab target siswa (UTBK / SKD / Lainnya).
     *
     * @return array{category: string, field_1: string, field_2: string, field_3: string, label_1: string, label_2: string, label_3: string}
     */
    public function getBiolinkTarget(): array
    {
        $target = $this->biolink_settings['target'] ?? [];

        return [
            'category' => $target['category'] ?? 'utbk',
            'field_1' => $target['field_1'] ?? ($target['major'] ?? ''),
            'field_2' => $target['field_2'] ?? ($target['institution'] ?? ''),
            'field_3' => $target['field_3'] ?? ($target['target_score'] ?? ''),
            'label_1' => $target['label_1'] ?? 'Jurusan / Bidang',
            'label_2' => $target['label_2'] ?? 'PTN / Instansi',
            'label_3' => $target['label_3'] ?? 'Target Nilai',
        ];
    }

    /**
     * Dapatkan daftar tautan & aktivitas rekomendasi kustom siswa.
     *
     * @return array<int, array{icon: string, title: string, url: string, subtitle?: string, badge?: string}>
     */
    public function getBiolinkLinks(): array
    {
        return $this->biolink_settings['links'] ?? [];
    }

    /**
     * Dapatkan daftar media sosial siswa.
     *
     * @return array<string, string>
     */
    public function getBiolinkSocials(): array
    {
        return $this->biolink_settings['social_links'] ?? [];
    }
}
