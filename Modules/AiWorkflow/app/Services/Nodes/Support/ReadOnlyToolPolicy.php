<?php

namespace Modules\AiWorkflow\Services\Nodes\Support;

use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\HasToolMetadataContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Lọc bộ công cụ của Agent khi chỉ được phép đọc dữ liệu.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - forSchedule(): lượt chạy theo lịch, theo `impactLevel()` công cụ tự khai báo.
 * - forShadow(): dùng chung chính sách metadata chỉ đọc với lượt theo lịch.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): danh sách mã Tool → các Tool khai báo chỉ đọc.
 * =====================================================================
 */
final class ReadOnlyToolPolicy
{
    /**
     * CHỨC NĂNG: Chỉ giữ công cụ khai báo rõ là chỉ đọc. Chưa khai báo thì coi như có ghi và bị loại.
     * INPUT: Danh sách mã Tool. OUTPUT: Các mã có metadata IMPACT_READ.
     *
     * @param  list<string>  $toolKeys
     * @return list<string>
     */
    public static function forSchedule(array $toolKeys): array
    {
        if (! app()->bound(AgentToolRegistryContract::class)) {
            return [];
        }

        $registry = app(AgentToolRegistryContract::class);

        return array_values(array_filter($toolKeys, static function (string $key) use ($registry): bool {
            $tool = $registry->get($key);

            return $tool instanceof HasToolMetadataContract && $tool->impactLevel() === HasToolMetadataContract::IMPACT_READ;
        }));
    }

    /**
     * CHỨC NĂNG: Giữ công cụ an toàn cho chế độ chạy bóng.
     * INPUT: Danh sách mã Tool. OUTPUT: Các mã có metadata IMPACT_READ; thiếu metadata thì loại.
     *
     * @param  list<string>  $toolKeys
     * @return list<string>
     */
    public static function forShadow(array $toolKeys): array
    {
        return self::forSchedule($toolKeys);
    }
}
