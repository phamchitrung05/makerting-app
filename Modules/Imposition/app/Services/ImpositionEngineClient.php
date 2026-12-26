<?php

namespace Modules\Imposition\Services;

use Modules\Core\Contracts\PythonEngineClientContract;
use Modules\Core\Exceptions\PythonEngineException;
use Modules\Imposition\Exceptions\ImpositionEngineException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Facade nghiệp vụ Bình file gọi sang Python Engine dùng chung
 * qua `PythonEngineClientContract` (`Modules/Core`, Tầng 0).
 * =====================================================================
 *
 * Không giữ URL/Token hay boilerplate HTTP riêng; toàn bộ kết nối, xác thực
 * `X-Internal-Token` và chuẩn hóa lỗi dùng chung từ `Modules/Core`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): tiêm `PythonEngineClientContract`.
 * - health(): ủy quyền `PythonEngineClientContract::health()`.
 * - inspectPreset(): gọi `POST /api/imposition/presets/inspect`.
 * - calculateLayout(): gọi `POST /api/imposition/layout/calculate`.
 * - analyzeItem(): gọi `POST /api/imposition/items/analyze`.
 * - generateExport(): gọi `POST /api/imposition/exports/generate`.
 * - postFeature() / previewTimeout() / exportTimeout(): helper timeout theo nghiệp vụ.
 * =====================================================================
 */
class ImpositionEngineClient
{
    /**
     * CHỨC NĂNG: Tiêm HTTP client Python Engine dùng chung từ `Modules/Core`.
     * INPUT : PythonEngineClientContract $pythonEngine. OUTPUT: void. SIDE EFFECT: không.
     */
    public function __construct(
        private readonly PythonEngineClientContract $pythonEngine,
    ) {}

    /**
     * CHỨC NĂNG: Kiểm tra tình trạng sống của Python Engine dùng chung (`GET /health`).
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: HTTP GET nội bộ.
     *
     * @return array<string, mixed>
     */
    public function health(): array
    {
        return $this->pythonEngine->health();
    }

    /**
     * CHỨC NĂNG: Gọi `POST /api/imposition/presets/inspect` đọc thông số cơ khí từ file `.pdf` bon & `.plt`.
     * INPUT : array<string, mixed> $payload. OUTPUT: array<string, mixed>.
     * EXCEPTION: ImpositionEngineException.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function inspectPreset(array $payload): array
    {
        return $this->postFeature('/api/imposition/presets/inspect', $payload, $this->previewTimeout());
    }

    /**
     * CHỨC NĂNG: Gọi `POST /api/imposition/layout/calculate` tính toán bình bài thuần số học (`< 20ms`).
     * INPUT : array<string, mixed> $payload. OUTPUT: array<string, mixed>.
     * EXCEPTION: ImpositionEngineException.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function calculateLayout(array $payload): array
    {
        return $this->postFeature('/api/imposition/layout/calculate', $payload, $this->previewTimeout());
    }

    /**
     * CHỨC NĂNG: Gọi `POST /api/imposition/items/analyze` tách nền OpenCV Flood-Fill, trim, tính DPI và trích đường bế.
     * INPUT : array<string, mixed> $payload. OUTPUT: array<string, mixed>.
     * EXCEPTION: ImpositionEngineException.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function analyzeItem(array $payload): array
    {
        return $this->postFeature('/api/imposition/items/analyze', $payload, $this->previewTimeout());
    }

    /**
     * CHỨC NĂNG: Gọi `POST /api/imposition/exports/generate` xuất file PDF đa Layer + `.PLT` + `.SVG`.
     * INPUT : array<string, mixed> $payload. OUTPUT: array<string, mixed>.
     * EXCEPTION: ImpositionEngineException.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function generateExport(array $payload): array
    {
        return $this->postFeature('/api/imposition/exports/generate', $payload, $this->exportTimeout());
    }

    /**
     * CHỨC NĂNG: Gọi `PythonEngineClientContract::postJson()` và chuyển lỗi về `ImpositionEngineException`.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function postFeature(string $uri, array $payload, int $timeoutSeconds): array
    {
        try {
            return $this->pythonEngine->postJson($uri, $payload, $timeoutSeconds);
        } catch (PythonEngineException $e) {
            if ($e instanceof ImpositionEngineException) {
                throw $e;
            }

            throw new ImpositionEngineException(
                $e->getMessage(),
                $e->statusCode,
                $e->context,
                $e,
            );
        }
    }

    /** Đọc timeout cho nhóm API nhẹ của Imposition (inspect, preview layout, analyze). */
    private function previewTimeout(): int
    {
        return max(5, (int) config('imposition.engine.preview_timeout', 30));
    }

    /** Đọc timeout cho API xuất file nặng (`/api/imposition/exports/generate`). */
    private function exportTimeout(): int
    {
        return max(30, (int) config('imposition.engine.export_timeout', 180));
    }
}
