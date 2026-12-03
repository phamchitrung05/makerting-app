<?php

namespace Modules\WritingStyle\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\CoreAi\Models\AiProvenance;
use Modules\CoreAi\Models\AiRun;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\TaskProgressUpdateDto;
use Modules\WritingStyle\DTOs\WritingSampleInputDto;
use Modules\WritingStyle\Enums\WritingProfileStatus;
use Modules\WritingStyle\Models\WritingProfile;
use Modules\WritingStyle\Services\WritingStyleAnalyzerService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Job nền giải mã 7 DNA văn phong trên queue `ai-agent`.
 * =====================================================================
 *
 * Hỗ trợ 2 chế độ giống `AnalyzeVisualStyleJob`:
 * 1. Stateless (`writingProfileId = null`): dùng trên trang Tạo mới —
 *    KHÔNG tạo bản ghi `writing_profiles` rác trong DB; toàn bộ `dna_json`,
 *    `metrics_json`, `samples` đã chuẩn hóa và `compiled_system_prompt`
 *    được lưu vào `system_task_runs.meta_json` để FE duyệt & chỉnh sửa
 *    trước khi bấm Lưu.
 * 2. Gắn hồ sơ sẵn có (`writingProfileId !== null`): dùng khi phân tích
 *    lại 1 `WritingProfile` — đồng bộ trạng thái & kết quả về DB kèm
 *    chống race-condition (`isStaleForProfile`).
 *
 * Lỗi tạm thời (`network`, `timeout`, `rate_limit`, `provider_error`)
 * ném lại để queue worker retry; hook `failed()` chốt thất bại cuối cùng.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : ?writingProfileId, taskRunId, rawSamples[], options[].
 * - OUTPUT: void — cập nhật SystemTaskRun (và WritingProfile nếu có).
 * =====================================================================
 */
class AnalyzeWritingProfileJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Timeout mặc định 300s. */
    public int $timeout = 300;

    /** Số lượt thử mặc định = 2. */
    public int $tries = 2;

    /**
     * @param  array<int, array<string, mixed>>  $rawSamples
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public readonly ?int $writingProfileId,
        public readonly string $taskRunId,
        public readonly array $rawSamples = [],
        public readonly array $options = [],
    ) {
        $this->timeout = (int) config('writingstyle.analysis.job.timeout', 300);
        $this->tries = (int) config('writingstyle.analysis.job.tries', 2);

        $this->afterCommit();
        $this->onQueue((string) config('writingstyle.analysis.queue', 'ai-agent'));
    }

    /**
     * CHỨC NĂNG: Thực thi giải mã DNA văn phong và đồng bộ TaskCenter (+ WritingProfile).
     */
    public function handle(
        TaskTrackerContract $tracker,
        WritingStyleAnalyzerService $analyzer,
    ): void {
        if (function_exists('set_time_limit')) {
            @set_time_limit(PHP_SAPI === 'cli' ? 0 : (int) $this->timeout);
        }

        $profile = null;
        if ($this->writingProfileId !== null) {
            $profile = WritingProfile::find($this->writingProfileId);
            if ($profile === null) {
                $tracker->fail($this->taskRunId, 'writing_profile_not_found', 'Không tìm thấy hồ sơ Writing Profile.');

                return;
            }
        }

        try {
            $tracker->start($this->taskRunId);
            $tracker->progress($this->taskRunId, new TaskProgressUpdateDto(20, 'Đang chuẩn hóa bài mẫu và đo chỉ số định lượng...'));
        } catch (Throwable) {
            // Không chặn xử lý chính nếu TaskTracker cập nhật tiến độ chậm.
        }

        if ($profile !== null) {
            $profile->markAnalyzing();
        }

        $samplesInput = $this->resolveSamplesInput($profile);
        if ($samplesInput === []) {
            $code = 'samples_missing';
            $message = 'Hồ sơ chưa có bài viết mẫu nào để phân tích.';
            if ($profile !== null) {
                $this->recordProfileFailure($profile, $code, $message);
            }
            $tracker->fail($this->taskRunId, $code, $message);

            return;
        }

        try {
            try {
                $tracker->progress($this->taskRunId, new TaskProgressUpdateDto(45, 'Đang gửi mẫu văn phong cho AI Agent giải mã 7 trục DNA...'));
            } catch (Throwable) {
            }

            $channelGroupId = isset($this->options['channel_group_id']) && is_numeric($this->options['channel_group_id'])
                ? (int) $this->options['channel_group_id']
                : null;
            $userId = isset($this->options['user_id']) && is_numeric($this->options['user_id'])
                ? (int) $this->options['user_id']
                : ($profile?->created_by);

            $mergedOptions = array_merge([
                'name'         => $profile?->name,
                'content_type' => $profile?->content_type,
                'objective'    => $profile?->objective,
                'language'     => $profile?->language,
            ], $this->options);

            $out = $analyzer->analyzeSamples($samplesInput, $mergedOptions, $channelGroupId, $userId);

            try {
                $tracker->progress($this->taskRunId, new TaskProgressUpdateDto(90, 'Đang kiểm chứng bằng chứng nguyên văn và biên dịch System Prompt...'));
            } catch (Throwable) {
            }

            $dna = $out['dna']->toArray();
            $diagnostics = $out['diagnostics'];
            $diagnostics['last_task_run_id'] = $this->taskRunId;
            $diagnostics['analyzed_at'] = now()->toIso8601String();
            $metrics = $out['metrics'];
            $compiledPrompt = $out['compiled_system_prompt'];
            $warnings = $out['warnings'];

            /** @var list<array<string, mixed>> $serializedSamples */
            $serializedSamples = array_map(
                static fn (WritingSampleInputDto $dto): array => $dto->toArray(),
                $out['samples']
            );

            if ($profile !== null) {
                $freshProfile = WritingProfile::find($this->writingProfileId);
                if ($freshProfile === null || $this->isStaleForProfile($freshProfile)) {
                    $tracker->complete($this->taskRunId, [
                        'writing_profile_id' => $this->writingProfileId,
                        'skipped'            => true,
                        'reason'             => $freshProfile === null ? 'writing_profile_deleted' : 'stale_task_run',
                    ]);

                    return;
                }

                $this->persistProfileResult(
                    profile:        $freshProfile,
                    dna:            $dna,
                    metrics:        $metrics,
                    compiledPrompt: $compiledPrompt,
                    diagnostics:    $diagnostics,
                    samples:        $out['samples'],
                );
            }

            $meta = [
                'dna_json'               => $dna,
                'metrics_json'           => $metrics,
                'samples'                => $serializedSamples,
                'compiled_system_prompt' => $compiledPrompt,
                'warnings'               => $warnings,
                'analysis_meta_json'     => $diagnostics,
                'sample_count'           => count($serializedSamples),
                'total_words'            => (int) ($metrics['total_words'] ?? 0),
                'confidence'             => $dna['confidence'] ?? null,
                'model'                  => $diagnostics['model'] ?? null,
            ];

            if ($profile !== null) {
                $meta['writing_profile_id'] = $profile->id;
            }

            $tracker->complete($this->taskRunId, $meta);
        } catch (Throwable $e) {
            $transient = ['network', 'timeout', 'rate_limit', 'provider_error'];
            $code = $e instanceof AiGatewayException
                ? $e->errorCode()
                : 'analyzer_error';

            if (in_array($code, $transient, true)) {
                throw $e;
            }

            if ($profile !== null) {
                $this->recordProfileFailure($profile, $code, $e->getMessage());
            }
            $tracker->fail($this->taskRunId, $code, $e->getMessage());
        }
    }

    /**
     * CHỨC NĂNG: Hook chốt thất bại cuối cùng khi job hết lượt retry.
     */
    public function failed(?Throwable $e = null): void
    {
        $message = $e?->getMessage() ?? 'Job giải mã DNA văn phong hết lượt thử lại.';
        $code = $e instanceof AiGatewayException ? $e->errorCode() : 'job_failed';

        if ($this->writingProfileId !== null) {
            try {
                $profile = WritingProfile::find($this->writingProfileId);
                if ($profile !== null && ! in_array($profile->status, [
                    WritingProfileStatus::Failed->value,
                    WritingProfileStatus::Archived->value,
                    WritingProfileStatus::Active->value,
                ], true)) {
                    $this->recordProfileFailure($profile, $code, $message);
                }
            } catch (Throwable) {
            }
        }

        try {
            app(TaskTrackerContract::class)->fail($this->taskRunId, $code, $message);
        } catch (Throwable) {
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function resolveSamplesInput(?WritingProfile $profile): array
    {
        if ($this->rawSamples !== []) {
            return $this->rawSamples;
        }

        if ($profile === null) {
            return [];
        }

        return $profile->samples()->get()->map(static fn ($sample): array => [
            'source_type'  => $sample->source_type,
            'source_label' => $sample->source_label,
            'source_url'   => $sample->source_url,
            'raw_content'  => $sample->raw_content,
            'sort_order'   => $sample->sort_order,
        ])->all();
    }

    protected function isStaleForProfile(WritingProfile $profile): bool
    {
        if ($profile->status === WritingProfileStatus::Archived->value) {
            return true;
        }

        $meta = is_array($profile->analysis_meta_json) ? $profile->analysis_meta_json : [];
        $latestTaskId = $meta['last_task_run_id'] ?? null;

        return is_string($latestTaskId) && $latestTaskId !== '' && $latestTaskId !== $this->taskRunId;
    }

    /**
     * @param  array<string, mixed>  $dna
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>  $diagnostics
     * @param  list<WritingSampleInputDto>  $samples
     */
    protected function persistProfileResult(
        WritingProfile $profile,
        array $dna,
        array $metrics,
        string $compiledPrompt,
        array $diagnostics,
        array $samples,
    ): void {
        DB::transaction(function () use ($profile, $dna, $metrics, $compiledPrompt, $diagnostics, $samples): void {
            $profile->forceFill([
                'dna_schema_version'     => (int) ($diagnostics['schema_version'] ?? 1),
                'dna_json'               => $dna,
                'metrics_json'           => $metrics,
                'compiled_system_prompt' => $compiledPrompt,
                'analysis_meta_json'     => $diagnostics,
            ]);
            $profile->markAnalyzed();

            if ($this->rawSamples !== []) {
                $profile->samples()->delete();
                foreach ($samples as $dto) {
                    $profile->samples()->create($dto->toArray());
                }
            }
        });

        if (! empty($diagnostics['ai_run_id'])) {
            try {
                $run = AiRun::find($diagnostics['ai_run_id']);
                if ($run !== null) {
                    AiProvenance::record(
                        $profile,
                        'dna_json',
                        json_encode($dna, JSON_UNESCAPED_UNICODE),
                        $run,
                        $profile->updated_by ?? $profile->created_by,
                    );
                }
            } catch (Throwable) {
                // Provenance không chặn nghiệp vụ.
            }
        }
    }

    protected function recordProfileFailure(WritingProfile $profile, string $code, string $message): void
    {
        $meta = is_array($profile->analysis_meta_json) ? $profile->analysis_meta_json : [];
        $meta['last_task_run_id'] = $this->taskRunId;

        $profile->forceFill(['analysis_meta_json' => $meta]);
        $profile->markFailed($code, $message);
    }
}
