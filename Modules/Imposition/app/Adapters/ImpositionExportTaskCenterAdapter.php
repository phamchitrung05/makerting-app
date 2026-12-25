<?php

namespace Modules\Imposition\Adapters;

use Illuminate\Support\Str;
use Modules\TaskCenter\Adapters\BaseTaskRunAdapter;
use Modules\TaskCenter\Models\SystemTaskRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Adapter TaskCenter theo dõi tiến trình nền xuất file
 * sản xuất PDF đa Layer + `.PLT` + `.SVG` của module `Imposition`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - module() / taskType() / label() / icon() / category(): metadata hiển thị TaskCenter.
 * - formatTitle(): định dạng tiêu đề tác vụ theo mã & tên phiên bình.
 * - detailRoute(): trỏ về màn hình Bình File khi người dùng bấm xem chi tiết.
 * =====================================================================
 */
class ImpositionExportTaskCenterAdapter extends BaseTaskRunAdapter
{
    public const MODULE = 'imposition';

    public const TASK_TYPE = 'imposition.export';

    /**
     * CHỨC NĂNG: Trả mã module sở hữu tác vụ trong TaskCenter.
     * INPUT : không. OUTPUT: string ('imposition'). SIDE EFFECT: không.
     */
    public function module(): string
    {
        return self::MODULE;
    }

    /**
     * CHỨC NĂNG: Trả mã loại tác vụ xuất file bình bài.
     * INPUT : không. OUTPUT: string ('imposition.export'). SIDE EFFECT: không.
     */
    public function taskType(): string
    {
        return self::TASK_TYPE;
    }

    /**
     * CHỨC NĂNG: Trả nhãn tiếng Việt hiển thị trên Popup TaskCenter.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function label(): string
    {
        return 'Xuất file Bình bài (PDF / PLT / SVG)';
    }

    /**
     * CHỨC NĂNG: Trả icon Tabler hiển thị cho tác vụ bình file.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function icon(): string
    {
        return 'tabler-layout-grid-add';
    }

    /**
     * CHỨC NĂNG: Phân loại tác vụ nền tiêu chuẩn.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function category(): string
    {
        return self::CATEGORY_NORMAL;
    }

    /**
     * CHỨC NĂNG: Định dạng tiêu đề tiến trình từ mã và tiêu đề phiên bình.
     * INPUT : array<string, mixed> $context. OUTPUT: string. SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $context
     */
    public function formatTitle(array $context = []): string
    {
        $code = trim((string) ($context['project_code'] ?? ''));
        $title = trim((string) ($context['project_title'] ?? 'Bình file in ấn'));

        return $code !== ''
            ? Str::limit("Xuất file [{$code}] {$title}", 120, '')
            : Str::limit("Xuất file: {$title}", 120, '');
    }

    /**
     * CHỨC NĂNG: Trả route điều hướng về màn hình Bình File khi người dùng bấm mở từ TaskCenter.
     * INPUT : ?SystemTaskRun $task. OUTPUT: string|array|null. SIDE EFFECT: không.
     */
    public function detailRoute(?SystemTaskRun $task = null): string|array|null
    {
        $projectId = data_get($task?->meta, 'project_id');
        if (is_numeric($projectId) && (int) $projectId > 0) {
            return [
                'name'  => 'admin-imposition',
                'query' => ['project_id' => (int) $projectId],
            ];
        }

        return 'admin-imposition';
    }
}
