<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request as ToolRequest;
use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\Registries\AgentToolRegistry;
use Modules\AiAgentStudio\Registries\QueryableEntityRegistry;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Stringable;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Task 1 (GT1) — Phân loại `tool_type`/`impact_level`
 * (`HasToolMetadataContract`), chống ghi đè âm thầm trong `AgentToolRegistry` &
 * `QueryableEntityRegistry` (`G01`) và payload `/tools`.
 * =====================================================================
 */
class ToolMetadataAndRegistryGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('agent.view', 'admin');
    }

    public function test_all_17_registered_tools_have_valid_tool_type_and_impact_level(): void
    {
        /** @var AgentToolRegistryContract $registry */
        $registry = app(AgentToolRegistryContract::class);
        $items = $registry->toMetadataList();

        $this->assertCount(17, $items);

        $expectedTypes = [
            'studio.query_data'                   => [HasToolMetadataContract::TYPE_GENERIC, HasToolMetadataContract::IMPACT_READ],
            'studio.list_resources'               => [HasToolMetadataContract::TYPE_GENERIC, HasToolMetadataContract::IMPACT_READ],
            'studio.describe_resource'            => [HasToolMetadataContract::TYPE_GENERIC, HasToolMetadataContract::IMPACT_READ],
            'studio.aggregate_data'               => [HasToolMetadataContract::TYPE_GENERIC, HasToolMetadataContract::IMPACT_READ],
            'studio.executive_summary'            => [HasToolMetadataContract::TYPE_GENERIC, HasToolMetadataContract::IMPACT_READ],
            'studio.search_knowledge'             => [HasToolMetadataContract::TYPE_GENERIC, HasToolMetadataContract::IMPACT_READ],
            'studio.save_knowledge'               => [HasToolMetadataContract::TYPE_GENERIC, HasToolMetadataContract::IMPACT_WRITE],
            'studio.delegate_agent'               => [HasToolMetadataContract::TYPE_GENERIC, HasToolMetadataContract::IMPACT_WRITE],
            'system.health_check'                 => [HasToolMetadataContract::TYPE_GENERIC, HasToolMetadataContract::IMPACT_READ],
            'omni_inbox.get_conversation_context' => [HasToolMetadataContract::TYPE_SPECIFIC, HasToolMetadataContract::IMPACT_READ],
            'omni_inbox.search_messages'          => [HasToolMetadataContract::TYPE_SPECIFIC, HasToolMetadataContract::IMPACT_READ],
            'omni_inbox.archive_message_media'    => [HasToolMetadataContract::TYPE_SPECIFIC, HasToolMetadataContract::IMPACT_WRITE],
            'omni_inbox.escalate_to_staff'        => [HasToolMetadataContract::TYPE_SPECIFIC, HasToolMetadataContract::IMPACT_WRITE],
            'omni_inbox.update_contact_info'      => [HasToolMetadataContract::TYPE_SPECIFIC, HasToolMetadataContract::IMPACT_WRITE],
            'omni_inbox.reply_quote'              => [HasToolMetadataContract::TYPE_SPECIFIC, HasToolMetadataContract::IMPACT_WRITE],
            'omni_inbox.send_message'             => [HasToolMetadataContract::TYPE_INTEGRATION, HasToolMetadataContract::IMPACT_EXTERNAL],
            'media.generate_image'                => [HasToolMetadataContract::TYPE_INTEGRATION, HasToolMetadataContract::IMPACT_EXTERNAL],
        ];

        $actualByKey = [];
        foreach ($items as $item) {
            $actualByKey[$item['key']] = [$item['tool_type'], $item['impact_level']];
        }

        ksort($expectedTypes);
        ksort($actualByKey);

        $this->assertSame($expectedTypes, $actualByKey);
    }

    public function test_tool_registry_allows_legacy_tool_without_metadata_contract(): void
    {
        $registry = new AgentToolRegistry();
        $registry->register($this->makeDummyTool('legacy.demo'));

        $items = $registry->toMetadataList();
        $this->assertCount(1, $items);
        $this->assertSame('legacy.demo', $items[0]['key']);
        $this->assertSame('unclassified', $items[0]['tool_type']);
        $this->assertSame('unknown', $items[0]['impact_level']);
    }

    public function test_tool_registry_is_idempotent_for_same_class_and_rejects_different_class_collision(): void
    {
        $registry = new AgentToolRegistry();
        $tool1 = new QuerySystemDataTool();
        $tool2 = new QuerySystemDataTool();

        // Đăng ký lặp cùng class -> an toàn không lỗi, chỉ có 1 bản ghi.
        $registry->register($tool1);
        $registry->register($tool2);
        $this->assertCount(1, $registry->all());

        // Đăng ký khác class nhưng trùng key -> báo xung đột rõ ràng.
        $colliding = $this->makeDummyTool(QuerySystemDataTool::KEY);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Xung đột khóa StudioTool '" . QuerySystemDataTool::KEY . "'");
        $registry->register($colliding);
    }

    public function test_queryable_entity_registry_is_idempotent_for_same_class_and_rejects_collision(): void
    {
        $registry = new QueryableEntityRegistry();
        $entityA = $this->makeDummyEntityA('orders_demo');
        $entityASame = $this->makeDummyEntityA('orders_demo');

        $registry->register($entityA);
        $registry->register($entityASame);
        $this->assertCount(1, $registry->all());

        $entityB = $this->makeDummyEntityB('orders_demo');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Xung đột khóa QueryableEntity 'orders_demo'");
        $registry->register($entityB);
    }

    public function test_tools_catalog_api_exposes_tool_type_metadata_and_type_counts(): void
    {
        $admin = User::query()->create([
            'name'     => 'Catalog Admin',
            'email'    => 'catalog_' . uniqid() . '@makerting.local',
            'password' => Hash::make('secret12345'),
        ]);
        $admin->givePermissionTo('agent.view');
        $headers = ['Authorization' => 'Bearer ' . $admin->createToken('test')->plainTextToken];

        $response = $this->getJson('/api/v1/admin/ai-agent-studio/tools', $headers)
            ->assertOk()
            ->assertJsonPath('data.type_counts.generic', 9)
            ->assertJsonPath('data.type_counts.specific', 6)
            ->assertJsonPath('data.type_counts.integration', 2);

        $items = $response->json('data.items');
        $this->assertCount(17, $items);
        $this->assertArrayHasKey('tool_type', $items[0]);
        $this->assertArrayHasKey('impact_level', $items[0]);
        $this->assertCount(9, $response->json('data.grouped_by_type.generic'));
        $this->assertCount(6, $response->json('data.grouped_by_type.specific'));
        $this->assertCount(2, $response->json('data.grouped_by_type.integration'));
    }

    private function makeDummyTool(string $key): StudioToolContract
    {
        return new class($key) implements StudioToolContract
        {
            public function __construct(private readonly string $toolKey) {}

            public function key(): string
            {
                return $this->toolKey;
            }

            public function module(): string
            {
                return 'demo';
            }

            public function label(): string
            {
                return 'Dummy Tool';
            }

            public function description(): string
            {
                return 'Dummy tool for testing.';
            }

            public function requiredPermission(): ?string
            {
                return null;
            }

            public function toSdkTool(AgentExecutionContextContract $context): Tool
            {
                return new class implements Tool
                {
                    public function description(): Stringable|string
                    {
                        return 'dummy';
                    }

                    public function handle(ToolRequest $request): Stringable|string
                    {
                        return '{}';
                    }

                    public function schema(JsonSchema $schema): array
                    {
                        return [];
                    }
                };
            }
        };
    }

    private function makeDummyEntityA(string $key): QueryableEntityContract
    {
        return new class($key) implements QueryableEntityContract
        {
            public function __construct(private readonly string $entityKey) {}

            public function entity(): string { return $this->entityKey; }
            public function module(): string { return 'module_a'; }
            public function label(): string { return 'Entity A'; }
            public function description(): string { return 'Entity A'; }
            public function requiredPermission(): ?string { return null; }
            public function allowedFields(): array { return ['id' => 'ID']; }
            public function defaultFields(): array { return ['id']; }
            public function allowedFilters(): array { return []; }
            public function allowedIncludes(): array { return []; }
            public function allowedSorts(): array { return ['id']; }
            public function executeQuery(QueryEntityRequestDto $request): array { return []; }
        };
    }

    private function makeDummyEntityB(string $key): QueryableEntityContract
    {
        return new class($key) implements QueryableEntityContract
        {
            public function __construct(private readonly string $entityKey) {}

            public function entity(): string { return $this->entityKey; }
            public function module(): string { return 'module_b'; }
            public function label(): string { return 'Entity B'; }
            public function description(): string { return 'Entity B'; }
            public function requiredPermission(): ?string { return null; }
            public function allowedFields(): array { return ['id' => 'ID']; }
            public function defaultFields(): array { return ['id']; }
            public function allowedFilters(): array { return []; }
            public function allowedIncludes(): array { return []; }
            public function allowedSorts(): array { return ['id']; }
            public function executeQuery(QueryEntityRequestDto $request): array { return []; }
        };
    }
}
