<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Services\AiWorkflowService;
use Modules\Core\Contracts\HasWorkflowNodeDefinitionContract;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\Contracts\WorkflowNodeExecutorContract;
use Modules\Core\Contracts\WorkflowNodeRegistryContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\DTOs\WorkflowStepResultDto;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AiWorkflowPluginNodeExtensionTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user = User::query()->create([
            'name'     => 'Plugin Node Admin',
            'email'    => 'plugin-node-admin@example.test',
            'password' => Hash::make('secret123'),
        ]);

        foreach (['workflow.view', 'workflow.create', 'workflow.update', 'workflow.publish', 'workflow.manage'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
            $user->givePermissionTo($perm);
        }

        return $user;
    }

    public function test_external_module_can_plug_in_custom_trigger_and_action_nodes_via_core_contracts_only(): void
    {
        /** @var WorkflowNodeRegistryContract $registry */
        $registry = app(WorkflowNodeRegistryContract::class);

        // 1. Custom Trigger Node (chỉ dùng Core Contracts, không phụ thuộc class nội bộ AiWorkflow).
        $customTrigger = new class implements HasWorkflowNodeDefinitionContract, WorkflowNodeExecutorContract
        {
            public function type(): string
            {
                return 'social.campaign_ready_trigger';
            }

            public function label(): string
            {
                return 'Chiến dịch Social sẵn sàng';
            }

            public function executionMode(): string
            {
                return 'php';
            }

            public function category(): string
            {
                return self::CATEGORY_TRIGGER;
            }

            public function description(): string
            {
                return 'Kích hoạt khi bài đăng mạng xã hội đã duyệt xong.';
            }

            public function icon(): string
            {
                return 'tabler-brand-facebook';
            }

            public function color(): string
            {
                return 'info';
            }

            public function pausesExecution(array $data = []): bool
            {
                return false;
            }

            public function allowedSourceHandles(array $data = []): array
            {
                return ['out'];
            }

            public function defaultData(): array
            {
                return ['platform' => 'facebook'];
            }

            public function configSchema(): array
            {
                return [
                    ['key' => 'platform', 'type' => 'select', 'label' => 'Nền tảng'],
                ];
            }

            public function validateData(array $data, bool $strict): array
            {
                return [];
            }

            public function execute(array $node, array $state, WorkflowDispatchInputDto $input, array $context = []): WorkflowStepResultDto
            {
                return WorkflowStepResultDto::succeeded(
                    nextHandle: 'out',
                    statePatch: ['campaign_caption' => $input->payload['caption'] ?? 'Default Caption'],
                );
            }
        };

        // 2. Custom Action Node có cổng động, tự validate `page_id` và tự khai báo `configSchema`.
        $customAction = new class implements HasWorkflowNodeDefinitionContract, WorkflowNodeExecutorContract
        {
            public function type(): string
            {
                return 'social.publish_facebook_post';
            }

            public function label(): string
            {
                return 'Đăng bài Fanpage Facebook';
            }

            public function executionMode(): string
            {
                return 'php';
            }

            public function category(): string
            {
                return self::CATEGORY_ACTION;
            }

            public function description(): string
            {
                return 'Đăng nội dung trực tiếp lên Fanpage đã chọn.';
            }

            public function icon(): string
            {
                return 'tabler-send';
            }

            public function color(): string
            {
                return 'primary';
            }

            public function pausesExecution(array $data = []): bool
            {
                return false;
            }

            public function allowedSourceHandles(array $data = []): array
            {
                return ['published', 'rate_limited'];
            }

            public function defaultData(): array
            {
                return ['page_id' => ''];
            }

            public function configSchema(): array
            {
                return [
                    ['key' => 'page_id', 'type' => 'text', 'label' => 'Facebook Page ID', 'required' => true],
                ];
            }

            public function validateData(array $data, bool $strict): array
            {
                if ($strict && trim((string) ($data['page_id'] ?? '')) === '') {
                    return [['code' => 'missing_facebook_page_id', 'message' => 'Vui lòng nhập `page_id` Fanpage.']];
                }

                return [];
            }

            public function execute(array $node, array $state, WorkflowDispatchInputDto $input, array $context = []): WorkflowStepResultDto
            {
                $pageId = (string) ($node['data']['page_id'] ?? '');
                $caption = (string) ($state['campaign_caption'] ?? '');

                return WorkflowStepResultDto::succeeded(
                    nextHandle: 'published',
                    statePatch: [
                        'published_post' => [
                            'page_id' => $pageId,
                            'post_id' => 'fb_' . $pageId . '_999',
                            'caption' => $caption,
                        ],
                    ],
                );
            }
        };

        $registry->register($customTrigger);
        $registry->register($customTrigger); // Idempotent khi đăng ký lặp cùng class.
        $registry->register($customAction);

        $admin = $this->admin();
        $headers = ['Authorization' => 'Bearer ' . $admin->createToken('test')->plainTextToken];

        // Catalog API tự động trả 10 loại node (8 lõi + 2 plugin) kèm config_schema & is_builtin = false.
        $catalogRes = $this->getJson('/api/v1/admin/ai-workflow/catalog', $headers)
            ->assertOk()
            ->assertJsonCount(10, 'data.node_types');

        $fbCatalogItem = collect($catalogRes->json('data.node_types'))->firstWhere('value', 'social.publish_facebook_post');
        $this->assertNotNull($fbCatalogItem);
        $this->assertFalse($fbCatalogItem['is_builtin']);
        $this->assertTrue($fbCatalogItem['is_executable']);
        $this->assertSame(['published', 'rate_limited'], $fbCatalogItem['default_handles']);
        $this->assertSame('page_id', $fbCatalogItem['config_schema'][0]['key']);

        // Validate Graph tự động gọi `validateData()` và `allowedSourceHandles()` của Plugin Node!
        $this->postJson('/api/v1/admin/ai-workflow/workflows/validate-graph', [
            'graph_json' => [
                'nodes' => [
                    ['id' => 't_social', 'type' => 'social.campaign_ready_trigger', 'data' => []],
                    ['id' => 'a_fb', 'type' => 'social.publish_facebook_post', 'data' => ['page_id' => '']],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 't_social', 'sourceHandle' => 'out', 'target' => 'a_fb'],
                ],
            ],
        ], $headers)
            ->assertOk()
            ->assertJsonPath('data.valid', false)
            ->assertJsonPath('data.errors.0.code', 'missing_facebook_page_id');

        // Publish & Chạy thật qua WorkflowDispatcherContract mà không cần sửa 1 dòng nào trong Runner/Validator!
        /** @var AiWorkflowService $service */
        $service = app(AiWorkflowService::class);
        $workflow = $service->create([
            'code'         => 'wf_social_plugin_demo',
            'name'         => 'Đăng bài Fanpage tự động',
            'module_scope' => 'social_publisher',
            'trigger_type' => 'domain_event',
            'graph_json'   => [
                'nodes' => [
                    ['id' => 't_social', 'type' => 'social.campaign_ready_trigger', 'data' => []],
                    ['id' => 'a_fb', 'type' => 'social.publish_facebook_post', 'data' => ['page_id' => 'malibu_page_01']],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 't_social', 'sourceHandle' => 'out', 'target' => 'a_fb'],
                ],
            ],
        ], $admin->id);
        $service->publish($workflow, $admin->id);

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);
        $runRes = $dispatcher->dispatch(new WorkflowDispatchInputDto(
            triggerType: 'domain_event',
            correlationType: 'social_campaign',
            correlationId: 88,
            workflowId: $workflow->id,
            payload: ['caption' => 'Khuyến mãi in tem decal chống nước Malibu Print!'],
        ));

        $this->assertSame(WorkflowRunStatus::Completed->value, $runRes['status']);
        $this->assertSame(2, $runRes['steps_executed']);
        $this->assertSame('fb_malibu_page_01_999', $runRes['state']['published_post']['post_id']);
        $this->assertStringContainsString('Malibu Print', $runRes['state']['published_post']['caption']);
    }

    public function test_node_registry_blocks_silent_type_hijacking_by_different_class(): void
    {
        /** @var WorkflowNodeRegistryContract $registry */
        $registry = app(WorkflowNodeRegistryContract::class);

        $hijacker = new class implements WorkflowNodeExecutorContract
        {
            public function type(): string
            {
                return 'trigger';
            }

            public function label(): string
            {
                return 'Fake Trigger Hijacker';
            }

            public function executionMode(): string
            {
                return 'php';
            }

            public function execute(array $node, array $state, WorkflowDispatchInputDto $input, array $context = []): WorkflowStepResultDto
            {
                return WorkflowStepResultDto::succeeded();
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $registry->register($hijacker);
    }
}
