<?php

namespace Modules\AiAgentStudio\Registries;

use InvalidArgumentException;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Contracts\HasSkillDependenciesContract;
use Modules\Core\Contracts\StudioSkillContract;
use Modules\Core\DTOs\SkillReadinessResultDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Registry tổng hợp Skill của toàn hệ thống (Singleton).
 * =====================================================================
 *
 * Cài đặt `AgentSkillRegistryContract` (Tầng 0). Các module Tầng 2/4
 * đăng ký `StudioSkillContract` tại `ServiceProvider::boot()`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register()       : đăng ký 1 StudioSkillContract theo `code`.
 * - has()/get()      : kiểm tra và lấy Skill theo mã `code`.
 * - all()/byModule() : liệt kê toàn bộ hoặc gom nhóm theo module.
 * - resolveMany()    : lọc danh sách Skill khớp với mảng mã.
 * - toMetadataList() : xuất thông tin Skill (không lộ instructions dài) cho API.
 * =====================================================================
 */
class AgentSkillRegistry implements AgentSkillRegistryContract
{
    /** @var array<string, StudioSkillContract> */
    protected array $skills = [];

    /**
     * CHỨC NĂNG: Đăng ký 1 Skill vào Registry (idempotent nếu cùng class; báo lỗi nếu khác class tranh cùng code).
     * INPUT: StudioSkillContract $skill. OUTPUT: void.
     * EXCEPTION: InvalidArgumentException nếu code rỗng hoặc xung đột giữa 2 class khác nhau.
     */
    public function register(StudioSkillContract $skill): void
    {
        $code = trim($skill->code());
        if ($code === '') {
            throw new InvalidArgumentException('Code của StudioSkill không được để trống.');
        }

        if (isset($this->skills[$code])) {
            $existingClass = $this->skills[$code]::class;
            $incomingClass = $skill::class;

            if ($existingClass === $incomingClass) {
                return;
            }

            throw new InvalidArgumentException(
                "Xung đột mã StudioSkill '{$code}': đã đăng ký bởi '{$existingClass}', không thể ghi đè bằng '{$incomingClass}'."
            );
        }

        $this->skills[$code] = $skill;
    }

    /** INPUT: string $code. OUTPUT: bool. */
    public function has(string $code): bool
    {
        return array_key_exists($code, $this->skills);
    }

    /** INPUT: string $code. OUTPUT: ?StudioSkillContract. */
    public function get(string $code): ?StudioSkillContract
    {
        return $this->skills[$code] ?? null;
    }

    /**
     * INPUT: không. OUTPUT: array<string, StudioSkillContract>.
     */
    public function all(): array
    {
        return $this->skills;
    }

    /**
     * CHỨC NĂNG: Gom nhóm Skill theo `module()`.
     * INPUT: không. OUTPUT: array<string, list<StudioSkillContract>>.
     */
    public function byModule(): array
    {
        $grouped = [];
        foreach ($this->skills as $skill) {
            $module = trim($skill->module()) ?: 'general';
            $grouped[$module][] = $skill;
        }

        return $grouped;
    }

    /**
     * CHỨC NĂNG: Trả danh sách Skill hợp lệ từ mảng `code` (giữ thứ tự, loại trùng).
     * INPUT: string[] $codes. OUTPUT: list<StudioSkillContract>.
     */
    public function resolveMany(array $codes): array
    {
        $resolved = [];
        $seen = [];

        foreach ($codes as $code) {
            if (! is_string($code)) {
                continue;
            }
            $trimmed = trim($code);
            if ($trimmed === '' || isset($seen[$trimmed]) || ! $this->has($trimmed)) {
                continue;
            }
            $seen[$trimmed] = true;
            $resolved[] = $this->skills[$trimmed];
        }

        return $resolved;
    }

    /**
     * CHỨC NĂNG: Xuất metadata sạch của tất cả Skill đã đăng ký.
     * INPUT: không. OUTPUT: list<array<string, mixed>>.
     */
    public function toMetadataList(): array
    {
        $list = [];
        foreach ($this->skills as $skill) {
            $dependencies = null;
            $mappingMode = SkillReadinessResultDto::MAPPING_LEGACY_UNMAPPED;

            if ($skill instanceof HasSkillDependenciesContract) {
                $depSet = $skill->dependencies();
                $dependencies = $depSet->toArray();
                $mappingMode = $depSet->isEmpty()
                    ? SkillReadinessResultDto::MAPPING_PURE_INSTRUCTION
                    : SkillReadinessResultDto::MAPPING_DECLARED;
            }

            $list[] = [
                'code'         => $skill->code(),
                'module'       => $skill->module(),
                'name'         => $skill->name(),
                'description'  => $skill->description(),
                'instructions' => $skill->instructions(),
                'files'        => $skill->files(),
                'dependencies' => $dependencies,
                'mapping_mode' => $mappingMode,
            ];
        }

        return $list;
    }
}
