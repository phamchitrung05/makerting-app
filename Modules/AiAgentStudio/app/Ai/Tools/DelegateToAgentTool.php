<?php

namespace Modules\AiAgentStudio\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\AiAgentStudio\Services\Delegation\AgentDelegationExecutor;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool điều phối tập trung `studio.delegate_agent` cho
 * phép Center Agent liệt kê và truyền chỉ thị tới các Agent tư vấn /
 * tương tác khách được phép trong `config/delegatable_agents.php`.
 * =====================================================================
 *
 * Center Agent không trực tiếp soạn câu trả lời thay cho Agent con mà chỉ
 * truyền nguyên văn chỉ thị của Chủ shop để Agent con tự áp dụng văn phong,
 * tên nhân vật (Hoa, Hùng...), Skill và ngữ cảnh cuộc hội thoại của mình.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / module() / label() / description() / requiredPermission(): metadata tool Studio.
 * - toSdkTool(AgentExecutionContextContract): bọc JSON Schema tương thích Laravel AI SDK.
 * - execute(array, AgentExecutionContextContract): ủy quyền `AgentDelegationExecutor` và trả JSON UTF-8.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `action` (`list` | `dispatch`), `agent_code`, `module_scope`, `target_id`,
 *           `directive`, `mode` (`draft` | `send`), `confirmed`, `edited_content`.
 * - OUTPUT: JSON kết quả danh sách agent khả dụng hoặc bản nháp/trạng thái gửi.
 * =====================================================================
 */
class DelegateToAgentTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'studio.delegate_agent';

    public function __construct(
        protected readonly ?AgentDelegationExecutor $executor = null,
    ) {}

    /** CHỨC NĂNG: Trả mã định danh duy nhất `studio.delegate_agent`. */
    public function key(): string
    {
        return self::KEY;
    }

    /** CHỨC NĂNG: Trả slug module sở hữu (`aiagentstudio`). */
    public function module(): string
    {
        return 'aiagentstudio';
    }

    /** CHỨC NĂNG: Trả nhãn tiếng Việt hiển thị trên AI Agent Studio. */
    public function label(): string
    {
        return 'Điều phối & Truyền chỉ thị cho Agent khác';
    }

    /** CHỨC NĂNG: Trả mô tả chi tiết giúp Center Agent gọi đúng quy trình 2 bước. */
    public function description(): string
    {
        return 'Cổng duy nhất để Center Agent tra danh sách (`action="list"`) và truyền chỉ thị của Chủ shop (`action="dispatch"`) tới các Agent tư vấn / tương tác khách (gồm cả bản nhân bản như Hoa, Hùng). Chỉ truyền nguyên ý chỉ thị vào `directive` để Agent con tự dùng văn phong & Skill của nó soạn nháp (`mode="draft"`); chỉ gọi `mode="send"` với `confirmed=true` sau khi Chủ shop đã duyệt câu nháp.';
    }

    /** CHỨC NĂNG: Yêu cầu quyền `agent.execute` (và kiểm tra thêm quyền của handler đích). */
    public function requiredPermission(): ?string
    {
        return 'agent.execute';
    }

    /** CHỨC NĂNG: Phân loại tool dùng chung (`generic`). INPUT: không. OUTPUT: string. */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_GENERIC;
    }

    /** CHỨC NĂNG: Mức tác động ghi/điều phối nội bộ (`write`). INPUT: không. OUTPUT: string. */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_WRITE;
    }

    /**
     * CHỨC NĂNG: Tạo wrapper Tool tương thích Laravel AI SDK kèm JSON Schema nullable đầy đủ.
     */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        return new class($owner, $context) implements Tool
        {
            public function __construct(
                protected DelegateToAgentTool $owner,
                protected AgentExecutionContextContract $context,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->execute($request->all(), $this->context);
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'action' => $schema->string()
                        ->required()
                        ->description('"list" để xem các agent tư vấn khả dụng kèm kênh/tên nhân vật (Hoa, Hùng...), hoặc "dispatch" để truyền chỉ thị thực thi.'),
                    'agent_code' => $schema->string()
                        ->nullable()
                        ->description('Mã agent đích (lấy từ `action="list"`, vd "omni_inbox.sales_consultant" hoặc mã agent nhân bản). Để null nếu muốn tự chọn đúng agent đang phụ trách kênh của `target_id`.'),
                    'module_scope' => $schema->string()
                        ->nullable()
                        ->description('Phạm vi module đích (vd "omni_inbox"). Có thể để null khi đã truyền `agent_code`.'),
                    'target_id' => $schema->integer()
                        ->min(0)
                        ->nullable()
                        ->description('ID đối tượng cần xử lý (vd `conversation_id` của khách hàng với scope `omni_inbox`).'),
                    'directive' => $schema->string()
                        ->nullable()
                        ->description('Nguyên văn chỉ thị nội bộ của Chủ shop (vd "chị nhận được tiền rồi, em trả lời xác nhận đi"). KHÔNG tự viết hộ câu trả lời của agent con.'),
                    'mode' => $schema->string()
                        ->nullable()
                        ->description('"draft" (mặc định: để agent con tự soạn nháp theo đúng văn phong/skill rồi trình sếp xem) hoặc "send" (gửi đúng bản nháp đã duyệt ra khách).'),
                    'confirmed' => $schema->boolean()
                        ->nullable()
                        ->description('false/null khi xem trước; CHỈ đặt true với `mode="send"` sau khi Chủ shop đã xác nhận rõ câu nháp.'),
                    'edited_content' => $schema->string()
                        ->nullable()
                        ->description('Nội dung chỉnh sửa lại (nếu Chủ shop yêu cầu sửa vài chữ trên bản nháp trước khi `mode="send"`). Để null để gửi nguyên văn bản nháp agent con vừa soạn.'),
                ];
            }
        };
    }

    /**
     * CHỨC NĂNG: Thực thi yêu cầu điều phối qua `AgentDelegationExecutor` và trả JSON UTF-8.
     *
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, AgentExecutionContextContract $context): string
    {
        $result = $this->resolveExecutor()->execute($args, $context);

        return json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }

    /**
     * CHỨC NĂNG: Phân giải `AgentDelegationExecutor` từ DI hoặc Container.
     */
    protected function resolveExecutor(): AgentDelegationExecutor
    {
        if ($this->executor !== null) {
            return $this->executor;
        }

        return app(AgentDelegationExecutor::class);
    }
}
