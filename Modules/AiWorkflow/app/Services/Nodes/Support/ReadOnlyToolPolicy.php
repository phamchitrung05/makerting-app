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
 * - forShadow(): chế độ chạy bóng, theo danh sách và tên công cụ như trước nay.
 * =====================================================================
 */
final class ReadOnlyToolPolicy
{
    private const SHADOW_KEYS = ['studio.query_data', 'studio.search_knowledge', 'studio.executive_summary', 'media.attach_library_image'];

    /**
     * CHỨC NĂNG: Chỉ giữ công cụ khai báo rõ là chỉ đọc. Chưa khai báo thì coi như có ghi và bị loại.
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
     *
     * @param  list<string>  $toolKeys
     * @return list<string>
     */
    public static function forShadow(array $toolKeys): array
    {
        return array_values(array_filter(
            $toolKeys,
            static fn (string $key): bool => in_array(strtolower($key), self::SHADOW_KEYS, true)
                || preg_match('/\.(?:query|search|list|get|inspect|lookup|read|summary|check)/', strtolower($key)) === 1,
        ));
    }
}
