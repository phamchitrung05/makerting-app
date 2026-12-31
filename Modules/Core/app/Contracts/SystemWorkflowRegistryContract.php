<?php

namespace Modules\Core\Contracts;

use Closure;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng để module nghiệp vụ khai báo quy trình hệ thống
 * mà không phụ thuộc `AiWorkflow`. Đặt tại `Core` để giữ chiều phụ thuộc.
 * =====================================================================
 *
 * Quy trình chỉ được tạo một lần bởi lệnh `ai-workflow:install-system`.
 * Đã có thì giữ nguyên phần chủ shop đã chỉnh.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(): khai báo một quy trình theo `code`.
 * - all(): mọi khai báo, `code` => hàm dựng định nghĩa.
 * =====================================================================
 */
interface SystemWorkflowRegistryContract
{
    /**
     * CHỨC NĂNG: Khai báo một quy trình hệ thống.
     * INPUT: `$code` duy nhất; `$definition` chỉ chạy lúc cài đặt, trả mảng
     * `name`, `description`, `module_scope`, `trigger_type`, `graph_json`, `is_active`.
     *
     * @param  Closure(): array<string, mixed>  $definition
     */
    public function register(string $code, Closure $definition): void;

    /**
     * CHỨC NĂNG: Trả mọi khai báo đã đăng ký.
     *
     * @return array<string, Closure(): array<string, mixed>>
     */
    public function all(): array;
}
