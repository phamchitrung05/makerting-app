<?php

namespace Modules\VisualStyle\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Media\Models\MediaAsset;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Http\Requests\AnalyzeImageRequest;
use Modules\VisualStyle\Http\Resources\VisualStyleResource;
use Modules\VisualStyle\Jobs\AnalyzeVisualStyleJob;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Adapters\VisualStyleAnalyzeTaskCenterAdapter;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Endpoint giải mã DNA từ ảnh tham chiếu (202) & poll kết quả.
 * =====================================================================
 *
 * Cung cấp 2 API bất đồng bộ:
 * - POST /v1/admin/visual-style/styles/analyze            -> 202 Accepted
 * - GET  /v1/admin/visual-style/styles/analyses/{taskRun} -> 200 OK
 *
 * Trên trang Tạo mới (không gửi `style_id`): KHÔNG ghi bản ghi vào bảng
 * `visual_styles` — chỉ tạo `SystemTaskRun` và đẩy `AnalyzeVisualStyleJob`
 * ở chế độ stateless. Khi người dùng bấm "Lưu hồ sơ", `POST /styles` mới
 * ghi bản ghi `visual_styles` vào DB (tránh sinh bản ghi rác chưa lưu).
 *
 * Khi gửi kèm `style_id` (trang Chỉnh sửa): tái giải mã trên hồ sơ đã lưu.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): Tiêm TaskTrackerContract.
 * - store(): Validate → tạo SystemTaskRun (+ cập nhật style nếu có style_id) → dispatch job → 202.
 * - show(): Đọc trạng thái & kết quả DNA từ SystemTaskRun cho FE poll.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : AnalyzeImageRequest hoặc UUID taskRun.
 * - OUTPUT: 202 BaseResponse::accepted hoặc 200 BaseResponse::success.
 * =====================================================================
 */
