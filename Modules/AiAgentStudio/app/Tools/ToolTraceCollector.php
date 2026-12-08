<?php

namespace Modules\AiAgentStudio\Tools;

use Illuminate\Support\Str;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Thu thập trace gọi Tool & bộ đếm chống lặp lỗi trong 1 run.
 * =====================================================================
 *
 * Dùng chung cho tất cả `AuthorizedSdkToolWrapper` trong một lượt chạy
 * Agent:
 * - Lưu danh sách trace đã lọc dữ liệu nhạy cảm để ghi vào
 *   `ai_agent_executions.tool_trace_json`.
 * - Đếm số lần lỗi liên tiếp cho cùng chữ ký `(tool_key + args_hash)`
 *   để ngắt vòng lặp vô hạn khi LLM gọi mãi một lệnh lỗi.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - signatureFor()          : tạo chữ ký ổn định từ toolKey + arguments.
 * - isLoopBlocked()         : kiểm tra chữ ký đã chạm ngưỡng lỗi liên tiếp chưa.
 * - recordSuccess()         : reset đếm lỗi + ghi trace thành công.
 * - recordFailure()         : tăng đếm lỗi liên tiếp + ghi trace lỗi.
 * - recordDenied()          : ghi trace từ chối do thiếu quyền Spatie.
 * - recordLoopBlocked()     : ghi trace ngắt do vòng lặp lỗi.
 * - all()                   : trả toàn bộ trace đã thu thập.
 * - sanitizePayload()       : ẩn toàn bộ trường nhạy cảm (key/token/password...).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Thông số gọi Tool từ `AuthorizedSdkToolWrapper`.
 * - OUTPUT: Mảng trace an toàn ghi DB và cờ chống lặp.
 * =====================================================================
 */
class ToolTraceCollector
{
    /** Danh sách từ khóa nhạy cảm bị che khỏi mọi trace. */
    protected const SENSITIVE_PATTERNS = [
        'api_key',
        'apikey',
        'secret',
        'password',
        'passwd',
        'token',
        'authorization',
        'cookie',
        'private_key',
        'credential',
    ];

    /** @var list<array<string, mixed>> */
    protected array $traces = [];

    /** @var array<string, int> signature => consecutive failure count */
    protected array $consecutiveFailures = [];

    public function __construct(
        protected int $maxConsecutiveFailures = 2,
    ) {}

