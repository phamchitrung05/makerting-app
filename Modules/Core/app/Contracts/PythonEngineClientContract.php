<?php

namespace Modules\Core\Contracts;

use Modules\Core\Exceptions\PythonEngineException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract giao tiếp HTTP nội bộ với Python Engine dùng chung
 * (`services/python-engine`, mặc định `127.0.0.1:8001`).
 * =====================================================================
 *
 * Đặt tại Tầng 0 (`Modules/Core`) để mọi module Tầng 2–3 (`Imposition`,
 * `Media`, `Order`, hay các feature Python mới) đều dùng chung 1 lớp
 * xác thực `X-Internal-Token`, xử lý timeout và chuẩn hóa lỗi — không gọi
 * chéo module và không lặp lại boilerplate HTTP client.
 * =====================================================================
 */
interface PythonEngineClientContract
{
    /**
     * Kiểm tra trạng thái hoạt động của Python Engine (`GET /health`).
     *
     * @return array<string, mixed>
     */
    public function health(): array;

    /**
     * Gửi request POST JSON tới endpoint nội bộ (vd `/api/imposition/layout/calculate`).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws PythonEngineException
     */
    public function postJson(string $uri, array $payload = [], ?int $timeoutSeconds = null): array;

    /** Trả URL gốc (đã cắt `/` cuối) của Python Engine đang cấu hình. */
    public function baseUrl(): string;
}
