<?php

namespace Modules\Core\Exceptions;

use RuntimeException;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Ngoại lệ chuẩn tầng Core khi giao tiếp với Python Engine
 * nội bộ (`services/python-engine`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): lưu thông điệp lỗi tiếng Việt, HTTP status code và ngữ cảnh debug.
 * =====================================================================
 */
class PythonEngineException extends RuntimeException
{
    /**
     * CHỨC NĂNG: Khởi tạo ngoại lệ giao tiếp Python Engine kèm HTTP status và ngữ cảnh.
     * INPUT : string $message, int $statusCode, ?array $context, ?Throwable $previous.
     * OUTPUT: void. SIDE EFFECT: không.
     *
     * @param  ?array<string, mixed>  $context
     */
    public function __construct(
        string $message,
        public readonly int $statusCode = 502,
        public readonly ?array $context = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }
}
