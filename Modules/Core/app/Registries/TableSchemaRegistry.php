<?php

namespace Modules\Core\Registries;

use Modules\Core\Contracts\TableSchemaContract;
use Modules\Core\Contracts\TableSchemaRegistryContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Registry lưu trữ tập trung cấu hình Filter & Cột của các page List.
 * =====================================================================
 */
class TableSchemaRegistry implements TableSchemaRegistryContract
{
    /** @var array<string, TableSchemaContract> */
    private array $schemas = [];

    public function register(TableSchemaContract $schema): void
    {
        $this->schemas[$schema->scope()] = $schema;
    }

    public function has(string $scope): bool
    {
        return isset($this->schemas[$scope]);
    }

    public function get(string $scope): ?TableSchemaContract
    {
        return $this->schemas[$scope] ?? null;
    }

    public function all(): array
    {
        return $this->schemas;
    }

    public function describe(string $scope): ?array
    {
        $schema = $this->get($scope);
        if ($schema === null) {
            return null;
        }

        return [
            'scope'   => $schema->scope(),
            'filters' => array_values($schema->filters()),
            'columns' => array_values($schema->columns()),
        ];
    }
}
