<?php

namespace Modules\AiAgentStudio\Registries;

use InvalidArgumentException;
use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Contracts\SupportsAggregationContract;
use Modules\Core\Contracts\SupportsTypedFiltersContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ đăng ký tập trung các nguồn dữ liệu đọc được
 * cho Universal Data Query Tool (`studio.query_data`).
 * =====================================================================
 *
 * Cài đặt `QueryableEntityRegistryContract` (Tầng 0) dưới dạng singleton ở
 * Tầng 3 (`AiAgentStudio`). Các module nghiệp vụ (`Product`, `Order`, `Customer`,
 * `Media`, `VisualStyle`, `WritingStyle`) tự gọi `register()` qua `RegisterAiStudio`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register()           : chuẩn hóa khóa và đăng ký 1 `QueryableEntityContract`.
 * - has() / get() / all(): kiểm tra và đọc danh sách entity đã đăng ký.
 * - resolveMany()        : rút danh sách entity hợp lệ từ mảng khóa.
 * - describeForCatalog() : sắp xếp theo module/entity và xuất metadata cho UI & prompt Agent.
 * - normalizeKey()       : chuẩn hóa khóa entity về chữ thường bỏ khoảng trắng.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các instance `QueryableEntityContract` do module đăng ký lúc boot.
 * - OUTPUT: Kho tra cứu entity và danh mục metadata chuẩn hóa.
 * =====================================================================
 */
class QueryableEntityRegistry implements QueryableEntityRegistryContract
{
    /** @var array<string, QueryableEntityContract> */
    protected array $entities = [];

    /**
     * CHỨC NĂNG: Đăng ký 1 nguồn dữ liệu đọc vào Registry (an toàn idempotent khi cùng class; báo lỗi nếu khác class tranh cùng key).
     * INPUT: QueryableEntityContract $entity. OUTPUT: void.
     * EXCEPTION: InvalidArgumentException nếu 2 class khác nhau cùng đăng ký 1 khóa entity.
     */
    public function register(QueryableEntityContract $entity): void
    {
        $key = $this->normalizeKey($entity->entity());
        if ($key === '') {
            return;
        }

        if (isset($this->entities[$key])) {
            $existingClass = $this->entities[$key]::class;
            $incomingClass = $entity::class;

            if ($existingClass === $incomingClass) {
                return;
            }

            throw new InvalidArgumentException(
                "Xung đột khóa QueryableEntity '{$key}': đã đăng ký bởi '{$existingClass}', không thể ghi đè bằng '{$incomingClass}'."
            );
        }

        $this->entities[$key] = $entity;
    }

    /**
     * CHỨC NĂNG: Kiểm tra khóa entity đã đăng ký hay chưa.
     * INPUT: string $entityKey. OUTPUT: bool.
     */
    public function has(string $entityKey): bool
    {
        return isset($this->entities[$this->normalizeKey($entityKey)]);
    }

    /**
     * CHỨC NĂNG: Truy xuất 1 `QueryableEntityContract` theo khóa entity.
     * INPUT: string $entityKey. OUTPUT: ?QueryableEntityContract.
     */
    public function get(string $entityKey): ?QueryableEntityContract
    {
        return $this->entities[$this->normalizeKey($entityKey)] ?? null;
    }

    /**
     * CHỨC NĂNG: Trả toàn bộ bản đồ `entityKey => QueryableEntityContract` đã đăng ký.
     * INPUT: không. OUTPUT: array<string, QueryableEntityContract>.
     *
     * @return array<string, QueryableEntityContract>
     */
    public function all(): array
    {
        return $this->entities;
    }

    /**
     * CHỨC NĂNG: Lọc và trả danh sách entity hợp lệ ứng với mảng khóa đầu vào.
     * INPUT: list<string> $entityKeys. OUTPUT: list<QueryableEntityContract>.
     *
     * @param  list<string>  $entityKeys
     * @return list<QueryableEntityContract>
     */
    public function resolveMany(array $entityKeys): array
    {
        $resolved = [];
        foreach ($entityKeys as $rawKey) {
            $key = $this->normalizeKey((string) $rawKey);
            if ($key !== '' && isset($this->entities[$key])) {
                $resolved[] = $this->entities[$key];
            }
        }

        return $resolved;
    }

    /**
     * CHỨC NĂNG: Xuất danh mục metadata các entity (sắp xếp theo module và khóa entity) cho UI & prompt LLM.
     * INPUT: ?list<string> $onlyKeys. OUTPUT: list<array<string, mixed>>.
     *
     * @param  list<string>|null  $onlyKeys
     * @return list<array<string, mixed>>
     */
    public function describeForCatalog(?array $onlyKeys = null): array
    {
        $targets = $onlyKeys === null
            ? array_values($this->entities)
            : $this->resolveMany($onlyKeys);

        usort($targets, static function (QueryableEntityContract $a, QueryableEntityContract $b): int {
            $modCmp = strcmp($a->module(), $b->module());

            return $modCmp !== 0 ? $modCmp : strcmp($a->entity(), $b->entity());
        });

        return array_map(static function (QueryableEntityContract $entity): array {
            $supportsTyped = $entity instanceof SupportsTypedFiltersContract;
            $supportsAggregate = $entity instanceof SupportsAggregationContract;
            $fieldDefs = $supportsTyped ? $entity->fieldDefinitions() : [];
            $groupBy = [];

            foreach ($fieldDefs as $fieldKey => $def) {
                if (! empty($def['groupable'])) {
                    $groupBy[] = $fieldKey;
                }
            }

            return [
                'entity'              => strtolower(trim($entity->entity())),
                'module'              => $entity->module(),
                'label'               => $entity->label(),
                'description'         => $entity->description(),
                'required_permission' => $entity->requiredPermission(),
                'fields'              => $entity->allowedFields(),
                'default_fields'      => $entity->defaultFields(),
                'filters'             => $entity->allowedFilters(),
                'includes'            => $entity->allowedIncludes(),
                'sorts'               => $entity->allowedSorts(),
                'supports_typed'      => $supportsTyped,
                'supports_aggregate'  => $supportsAggregate,
                'operations'          => $supportsTyped ? array_values(array_unique($entity->supportedOperations())) : ['query'],
                'field_definitions'   => $fieldDefs,
                'group_by'            => $groupBy,
                'max_page_size'       => $supportsTyped
                    ? min((int) config('aiagentstudio.generic_tools.max_limit', 100), $entity->maxPageSize() ?: (int) config('aiagentstudio.generic_tools.max_limit', 100))
                    : (int) config('aiagentstudio.generic_tools.legacy_max_limit', 20),
            ];
        }, $targets);
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa khóa entity về chữ thường không khoảng trắng thừa.
     * INPUT: string $key. OUTPUT: string.
     */
    protected function normalizeKey(string $key): string
    {
        return strtolower(trim($key));
    }
}
