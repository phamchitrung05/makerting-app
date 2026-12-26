<?php

namespace Modules\Core\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Modules\Core\Contracts\PythonEngineClientContract;
use Modules\Core\Exceptions\PythonEngineException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: HTTP Client dùng chung tầng Core kết nối tới Python Engine
 * nội bộ (`services/python-engine` tại `127.0.0.1:8001`).
 * =====================================================================
 *
 * Đọc cấu hình từ `config('core.python_engine.*')` (kèm fallback tương thích
 * ngược nếu cấu hình cũ vẫn nằm tại `imposition.engine.*`), tự gắn header
 * `X-Internal-Token` và chuẩn hóa lỗi sang `PythonEngineException`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - health(): kiểm tra `GET /health`.
 * - postJson(): gửi `POST` JSON tới bất kỳ endpoint `/api/<feature>/...`.
 * - baseUrl() / token() / connectTimeout() / defaultTimeout(): đọc cấu hình.
 * - request() / extractErrorMessage(): helper nội bộ.
 * =====================================================================
 */
class PythonEngineClient implements PythonEngineClientContract
{
    /**
     * CHỨC NĂNG: Kiểm tra tình trạng sống & sẵn sàng lưu trữ của Python Engine (`GET /health`).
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
                'error'            => 'Không kết nối được Python Engine: ' . $e->getMessage(),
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
     * CHỨC NĂNG: Gửi POST JSON kèm `X-Internal-Token` và chuẩn hóa lỗi sang `PythonEngineException`.
     * INPUT : string $uri, array<string, mixed> $payload, ?int $timeoutSeconds.
     * OUTPUT: array<string, mixed>. EXCEPTION: PythonEngineException.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function postJson(string $uri, array $payload = [], ?int $timeoutSeconds = null): array
    {
        $timeout = max(5, $timeoutSeconds ?? $this->defaultTimeout());

        try {
            $response = $this->request($timeout)->post($uri, $payload);
        } catch (ConnectionException $e) {
            throw new PythonEngineException(
                'Không thể kết nối Python Engine tại ' . $this->baseUrl() . '.',
                503,
                ['uri' => $uri],
                $e,
            );
        }

        if (! $response->successful()) {
            throw new PythonEngineException(
                $this->extractErrorMessage($response),
                $response->status(),
                ['uri' => $uri, 'body' => $response->json()],
            );
        }

        $decoded = $response->json();
        if (! is_array($decoded)) {
            throw new PythonEngineException(
                'Python Engine trả về định dạng JSON không hợp lệ.',
                502,
                ['uri' => $uri],
            );
        }

        return $decoded;
    }

    /**
     * CHỨC NĂNG: Đọc URL gốc của Python Engine từ `core.python_engine.url`.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function baseUrl(): string
    {
        $url = trim((string) config('core.python_engine.url', ''));
        if ($url === '') {
            $url = trim((string) config('imposition.engine.url', 'http://127.0.0.1:8001'));
        }

        return rtrim($url !== '' ? $url : 'http://127.0.0.1:8001', '/');
    }

    /**
     * CHỨC NĂNG: Khởi tạo PendingRequest gắn `baseUrl`, timeout và header `X-Internal-Token`.
     * INPUT : int $timeoutSeconds. OUTPUT: PendingRequest. SIDE EFFECT: không.
     */
    protected function request(int $timeoutSeconds): PendingRequest
    {
        $token = $this->token();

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
     * CHỨC NĂNG: Trích thông điệp lỗi tiếng Việt dễ hiểu từ response JSON của FastAPI/Middleware.
     * INPUT : Response $response. OUTPUT: string. SIDE EFFECT: không.
     */
    protected function extractErrorMessage(Response $response): string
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
                return 'Dữ liệu gửi sang Python Engine không hợp lệ.';
            }
        }

        return 'Python Engine báo lỗi HTTP ' . $response->status() . '.';
    }

    /** Đọc token xác thực nội bộ (ưu tiên `core.python_engine.token`, fallback `imposition.engine.token`). */
    protected function token(): string
    {
        $token = trim((string) config('core.python_engine.token', ''));
        if ($token === '') {
            $token = trim((string) config('imposition.engine.token', ''));
        }

        return $token;
    }

    /** Đọc thời gian chờ kết nối TCP (`connectTimeout`). */
    protected function connectTimeout(): int
    {
        return max(1, (int) config('core.python_engine.connect_timeout', 3));
    }

    /** Đọc timeout mặc định cho request nhẹ sang Python Engine. */
    protected function defaultTimeout(): int
    {
        return max(5, (int) config('core.python_engine.default_timeout', 30));
    }
}
