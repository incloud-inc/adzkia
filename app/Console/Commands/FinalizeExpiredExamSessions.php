<?php

namespace App\Console\Commands;

use App\Jobs\GradeExamSessionJob;
use App\Models\ExamSession;
use App\Models\UserAssessmentAccess;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class FinalizeExpiredExamSessions extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'exam:finalize-expired
                            {--dry-run : Tampilkan jumlah sesi kedaluwarsa tanpa mengubah data}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Finalisasi otomatis sesi ujian kedaluwarsa yang masih in_progress/interrupted_locked lalu jadwalkan penilaian.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $baseQuery = ExamSession::query()
            ->whereIn('status', ['in_progress', 'interrupted_locked'])
            ->whereNull('completed_at')
            ->where(function ($query) {
                $query->whereNull('meta->finalize_reason');
            })
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now());

        $total = (clone $baseQuery)->count();

        if ($total === 0) {
            $this->info('Tidak ada sesi ujian kedaluwarsa yang perlu difinalisasi.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->info("[DRY-RUN] {$total} sesi ujian kedaluwarsa akan difinalisasi.");

            return self::SUCCESS;
        }

        $finalizedCount = 0;
        $gradingDispatchedCount = 0;

        $baseQuery->chunkById(100, function ($sessions) use (&$finalizedCount, &$gradingDispatchedCount) {
            foreach ($sessions as $session) {
                $result = DB::transaction(function () use ($session): ?array {
                    /** @var ExamSession|null $fresh */
                    $fresh = ExamSession::query()->lockForUpdate()->find($session->id);

                    if (! $fresh || $fresh->completed_at !== null || ! in_array($fresh->status, ['in_progress', 'interrupted_locked'], true)) {
                        return null;
                    }

                    if ($fresh->expires_at === null || $fresh->expires_at->isFuture()) {
                        return null;
                    }

                    $assessment = $fresh->assessment;
                    $hasEssay = $assessment ? $assessment->hasEssayQuestions() : false;
                    $meta = (array) ($fresh->meta ?? []);

                    if ($hasEssay) {
                        $meta['is_score_released'] = false;
                    }

                    $meta['is_violated_locked'] = false;
                    $meta['proctor_action'] = null;
                    $meta['finalize_reason'] = 'auto_expired';
                    $meta['finalized_at'] = now()->toIso8601String();

                    $alreadyGraded = in_array($fresh->grading_status, ['completed', 'pending_manual'], true);

                    $fresh->forceFill([
                        'status' => 'completed',
                        'grading_status' => $alreadyGraded ? $fresh->grading_status : 'pending',
                        'completed_at' => now(),
                        'lock_reason' => null,
                        'meta' => $meta,
                    ])->save();

                    try {
                        UserAssessmentAccess::query()
                            ->where('user_id', $fresh->user_id)
                            ->where('assessment_id', $fresh->assessment_id)
                            ->increment('attempts_used');
                    } catch (\Throwable $e) {
                        Log::warning('Gagal menambah attempts_used saat finalisasi sesi kedaluwarsa: '.$e->getMessage(), [
                            'session_id' => $fresh->id,
                        ]);
                    }

                    return [
                        'session_id' => $fresh->id,
                        'needs_grading' => ! $alreadyGraded,
                    ];
                });

                if ($result === null) {
                    continue;
                }

                $finalizedCount++;

                if ($result['needs_grading']) {
                    GradeExamSessionJob::dispatch($result['session_id'])
                        ->onQueue('grading');
                    $gradingDispatchedCount++;
                }
            }
        });

        $this->info("Selesai: {$finalizedCount} sesi difinalisasi, {$gradingDispatchedCount} job penilaian dijadwalkan.");

        return self::SUCCESS;
    }
}
