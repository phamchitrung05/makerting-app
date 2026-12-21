<?php

namespace Modules\AiAgentStudio\Services\GenericTools;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đọc tập trung cấu hình giới hạn an toàn cho bộ
 * Generic Tools (`config/generic_tools.php`).
 * =====================================================================
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `config('aiagentstudio.generic_tools.*')`.
 * - OUTPUT: Các giá trị giới hạn kiểu mạnh (đã ép ngưỡng hợp lệ).
 * =====================================================================
 */
class GenericToolConfig
{
    /** CHỨC NĂNG: Số dòng mặc định mỗi trang truy vấn. INPUT: không. OUTPUT: int. */
    public function defaultLimit(): int
    {
        return max(1, min($this->maxLimit(), (int) config('aiagentstudio.generic_tools.default_limit', 20)));
    }

    /** CHỨC NĂNG: Trần số dòng tối đa toàn hệ thống. INPUT: không. OUTPUT: int. */
    public function maxLimit(): int
    {
        return max(1, (int) config('aiagentstudio.generic_tools.max_limit', 100));
    }

    /** CHỨC NĂNG: Trần số dòng tương thích ngược cho `filters_json` cũ. INPUT: không. OUTPUT: int. */
    public function legacyMaxLimit(): int
    {
        return max(1, (int) config('aiagentstudio.generic_tools.legacy_max_limit', 20));
    }

    /** CHỨC NĂNG: Tính trần dòng hiệu lực cho 1 entity (module chỉ được phép hạ, không nâng vượt trần chung). */
    public function effectiveMaxLimit(?int $entityMaxPageSize): int
    {
        $global = $this->maxLimit();
        if ($entityMaxPageSize === null || $entityMaxPageSize <= 0) {
            return $global;
        }

        return min($global, $entityMaxPageSize);
    }

    /** CHỨC NĂNG: Số lượng điều kiện filter tối đa trong 1 truy vấn. INPUT: không. OUTPUT: int. */
    public function maxFilters(): int
    {
        return max(1, (int) config('aiagentstudio.generic_tools.max_filters', 10));
    }

    /** CHỨC NĂNG: Số phần tử tối đa trong toán tử `in`. INPUT: không. OUTPUT: int. */
    public function maxInValues(): int
    {
        return max(1, (int) config('aiagentstudio.generic_tools.max_in_values', 50));
    }

    /** CHỨC NĂNG: Số trường tối đa trong `sorts`. INPUT: không. OUTPUT: int. */
    public function maxSorts(): int
    {
        return max(1, (int) config('aiagentstudio.generic_tools.max_sorts', 2));
    }

    /** CHỨC NĂNG: Số nhóm tối đa trả về khi `group_by`. INPUT: không. OUTPUT: int. */
    public function maxGroups(): int
    {
        return max(1, (int) config('aiagentstudio.generic_tools.max_groups', 100));
    }

    /** CHỨC NĂNG: Múi giờ mặc định doanh nghiệp (mặc định `Asia/Ho_Chi_Minh`). INPUT: không. OUTPUT: string. */
    public function defaultTimezone(): string
    {
        $tz = trim((string) config('aiagentstudio.generic_tools.default_timezone', 'Asia/Ho_Chi_Minh'));

        return $tz !== '' ? $tz : 'Asia/Ho_Chi_Minh';
    }
}
