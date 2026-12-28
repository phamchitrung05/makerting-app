<?php

namespace Modules\VisualStyle\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Services\VisualStyleAnalyzerService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Job giải mã DNA ảnh qua AiAgentStudio trên queue `ai-agent`.
 * =====================================================================
 *
 * Hỗ trợ 2 chế độ:
 * 1. Stateless (`visualStyleId = null`, có `referenceMediaId`): dùng cho
 *    trang Tạo Visual Style — KHÔNG tạo bản ghi `visual_styles` rác trong DB;
 *    kết quả `dna_json` + `analysis_meta_json` lưu vào `system_task_runs.meta_json`
 *    để FE poll. Chỉ khi người dùng bấm "Lưu hồ sơ" mới ghi bảng `visual_styles`.
 * 2. Gắn hồ sơ có sẵn (`visualStyleId !== null`): dùng khi giải mã lại 1
 *    VisualStyle đã lưu — đồng bộ `visual_styles.status` + `system_task_runs`.
 *
 * Lỗi tạm thời (network/timeout/rate_limit/provider_error) giữ trạng thái
 * đang chạy và ném lại để worker retry; hook failed() chốt thất bại cuối cùng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): gắn queue `visualstyle.analysis.queue` (mặc định `ai-agent`), timeout/tries và afterCommit().
 * - handle(): markRunning -> analyzer->analyzeMedia -> complete/fail.
 * - failed(): chốt trạng thái thất bại khi job hết lượt retry.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : ?visualStyleId, taskRunId, ?referenceMediaId.
 * - OUTPUT: void — ghi kết quả vào SystemTaskRun (và VisualStyle nếu có).
 * =====================================================================
 */
class AnalyzeVisualStyleJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Timeout 300s (khớp config/queue.php ai-agent). */
    public int $timeout = 300;

    /** tries=2 theo config visualstyle.analysis.job.tries. */
    public int $tries = 2;

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo job với ?visualStyleId, taskRunId và ?referenceMediaId
     * =====================================================================
     *
     * INPUT:
     * - ?int $visualStyleId — null nếu giải mã nháp chưa lưu DB; >0 nếu gắn style có sẵn.
     * - string $taskRunId — UUID SystemTaskRun đã tạo.
     * - ?int $referenceMediaId — media_asset_id ảnh tham chiếu (bắt buộc khi visualStyleId=null).
     *
     * OUTPUT:
     * - instance cấu hình queue/timeout/afterCommit.
     * =====================================================================
     */
    public function __construct(
        public readonly ?int $visualStyleId,
        public readonly string $taskRunId,
        public readonly ?int $referenceMediaId = null,
        public readonly ?string $designType = null,
        public readonly ?string $schemaVersion = null,
    ) {
        $this->timeout = (int) config('visualstyle.analysis.job.timeout', 300);
        $this->tries = (int) config('visualstyle.analysis.job.tries', 2);

        $this->afterCommit();
        $this->onQueue((string) config('visualstyle.analysis.queue', 'ai-agent'));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chạy Vision Analyzer và đồng bộ SystemTaskRun (+ VisualStyle nếu có)
     * =====================================================================
     *
     * INPUT: TaskTrackerContract + VisualStyleAnalyzerService (DI container).
     * OUTPUT: void.
     * =====================================================================
     */
    public function handle(
        TaskTrackerContract $tracker,
        VisualStyleAnalyzerService $analyzer,
    ): void {
        if (function_exists('set_time_limit')) {
            @set_time_limit(PHP_SAPI === 'cli' ? 0 : (int) $this->timeout);
        }

        $style = null;
        if ($this->visualStyleId !== null) {
            $style = VisualStyle::find($this->visualStyleId);
            if ($style === null) {
                $tracker->fail($this->taskRunId, 'visual_style_not_found', 'Không tìm thấy Visual Style');

                return;
            }
        }

        try {
            $tracker->start($this->taskRunId);
        } catch (\Throwable) {
            // start chỉ là cập nhật status; job chạy bình thường.
        }

        if ($style !== null) {
            $style->markAnalyzing();
        }

        $mediaAssetId = $this->referenceMediaId ?? $style?->reference_media_id;
        if (empty($mediaAssetId)) {
            $code = 'reference_media_missing';
            $message = 'Visual Style chưa gắn ảnh tham chiếu';
            if ($style !== null) {
                $this->recordStyleFailure($style, $code, $message, null);
            }
            $tracker->fail($this->taskRunId, $code, $message);

            return;
        }

        try {
            $useV2 = $this->schemaVersion === '2.0' || $this->designType !== null;
            if ($useV2) {
                $out = $analyzer->analyzeMediaV2((int) $mediaAssetId, $this->designType, null);
                $dna = is_array($out['dna'] ?? null) ? $out['dna'] : [];
                $diagnostics = is_array($out['diagnostics'] ?? null) ? $out['diagnostics'] : [];
                $resolvedSchema = '2.0';
            } else {
                $out = $analyzer->analyzeMedia((int) $mediaAssetId, null);
                $dna = $out['dna']->toArray();
                $diagnostics = $out['diagnostics'];
                $resolvedSchema = '1.0';
            }

            if ($style !== null) {
                $freshStyle = VisualStyle::find($this->visualStyleId);
                if ($freshStyle === null || $this->isStaleForStyle($freshStyle, (int) $mediaAssetId)) {
                    $tracker->complete($this->taskRunId, [
                        'visual_style_id'    => $this->visualStyleId,
                        'reference_media_id' => (int) $mediaAssetId,
                        'skipped'            => true,
                        'reason'             => $freshStyle === null ? 'visual_style_deleted' : 'stale_reference_media',
                    ]);

                    return;
                }

                $diagnostics['last_task_run_id'] = $this->taskRunId;

                $fillData = [
                    'dna_json'           => $dna,
                    'schema_version'     => $resolvedSchema,
                    'analysis_meta_json' => $diagnostics,
                ];
                if ($this->designType !== null) {
                    $fillData['design_type'] = $this->designType;
                }

                $freshStyle->forceFill($fillData);
                $freshStyle->markAnalyzed();

                if (! empty($diagnostics['ai_run_id']) && $freshStyle->dna_json !== null) {
                    try {
                        $run = \Modules\CoreAi\Models\AiRun::find($diagnostics['ai_run_id']);
                        if ($run !== null) {
                            \Modules\CoreAi\Models\AiProvenance::record(
                                $freshStyle,
                                'dna_json',
                                json_encode($dna),
                                $run,
                                $freshStyle->created_by,
                            );
                        }
                    } catch (\Throwable) {
                        // Provenance không chặn nghiệp vụ.
                    }
                }
            }

            $meta = [
                'reference_media_id' => (int) $mediaAssetId,
                'dna_json'           => $dna,
                'analysis_meta_json' => $diagnostics,
                'confidence'         => $dna['confidence'] ?? null,
                'model'              => $diagnostics['model'] ?? null,
            ];

            if ($style !== null) {
                $meta['visual_style_id'] = $style->id;
            }

            $tracker->complete($this->taskRunId, $meta);
        } catch (\Throwable $e) {
            $transient = [
                'network',
                'timeout',
                'rate_limit',
                'provider_error',
            ];
            $code = $e instanceof \Modules\CoreAi\Exceptions\AiGatewayException
                ? $e->errorCode()
                : 'analyzer_error';

            if (in_array($code, $transient, true)) {
                throw $e;
            }

            if ($style !== null) {
                $this->recordStyleFailure($style, $code, $e->getMessage(), (int) $mediaAssetId);
            }
            $tracker->fail($this->taskRunId, $code, $e->getMessage());
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Hook khi job hết lượt retry ($tries) mà vẫn lỗi
     * =====================================================================
     * INPUT: ?Throwable $e.
     * OUTPUT: void.
     * =====================================================================
     */
    public function failed(?\Throwable $e = null): void
    {
        $message = $e?->getMessage() ?? 'Job hết lượt retry';
        $code = $e instanceof \Modules\CoreAi\Exceptions\AiGatewayException
            ? $e->errorCode()
            : 'job_failed';

        if ($this->visualStyleId !== null) {
            try {
                $style = VisualStyle::find($this->visualStyleId);

                if ($style !== null && ! in_array($style->status, ['failed', 'archived', 'active'], true)) {
                    $this->recordStyleFailure($style, $code, $message, $this->referenceMediaId);
                }
            } catch (\Throwable) {
                // nuốt — vẫn phải cố fail taskRun bên dưới.
            }
        }

        try {
            app(\Modules\TaskCenter\Contracts\TaskTrackerContract::class)->fail(
                $this->taskRunId,
                'job_failed',
                $message,
            );
        } catch (\Throwable) {
            // nuốt — không để hook failed gây thêm lỗi.
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra job hiện tại có bị lạc hậu so với hồ sơ mới nhất không
     * =====================================================================
     * Chặn race condition: nếu ảnh tham chiếu đã đổi hoặc có task run mới hơn
     * đang chạy (hoặc hồ sơ đã archived), job cũ không được ghi đè kết quả.
     *
     * INPUT: VisualStyle $style, ?int $mediaAssetId.
     * OUTPUT: bool — true nếu job đã lạc hậu và cần bỏ qua ghi vào visual_styles.
     * =====================================================================
     */
    protected function isStaleForStyle(VisualStyle $style, ?int $mediaAssetId): bool
    {
        if ($style->status === 'archived') {
            return true;
        }

        if ($mediaAssetId !== null && $style->reference_media_id !== null && (int) $style->reference_media_id !== $mediaAssetId) {
            return true;
        }

        $activeRunId = is_array($style->analysis_meta_json)
            ? ($style->analysis_meta_json['active_task_run_id'] ?? null)
            : null;

        if (is_string($activeRunId) && $activeRunId !== '' && $activeRunId !== $this->taskRunId) {
            return true;
        }

        return false;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Ghi lý do lỗi thật vào visual_styles.analysis_meta_json và đánh dấu failed
     * =====================================================================
     * INPUT: VisualStyle $style, string $code, string $message, ?int $expectedMediaId.
     * OUTPUT: void.
     * =====================================================================
     */
    protected function recordStyleFailure(VisualStyle $style, string $code, string $message, ?int $expectedMediaId): void
    {
        $fresh = VisualStyle::find($style->id);
        if ($fresh === null || $this->isStaleForStyle($fresh, $expectedMediaId)) {
            return;
        }

        $meta = is_array($fresh->analysis_meta_json) ? $fresh->analysis_meta_json : [];
        unset($meta['active_task_run_id']);
        $meta['last_error_code'] = $code;
        $meta['last_error'] = $message;
        $meta['last_failed_at'] = now()->toIso8601String();
        $meta['last_task_run_id'] = $this->taskRunId;

        $fresh->forceFill(['analysis_meta_json' => $meta]);
        $fresh->markFailed();
    }
}
