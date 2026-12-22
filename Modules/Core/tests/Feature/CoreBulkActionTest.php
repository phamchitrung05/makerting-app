<?php

namespace Modules\Core\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\Core\Contracts\BulkActionContract;
use Modules\Core\Contracts\BulkActionRegistryContract;
use Modules\Core\DTOs\BulkActionResultDto;
use Modules\Core\Registries\BulkActionRegistry;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test xác minh BulkActionRegistry, schema API
 * `bulk_actions` và endpoint thực thi `POST /api/v1/admin/core/tables/{scope}/bulk`.
 * =====================================================================
 */
class CoreBulkActionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['order.view', 'order.update'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }

        $registry = app(BulkActionRegistryContract::class);
        $registry->register($this->makeServerAction());
        $registry->register($this->makeClientAction());
    }

    private function admin(array $perms = []): User
    {
        static $seq = 0;
        $seq++;

        $user = User::query()->create([
            'name'     => "Bulk Admin {$seq}",
            'email'    => "bulk-admin-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return $user;
    }

    private function makeServerAction(): BulkActionContract
    {
        return new class implements BulkActionContract
        {
            public function scope(): string
            {
                return 'order';
            }

            public function key(): string
            {
                return 'test_mark_urgent';
            }

            public function label(): string
            {
                return 'Đánh dấu gấp';
            }

            public function icon(): string
            {
                return 'tabler-flag';
            }

            public function color(): string
            {
                return 'error';
            }

            public function mode(): string
            {
                return self::MODE_SERVER;
            }

            public function requiredPermission(): ?string
            {
                return 'order.update';
            }

            public function confirm(): ?array
            {
                return [
                    'title'        => 'Đánh dấu gấp hàng loạt',
                    'message'      => 'Áp dụng cho các đơn hàng đã chọn.',
                    'confirm_text' => 'Xác nhận',
                ];
            }

            public function fields(): array
            {
                return [
                    [
                        'key'      => 'is_urgent',
                        'label'    => 'Trạng thái gấp',
                        'type'     => 'select',
                        'required' => true,
                        'options'  => [
                            ['title' => 'Gấp', 'value' => true],
                            ['title' => 'Bình thường', 'value' => false],
                        ],
                    ],
                ];
            }

            public function execute(array $ids, Authenticatable $user, array $payload = []): BulkActionResultDto
            {
                $succeeded = [];
                $errors = [];

                foreach ($ids as $id) {
                    if ($id === 19) {
                        $errors[] = [
                            'id'     => $id,
                            'reason' => 'Đơn hàng đã hoàn thành nên không thể đổi trạng thái gấp.',
                        ];
                        continue;
                    }

                    $succeeded[] = $id;
                }

                return BulkActionResultDto::fromResult($succeeded, $errors);
            }
        };
    }

    private function makeClientAction(): BulkActionContract
    {
        return new class implements BulkActionContract
        {
            public function scope(): string
            {
                return 'order';
            }

            public function key(): string
            {
                return 'test_print_selected';
            }

            public function label(): string
            {
                return 'In đã chọn';
            }

            public function icon(): string
            {
                return 'tabler-printer';
            }

            public function color(): string
            {
                return 'secondary';
            }

            public function mode(): string
            {
                return self::MODE_CLIENT;
            }

            public function requiredPermission(): ?string
            {
                return 'order.view';
            }

            public function confirm(): ?array
            {
                return null;
            }

            public function fields(): array
            {
                return [];
            }

            public function execute(array $ids, Authenticatable $user, array $payload = []): BulkActionResultDto
            {
                return BulkActionResultDto::fromResult([]);
            }
        };
    }

    public function test_registry_is_bound_as_singleton_and_alias(): void
    {
        $byContract = app(BulkActionRegistryContract::class);
        $byClass = app(BulkActionRegistry::class);

        $this->assertInstanceOf(BulkActionRegistry::class, $byContract);
        $this->assertSame($byContract, $byClass);
    }

    public function test_table_schema_returns_bulk_actions_filtered_by_user_permission(): void
    {
        $viewer = $this->admin(['order.view']);
        $editor = $this->admin(['order.view', 'order.update']);

        $viewerRes = $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/v1/admin/core/tables/order')
            ->assertOk();

        $viewerKeys = collect($viewerRes->json('data.bulk_actions'))->pluck('key')->all();
        $this->assertContains('test_print_selected', $viewerKeys);
        $this->assertNotContains('test_mark_urgent', $viewerKeys);

        $editorRes = $this->actingAs($editor, 'sanctum')
            ->getJson('/api/v1/admin/core/tables/order')
            ->assertOk();

        $editorKeys = collect($editorRes->json('data.bulk_actions'))->pluck('key')->all();
        $this->assertContains('test_print_selected', $editorKeys);
        $this->assertContains('test_mark_urgent', $editorKeys);
    }

    public function test_bulk_endpoint_requires_authentication(): void
    {
        $this->postJson('/api/v1/admin/core/tables/order/bulk', [
            'action' => 'test_mark_urgent',
            'ids'    => [1, 2],
        ])->assertUnauthorized();
    }

    public function test_bulk_endpoint_returns_404_for_unknown_scope_or_action(): void
    {
        $admin = $this->admin(['order.view', 'order.update']);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/core/tables/unknown_scope/bulk', [
                'action' => 'test_mark_urgent',
                'ids'    => [1],
            ])
            ->assertNotFound();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/core/tables/order/bulk', [
                'action' => 'non_existent_action',
                'ids'    => [1],
            ])
            ->assertNotFound();
    }

    public function test_bulk_endpoint_returns_403_when_missing_permission(): void
    {
        $viewer = $this->admin(['order.view']);

        $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/v1/admin/core/tables/order/bulk', [
                'action' => 'test_mark_urgent',
                'ids'    => [12, 15],
            ])
            ->assertForbidden();
    }

    public function test_bulk_endpoint_rejects_client_mode_and_invalid_ids_with_422(): void
    {
        $admin = $this->admin(['order.view', 'order.update']);

        // mode: 'client' bị chặn trên server
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/core/tables/order/bulk', [
                'action' => 'test_print_selected',
                'ids'    => [12, 15],
            ])
            ->assertUnprocessable();

        // ids rỗng
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/core/tables/order/bulk', [
                'action' => 'test_mark_urgent',
                'ids'    => [],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids']);

        // ids trùng lặp
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/core/tables/order/bulk', [
                'action' => 'test_mark_urgent',
                'ids'    => [12, 12],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids.0', 'ids.1']);

        // ids vượt quá 100
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/core/tables/order/bulk', [
                'action' => 'test_mark_urgent',
                'ids'    => range(1, 101),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids']);

        // id <= 0
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/core/tables/order/bulk', [
                'action' => 'test_mark_urgent',
                'ids'    => [0, -5],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids.0', 'ids.1']);
    }

    public function test_bulk_endpoint_returns_partial_success_result(): void
    {
        $admin = $this->admin(['order.view', 'order.update']);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/core/tables/order/bulk', [
                'action'  => 'test_mark_urgent',
                'ids'     => [12, 15, 19],
                'payload' => ['is_urgent' => true],
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Đã xử lý 2/3 mục (1 mục bị bỏ qua).')
            ->assertJsonPath('data.action', 'test_mark_urgent')
            ->assertJsonPath('data.total_count', 3)
            ->assertJsonPath('data.succeeded_count', 2)
            ->assertJsonPath('data.failed_count', 1)
            ->assertJsonPath('data.succeeded_ids', [12, 15])
            ->assertJsonPath('data.errors.0.id', 19);
    }
}
