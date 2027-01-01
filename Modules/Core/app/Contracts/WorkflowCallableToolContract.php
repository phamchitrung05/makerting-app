<?php

declare(strict_types=1);

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo khả năng dùng Tool trong Node Workflow.
 * =====================================================================
 * Hợp đồng tùy chọn, được cài đặt cùng StudioToolContract khi Tool cho phép
 * Workflow gọi; không thay đổi giao diện của các Tool Studio hiện có.
 * CÁC HÀM/METHOD TRONG FILE:
 * - workflowExecutionKind(): Khai báo cách thực thi PHP hoặc AI.
 * - workflowCategoryLabel(): Cung cấp nhãn nhóm tiếng Việt.
 * - workflowFieldsSchema(): Khai báo trường dùng chung cho SDK và kiểm định.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT: Khai báo của Tool cho phép Workflow sử dụng.
 * - OUTPUT: Loại thực thi, nhãn nhóm và schema tham số.
 * =====================================================================
 */
interface WorkflowCallableToolContract
{
    public const KIND_PHP = 'php';

    public const KIND_AI = 'ai';

    /**
     * CHỨC NĂNG: Xác định cách thực thi Tool trong Workflow.
     * INPUT: Không có.
     * OUTPUT: 'php' hoặc 'ai'.
     * SIDE EFFECT: Không có.
     */
    public function workflowExecutionKind(): string;

    /**
     * CHỨC NĂNG: Cung cấp nhãn gom nhóm Tool trên giao diện Workflow.
     * INPUT: Không có.
     * OUTPUT: Nhãn tiếng Việt, ví dụ 'Đơn hàng & Báo giá'.
     * SIDE EFFECT: Không có.
     */
    public function workflowCategoryLabel(): string;

    /**
     * CHỨC NĂNG: Khai báo một lần các trường tham số cho SDK và kiểm định.
     * INPUT: Không có.
     * OUTPUT: Các trường có type thuộc text|textarea|number|integer|boolean|select|tags|json.
     * SIDE EFFECT: Không có.
     *
     * @return array<int, array{key: string, label: string, type: string, description?: string, required?: bool, default?: mixed, placeholder?: string, options?: array<int, mixed>}>
     */
    public function workflowFieldsSchema(): array;
}
