<?php

namespace Modules\VisualStyle\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\VisualStyle\Actions\GenerateImageFromDnaAction;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleShot;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Job sinh ảnh thử nghiệm từ DNA trên queue `ai-media`.
 * =====================================================================
 *
 * Chạy bất đồng bộ sau commit (`afterCommit()`), đồng bộ tiến độ và kết
 * quả (`media_asset_id`, `preview_url`, `prompt_used`, `layers`) vào
 * `system_task_runs.meta_json` để Phòng thử DNA trên FE poll hiển thị.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): Gắn queue `ai-media`, timeout/tries và afterCommit().
 * - handle(): Đọc VisualStyle + Shot → gọi GenerateImageFromDnaAction → complete/fail.
 * - failed(): Chốt thất bại trên SystemTaskRun khi hết lượt retry.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : visualStyleId, taskRunId, shotId?, userVars, purpose?, userId?.
 * - OUTPUT: void — ghi kết quả hoặc lỗi vào SystemTaskRun.
 * =====================================================================
 */
class GenerateVisualStyleImageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Timeout 300s (khớp queue ai-media). */
    public int $timeout = 300;

    /** tries=2 theo config ai-media. */
    public int $tries = 2;

    /**
     * CHỨC NĂNG: Khởi tạo job sinh ảnh DNA với cấu hình queue `ai-media`.
     * INPUT: int $visualStyleId, string $taskRunId, ?int $shotId, array $userVars, ?string $purpose, ?int $userId.
     * OUTPUT: void.
     */
    public function __construct(
        public readonly int $visualStyleId,
        public readonly string $taskRunId,
        public readonly ?int $shotId = null,
        public readonly array $userVars = [],
        public readonly ?string $purpose = null,
        public readonly ?int $userId = null,
    ) {
        $this->timeout = (int) config('visualstyle.analysis.job.timeout', 300);
        $this->tries = (int) config('visualstyle.analysis.job.tries', 2);

        $this->afterCommit();
        $this->onQueue('ai-media');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chạy GenerateImageFromDnaAction và ghi kết quả vào SystemTaskRun
     * =====================================================================
     *
     * INPUT: TaskTrackerContract, GenerateImageFromDnaAction (DI container).
     * OUTPUT: void.
     * SIDE EFFECT: Gọi AI sinh ảnh, tạo MediaAsset, cập nhật SystemTaskRun.
     * =====================================================================
     */
    public function handle(
        TaskTrackerContract $tracker,
        GenerateImageFromDnaAction $action,
    ): void {
        if (function_exists('set_time_limit')) {
            @set_time_limit(PHP_SAPI === 'cli' ? 0 : (int) $this->timeout);
        }

        $style = VisualStyle::query()->find($this->visualStyleId);
        if ($style === null) {
            $tracker->fail($this->taskRunId, 'visual_style_not_found', 'Không tìm thấy hồ sơ Visual Style.');

            return;
        }

        $shot = $this->shotId !== null
            ? VisualStyleShot::query()
                ->where('visual_style_id', $style->id)
                ->whereKey($this->shotId)
                ->first()
            : null;

        try {
            $tracker->start($this->taskRunId);
        } catch (\Throwable) {
            // Không chặn sinh ảnh nếu start gặp lỗi phụ.
        }

        try {
            $out = $action->handle(
                style: $style,
                shot: $shot,
                userVars: $this->userVars,
                purpose: $this->purpose,
                userId: $this->userId,
            );

            $tracker->complete($this->taskRunId, [
                'visual_style_id' => $style->id,
                'shot_id'         => $shot?->id,
                'result'          => $out['result']->toArray(),
                'layers'          => $out['layers'],
                'model'           => $out['model'],
                'provider'        => $out['provider'],
            ]);
        } catch (\Throwable $e) {
            $transient = ['network', 'timeout', 'rate_limit', 'provider_error'];
            $code = $e instanceof \Modules\CoreAi\Exceptions\AiGatewayException
                ? $e->errorCode()
                : 'image_generation_error';

            if (in_array($code, $transient, true)) {
                throw $e;
            }

            $tracker->fail($this->taskRunId, $code, $e->getMessage());
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Hook khi job hết lượt retry mà vẫn lỗi
     * =====================================================================
     * INPUT: ?Throwable $e.
     * OUTPUT: void.
     * =====================================================================
     */
    public function failed(?\Throwable $e = null): void
    {
        $message = $e?->getMessage() ?? 'Sinh ảnh thất bại sau khi hết lượt thử lại.';

        try {
            app(TaskTrackerContract::class)->fail(
                $this->taskRunId,
                'job_failed',
                $message,
            );
        } catch (\Throwable) {
            // Không để hook failed ném lỗi phụ.
        }
    }
}
