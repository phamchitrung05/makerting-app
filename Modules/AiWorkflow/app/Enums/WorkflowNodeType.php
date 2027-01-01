<?php

namespace Modules\AiWorkflow\Enums;

use Modules\Core\Contracts\HasWorkflowNodeDefinitionContract;
use Modules\Core\Contracts\WorkflowNodeContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum 9 loại Node lõi dựng sẵn của `AiWorkflow`.
 * =====================================================================
 *
 * Lưu ý: Hệ thống KHÔNG khóa cứng vào 9 giá trị này. Các module khác có thể
 * tự đăng ký thêm loại Node mới qua `WorkflowNodeRegistryContract`.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(), category(), groupKey(), description().
 * - icon(), color(), executionMode(), canPause().
 * - defaultSourceHandles(), toCatalogItem(), options().
 * INPUT/OUTPUT CỦA CLASS (tổng thể): loại node lõi → metadata, nhóm và cổng ra cho Canvas.
 */
enum WorkflowNodeType: string
{
    case Trigger = 'trigger';
    case AiRouter = 'ai_router';
    case CollectBrief = 'collect_brief';
    case ToolAction = 'tool_action';
    case AiToolAction = 'ai_tool_action';
    case Condition = 'condition';
    case AgentStep = 'agent_step';
    case FollowupWait = 'followup_wait';
    case HandoffEscalate = 'handoff_escalate';

    /** INPUT: Không có. OUTPUT: Nhãn tiếng Việt của loại node. */
    public function label(): string
    {
        return match ($this) {
            self::Trigger         => 'Kích hoạt (Trigger)',
            self::AiRouter        => 'Phân loại ý định (AI Router)',
            self::CollectBrief    => 'Gom thông số (Collect Brief)',
            self::ToolAction      => 'Chạy công cụ (PHP Tool)',
            self::AiToolAction    => 'Chạy công cụ AI (AI Tool)',
            self::Condition       => 'Điều kiện rẽ nhánh (If/Else)',
            self::AgentStep       => 'Bước AI Agent',
            self::FollowupWait    => 'Nhắc khách (Follow-up)',
            self::HandoffEscalate => 'Chuyển giao / Chờ duyệt',
        };
    }

    /** INPUT: Không có. OUTPUT: Danh mục hiển thị trên Canvas. */
    public function category(): string
    {
        return match ($this) {
            self::Trigger                        => HasWorkflowNodeDefinitionContract::CATEGORY_TRIGGER,
            self::AiRouter, self::AgentStep, self::AiToolAction => HasWorkflowNodeDefinitionContract::CATEGORY_AI,
            self::CollectBrief, self::FollowupWait => HasWorkflowNodeDefinitionContract::CATEGORY_FLOW,
            self::Condition                      => HasWorkflowNodeDefinitionContract::CATEGORY_LOGIC,
            self::ToolAction                     => HasWorkflowNodeDefinitionContract::CATEGORY_ACTION,
            self::HandoffEscalate                => HasWorkflowNodeDefinitionContract::CATEGORY_HANDOFF,
        };
    }

    /** INPUT: Không có. OUTPUT: Nhóm chuẩn của chín node lõi. */
    public function groupKey(): string
    {
        return match ($this) {
            self::Trigger => WorkflowNodeContract::GROUP_TRIGGER,
            self::AiRouter, self::AgentStep, self::AiToolAction => WorkflowNodeContract::GROUP_AI,
            self::ToolAction, self::Condition => WorkflowNodeContract::GROUP_PHP_LOGIC,
            self::CollectBrief, self::FollowupWait, self::HandoffEscalate => WorkflowNodeContract::GROUP_FLOW_PAUSE,
        };
    }

