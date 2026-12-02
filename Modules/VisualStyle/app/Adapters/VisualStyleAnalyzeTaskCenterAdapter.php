<?php

namespace Modules\VisualStyle\Adapters;

use Illuminate\Support\Str;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\Models\MediaAsset;
use Modules\TaskCenter\Adapters\BaseTaskRunAdapter;
use Modules\TaskCenter\Models\SystemTaskRun;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Adapter định nghĩa tiến trình giải mã DNA ảnh
 * (`visualstyle:visual_style.analyze`) đăng ký vào TaskCenter.
 * =====================================================================
 *
 * Quy định nhãn, icon, phân nhóm AI, công thức đặt tiêu đề chuẩn
 * "Giải mã DNA ảnh — {tên}", đường dẫn về danh sách Visual Styles và
 * 4 bước thực thi chuyên biệt trên Timeline Tree.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - module()      : 'visualstyle'.
 * - taskType()    : 'visual_style.analyze'.
 * - label()       : 'Giải mã DNA ảnh'.
 * - icon()        : 'tabler-photo-spark'.
 * - category()    : CATEGORY_AI ('ai').
 * - formatTitle()    : 'Giải mã DNA ảnh — {name}'.
 * - hasImageColumn() : true (bật cột ảnh bên trái trên dialog chi tiết 3 cột).
 * - detailRoute()    : route danh sách Visual Styles.
 * - steps()          : 4 bước giải mã DNA ảnh bằng Vision AI.
 * - imagePreview()   : nạp ảnh tham chiếu nguồn từ MediaAsset cho cột bên trái.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : ngữ cảnh tạo tiến trình hoặc bản ghi SystemTaskRun.
 * - OUTPUT: metadata và cấu trúc Timeline Tree cho TaskCenter.
 * =====================================================================
 */
class VisualStyleAnalyzeTaskCenterAdapter extends BaseTaskRunAdapter
{
    public const MODULE = 'visualstyle';
    public const TASK_TYPE = 'visual_style.analyze';

