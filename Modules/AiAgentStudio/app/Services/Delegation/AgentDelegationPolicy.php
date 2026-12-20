<?php

namespace Modules\AiAgentStudio\Services\Delegation;

use Modules\AiAgentStudio\Ai\Presets\CentralAssistantPreset;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chính sách kiểm duyệt danh sách Agent được phép điều
 * phối từ Center Agent (`AgentDelegationPolicy`), đọc từ file cấu hình
 * `Modules/AiAgentStudio/config/delegatable_agents.php`.
 * =====================================================================
 *
 * Bảo đảm 3 nguyên tắc an toàn cứng:
 * 1. Luôn chặn `studio.central_assistant` (chống đệ quy vô hạn).
 * 2. Luôn ưu tiên `blocked_codes` cao hơn `allowed_scopes` và `allowed_codes`.
 * 3. Chỉ cho phép agent thuộc `allowed_scopes` (vd `omni_inbox`, tự động bao gồm
 *    cả bản nhân bản Hoa/Hùng) hoặc nằm trong `allowed_codes`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - isAllowed(string $agentCode, string $moduleScope): kiểm tra agent có được điều phối không.
 * - isScopeAllowed(string $moduleScope): kiểm tra 1 scope có trong `allowed_scopes` không.
 * - denialReason(string $agentCode, string $moduleScope): trả lý do bị từ chối rõ ràng.
 * - requiresConfirmation(): kiểm tra có bắt buộc xác nhận 2 bước khi gửi thật không.
 * - defaultMode(): trả chế độ mặc định (`draft`).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mã agent (`code`), phạm vi (`module_scope`) và config `aiagentstudio.delegatable_agents`.
 * - OUTPUT: Kết quả cho phép (`bool`) và thông số chính sách điều phối.
 * =====================================================================
 */
class AgentDelegationPolicy
{
    /**
     * CHỨC NĂNG: Kiểm tra một agent có được Center Agent phép truyền chỉ thị hay không.
     * INPUT: string $agentCode, string $moduleScope. OUTPUT: bool.
     */
    public function isAllowed(string $agentCode, string $moduleScope): bool
    {
        return $this->denialReason($agentCode, $moduleScope) === null;
    }

    /**
     * CHỨC NĂNG: Kiểm tra một `module_scope` có nằm trong `allowed_scopes` hay không.
     * INPUT: string $moduleScope. OUTPUT: bool.
     */
    public function isScopeAllowed(string $moduleScope): bool
    {
        $scope = strtolower(trim($moduleScope));
        if ($scope === '') {
            return false;
        }

        return in_array($scope, $this->normalizedList('allowed_scopes'), true);
    }

    /**
     * CHỨC NĂNG: Trả lý do tiếng Việt nếu agent bị chặn điều phối, hoặc `null` nếu hợp lệ.
     * INPUT: string $agentCode, string $moduleScope. OUTPUT: ?string.
     */
    public function denialReason(string $agentCode, string $moduleScope): ?string
    {
        $code = strtolower(trim($agentCode));
        $scope = strtolower(trim($moduleScope));

        if ($code === strtolower(CentralAssistantPreset::CODE)) {
            return 'Không được điều phối đệ quy vào chính Center Agent.';
        }

        if ($code !== '' && in_array($code, $this->normalizedList('blocked_codes'), true)) {
            return "Agent `{$agentCode}` là agent kỹ thuật/bị chặn trong `config/delegatable_agents.php`, không thuộc phạm vi điều phối của Center Agent.";
        }

        $allowedCodes = $this->normalizedList('allowed_codes');
        if ($code !== '' && in_array($code, $allowedCodes, true)) {
            return null;
        }

        if ($scope !== '' && in_array($scope, $this->normalizedList('allowed_scopes'), true)) {
            return null;
        }

        return "Agent `{$agentCode}` (scope `{$moduleScope}`) không nằm trong danh sách cho phép của `config/delegatable_agents.php`.";
    }

    /**
     * CHỨC NĂNG: Kiểm tra có bắt buộc xác nhận 2 bước (`confirmed = true`) khi gửi thật không.
     * INPUT: không. OUTPUT: bool.
     */
    public function requiresConfirmation(): bool
    {
        return (bool) config('aiagentstudio.delegatable_agents.require_confirmation', true);
    }

    /**
     * CHỨC NĂNG: Trả chế độ mặc định (`draft` hoặc `send`).
     * INPUT: không. OUTPUT: string.
     */
    public function defaultMode(): string
    {
        $mode = strtolower(trim((string) config('aiagentstudio.delegatable_agents.default_mode', 'draft')));

        return in_array($mode, ['draft', 'send'], true) ? $mode : 'draft';
    }

    /**
     * CHỨC NĂNG: Đọc mảng danh sách chuỗi từ config và chuẩn hóa chữ thường.
     *
     * @return list<string>
     */
    private function normalizedList(string $key): array
    {
        $raw = config("aiagentstudio.delegatable_agents.{$key}", []);
        if (! is_array($raw)) {
            return [];
        }

        $items = [];
        foreach ($raw as $entry) {
            $clean = strtolower(trim((string) $entry));
            if ($clean !== '') {
                $items[] = $clean;
            }
        }

        return array_values(array_unique($items));
    }
}
