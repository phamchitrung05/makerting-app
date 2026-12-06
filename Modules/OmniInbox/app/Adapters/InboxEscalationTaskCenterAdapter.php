<?php

namespace Modules\OmniInbox\Adapters;

use Illuminate\Support\Str;
use Modules\TaskCenter\Adapters\BaseTaskRunAdapter;
use Modules\TaskCenter\Models\SystemTaskRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Adapter TaskCenter ghi nhận cảnh báo khi AI Agent
 * chuyển giao hội thoại OmniInbox cho nhân viên thật xử lý.
 * =====================================================================
 *
 * Được gọi gián tiếp qua `EscalateToStaffTool` và đăng ký tại
 * `RegisterTaskCenter` để nhân viên theo dõi các hội thoại cần can thiệp gấp.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - module(): trả mã module 'omniinbox'.
 * - taskType(): trả mã tác vụ 'inbox.escalate_to_staff'.
 * - label(): trả nhãn tiếng Việt của cảnh báo chuyển giao.
 * - icon(): trả icon Tabler cảnh báo chuông.
 * - category(): trả danh mục tác vụ thường (`CATEGORY_NORMAL`).
 * - formatTitle(array $context): ghép tên khách hàng & lý do cần hỗ trợ.
 * - detailRoute(?SystemTaskRun $task): trả route về trang Live Chat.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : mảng `$context` (chứa `customer_name`, `reason`) và `SystemTaskRun`.
 * - OUTPUT: metadata hiển thị cho TaskCenter và điều hướng Live Chat.
 * =====================================================================
 */
class InboxEscalationTaskCenterAdapter extends BaseTaskRunAdapter
{
    public const MODULE = 'omniinbox';
    public const TASK_TYPE = 'inbox.escalate_to_staff';

    /**
     * CHỨC NĂNG: Trả về mã định danh module sở hữu adapter.
     * INPUT: không. OUTPUT: string ('omniinbox').
     */
    public function module(): string
    {
        return self::MODULE;
    }

    /**
     * CHỨC NĂNG: Trả về mã loại tác vụ chuyển giao nhân viên.
     * INPUT: không. OUTPUT: string ('inbox.escalate_to_staff').
     */
    public function taskType(): string
    {
        return self::TASK_TYPE;
    }

    /**
     * CHỨC NĂNG: Trả về nhãn tiếng Việt hiển thị trên danh sách TaskCenter.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return 'Khách Inbox cần nhân viên hỗ trợ';
    }

    /**
     * CHỨC NĂNG: Trả về icon Tabler hiển thị cảnh báo chuyển giao.
     * INPUT: không. OUTPUT: string ('tabler-bell-ringing').
     */
    public function icon(): string
    {
        return 'tabler-bell-ringing';
    }

    /**
     * CHỨC NĂNG: Trả về nhóm danh mục tác vụ thường của TaskCenter.
     * INPUT: không. OUTPUT: string (self::CATEGORY_NORMAL).
     */
    public function category(): string
    {
        return self::CATEGORY_NORMAL;
    }

    /**
     * CHỨC NĂNG: Định dạng tiêu đề cảnh báo từ tên khách hàng và lý do chuyển giao.
     * INPUT: array<string, mixed> $context (`customer_name`, `reason`).
     * OUTPUT: string tiêu đề giới hạn tối đa 120 ký tự.
     */
    public function formatTitle(array $context = []): string
    {
        $customer = trim((string) ($context['customer_name'] ?? 'Khách hàng'));
        $reason = trim((string) ($context['reason'] ?? ''));

        return $reason !== ''
            ? Str::limit("Cần hỗ trợ: {$customer} — {$reason}", 120, '')
            : "Cần hỗ trợ: {$customer}";
    }

    /**
     * CHỨC NĂNG: Trả về tên route trang Live Chat để nhân viên mở hội thoại xử lý.
     * INPUT: ?SystemTaskRun $task. OUTPUT: string ('admin-omni-inbox-conversations').
     */
    public function detailRoute(?SystemTaskRun $task = null): string|array|null
    {
        return 'admin-omni-inbox-conversations';
    }
}
