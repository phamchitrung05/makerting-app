<?php

namespace Modules\OmniInbox\Adapters;

use Illuminate\Support\Str;
use Modules\OmniInbox\Ai\Learning\ConversationLearningService;
use Modules\TaskCenter\Adapters\BaseTaskRunAdapter;
use Modules\TaskCenter\Contracts\RetryableTaskAdapterContract;
use Modules\TaskCenter\Contracts\TaskRunAdapterContract;
use Modules\TaskCenter\Models\SystemTaskRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Adapter TaskCenter quản lý hàng đợi **AI Tự Học** của
 * module OmniInbox (`InboxLearningTaskCenterAdapter`).
 * =====================================================================
 *
 * Đăng ký vào `TaskCenter` thông qua `RegisterTaskCenter` với:
 * - `category = CATEGORY_AI_LEARNING` (`ai_learning`) → hiển thị ở tab
 *   thứ 3 **AI Tự Học** trong `SystemTaskQueueDialog` (tự ẩn khi `completed`,
 *   giữ nguyên các job `failed` qua ngày cho tới khi retry thành công).
 * - Cài đặt `RetryableTaskAdapterContract::retry()` cho phép người dùng bấm
 *   nút **Thử lại** trực tiếp trên popup tiến trình.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - module() / taskType() / label() / icon() / category(): metadata hiển thị.
 * - formatTitle(): dựng tiêu đề theo tên khách & nguồn học.
 * - detailRoute(): điều hướng về màn hình Live Chat OmniInbox.
 * - retry(): ủy quyền `ConversationLearningService::retryTaskRun()`.
 * =====================================================================
 */
class InboxLearningTaskCenterAdapter extends BaseTaskRunAdapter implements RetryableTaskAdapterContract
{
    public const MODULE = 'omniinbox';
    public const TASK_TYPE = 'inbox.ai_learning';

    public function module(): string
    {
        return self::MODULE;
    }

    public function taskType(): string
    {
        return self::TASK_TYPE;
    }

    public function label(): string
    {
        return 'AI Tự Học từ hội thoại';
    }

    public function icon(): string
    {
        return 'tabler-brain';
    }

    public function category(): string
    {
        return TaskRunAdapterContract::CATEGORY_AI_LEARNING;
    }

    public function formatTitle(array $context = []): string
    {
        $customer = trim((string) ($context['customer_name'] ?? ''));
        $source = trim((string) ($context['source_label'] ?? ''));

        if ($customer === '') {
            return $this->label();
        }

        $title = 'AI Tự Học — ' . Str::limit($customer, 60, '');

        return $source !== '' ? "{$title} ({$source})" : $title;
    }

    public function detailRoute(?SystemTaskRun $task = null): string|array|null
    {
        return 'admin-omni-inbox-chat';
    }

    /**
     * CHỨC NĂNG: Đưa tác vụ tự học bị lỗi quay lại hàng đợi chạy ngay lập tức.
     * INPUT: SystemTaskRun $taskRun. OUTPUT: SystemTaskRun.
     */
    public function retry(SystemTaskRun $taskRun): SystemTaskRun
    {
        return app(ConversationLearningService::class)->retryTaskRun($taskRun);
    }
}
