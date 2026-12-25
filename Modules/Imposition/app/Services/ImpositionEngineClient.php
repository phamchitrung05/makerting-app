<?php

namespace Modules\Imposition\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Modules\Imposition\Exceptions\ImpositionEngineException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: HTTP Client nội bộ kết nối sang Python Graphics Engine
 * (`127.0.0.1:8001`) kèm xác thực `X-Internal-Token` và timeout tách biệt
 * cho Preview (`30s`) vs Export (`180s`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - health(): kiểm tra `GET /health` của Python Graphics Engine.
 * - inspectPreset(): gọi `POST /presets/inspect` đọc phôi PDF bon & PLT mẫu.
 * - calculateLayout(): gọi `POST /layout/calculate` tính bình bài thuần toán học.
 * - analyzeItem(): gọi `POST /items/analyze` tách nền Flood-Fill & trích đường bế.
 * - generateExport(): gọi `POST /exports/generate` xuất PDF đa Layer + PLT + SVG.
 * - postJson() / request() / extractErrorMessage() / baseUrl() / *Timeout(): helper nội bộ.
 * =====================================================================
 */
class ImpositionEngineClient
{
    /**
     * CHỨC NĂNG: Kiểm tra tình trạng sống & sẵn sàng lưu trữ của Python Graphics Engine (`GET /health`).
     * INPUT : không. OUTPUT: array<string, mixed> (kèm cờ `reachable`). SIDE EFFECT: HTTP GET nội bộ.
     *
     * @return array<string, mixed>
     */
    public function health(): array
    {
        try {
            $response = Http::baseUrl($this->baseUrl())
                ->acceptJson()
                ->connectTimeout($this->connectTimeout())
                ->timeout(5)
                ->get('/health');
        } catch (ConnectionException $e) {
            return [
                'status'           => 'unreachable',
                'reachable'        => false,
                'error'            => 'Không kết nối được Python Graphics Engine: ' . $e->getMessage(),
                'storage_ready'    => false,
                'token_configured' => false,
            ];
        }

        if (! $response->successful()) {
            return [
                'status'           => 'error',
                'reachable'        => false,
                'http_status'      => $response->status(),
                'error'            => $this->extractErrorMessage($response),
                'storage_ready'    => false,
                'token_configured' => false,
            ];
        }

        $json = $response->json();

        return array_merge(is_array($json) ? $json : [], ['reachable' => true]);
    }

    /**
     * CHỨC NĂNG: Gọi `POST /presets/inspect` đọc thông số cơ khí từ file `.pdf` bon & `.plt`.
     * INPUT : array<string, mixed> $payload. OUTPUT: array<string, mixed>.
     * SIDE EFFECT: HTTP POST nội bộ (timeout preview). EXCEPTION: ImpositionEngineException.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function inspectPreset(array $payload): array
    {
        return $this->postJson('/presets/inspect', $payload, $this->previewTimeout());
    }

    /**
     * CHỨC NĂNG: Gọi `POST /layout/calculate` tính toán bình bài thuần số học (`< 20ms`).
     * INPUT : array<string, mixed> $payload. OUTPUT: array<string, mixed>.
     * SIDE EFFECT: HTTP POST nội bộ (timeout preview). EXCEPTION: ImpositionEngineException.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function calculateLayout(array $payload): array
    {
        return $this->postJson('/layout/calculate', $payload, $this->previewTimeout());
    }

    /**
     * CHỨC NĂNG: Gọi `POST /items/analyze` tách nền OpenCV Flood-Fill, trim, tính DPI và trích đường bế.
     * INPUT : array<string, mixed> $payload. OUTPUT: array<string, mixed>.
     * SIDE EFFECT: HTTP POST nội bộ (timeout preview). EXCEPTION: ImpositionEngineException.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function analyzeItem(array $payload): array
    {
        return $this->postJson('/items/analyze', $payload, $this->previewTimeout());
    }

    /**
     * CHỨC NĂNG: Gọi `POST /exports/generate` xuất file PDF đa Layer + `.PLT` + `.SVG`.
     * INPUT : array<string, mixed> $payload. OUTPUT: array<string, mixed>.
     * SIDE EFFECT: HTTP POST nội bộ (timeout export 180s). EXCEPTION: ImpositionEngineException.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function generateExport(array $payload): array
    {
        return $this->postJson('/exports/generate', $payload, $this->exportTimeout());
    }

    /**
     * CHỨC NĂNG: Gửi POST JSON kèm `X-Internal-Token` và chuẩn hóa lỗi sang `ImpositionEngineException`.
     * INPUT : string $uri, array<string, mixed> $payload, int $timeoutSeconds.
     * OUTPUT: array<string, mixed>. EXCEPTION: ImpositionEngineException.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function postJson(string $uri, array $payload, int $timeoutSeconds): array
    {
        try {
            $response = $this->request($timeoutSeconds)->post($uri, $payload);
        } catch (ConnectionException $e) {
            throw new ImpositionEngineException(
                'Không thể kết nối Python Graphics Engine tại ' . $this->baseUrl() . '.',
                503,
                ['uri' => $uri],
                $e,
            );
        }

        if (! $response->successful()) {
            throw new ImpositionEngineException(
                $this->extractErrorMessage($response),
                $response->status(),
                ['uri' => $uri, 'body' => $response->json()],
            );
        }

        $decoded = $response->json();
        if (! is_array($decoded)) {
            throw new ImpositionEngineException(
                'Python Graphics Engine trả về định dạng JSON không hợp lệ.',
                502,
                ['uri' => $uri],
            );
        }

        return $decoded;
    }

    /**
     * CHỨC NĂNG: Khởi tạo PendingRequest gắn `baseUrl`, timeout và header `X-Internal-Token`.
     * INPUT : int $timeoutSeconds. OUTPUT: PendingRequest. SIDE EFFECT: không.
     */
    private function request(int $timeoutSeconds): PendingRequest
    {
        $token = trim((string) config('imposition.engine.token', ''));

        $client = Http::baseUrl($this->baseUrl())
            ->acceptJson()
            ->asJson()
            ->connectTimeout($this->connectTimeout())
            ->timeout($timeoutSeconds);

        if ($token !== '') {
            $client = $client->withHeaders(['X-Internal-Token' => $token]);
        }

        return $client;
    }

    /**
     * CHỨC NĂNG: Trích thông điệp lỗi dễ hiểu từ response JSON của FastAPI/Middleware.
     * INPUT : Response $response. OUTPUT: string. SIDE EFFECT: không.
     */
    private function extractErrorMessage(Response $response): string
    {
        $json = $response->json();
        if (is_array($json)) {
            if (is_string($json['error'] ?? null) && $json['error'] !== '') {
                return $json['error'];
            }
            if (is_string($json['detail'] ?? null) && $json['detail'] !== '') {
                return $json['detail'];
            }
            if (is_array($json['detail'] ?? null)) {
                return 'Dữ liệu gửi sang Python Graphics Engine không hợp lệ.';
            }
        }

        return 'Python Graphics Engine báo lỗi HTTP ' . $response->status() . '.';
    }

    /**
     * CHỨC NĂNG: Đọc URL gốc của Python Engine từ cấu hình `imposition.engine.url`.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    private function baseUrl(): string
    {
        return rtrim((string) config('imposition.engine.url', 'http://127.0.0.1:8001'), '/');
    }

    /**
     * CHỨC NĂNG: Đọc thời gian chờ kết nối TCP (`connectTimeout`).
     * INPUT : không. OUTPUT: int (giây). SIDE EFFECT: không.
     */
    private function connectTimeout(): int
    {
        return max(1, (int) config('imposition.engine.connect_timeout', 3));
    }

    /**
     * CHỨC NĂNG: Đọc timeout cho nhóm API nhẹ (inspect, preview layout, analyze).
     * INPUT : không. OUTPUT: int (giây). SIDE EFFECT: không.
     */
    private function previewTimeout(): int
    {
        return max(5, (int) config('imposition.engine.preview_timeout', 30));
    }

    /**
     * CHỨC NĂNG: Đọc timeout cho API xuất file nặng (`/exports/generate`).
     * INPUT : không. OUTPUT: int (giây). SIDE EFFECT: không.
     */
    private function exportTimeout(): int
    {
        return max(30, (int) config('imposition.engine.export_timeout', 180));
    }
}