class ImageDnaAnalyzeController extends Controller
{
    /**
     * CHỨC NĂNG: Khởi tạo controller với TaskTrackerContract.
     * INPUT: TaskTrackerContract $tracker. OUTPUT: void.
     */
    public function __construct(
        protected readonly TaskTrackerContract $tracker,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Tiếp nhận ảnh tham chiếu, tạo task run và đẩy job giải mã
     * =====================================================================
     *
     * INPUT:
     * - AnalyzeImageRequest $request
     *
     * OUTPUT:
     * - \Illuminate\Http\JsonResponse: 202 BaseResponse::accepted
     *
     * SIDE EFFECT:
     * - Không tạo `visual_styles` nếu không truyền `style_id`.
     * - Tạo SystemTaskRun + đẩy AnalyzeVisualStyleJob lên queue `ai-agent`.
     *
     * EXCEPTION/TRANSACTION:
     * - ValidationException (422) nếu style_id đã archived.
     * - Chạy trong DB::transaction.
     * =====================================================================
     */
    public function store(AnalyzeImageRequest $request)
    {
        $data = $request->validated();
        $userId = $request->user()?->id;

        /** @var MediaAsset $asset */
        $asset = MediaAsset::query()->findOrFail((int) $data['reference_media_id']);
        $styleId = isset($data['style_id']) ? (int) $data['style_id'] : null;

        $result = DB::transaction(function () use ($data, $asset, $userId, $styleId): array {
            $style = null;

            if ($styleId !== null) {
                /** @var VisualStyle $style */
                $style = VisualStyle::query()->whereKey($styleId)->lockForUpdate()->firstOrFail();

                if ($style->status === VisualStyleStatus::Archived->value) {
                    throw ValidationException::withMessages([
                        'style_id' => ['Không thể giải mã lại hồ sơ Visual Style đang lưu trữ.'],
                    ]);
                }

                if ($style->status === VisualStyleStatus::Analyzing->value) {
                    throw ValidationException::withMessages([
                        'style_id' => ['Hồ sơ Visual Style đang được giải mã DNA. Vui lòng đợi hoàn tất trước khi chạy lại.'],
                    ]);
                }

                $meta = is_array($style->analysis_meta_json) ? $style->analysis_meta_json : [];
                unset($meta['last_error'], $meta['last_error_code'], $meta['last_failed_at']);

                $updates = [
                    'reference_media_id' => $asset->id,
                    'status'             => VisualStyleStatus::Analyzing->value,
                    'analysis_meta_json' => $meta !== [] ? $meta : null,
                    'updated_by'         => $userId,
                ];

                if (! empty(trim((string) ($data['name'] ?? '')))) {
                    $updates['name'] = trim((string) $data['name']);
                }
                if (array_key_exists('description', $data)) {
                    $updates['description'] = $data['description'];
                }

                $style->fill($updates);
                $style->save();

                if (! empty($data['slug'])) {
                    $style->syncSlugNow($data['slug']);
                }

                $style->syncMedia([$asset->id], 'reference');
            }

            $titleSuffix = $style?->name
                ?: (trim((string) ($data['name'] ?? '')) ?: ($asset->title ?: ('Ảnh #' . $asset->id)));

            $title = app(TaskRunAdapterRegistry::class)->formatTitle(
                VisualStyleAnalyzeTaskCenterAdapter::MODULE,
                VisualStyleAnalyzeTaskCenterAdapter::TASK_TYPE,
                ['name' => $titleSuffix],
            ) ?? ('Giải mã DNA ảnh — ' . Str::limit($titleSuffix, 120, ''));

            $taskRun = $this->tracker->create(new CreateTaskRunDto(
                dedupeKey: sprintf('vs-analyze:%s:%d:%s', $style?->id ?? 'draft', $asset->id, Str::uuid()->toString()),
                module: VisualStyleAnalyzeTaskCenterAdapter::MODULE,
                taskType: VisualStyleAnalyzeTaskCenterAdapter::TASK_TYPE,
                title: $title,
                channelGroupId: isset($data['channel_group_id']) ? (string) $data['channel_group_id'] : null,
                taskableType: $style !== null ? VisualStyle::class : MediaAsset::class,
                taskableId: (string) ($style?->id ?? $asset->id),
                initiatedBy: $userId,
                meta: array_filter([
                    'visual_style_id'    => $style?->id,
                    'reference_media_id' => $asset->id,
                ], static fn ($v) => $v !== null),
            ));

            if ($style !== null) {
                $styleMeta = is_array($style->analysis_meta_json) ? $style->analysis_meta_json : [];
                $styleMeta['active_task_run_id'] = $taskRun->id;
                $style->forceFill(['analysis_meta_json' => $styleMeta])->save();
            }

            $designType = isset($data['design_type']) ? (string) $data['design_type'] : ($style?->design_type ?: null);
            $schemaVersion = isset($data['schema_version']) ? (string) $data['schema_version'] : null;

            AnalyzeVisualStyleJob::dispatch($style?->id, $taskRun->id, $asset->id, $designType, $schemaVersion);

            return [
                'style'   => $style?->fresh(['referenceMedia', 'categories', 'tags', 'shots']),
                'taskRun' => $taskRun,
            ];
        });

        /** @var ?VisualStyle $style */
        $style = $result['style'];
        $taskRun = $result['taskRun'];

        $payload = [
            'task_run_id'        => $taskRun->id,
            'status'             => $style !== null ? $style->status : $taskRun->status,
            'reference_media_id' => $asset->id,
        ];

        if ($style !== null) {
            $payload['style_id'] = $style->id;
            $payload['style'] = (new VisualStyleResource($style))->resolve($request);
        }

        return BaseResponse::accepted($payload, 'Đã tiếp nhận yêu cầu giải mã DNA ảnh');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đọc trạng thái và kết quả DNA của 1 phiên giải mã (FE poll)
     * =====================================================================
     *
     * INPUT:
     * - string $taskRun: UUID của SystemTaskRun thuộc module visualstyle.
     *
     * OUTPUT:
     * - \Illuminate\Http\JsonResponse: 200 BaseResponse::success hoặc 404.
     * =====================================================================
     */
    public function show(string $taskRun)
    {
        $run = SystemTaskRun::query()
            ->whereKey($taskRun)
            ->where('module', 'visualstyle')
            ->where('task_type', 'visual_style.analyze')
            ->first();

        if ($run === null) {
            return BaseResponse::error('Không tìm thấy phiên giải mã DNA ảnh.', 404);
        }

        $meta = is_array($run->meta_json) ? $run->meta_json : [];

        return BaseResponse::success([
            'task_run_id'        => $run->id,
            'status'             => $run->status,
            'progress'           => (int) $run->progress,
            'reference_media_id' => isset($meta['reference_media_id']) ? (int) $meta['reference_media_id'] : null,
            'visual_style_id'    => isset($meta['visual_style_id']) ? (int) $meta['visual_style_id'] : null,
            'dna_json'           => is_array($meta['dna_json'] ?? null) ? $meta['dna_json'] : null,
            'analysis_meta_json' => is_array($meta['analysis_meta_json'] ?? null) ? $meta['analysis_meta_json'] : null,
            'error_code'         => $run->error_code,
            'error_message'      => $run->error_message,
            'completed_at'       => $run->completed_at?->toIso8601String(),
        ], 'Lấy trạng thái giải mã DNA ảnh thành công');
    }
}
