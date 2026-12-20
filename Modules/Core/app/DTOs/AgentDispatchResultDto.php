<?php

namespace Modules\Core\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến đóng gói kết quả thực thi điều phối từ
 * một `AgentDispatchHandlerContract` trả về cho `AiAgentStudio`
 * (`AgentDispatchResultDto`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): khởi tạo kết quả bất biến (`ok`, `status`, `agentCode`, `message`, `errorCode`, `data`).
 * - toArray(): chuyển đổi sang mảng sạch phục vụ serialize JSON cho LLM tool.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Trạng thái và dữ liệu đầu ra từ handler tầng 4.
 * - OUTPUT: Readonly DTO + mảng JSON chuẩn hóa.
 * =====================================================================
 */
final readonly class AgentDispatchResultDto
{
    /**
     * CHỨC NĂNG: Khởi tạo DTO kết quả điều phối agent.
     *
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public bool $ok,
        public string $status,
        public string $agentCode,
        public ?string $message = null,
        public ?string $errorCode = null,
        public array $data = [],
    ) {}

    /**
     * CHỨC NĂNG: Chuyển DTO sang mảng JSON sạch trả về cho tool `studio.delegate_agent`.
     * INPUT: không. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'ok'         => $this->ok,
            'status'     => $this->status,
            'agent_code' => $this->agentCode,
        ];

        if ($this->errorCode !== null) {
            $payload['error'] = $this->errorCode;
        }
        if ($this->message !== null) {
            $payload['message'] = $this->message;
        }
        if ($this->data !== []) {
            $payload['data'] = $this->data;
        }

        return $payload;
    }
}
