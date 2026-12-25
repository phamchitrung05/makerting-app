<?php

namespace Modules\Imposition\Exceptions;

use RuntimeException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Ngoại lệ chuẩn khi giao tiếp với Python Graphics Engine
 * nội bộ (`127.0.0.1:8001`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): lưu thông điệp lỗi tiếng Việt, HTTP status code và ngữ cảnh debug.
 * =====================================================================
 */
class ImpositionEngineException extends RuntimeException
{
    /**
     * CHỨC NĂNG: Khởi tạo ngoại lệ giao tiếp Python Engine kèm HTTP status và ngữ cảnh.
     * INPUT : string $message, int $statusCode, ?array $context, ?\Throwable $previous.
     * OUTPUT: void. SIDE EFFECT: không.
     *
     * @param  ?array<string, mixed>  $context
     */
    public function __construct(
        string $message,
        public readonly int $statusCode = 502,
        public readonly ?array $context = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }
}
