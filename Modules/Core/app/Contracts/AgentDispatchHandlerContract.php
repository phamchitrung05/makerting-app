<?php

namespace Modules\Core\Contracts;

use Modules\Core\DTOs\AgentDispatchRequestDto;
use Modules\Core\DTOs\AgentDispatchResultDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng Handler điều phối Agent thuộc Tầng 0 (`Core`),
 * cho phép các module Tầng 4 (như `OmniInbox`) tự đăng ký cách tiếp nhận
 * chỉ thị từ Center Agent mà không tạo phụ thuộc ngược từ `AiAgentStudio`.
 * =====================================================================
 *
 * Mỗi Handler đăng ký theo `moduleScope()` (vd: `'omni_inbox'`), nhờ đó
 * tự động hỗ trợ cả Agent gốc lẫn mọi Agent nhân bản (vd: Hoa, Hùng)
 * trong cùng phạm vi nghiệp vụ.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - moduleScope()        : phạm vi module mà handler phụ trách (khớp `ai_agents.module_scope`).
 * - label()              : tên hiển thị tiếng Việt của nhóm điều phối.
 * - description()        : mô tả ngắn nhiệm vụ để Center Agent hiểu phạm vi giao việc.
 * - inputHint()          : gợi ý tham số cần truyền (`target_id`, `directive`, `mode`...).
 * - supportedModes()     : danh sách chế độ hỗ trợ (vd: `['draft', 'send']`).
 * - requiredPermission() : quyền Spatie bắt buộc của người ra lệnh (guard `admin`).
 * - describeTargets()    : trả thông tin kênh/nhân vật (`ai_persona_name`) gắn với 1 `agent_code`.
 * - dispatch()           : nhận `AgentDispatchRequestDto` và trả `AgentDispatchResultDto`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `AgentDispatchRequestDto` + `AgentExecutionContextContract`.
 * - OUTPUT: `AgentDispatchResultDto` (nháp chờ duyệt, yêu cầu xác nhận hoặc kết quả thực thi).
 * =====================================================================
 */
interface AgentDispatchHandlerContract
{
    /** CHỨC NĂNG: Trả phạm vi module (khớp `ai_agents.module_scope`, vd `'omni_inbox'`). */
    public function moduleScope(): string;

    /** CHỨC NĂNG: Trả nhãn tiếng Việt ngắn gọn của nhóm điều phối. */
    public function label(): string;

    /** CHỨC NĂNG: Trả mô tả nhiệm vụ giúp Center Agent hiểu khi nào giao việc. */
    public function description(): string;

    /** CHỨC NĂNG: Trả gợi ý tham số cần truyền (`target_id`, `directive`, `mode`...). */
    public function inputHint(): string;

    /**
     * CHỨC NĂNG: Trả danh sách chế độ hoạt động hỗ trợ (vd `['draft', 'send']`).
     *
     * @return list<string>
     */
    public function supportedModes(): array;

    /** CHỨC NĂNG: Trả mã quyền Spatie (guard `admin`) bắt buộc để điều khiển nhóm agent này. */
    public function requiredPermission(): ?string;

    /**
     * CHỨC NĂNG: Mô tả các đối tượng/kênh/tên nhân vật (`ai_persona_name`) đang gắn với `$agentCode`
     * giúp Center Agent phân biệt giữa các agent nhân bản (vd: Hoa vs Hùng).
     *
     * @return list<array<string, mixed>>
     */
    public function describeTargets(string $agentCode, AgentExecutionContextContract $context): array;

    /**
     * CHỨC NĂNG: Thực thi hoặc soạn nháp theo chỉ thị truyền từ Center Agent.
     */
    public function dispatch(
        AgentDispatchRequestDto $request,
        AgentExecutionContextContract $context,
    ): AgentDispatchResultDto;
}