    /**
     * CHỨC NĂNG: Tính hash chữ ký ổn định cho `(toolKey, arguments)`.
     * INPUT: string $toolKey, array $arguments. OUTPUT: string sha256.
     */
    public function signatureFor(string $toolKey, array $arguments): string
    {
        $normalized = $this->sortRecursive($arguments);

        return hash('sha256', $toolKey . '|' . json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * CHỨC NĂNG: Kiểm tra chữ ký đã vượt giới hạn lỗi liên tiếp chưa.
     * INPUT: string $toolKey, array $arguments. OUTPUT: bool.
     */
    public function isLoopBlocked(string $toolKey, array $arguments): bool
    {
        $sig = $this->signatureFor($toolKey, $arguments);

        return ($this->consecutiveFailures[$sig] ?? 0) >= $this->maxConsecutiveFailures;
    }

    /**
     * CHỨC NĂNG: Ghi nhận 1 lần gọi Tool thành công và reset bộ đếm lỗi chữ ký.
     * INPUT: toolKey, sdkName, module, arguments, resultPreview, latencyMs. OUTPUT: void.
     */
    public function recordSuccess(
        string $toolKey,
        string $sdkName,
        string $module,
        array $arguments,
        string $resultPreview,
        int $latencyMs,
    ): void {
        $sig = $this->signatureFor($toolKey, $arguments);
        unset($this->consecutiveFailures[$sig]);

        $decoded = json_decode($resultPreview, true);

        $this->traces[] = [
            'tool_key' => $toolKey,
            'sdk_name' => $sdkName,
            'module' => $module,
            'status' => 'ok',
            'latency_ms' => max(0, $latencyMs),
            'arguments' => $this->sanitizePayload($arguments),
            'result_preview' => Str::limit($resultPreview, 500),
            'result_data' => is_array($decoded) ? $this->sanitizePayload($decoded) : null,
            'error' => null,
            'at' => now()->toIso8601String(),
        ];
    }

    /**
     * CHỨC NĂNG: Ghi nhận 1 lần gọi Tool lỗi và tăng bộ đếm lỗi liên tiếp.
     * INPUT: toolKey, sdkName, module, arguments, errorMessage, latencyMs. OUTPUT: int số lỗi liên tiếp.
     */
    public function recordFailure(
        string $toolKey,
        string $sdkName,
        string $module,
        array $arguments,
        string $errorMessage,
        int $latencyMs,
    ): int {
        $sig = $this->signatureFor($toolKey, $arguments);
        $count = ($this->consecutiveFailures[$sig] ?? 0) + 1;
        $this->consecutiveFailures[$sig] = $count;

        $this->traces[] = [
            'tool_key' => $toolKey,
            'sdk_name' => $sdkName,
            'module' => $module,
            'status' => 'error',
            'latency_ms' => max(0, $latencyMs),
            'arguments' => $this->sanitizePayload($arguments),
            'result_preview' => null,
            'error' => Str::limit($errorMessage, 500),
            'consecutive_failures' => $count,
            'at' => now()->toIso8601String(),
        ];

        return $count;
    }

    /**
     * CHỨC NĂNG: Ghi nhận từ chối gọi Tool do user thiếu quyền Spatie.
     * INPUT: toolKey, sdkName, module, arguments, requiredPermission. OUTPUT: void.
     */
    public function recordDenied(
        string $toolKey,
        string $sdkName,
        string $module,
        array $arguments,
        string $requiredPermission,
    ): void {
        $this->traces[] = [
            'tool_key' => $toolKey,
            'sdk_name' => $sdkName,
            'module' => $module,
            'status' => 'denied',
            'latency_ms' => 0,
            'arguments' => $this->sanitizePayload($arguments),
            'result_preview' => null,
            'error' => "Thiếu quyền '{$requiredPermission}'.",
            'at' => now()->toIso8601String(),
        ];
    }

    /**
     * CHỨC NĂNG: Ghi nhận ngắt sớm do LLM lặp cùng Tool + tham số lỗi.
     * INPUT: toolKey, sdkName, module, arguments. OUTPUT: void.
     */
    public function recordLoopBlocked(
        string $toolKey,
        string $sdkName,
        string $module,
        array $arguments,
    ): void {
        $this->traces[] = [
            'tool_key' => $toolKey,
            'sdk_name' => $sdkName,
            'module' => $module,
            'status' => 'loop_blocked',
            'latency_ms' => 0,
            'arguments' => $this->sanitizePayload($arguments),
            'result_preview' => null,
            'error' => 'Đã chặn do lặp lỗi liên tiếp với cùng tham số.',
            'at' => now()->toIso8601String(),
        ];
    }

    /**
     * INPUT: không. OUTPUT: list<array<string, mixed>> toàn bộ trace.
     */
    public function all(): array
    {
        return $this->traces;
    }

    /**
     * CHỨC NĂNG: Lọc đệ quy mọi trường nhạy cảm ra khỏi payload trước khi lưu DB.
     * INPUT: array<string|int, mixed> $payload. OUTPUT: array<string|int, mixed>.
     */
    public function sanitizePayload(array $payload): array
    {
        $clean = [];
        foreach ($payload as $key => $value) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $clean[$key] = '[REDACTED]';

                continue;
            }

            if (is_array($value)) {
                $clean[$key] = $this->sanitizePayload($value);
            } elseif (is_string($value)) {
                $clean[$key] = Str::limit($value, 300);
            } else {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    /**
     * CHỨC NĂNG: Kiểm tra tên key có chứa từ khóa bí mật không.
     * INPUT: string $key. OUTPUT: bool.
     */
    protected function isSensitiveKey(string $key): bool
    {
        $lower = strtolower($key);
        foreach (self::SENSITIVE_PATTERNS as $pattern) {
            if (str_contains($lower, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * CHỨC NĂNG: Sắp xếp mảng đệ quy theo key để tạo hash ổn định.
     * INPUT: array $data. OUTPUT: array.
     */
    protected function sortRecursive(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data);
        }

        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $data[$k] = $this->sortRecursive($v);
            }
        }

        return $data;
    }
}
