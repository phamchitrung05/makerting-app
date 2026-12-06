<?php

namespace Modules\OmniInbox\Adapters;

use Illuminate\Support\Str;
use Modules\TaskCenter\Adapters\BaseTaskRunAdapter;
use Modules\TaskCenter\Models\SystemTaskRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Adapter TaskCenter theo dõi tiến trình AI tạo ảnh
 * mockup / tư vấn hình ảnh trực tiếp trong hội thoại OmniInbox.
 * =====================================================================
 *
 * Được đăng ký vào TaskCenter qua `RegisterTaskCenter` để hiển thị tiến
 * trình chạy AI sinh ảnh mockup ở popup TaskCenter và điều hướng về
 * màn hình Live Chat khi bấm xem chi tiết.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - module(): trả mã module 'omniinbox'.
 * - taskType(): trả định danh loại tác vụ 'inbox.design_mockup'.
 * - label(): trả nhãn tiếng Việt hiển thị trên UI TaskCenter.
 * - icon(): trả icon Tabler đại diện cho tác vụ sinh ảnh tư vấn.
 * - category(): trả nhóm danh mục AI của tác vụ.
 * - formatTitle(array $context): tạo tiêu đề tác vụ theo tên khách hàng.
 * - detailRoute(?SystemTaskRun $task): trả route điều hướng tới Live Chat.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : mảng `$context` (chứa `customer_name` / `name`) và model `SystemTaskRun`.
 * - OUTPUT: metadata hiển thị (module, type, label, icon, title, route) cho TaskCenter.
 * =====================================================================
 */
class InboxDesignMockupTaskCenterAdapter extends BaseTaskRunAdapter
{
    public const MODULE = 'omniinbox';
    public const TASK_TYPE = 'inbox.design_mockup';

    /**
     * CHỨC NĂNG: Trả về mã định danh module sở hữu adapter.
     * INPUT: không. OUTPUT: string ('omniinbox').
     */
    public function module(): string
    {
        return self::MODULE;
    }

    /**
     * CHỨC NĂNG: Trả về mã loại tác vụ sinh ảnh mockup OmniInbox.
     * INPUT: không. OUTPUT: string ('inbox.design_mockup').
     */
    public function taskType(): string
    {
        return self::TASK_TYPE;
    }

    /**
     * CHỨC NĂNG: Trả về nhãn hiển thị tiếng Việt cho tác vụ.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return 'Sinh ảnh mockup tư vấn Inbox';
    }

    /**
     * CHỨC NĂNG: Trả về tên icon Tabler hiển thị trên TaskCenter.
     * INPUT: không. OUTPUT: string ('tabler-photo-spark').
     */
    public function icon(): string
    {
        return 'tabler-photo-spark';
    }

    /**
     * CHỨC NĂNG: Trả về danh mục phân loại tác vụ AI.
     * INPUT: không. OUTPUT: string (self::CATEGORY_AI).
     */
    public function category(): string
    {
        return self::CATEGORY_AI;
    }

    /**
     * CHỨC NĂNG: Định dạng tiêu đề hiển thị cho lượt chạy sinh ảnh dựa vào tên khách.
     * INPUT: array<string, mixed> $context (tùy chọn `customer_name` hoặc `name`).
     * OUTPUT: string tiêu đề giới hạn tối đa 90 ký tự hậu tố.
     */
    public function formatTitle(array $context = []): string
    {
        $suffix = trim((string) ($context['customer_name'] ?? $context['name'] ?? ''));

        return $suffix === ''
            ? $this->label()
            : 'Ảnh tư vấn Inbox — ' . Str::limit($suffix, 90, '');
    }

    /**
     * CHỨC NĂNG: Trả về tên route trang Live Chat để người dùng bấm xem chi tiết.
     * INPUT: ?SystemTaskRun $task. OUTPUT: string ('admin-omni-inbox-conversations').
     */
    public function detailRoute(?SystemTaskRun $task = null): string|array|null
    {
        return 'admin-omni-inbox-conversations';
    }
}
