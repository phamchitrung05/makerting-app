<?php

namespace Modules\AiWorkflow\Registries;

use Closure;
use Modules\Core\Contracts\SystemWorkflowRegistryContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Lưu khai báo quy trình hệ thống do các module đăng ký lúc
 * `boot()`. Lệnh `ai-workflow:install-system` đọc danh sách này.
 * =====================================================================
 */
class SystemWorkflowRegistry implements SystemWorkflowRegistryContract
{
    /** @var array<string, Closure(): array<string, mixed>> */
    private array $definitions = [];

    /** CHỨC NĂNG: Khai báo quy trình; đăng ký lại cùng `code` thì lấy bản sau. */
    public function register(string $code, Closure $definition): void
    {
        $this->definitions[$code] = $definition;
    }

    /** CHỨC NĂNG: Trả mọi khai báo theo `code`. */
    public function all(): array
    {
        return $this->definitions;
    }
}
