<?php

namespace Modules\Core\Registries;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Contracts\BulkActionContract;
use Modules\Core\Contracts\BulkActionRegistryContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Registry lưu trữ tập trung các Bulk Action theo `scope`.
 * =====================================================================
 */
class BulkActionRegistry implements BulkActionRegistryContract
{
    /** @var array<string, array<string, BulkActionContract>> */
    private array $actions = [];

    /**
     * CHỨC NĂNG: Đăng ký (hoặc ghi đè theo `scope` + `key`) một bulk action.
     */
    public function register(BulkActionContract $action): void
    {
        $this->actions[$action->scope()][$action->key()] = $action;
    }

    /**
     * CHỨC NĂNG: Trả toàn bộ bulk action đã đăng ký cho `scope`.
     *
     * @return list<BulkActionContract>
     */
    public function forScope(string $scope): array
    {
        return array_values($this->actions[$scope] ?? []);
    }

    /**
     * CHỨC NĂNG: Tìm một bulk action theo `scope` và `key` (`null` nếu không tồn tại).
     */
    public function find(string $scope, string $key): ?BulkActionContract
    {
        return $this->actions[$scope][$key] ?? null;
    }

    /**
     * CHỨC NĂNG: Xuất metadata `bulk_actions` cho API bảng Core, đã lọc ẩn action thiếu quyền.
     *
     * @return list<array<string, mixed>>
     */
    public function describeForUser(string $scope, ?Authenticatable $user): array
    {
        $items = [];

        foreach ($this->forScope($scope) as $action) {
            $permission = $action->requiredPermission();
            if ($permission !== null && ($user === null || ! Gate::forUser($user)->allows($permission))) {
                continue;
            }

            $items[] = [
                'key'     => $action->key(),
                'label'   => $action->label(),
                'icon'    => $action->icon(),
                'color'   => $action->color(),
                'mode'    => $action->mode(),
                'confirm' => $action->confirm(),
                'fields'  => array_values($action->fields()),
            ];
        }

        return $items;
    }
}
