<?php

namespace Modules\TaskCenter\Contracts;

use Modules\TaskCenter\Models\SystemTaskRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng bổ sung cho Adapter hỗ trợ chạy lại thủ công
 * (`retry`) một `SystemTaskRun` đang ở trạng thái `failed`.
 * =====================================================================
 *
 * Module sở hữu tác vụ (vd: `InboxLearningTaskCenterAdapter` của OmniInbox)
 * cài đặt thêm interface này để `TaskRunController::retry()` có thể bấm
 * "Thử lại" ngay trên popup `SystemTaskQueueDialog` mà không phụ thuộc cứng
 * vào Job cụ thể của module đó.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - retry(SystemTaskRun $taskRun): đưa bản ghi task về `queued` và dispatch lại Job.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : SystemTaskRun đang ở trạng thái `failed`.
 * - OUTPUT: SystemTaskRun sau khi đã reset sang `queued` và xếp hàng chạy lại.
 * =====================================================================
 */
interface RetryableTaskAdapterContract
{
    /**
     * CHỨC NĂNG: Reset trạng thái task về `queued` và đẩy lại Job thực thi lên hàng đợi.
     * INPUT: SystemTaskRun $taskRun.
     * OUTPUT: SystemTaskRun đã cập nhật trạng thái mới.
     */
    public function retry(SystemTaskRun $taskRun): SystemTaskRun;
}
