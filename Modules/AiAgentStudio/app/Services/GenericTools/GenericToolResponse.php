<?php

namespace Modules\AiAgentStudio\Services\GenericTools;

use Illuminate\Support\Str;
use Modules\Core\Contracts\AgentExecutionContextContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo cấu trúc phản hồi & lỗi chuẩn hóa kèm `trace_id`
 * cho toàn bộ Generic Tools (`list_resources`, `describe_resource`,
 * `query_data`, `aggregate_data`).
 * =====================================================================
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mã lỗi, path trường lỗi, thông báo, `meta`, `data`, `trace_id`.
 * - OUTPUT: Mảng chuẩn `{ok, status, data, meta, error, trace_id}`.
 * =====================================================================
 */
class GenericToolResponse
{
    public const ERR_TOOL_FORBIDDEN = 'TOOL_FORBIDDEN';

    public const ERR_RESOURCE_UNAVAILABLE = 'RESOURCE_UNAVAILABLE';

    public const ERR_FIELD_FORBIDDEN = 'FIELD_FORBIDDEN';

    public const ERR_INVALID_FILTER = 'INVALID_FILTER';

    public const ERR_INVALID_INPUT = 'INVALID_INPUT';

    public const ERR_INVALID_OPERATION = 'INVALID_OPERATION';

    public const ERR_INVALID_CURSOR = 'INVALID_CURSOR';

    public const ERR_QUERY_LIMIT_EXCEEDED = 'QUERY_LIMIT_EXCEEDED';

    public const ERR_SOURCE_ERROR = 'SOURCE_ERROR';

    /**
     * CHỨC NĂNG: Lấy `trace_id` từ context server hoặc sinh UUID mới nếu chưa có.
     * INPUT: ?AgentExecutionContextContract $context. OUTPUT: string.
     */
    public static function resolveTraceId(?AgentExecutionContextContract $context): string
    {
        $existing = trim((string) ($context?->variable('trace_id') ?? ''));

        return $existing !== '' ? $existing : (string) Str::uuid();
    }

    /**
     * CHỨC NĂNG: Trả payload thành công chuẩn hóa.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public static function success(array $data, array $meta, string $traceId): array
    {
        return [
            'ok'       => true,
            'status'   => 'success',
            'data'     => $data,
            'meta'     => $meta,
            'error'    => null,
            'trace_id' => $traceId,
        ];
    }

    /**
     * CHỨC NĂNG: Trả payload lỗi chuẩn hóa kèm `code`, `path`, `message`, `retryable`.
     *
     * @return array<string, mixed>
     */
    public static function error(
        string $code,
        string $message,
        string $traceId,
        ?string $path = null,
        bool $retryable = false,
    ): array {
        return [
            'ok'     => false,
            'status' => 'error',
            'data'   => null,
            'meta'   => [],
            'error'  => [
                'code'      => $code,
                'path'      => $path,
                'message'   => $message,
                'retryable' => $retryable,
            ],
            'trace_id' => $traceId,
        ];
    }
}
