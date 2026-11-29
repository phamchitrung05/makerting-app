<?php

namespace Modules\AiAgentStudio\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Identity\Models\User;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Stringable;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Lớp bọc bảo mật, chống lặp và ghi trace cho mọi Tool SDK.
 * =====================================================================
 *
 * Mọi `StudioToolContract` trước khi đưa cho `laravel/ai` đều đi qua
 * wrapper này. Ngay khi LLM phát lệnh gọi Tool:
 * 1. Đặt tên tool an toàn cho mọi hãng LLM (`ToolNameResolver` gọi `name()`).
 * 2. Kiểm tra quyền Spatie (`guard = admin`) của `context->userId()` —
 *    chống leo thang quyền kể cả khi chạy trong Queue Job nền.
 * 3. Kiểm tra bộ chống lặp lỗi (`ToolTraceCollector::isLoopBlocked()`):
 *    nếu cùng `(tool_key + args_hash)` lỗi 2 lần liên tiếp → dừng ngay.
 * 4. Thực thi Tool thật, bắt lỗi an toàn, lọc secret và ghi trace.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - name()        : tên tool hợp lệ cho OpenAI/Anthropic/Gemini (`^[a-zA-Z0-9_-]{1,64}$`).
 * - description() : mô tả công cụ gửi cho LLM.
 * - schema()      : JSON Schema tham số đầu vào từ Tool gốc.
 * - handle()      : check quyền → check loop guard → chạy Tool gốc → ghi trace.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : StudioToolContract, AgentExecutionContextContract, ToolTraceCollector.
 * - OUTPUT: Tool chuẩn `Laravel\Ai\Contracts\Tool` trả chuỗi kết quả/lỗi an toàn.
 * =====================================================================
 */
class AuthorizedSdkToolWrapper implements Tool
{
    protected Tool $innerTool;

    protected string $sdkName;

    public function __construct(
        protected StudioToolContract $studioTool,
        protected AgentExecutionContextContract $context,
        protected ToolTraceCollector $traces,
    ) {
        $this->innerTool = $this->studioTool->toSdkTool($this->context);
        $this->sdkName = self::sanitizeSdkToolName($this->studioTool->key());
    }

    /**
     * CHỨC NĂNG: Trả tên tool chuẩn hóa cho `Laravel\Ai\Tools\ToolNameResolver`.
     * INPUT: không. OUTPUT: string (chỉ gồm a-zA-Z0-9_-, tối đa 64 ký tự).
     */
    public function name(): string
    {
        return $this->sdkName;
    }

    /**
     * CHỨC NĂNG: Trả key gốc trong `AgentToolRegistry`.
     * INPUT: không. OUTPUT: string.
     */
    public function toolKey(): string
    {
        return $this->studioTool->key();
    }

    /**
     * CHỨC NĂNG: Mô tả công cụ gửi lên LLM.
     * INPUT: không. OUTPUT: Stringable|string.
     */
    public function description(): Stringable|string
    {
        $desc = trim((string) $this->innerTool->description());

        return $desc !== '' ? $desc : $this->studioTool->description();
    }

    /**
     * CHỨC NĂNG: Định nghĩa JSON Schema tham số của Tool.
     * INPUT: JsonSchema $schema. OUTPUT: array<string, \Illuminate\JsonSchema\Types\Type>.
     */
    public function schema(JsonSchema $schema): array
    {
        return $this->innerTool->schema($schema);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thực thi Tool có kiểm tra quyền Spatie, chống lặp và ghi trace.
     * =====================================================================
     * INPUT: Request $request tham số do LLM truyền xuống.
     * OUTPUT: Stringable|string kết quả hoặc JSON thông báo từ chối/lỗi an toàn.
     * SIDE EFFECT: ghi trace vào `ToolTraceCollector` + chạy Tool gốc nếu hợp lệ.
     * =====================================================================
     */
    public function handle(Request $request): Stringable|string
    {
        $arguments = $request->all();
        $toolKey = $this->studioTool->key();
        $module = $this->studioTool->module();
        $requiredPermission = $this->studioTool->requiredPermission();

        if ($requiredPermission !== null && $requiredPermission !== '' && ! $this->isAuthorized($requiredPermission)) {
            $this->traces->recordDenied($toolKey, $this->sdkName, $module, $arguments, $requiredPermission);

            return json_encode([
                'ok' => false,
                'error' => 'permission_denied',
                'tool' => $toolKey,
                'message' => "Người dùng hiện tại không có quyền '{$requiredPermission}' để thực thi công cụ '{$toolKey}'.",
            ], JSON_UNESCAPED_UNICODE);
        }

        if ($this->traces->isLoopBlocked($toolKey, $arguments)) {
            $this->traces->recordLoopBlocked($toolKey, $this->sdkName, $module, $arguments);

            return json_encode([
                'ok' => false,
                'error' => 'loop_guard_triggered',
                'tool' => $toolKey,
                'message' => "Công cụ '{$toolKey}' đã gặp lỗi liên tiếp với cùng tham số. Đã dừng gọi lặp để bảo vệ hạn mức.",
            ], JSON_UNESCAPED_UNICODE);
        }

        $started = microtime(true);

        try {
            $result = (string) $this->innerTool->handle($request);
            $latencyMs = (int) round((microtime(true) - $started) * 1000);

            $this->traces->recordSuccess($toolKey, $this->sdkName, $module, $arguments, $result, $latencyMs);

            return $result;
        } catch (Throwable $e) {
            $latencyMs = (int) round((microtime(true) - $started) * 1000);
            $message = $e->getMessage() !== '' ? $e->getMessage() : get_class($e);

            $this->traces->recordFailure($toolKey, $this->sdkName, $module, $arguments, $message, $latencyMs);

            return json_encode([
                'ok' => false,
                'error' => 'tool_execution_error',
                'tool' => $toolKey,
                'message' => $message,
            ], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * CHỨC NĂNG: Chuyển key dạng `module.action` thành tên Tool hợp lệ cho mọi LLM.
     * INPUT: string $key. OUTPUT: string.
     */
    public static function sanitizeSdkToolName(string $key): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9_-]+/', '_', trim($key)) ?: 'studio_tool';

        return substr($clean, 0, 64);
    }

    /**
     * CHỨC NĂNG: Kiểm tra quyền Spatie (guard `admin`) của user khởi tạo Agent.
     * INPUT: string $permission. OUTPUT: bool.
     */
    protected function isAuthorized(string $permission): bool
    {
        $userId = $this->context->userId();
        if ($userId === null) {
            return false;
        }

        $user = User::query()->find($userId);
        if ($user === null) {
            return false;
        }

        if ($user->hasRole('super-admin', 'admin') || $user->isSuperAdmin()) {
            return true;
        }

        try {
            return $user->hasPermissionTo($permission, 'admin');
        } catch (PermissionDoesNotExist) {
            return false;
        }
    }
}