    /**
     * =====================================================================
     * CHỨC NĂNG: Mã module sở hữu tiến trình.
     * =====================================================================
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function module(): string
    {
        return self::MODULE;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Mã loại tác vụ giải mã DNA ảnh.
     * =====================================================================
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function taskType(): string
    {
        return self::TASK_TYPE;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nhãn hiển thị tiếng Việt.
     * =====================================================================
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function label(): string
    {
        return 'Giải mã DNA ảnh';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Icon Tabler đại diện cho giải mã DNA ảnh.
     * =====================================================================
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function icon(): string
    {
        return 'tabler-photo-spark';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Phân loại thuộc nhóm Tiến trình AI.
     * =====================================================================
     * INPUT: không. OUTPUT: string ('ai'). SIDE EFFECT: không.
     */
    public function category(): string
    {
        return self::CATEGORY_AI;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Định dạng tiêu đề chuẩn 'Giải mã DNA ảnh — {name}'.
     * =====================================================================
     * INPUT: array $context (đọc 'name' | 'style_name' | 'subject' | 'title').
     * OUTPUT: string. SIDE EFFECT: không.
     */
    public function formatTitle(array $context = []): string
    {
        $suffix = trim((string) ($context['name'] ?? $context['style_name'] ?? $context['subject'] ?? $context['title'] ?? ''));

        if ($suffix === '') {
            return $this->label();
        }

        return 'Giải mã DNA ảnh — ' . Str::limit($suffix, 120, '');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả route màn hình danh sách Visual Styles.
     * =====================================================================
     * INPUT: ?SystemTaskRun $task. OUTPUT: string. SIDE EFFECT: không.
     */
    public function detailRoute(?SystemTaskRun $task = null): string|array|null
    {
        return 'admin-visual-style-visual-styles-list';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Bật cột ảnh bên trái trên dialog chi tiết TaskCenter.
     * =====================================================================
     * INPUT: không. OUTPUT: bool (true). SIDE EFFECT: không.
     */
    public function hasImageColumn(): bool
    {
        return true;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả ảnh tham chiếu đang được giải mã DNA cho cột bên trái.
     * =====================================================================
     * INPUT: SystemTaskRun $task. OUTPUT: array<string, mixed>|null.
     * SIDE EFFECT: đọc MediaAsset theo reference_media_id.
     */
    public function imagePreview(SystemTaskRun $task): ?array
    {
        $meta = is_array($task->meta_json) ? $task->meta_json : [];
        $mediaId = isset($meta['reference_media_id']) && is_numeric($meta['reference_media_id'])
            ? (int) $meta['reference_media_id']
            : null;

        if ($mediaId !== null && class_exists(MediaAsset::class) && class_exists(MediaItemDto::class)) {
            try {
                $asset = MediaAsset::query()->find($mediaId);
                if ($asset !== null) {
                    $dto = MediaItemDto::fromModel($asset);

                    return [
                        'title' => 'Ảnh tham chiếu giải mã',
                        'status' => 'ready',
                        'url' => $dto->url,
                        'thumb_url' => $dto->conversions['thumb'] ?? $dto->url,
                        'aspect_ratio' => null,
                        'width' => $dto->width,
                        'height' => $dto->height,
                        'mime' => $dto->mime,
                        'media_asset_id' => $dto->id,
                        'folder' => $dto->folder,
                        'provider' => null,
                        'model' => null,
                        'caption' => $dto->title,
                        'empty_text' => null,
                    ];
                }
            } catch (Throwable) {
                // Giữ fallback an toàn nếu MediaAsset không truy xuất được.
            }
        }

        return [
            'title' => 'Ảnh tham chiếu giải mã',
            'status' => 'empty',
            'url' => null,
            'thumb_url' => null,
            'aspect_ratio' => null,
            'width' => null,
            'height' => null,
            'mime' => null,
            'media_asset_id' => $mediaId,
            'folder' => null,
            'provider' => null,
            'model' => null,
            'caption' => null,
            'empty_text' => $mediaId !== null
                ? "Không tìm thấy tệp ảnh tham chiếu #{$mediaId} trong thư viện Media."
                : 'Tiến trình này chưa đính kèm ảnh tham chiếu nguồn.',
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xây dựng 4 bước chuyên biệt của quy trình Giải mã DNA ảnh.
     * =====================================================================
     * INPUT: SystemTaskRun $task. OUTPUT: array. SIDE EFFECT: không.
     */
    public function steps(SystemTaskRun $task): array
    {
        $meta = is_array($task->meta_json) ? $task->meta_json : [];
        if (! empty($meta['steps']) && is_array($meta['steps'])) {
            return array_values($meta['steps']);
        }

        $isQueued = $task->status === SystemTaskRun::STATUS_QUEUED;
        $isRunning = $task->status === SystemTaskRun::STATUS_RUNNING;
        $progress = (int) $task->progress;
        [$finishStatus, $finishSubtitle] = $this->resolveFinalizeStep($task);

        $mediaId = $meta['reference_media_id'] ?? null;
        $normalizeDone = ! $isQueued && ! $isRunning && $task->status === SystemTaskRun::STATUS_COMPLETED;
        $normalizeStatus = $normalizeDone
            ? 'done'
            : ($isRunning && $progress >= 70 ? 'processing' : 'pending');

        return [
            [
                'id' => 'source',
                'title' => 'Đọc ảnh tham chiếu nguồn',
                'subtitle' => $mediaId ? "Đã xác thực tệp ảnh tham chiếu #{$mediaId}." : 'Tiếp nhận ảnh nguồn từ thư viện Media.',
                'status' => 'done',
                'time' => $this->formatStepTime($task->created_at),
                'icon' => 'tabler-photo',
                'children' => array_values(array_filter([
                    $mediaId ? [
                        'id' => 'source-media',
                        'title' => 'Media ID',
                        'value' => '#' . $mediaId,
                        'status' => 'done',
                        'time' => $this->formatStepTime($task->created_at),
                    ] : null,
                ])),
            ],
            [
                'id' => 'execute',
                'title' => 'Phân tích thị giác (Vision AI)',
                'subtitle' => (string) ($meta['last_message'] ?? ($isQueued ? 'Đang chờ gọi mô hình Vision AI.' : 'Trích xuất ánh sáng, ống kính, bảng màu và bố cục.')),
                'status' => $isQueued ? 'pending' : ($isRunning && $progress < 70 ? 'processing' : ($task->status === SystemTaskRun::STATUS_FAILED ? 'error' : 'done')),
                'time' => $this->formatStepTime($task->started_at),
                'icon' => 'tabler-eye-spark',
                'children' => [
                    [
                        'id' => 'vision-progress',
                        'title' => 'Tiến độ phân tích',
                        'value' => "{$progress}%",
                        'status' => $this->resolveExecuteStatus($task),
                        'time' => '',
                    ],
                ],
            ],
            [
                'id' => 'normalize',
                'title' => 'Chuẩn hóa 5 phân vùng DNA & gợi ý thẻ',
                'subtitle' => 'Kiểm tra enum schema 5 nhóm nhiếp ảnh và đối chiếu danh mục/thẻ.',
                'status' => $normalizeStatus,
                'time' => $normalizeDone ? $this->formatStepTime($task->completed_at) : '—',
                'icon' => 'tabler-dna-2',
                'children' => [
                    [
                        'id' => 'normalize-pack',
                        'title' => 'Cấu trúc',
                        'value' => '5 nhóm DNA chuẩn VisualPromptPack',
                        'status' => $normalizeStatus,
                        'time' => '',
                    ],
                ],
            ],
            [
                'id' => 'finalize',
                'title' => 'Hoàn tất & đóng gói hồ sơ',
                'subtitle' => $finishSubtitle,
                'status' => $finishStatus,
                'time' => $this->formatStepTime($task->completed_at),
                'icon' => 'tabler-package',
                'children' => [
                    [
                        'id' => 'finalize-result',
                        'title' => 'Kết quả',
                        'value' => $finishSubtitle,
                        'status' => $finishStatus,
                        'time' => $this->formatStepTime($task->completed_at),
                    ],
                ],
            ],
        ];
    }
}
