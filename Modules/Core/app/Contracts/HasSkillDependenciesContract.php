<?php

namespace Modules\Core\Contracts;

use Modules\Core\DTOs\SkillDependencySetDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng tùy chọn cho phép một `StudioSkillContract`
 * khai báo rõ các phụ thuộc (`tools`, `resources`, `knowledge_domains`, `skills`).
 * =====================================================================
 *
 * Đặt tại `Modules/Core` (Tầng 0) tách riêng khỏi `StudioSkillContract`
 * để giữ tương thích ngược 100%:
 * - Skill cũ chưa implement interface này được xem là `legacy_unmapped`
 *   (giữ nguyên hành vi cũ, không tự chặn hay tự cấp quyền).
 * - Skill implement và trả `SkillDependencySetDto::empty()` được xem là
 *   `pure_instruction` (khai báo tường minh không cần Tool — `SK03`).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Không.
 * - OUTPUT: `SkillDependencySetDto` bất biến.
 * =====================================================================
 */
interface HasSkillDependenciesContract
{
    /**
     * CHỨC NĂNG: Trả về tập phụ thuộc mà Skill cần để hoạt động đầy đủ.
     * INPUT: không. OUTPUT: SkillDependencySetDto.
     */
    public function dependencies(): SkillDependencySetDto;
}
