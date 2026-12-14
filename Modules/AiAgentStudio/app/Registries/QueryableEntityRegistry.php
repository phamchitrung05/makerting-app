<?php

namespace Modules\AiAgentStudio\Registries;

use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;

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
     * CHỨC NĂNG: Đăng ký (hoặc cập nhật nếu trùng khóa) 1 nguồn dữ liệu đọc vào Registry.
     * INPUT: QueryableEntityContract $entity. OUTPUT: void.
     */
    public function register(QueryableEntityContract $entity): void
    {
        $key = $this->normalizeKey($entity->entity());
        if ($key === '') {
            return;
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

        return array_map(static fn (QueryableEntityContract $entity): array => [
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
        ], $targets);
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
