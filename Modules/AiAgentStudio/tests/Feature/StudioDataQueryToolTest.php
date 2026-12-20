<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Modules\AiAgentStudio\Agents\DynamicStudioAgent;
use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\AiAgentStudio\Services\Query\StudioDataQueryExecutor;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test nền tảng Giai đoạn 1 cho Universal Data
 * Query Tool (`studio.query_data`, `QueryableEntityRegistry`, Executor & Agent).
 * =====================================================================
 */
class StudioDataQueryToolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::firstOrCreate(['name' => 'demo.view', 'guard_name' => 'admin']);
        Permission::firstOrCreate(['name' => 'secret.view', 'guard_name' => 'admin']);
    }

    private function makeUser(array $perms = []): User
    {
        static $seq = 0;
        $seq++;

        $user = User::query()->create([
            'name'     => "Query Test User {$seq}",
            'email'    => "query-user-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return $user;
    }

    private function makeDemoEntity(string $key = 'demo_item', ?string $perm = 'demo.view'): QueryableEntityContract
    {
        return new class($key, $perm) implements QueryableEntityContract
        {
            public ?QueryEntityRequestDto $lastRequest = null;

            public function __construct(
                protected string $key,
                protected ?string $perm,
            ) {}

            public function entity(): string
            {
                return $this->key;
            }

            public function module(): string
            {
                return 'demo';
            }

            public function label(): string
            {
                return 'Dữ liệu thử nghiệm';
            }

            public function description(): string
            {
                return 'Nguồn dữ liệu mẫu dùng cho kiểm thử Giai đoạn 1.';
            }

            public function requiredPermission(): ?string
            {
                return $this->perm;
            }

            public function allowedFields(): array
            {
                return [
                    'id'          => 'ID bản ghi',
                    'name'        => 'Tên hiển thị',
                    'price'       => 'Đơn giá',
                    'status'      => 'Trạng thái',
                    'description' => 'Mô tả chi tiết',
                ];
            }

            public function defaultFields(): array
            {
                return ['id', 'name', 'price'];
            }

            public function allowedFilters(): array
            {
                return [
                    'status' => 'Trạng thái bản ghi',
                ];
            }

            public function allowedIncludes(): array
            {
                return [
                    'variants' => 'Danh sách biến thể',
                ];
            }

            public function allowedSorts(): array
            {
                return ['id', 'price'];
            }

            public function executeQuery(QueryEntityRequestDto $request): array
            {
                $this->lastRequest = $request;

                return [
                    [
                        'id'           => 101,
                        'name'         => 'Hộp Giấy Kraft',
                        'price'        => 4500,
                        'status'       => $request->filter('status', 'active'),
                        'description'  => str_repeat('A', 2200),
                        'secret_token' => 'SHOULD_NEVER_LEAK',
                        'variants'     => [['id' => 1, 'name' => 'Size M']],
                    ],
                ];
            }
        };
    }

    public function test_registry_and_tool_and_schema_are_wired(): void
    {
        $this->assertTrue(Schema::hasColumn('ai_agents', 'allowed_query_entities_json'));

        $toolRegistry = app(AgentToolRegistryContract::class);
        $queryTool = $toolRegistry->get(QuerySystemDataTool::KEY);
        $this->assertInstanceOf(QuerySystemDataTool::class, $queryTool);
        $this->assertNull($queryTool->requiredPermission());

        /** @var QueryableEntityRegistryContract $entityRegistry */
        $entityRegistry = app(QueryableEntityRegistryContract::class);
        $entityRegistry->register($this->makeDemoEntity('alpha_item', 'demo.view'));
        $entityRegistry->register($this->makeDemoEntity('beta_item', 'secret.view'));

        $this->assertTrue($entityRegistry->has('ALPHA_ITEM'));
        $catalog = $entityRegistry->describeForCatalog(['alpha_item']);
        $this->assertCount(1, $catalog);
        $this->assertSame('alpha_item', $catalog[0]['entity']);
        $this->assertArrayHasKey('price', $catalog[0]['fields']);
    }

    public function test_executor_enforces_entity_whitelist_spatie_permission_and_field_projection(): void
    {
        /** @var QueryableEntityRegistryContract $registry */
        $registry = app(QueryableEntityRegistryContract::class);
        $demoEntity = $this->makeDemoEntity('demo_item', 'demo.view');
        $secretEntity = $this->makeDemoEntity('secret_item', 'secret.view');
        $registry->register($demoEntity);
        $registry->register($secretEntity);

        /** @var StudioDataQueryExecutor $executor */
        $executor = app(StudioDataQueryExecutor::class);

        $noPermUser = $this->makeUser([]);
        $viewerUser = $this->makeUser(['demo.view']);

        // 1. Thiếu entity
        $missingRes = $executor->execute([], new AgentExecutionContext(userId: $viewerUser->id));
        $this->assertFalse($missingRes['ok']);
        $this->assertSame('missing_entity', $missingRes['error']);

        // 2. Chặn entity không nằm trong allowed_query_entities của Agent
        $deniedEntityRes = $executor->execute(
            ['entity' => 'secret_item'],
            new AgentExecutionContext(
                userId: $viewerUser->id,
                variables: ['allowed_query_entities' => ['demo_item']],
            ),
        );
        $this->assertFalse($deniedEntityRes['ok']);
        $this->assertSame('entity_not_allowed', $deniedEntityRes['error']);

        // 3. Chặn khi user không có quyền Spatie của entity
        $deniedPermRes = $executor->execute(
            ['entity' => 'demo_item'],
            new AgentExecutionContext(
                userId: $noPermUser->id,
                variables: ['allowed_query_entities' => ['demo_item']],
            ),
        );
        $this->assertFalse($deniedPermRes['ok']);
        $this->assertSame('permission_denied', $deniedPermRes['error']);

        // 4. Thực thi hợp lệ: lọc field, lọc filter_json, includes, clamp limit, cắt text dài và chặn cột secret_token
        $okRes = $executor->execute(
            [
                'entity'       => 'demo_item',
                'keyword'      => 'Kraft',
                'filters_json' => '{"status":"active","forbidden_col":"hack"}',
                'fields'       => ['name', 'price', 'description', 'secret_token'],
                'includes'     => ['variants', 'unknown_rel'],
                'sort'         => '-price',
                'limit'        => 99,
            ],
            new AgentExecutionContext(
                userId: $viewerUser->id,
                variables: ['allowed_query_entities' => ['demo_item']],
            ),
        );

        $this->assertTrue($okRes['ok']);
        $this->assertSame(1, $okRes['count']);
        $this->assertSame(['name', 'price', 'description'], $okRes['fields']);
        $this->assertSame(['variants'], $okRes['includes']);

        $row = $okRes['items'][0];
        $this->assertSame('Hộp Giấy Kraft', $row['name']);
        $this->assertSame(4500, $row['price']);
        $this->assertArrayNotHasKey('secret_token', $row);
        $this->assertArrayHasKey('variants', $row);
        $this->assertLessThanOrEqual(1503, mb_strlen($row['description'], 'UTF-8'));
        $this->assertSame(['status' => 'active'], $demoEntity->lastRequest?->filters);
        $this->assertSame(20, $demoEntity->lastRequest?->limit);

        // 5. Khi truy vấn đơn lẻ theo id -> maxTextLength mở rộng hơn (<= 4003) & limit = 1
        $tool = app(AgentToolRegistryContract::class)->get(QuerySystemDataTool::KEY);
        $json = $tool->execute(
            ['entity' => 'demo_item', 'id' => 101, 'fields' => ['description']],
            new AgentExecutionContext(
                userId: $viewerUser->id,
                variables: ['allowed_query_entities' => ['demo_item']],
            ),
        );
        $decoded = json_decode($json, true);
        $this->assertTrue($decoded['ok'] ?? false);
        $this->assertSame(1, $demoEntity->lastRequest?->limit);
        $this->assertSame(2200, mb_strlen($decoded['items'][0]['description'] ?? '', 'UTF-8'));
    }

    public function test_dynamic_studio_agent_and_runner_expose_only_allowed_query_entities(): void
    {
        /** @var QueryableEntityRegistryContract $registry */
        $registry = app(QueryableEntityRegistryContract::class);
        $registry->register($this->makeDemoEntity('demo_item', 'demo.view'));
        $registry->register($this->makeDemoEntity('secret_item', 'secret.view'));

        $agent = AiAgent::query()->create([
            'code'                         => 'test_query_agent',
            'name'                         => 'Test Query Agent',
            'module_scope'                 => AiAgent::SCOPE_GENERAL,
            'system_prompt'                => 'Bạn là trợ lý tra cứu.',
            'enabled_tools_json'           => [QuerySystemDataTool::KEY],
            'allowed_query_entities_json'  => ['demo_item'],
            'is_active'                    => true,
        ]);

        $context = new AgentExecutionContext(
            userId: 1,
            variables: ['allowed_query_entities' => ['demo_item']],
        );

        $sdkAgent = new DynamicStudioAgent($agent, [], $context, [], null, $registry);
        $instructions = (string) $sdkAgent->instructions();

        $this->assertStringContainsString('Danh mục dữ liệu có thể tra cứu (`studio.query_data`)', $instructions);
        $this->assertStringContainsString('**demo_item**', $instructions);
        $this->assertStringNotContainsString('secret_item', $instructions);

        // Kiểm tra AgentStudioRunner::enrichContextForAgent() giao cắt chặt chẽ với cấu hình của Agent
        $runner = new class(
            app(\Modules\CoreAi\Services\LaravelAiProviderBridge::class),
            app(AgentToolRegistryContract::class),
            app(\Modules\TaskCenter\Contracts\TaskTrackerContract::class),
            null,
            null,
            $registry,
        ) extends AgentStudioRunner {
            public function exposedEnrich(AgentExecutionContext $ctx, AiAgent $a): AgentExecutionContext
            {
                return $this->enrichContextForAgent($ctx, $a);
            }
        };

        $enriched = $runner->exposedEnrich(
            new AgentExecutionContext(
                userId: 1,
                variables: ['allowed_query_entities' => ['demo_item', 'secret_item']],
            ),
            $agent,
        );
        $this->assertSame(['demo_item'], $enriched->variable('allowed_query_entities'));
    }

    public function test_query_system_data_tool_allows_nullable_or_zero_id_for_list_search(): void
    {
        $user = $this->makeUser(['demo.view']);
        $demoEntity = $this->makeDemoEntity('demo_item', 'demo.view');

        /** @var QueryableEntityRegistryContract $registry */
        $registry = app(QueryableEntityRegistryContract::class);
        $registry->register($demoEntity);

        $context = new AgentExecutionContext(
            userId: $user->id,
            variables: ['allowed_query_entities' => ['demo_item']],
        );

        $tool = new QuerySystemDataTool();
        $sdkTool = $tool->toSdkTool($context);
        $schemaFactory = new \Illuminate\JsonSchema\JsonSchemaTypeFactory();
        $idSpec = $sdkTool->schema($schemaFactory)['id']->toArray();

        $this->assertSame(0, $idSpec['minimum'] ?? null);
        $this->assertTrue(
            ($idSpec['type'] ?? null) === 'integer' && isset($idSpec['nullable'])
                || (is_array($idSpec['type'] ?? null) && in_array('null', $idSpec['type'], true)),
            'Tham số id phải hỗ trợ nullable để LLM không bị ép điền id >= 1 khi tìm danh sách.',
        );

        // id = 0 -> coi là tìm kiếm danh sách, giữ nguyên keyword, filters và limit.
        $resZero = json_decode($tool->execute([
            'entity'       => 'demo_item',
            'id'           => 0,
            'keyword'      => 'ly nhựa',
            'filters_json' => json_encode(['status' => 'active']),
            'limit'        => 10,
        ], $context), true);

        $this->assertTrue($resZero['ok'] ?? false);
        $this->assertNull($demoEntity->lastRequest?->id);
        $this->assertFalse($demoEntity->lastRequest?->isSingleLookup());
        $this->assertSame('ly nhựa', $demoEntity->lastRequest?->keyword);
        $this->assertSame(['status' => 'active'], $demoEntity->lastRequest?->filters);
        $this->assertSame(10, $demoEntity->lastRequest?->limit);

        // id = null -> vẫn tìm danh sách bình thường.
        $tool->execute([
            'entity'  => 'demo_item',
            'id'      => null,
            'keyword' => 'cốc',
            'limit'   => 5,
        ], $context);

        $this->assertNull($demoEntity->lastRequest?->id);
        $this->assertFalse($demoEntity->lastRequest?->isSingleLookup());
        $this->assertSame('cốc', $demoEntity->lastRequest?->keyword);
        $this->assertSame(5, $demoEntity->lastRequest?->limit);

        // id >= 1 -> vẫn là tra cứu chi tiết 1 bản ghi.
        $tool->execute([
            'entity' => 'demo_item',
            'id'     => 18,
            'limit'  => 10,
        ], $context);

        $this->assertSame(18, $demoEntity->lastRequest?->id);
        $this->assertTrue($demoEntity->lastRequest?->isSingleLookup());
        $this->assertSame(1, $demoEntity->lastRequest?->limit);
    }
}
