<?php

namespace Modules\VisualStyle\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\VisualStyle\Http\Requests\GenerateDnaImageRequest;
use Modules\VisualStyle\Jobs\GenerateVisualStyleImageJob;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleShot;
use Modules\VisualStyle\Services\VisualPromptBuilder;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller Phòng thử DNA — xem trước Prompt 7 lớp & sinh ảnh thử.
 * =====================================================================
 *
 * Cung cấp 3 endpoint cho Phòng thử DNA:
 * - POST /v1/admin/visual-style/styles/{visual_style}/preview-prompt -> 200 OK (đồng bộ, không gọi AI)
 * - POST /v1/admin/visual-style/styles/{visual_style}/generate       -> 202 Accepted (queue ai-media)
 * - GET  /v1/admin/visual-style/styles/generations/{taskRun}         -> 200 OK (poll kết quả sinh ảnh)
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): Tiêm VisualPromptBuilder và TaskTrackerContract.
 * - previewPrompt(): Biên dịch prompt 7 lớp tức thì cho chủ thể/định dạng thử nghiệm.
 * - store(): Tạo SystemTaskRun + dispatch GenerateVisualStyleImageJob trên queue ai-media.
 * - show(): Đọc trạng thái & kết quả ảnh đã sinh từ SystemTaskRun.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : GenerateDnaImageRequest, VisualStyle, hoặc UUID taskRun.
 * - OUTPUT: BaseResponse::success (200) hoặc BaseResponse::accepted (202).
 * =====================================================================
 */
class VisualStyleGenerateController extends Controller
{
    /**
     * CHỨC NĂNG: Khởi tạo controller với VisualPromptBuilder và TaskTrackerContract.
     * INPUT: VisualPromptBuilder, TaskTrackerContract. OUTPUT: void.
     */
    public function __construct(
        protected readonly VisualPromptBuilder $promptBuilder,
        protected readonly TaskTrackerContract $tracker,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Biên dịch trước Prompt 7 lớp cho Phòng thử DNA (không tốn AI)
     * =====================================================================
     *
     * INPUT: GenerateDnaImageRequest $request, VisualStyle $visual_style.
     * OUTPUT: \Illuminate\Http\JsonResponse 200 gồm prompt, negative_prompt, aspect_ratio, layers.
     * SIDE EFFECT: Chỉ đọc DB; không ghi visual_styles và không gọi AI.
     * =====================================================================
     */
    public function previewPrompt(GenerateDnaImageRequest $request, VisualStyle $visual_style)
    {
        $data = $request->validated();
        $visual_style->loadMissing(['categories', 'tags']);

        $shot = ! empty($data['shot_id'])
            ? VisualStyleShot::query()
                ->where('visual_style_id', $visual_style->id)
                ->whereKey((int) $data['shot_id'])
                ->first()
            : null;

        $compiled = $this->promptBuilder->build(
            style: $visual_style,
            shot: $shot,
            userVars: [
                'subject'      => $data['subject'],
                'instructions' => $data['instructions'] ?? '',
                'aspect_ratio' => $data['aspect_ratio'] ?? '',
            ],
            purpose: $data['purpose'] ?? null,
            persistPreview: false,
        );

        return BaseResponse::success([
            'prompt'              => $compiled->prompt,
            'negative_prompt'     => $compiled->negativePrompt,
            'aspect_ratio'        => $compiled->aspectRatio,
            'layers'              => $compiled->layers,
            'has_reference_image' => $compiled->referenceImages !== [],
        ], 'Biên dịch Prompt 7 lớp thành công');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tiếp nhận yêu cầu sinh ảnh thử từ DNA và đẩy lên queue `ai-media`
     * =====================================================================
     *
     * INPUT: GenerateDnaImageRequest $request, VisualStyle $visual_style.
     * OUTPUT: \Illuminate\Http\JsonResponse 202 gồm task_run_id và status.
     * SIDE EFFECT: Tạo SystemTaskRun và dispatch GenerateVisualStyleImageJob sau commit.
     * =====================================================================
     */
    public function store(GenerateDnaImageRequest $request, VisualStyle $visual_style)
    {
        $data = $request->validated();
        $userId = $request->user()?->id;
        $shotId = ! empty($data['shot_id']) ? (int) $data['shot_id'] : null;

        $taskRun = DB::transaction(function () use ($visual_style, $data, $shotId, $userId): SystemTaskRun {
            $taskRun = $this->tracker->create(new CreateTaskRunDto(
                dedupeKey: sprintf('vs-generate:%d:%s', $visual_style->id, Str::uuid()->toString()),
                module: 'visualstyle',
                taskType: 'visual_style.generate',
                title: 'Sinh ảnh thử DNA — ' . Str::limit($visual_style->name, 100, ''),
                taskableType: VisualStyle::class,
                taskableId: (string) $visual_style->id,
                initiatedBy: $userId,
                meta: array_filter([
                    'visual_style_id' => $visual_style->id,
                    'shot_id'         => $shotId,
                    'subject'         => trim((string) $data['subject']),
                ], static fn ($v) => $v !== null && $v !== ''),
            ));

            GenerateVisualStyleImageJob::dispatch(
                visualStyleId: $visual_style->id,
                taskRunId: $taskRun->id,
                shotId: $shotId,
                userVars: [
                    'subject'      => trim((string) $data['subject']),
                    'instructions' => trim((string) ($data['instructions'] ?? '')),
                    'aspect_ratio' => trim((string) ($data['aspect_ratio'] ?? '')),
                ],
                purpose: $data['purpose'] ?? null,
                userId: $userId,
            );

            return $taskRun;
        });

        return BaseResponse::accepted([
            'task_run_id'     => $taskRun->id,
            'visual_style_id' => $visual_style->id,
            'status'          => $taskRun->status,
        ], 'Đã đưa yêu cầu sinh ảnh thử vào hàng đợi xử lý nền');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đọc trạng thái & kết quả ảnh đã sinh theo task_run_id (FE poll)
     * =====================================================================
     *
     * INPUT: string $taskRun UUID của SystemTaskRun.
     * OUTPUT: \Illuminate\Http\JsonResponse 200 hoặc 404.
     * =====================================================================
     */
    public function show(string $taskRun)
    {
        $run = SystemTaskRun::query()
            ->whereKey($taskRun)
            ->where('module', 'visualstyle')
            ->where('task_type', 'visual_style.generate')
            ->first();

        if ($run === null) {
            return BaseResponse::error('Không tìm thấy phiên sinh ảnh thử DNA.', 404);
        }

        $meta = is_array($run->meta_json) ? $run->meta_json : [];

        return BaseResponse::success([
            'task_run_id'     => $run->id,
            'status'          => $run->status,
            'progress'        => (int) $run->progress,
            'visual_style_id' => isset($meta['visual_style_id']) ? (int) $meta['visual_style_id'] : null,
            'result'          => is_array($meta['result'] ?? null) ? $meta['result'] : null,
            'layers'          => is_array($meta['layers'] ?? null) ? $meta['layers'] : null,
            'model'           => $meta['model'] ?? null,
            'provider'        => $meta['provider'] ?? null,
            'error_code'      => $run->error_code,
            'error_message'   => $run->error_message,
            'completed_at'    => $run->completed_at?->toIso8601String(),
        ], 'Lấy trạng thái sinh ảnh thử thành công');
    }
}
