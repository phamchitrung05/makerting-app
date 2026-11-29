<?php

namespace Modules\AiAgentStudio\Registries;

use InvalidArgumentException;
use Modules\AiAgentStudio\Contracts\AgentPresetContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Registry tổng hợp các Agent hệ thống mẫu (Preset).
 * =====================================================================
 *
 * Các module Tầng 4 đăng ký Preset mặc định của mình tại `boot()`.
 * `AgentPresetSyncService` đọc danh sách từ đây để đồng bộ vào bảng
 * `ai_agents` (`is_system = true`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register()      : đăng ký 1 AgentPresetContract theo code.
 * - has()           : kiểm tra code Preset đã tồn tại chưa.
 * - get()           : lấy 1 Preset theo code.
 * - all()           : lấy toàn bộ Preset.
 * - byModuleScope() : gom nhóm Preset theo `module_scope`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các instance `AgentPresetContract`.
 * - OUTPUT: Kho Preset in-memory dùng cho sync và khôi phục mặc định.
 * =====================================================================
 */
class AgentPresetRegistry
{
    /** @var array<string, AgentPresetContract> */
    protected array $presets = [];

    /**
     * CHỨC NĂNG: Đăng ký 1 Agent Preset theo `code`.
     * INPUT: AgentPresetContract $preset. OUTPUT: void.
     * EXCEPTION: InvalidArgumentException nếu code rỗng.
     */
    public function register(AgentPresetContract $preset): void
    {
        $code = trim($preset->code());
        if ($code === '') {
            throw new InvalidArgumentException('Code của AgentPreset không được để trống.');
        }

        $this->presets[$code] = $preset;
    }

    /** INPUT: string $code. OUTPUT: bool. */
    public function has(string $code): bool
    {
        return array_key_exists($code, $this->presets);
    }

    /** INPUT: string $code. OUTPUT: ?AgentPresetContract. */
    public function get(string $code): ?AgentPresetContract
    {
        return $this->presets[$code] ?? null;
    }

    /**
     * INPUT: không. OUTPUT: array<string, AgentPresetContract>.
     */
    public function all(): array
    {
        return $this->presets;
    }

    /**
     * CHỨC NĂNG: Gom nhóm Preset theo `module_scope`.
     * INPUT: không. OUTPUT: array<string, list<AgentPresetContract>>.
     */
    public function byModuleScope(): array
    {
        $grouped = [];
        foreach ($this->presets as $preset) {
            $scope = $preset->moduleScope() ?: 'general';
            $grouped[$scope][] = $preset;
        }

        ksort($grouped);

        return $grouped;
    }
}