    /** INPUT: Không có. OUTPUT: Mô tả chức năng node trên Canvas. */
    public function description(): string
    {
        return match ($this) {
            self::Trigger         => 'Điểm bắt đầu quy trình từ tin nhắn mới, lịch định kỳ hoặc sự kiện hệ thống.',
            self::AiRouter        => 'Phân loại ý định tin nhắn (ưu tiên từ khóa nhanh 0 token trước khi gọi LLM).',
            self::CollectBrief    => 'Tự động hỏi và gom đủ các thông số bắt buộc, neo chờ tại chỗ khi còn thiếu.',
            self::ToolAction      => 'Chủ động gọi Tool hệ thống bằng PHP thuần với tham số nội suy (0 token).',
            self::AiToolAction    => 'Chủ động gọi công cụ có sử dụng AI / sinh ảnh với tham số nội suy và cơ chế tự thử lại khi lỗi mạng.',
            self::Condition       => 'Đánh giá biểu thức điều kiện an toàn để rẽ nhánh (0 token).',
            self::AgentStep       => 'Giao nhiệm vụ cho AI Agent với bộ Skill & Tool thu gọn riêng cho chặng.',
            self::FollowupWait    => 'Nhắc khách tự động khi quá thời gian chờ phản hồi, tự né khung giờ đêm.',
            self::HandoffEscalate => 'Chuyển nhân viên hỗ trợ hoặc dừng xin phê duyệt từ chủ shop.',
        };
    }

    /** INPUT: Không có. OUTPUT: Tên icon Tabler của node. */
    public function icon(): string
    {
        return match ($this) {
            self::Trigger         => 'tabler-bolt',
            self::AiRouter        => 'tabler-arrows-split-2',
            self::CollectBrief    => 'tabler-clipboard-check',
            self::ToolAction      => 'tabler-tool',
            self::AiToolAction    => 'tabler-sparkles',
            self::Condition       => 'tabler-git-branch',
            self::AgentStep       => 'tabler-robot',
            self::FollowupWait    => 'tabler-clock-pause',
            self::HandoffEscalate => 'tabler-user-share',
        };
    }

    /** INPUT: Không có. OUTPUT: Màu chủ đề của node. */
    public function color(): string
    {
        return match ($this) {
            self::Trigger         => 'primary',
            self::AiRouter        => 'success',
            self::CollectBrief    => 'warning',
            self::ToolAction      => 'info',
            self::AiToolAction    => 'success',
            self::Condition       => 'primary',
            self::AgentStep       => 'success',
            self::FollowupWait    => 'warning',
            self::HandoffEscalate => 'secondary',
        };
    }

    /** INPUT: Không có. OUTPUT: Chế độ thực thi tương thích metadata cũ. */
    public function executionMode(): string
    {
        return match ($this) {
            self::Trigger, self::ToolAction, self::Condition, self::HandoffEscalate => 'php',
            self::AiRouter, self::AgentStep, self::AiToolAction                    => 'llm',
            self::CollectBrief, self::FollowupWait                                  => 'pause',
        };
    }

    /** INPUT: Không có. OUTPUT: Loại node có hỗ trợ tạm dừng hay không. */
    public function canPause(): bool
    {
        return in_array($this, [self::CollectBrief, self::AgentStep, self::FollowupWait, self::HandoffEscalate], true);
    }

    /**
     * @return list<string>
     * INPUT: Không có. OUTPUT: Cổng ra mặc định, gồm timeout của bước chờ duyệt.
     */
    public function defaultSourceHandles(): array
    {
        return match ($this) {
            self::Trigger         => ['out'],
            self::AiRouter        => ['fallback'],
            self::CollectBrief    => ['complete', 'deferred', 'timeout', 'escalate'],
            self::ToolAction      => ['success', 'error'],
            self::AiToolAction    => ['success', 'error'],
            self::Condition       => ['true', 'false'],
            self::AgentStep       => ['next', 'slot_changed', 'waiting', 'timeout', 'escalate'],
            self::FollowupWait    => ['reminded', 'max_reached'],
            self::HandoffEscalate => ['approved', 'rejected', 'timeout'],
        };
    }

    /**
     * @return array<string, mixed>
     * INPUT: Cờ đã đăng ký. OUTPUT: Metadata catalog gồm group_key.
     */
    public function toCatalogItem(bool $isRegistered = false): array
    {
        return [
            'value'           => $this->value,
            'label'           => $this->label(),
            'category'        => $this->category(),
            'group_key'       => $this->groupKey(),
            'description'     => $this->description(),
            'icon'            => $this->icon(),
            'color'           => $this->color(),
            'execution_mode'  => $this->executionMode(),
            'can_pause'       => $this->canPause(),
            'default_handles' => $this->defaultSourceHandles(),
            'default_data'    => [],
            'config_schema'   => [],
            'is_builtin'      => true,
            'is_executable'   => $isRegistered,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     * INPUT: Không có. OUTPUT: Danh sách metadata các node lõi.
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $case): array => $case->toCatalogItem(),
            self::cases(),
        );
    }
}
