<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Tools\Request as ToolRequest;
use Laravel\Ai\Tools\ToolNameResolver;
use Modules\AiAgentStudio\Agents\DynamicStructuredStudioAgent;
use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentExecution;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\AiAgentStudio\Services\Query\StudioDataQueryExecutor;
use Modules\AiAgentStudio\Tools\AuthorizedSdkToolWrapper;
use Modules\AiAgentStudio\Tools\ToolTraceCollector;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Services\CredentialVault;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\Customer\Models\Customer;
use Modules\Identity\Models\User;
use Modules\Media\Models\MediaAsset;
use Modules\OmniInbox\Ai\Presets\SalesConsultantPreset;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\WritingStyle\Enums\WritingContentType;
use Modules\WritingStyle\Enums\WritingProfileStatus;
use Modules\WritingStyle\Models\WritingProfile;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ kiểm thử chuyên sâu Giai đoạn 5 cho Universal Data
 * Query Tool (`studio.query_data`) — bao phủ SDK Wrapper, Structured Agent,
 * Runner end-to-end, bảo mật input/wildcard/permission và Migration rollback.
 * =====================================================================
 */
class StudioDataQueryVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'product.view',
            'order.view',
            'customer.view',
            'media.view',
            'visual.style.view',
            'writing.profile.view',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }
    }

    private function makeUser(array $perms = [], ?string $role = null): User
    {
        static $seq = 0;
        $seq++;

        $user = User::query()->create([
            'name'     => "Phase5 Verifier {$seq}",
            'email'    => "phase5-verifier-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        if ($role !== null) {
            $roleModel = Role::firstOrCreate(['name' => $role, 'guard_name' => 'admin']);
            $user->assignRole($roleModel);
        }

        return $user;
    }

    public function test_authorized_sdk_tool_wrapper_wraps_query_system_data_tool_and_records_traces(): void
    {
        $user = $this->makeUser(['product.view']);

        Product::query()->create([
            'name'   => 'Túi Giấy Ivory 250gsm',
            'sku'    => 'TG-IVORY-250',
            'price'  => 6200,
            'status' => ProductStatus::Active->value,
        ]);

        $studioTool = app(AgentToolRegistryContract::class)->get(QuerySystemDataTool::KEY);
        $this->assertInstanceOf(QuerySystemDataTool::class, $studioTool);

        $traces = new ToolTraceCollector();
        $wrapper = new AuthorizedSdkToolWrapper(
            $studioTool,
            new AgentExecutionContext(
                userId: $user->id,
                variables: ['allowed_query_entities' => ['product']],
            ),
            $traces,
        );

        // 1. Tên SDK tuân chuẩn OpenAI/Gemini/Anthropic (^[a-zA-Z0-9_-]{1,64}$)
        $sdkName = ToolNameResolver::resolve($wrapper);
        $this->assertSame('studio_query_data', $sdkName);
        $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_-]{1,64}$/', $sdkName);

        // 2. JSON Schema dựng đầy đủ tham số để LLM gọi được
        $schema = $wrapper->schema(new JsonSchemaTypeFactory());
        foreach (['entity', 'id', 'code', 'keyword', 'filters_json', 'fields', 'includes', 'sort', 'limit'] as $key) {
            $this->assertArrayHasKey($key, $schema);
        }

        // 3. Thực thi thật qua Wrapper -> trả JSON sạch và ghi trace đầy đủ
        $rawOut = (string) $wrapper->handle(new ToolRequest([
            'entity'  => 'product',
            'keyword' => 'Ivory',
            'fields'  => ['name', 'sku', 'price'],
        ]));

        $decoded = json_decode($rawOut, true);
        $this->assertTrue($decoded['ok'] ?? false);
        $this->assertSame(1, $decoded['count'] ?? 0);
        $this->assertSame('TG-IVORY-250', $decoded['items'][0]['sku'] ?? null);

        $recorded = $traces->all();
        $this->assertCount(1, $recorded);
        $this->assertSame(QuerySystemDataTool::KEY, $recorded[0]['tool_key']);
        $this->assertSame('studio_query_data', $recorded[0]['sdk_name']);
        $this->assertSame('ok', $recorded[0]['status']);
    }

    public function test_dynamic_structured_agent_and_runner_wire_query_entities_for_sales_consultant(): void
    {
        app(AgentPresetSyncService::class)->syncAll();
        $salesAgent = AiAgent::query()->where('code', SalesConsultantPreset::CODE)->firstOrFail();

        $user = $this->makeUser(['product.view', 'order.view']);
        $registry = app(QueryableEntityRegistryContract::class);

        // 1. DynamicStructuredStudioAgent bơm đúng catalog 6 entity vào system instructions
        $structured = new DynamicStructuredStudioAgent(
            $salesAgent,
            [],
            new AgentExecutionContext(
                userId: $user->id,
                variables: ['allowed_query_entities' => $salesAgent->allowedQueryEntities()],
            ),
            [],
            null,
            null,
            $registry,
        );

        $instructions = (string) $structured->instructions();
        $this->assertStringContainsString('Danh mục dữ liệu có thể tra cứu (`studio.query_data`)', $instructions);
        foreach (['product', 'order', 'customer', 'media', 'visual_style', 'writing_style'] as $entityKey) {
            $this->assertStringContainsString("**{$entityKey}**", $instructions);
        }

        // 2. Khi Agent KHÔNG bật studio.query_data -> không chèn section catalog (tiết kiệm token)
        $noToolAgent = AiAgent::query()->create([
            'code'                        => 'phase5.no_query_tool',
            'name'                        => 'No Query Tool Agent',
            'module_scope'                => AiAgent::SCOPE_GENERAL,
            'system_prompt'               => 'Chỉ trả lời văn bản thuần.',
            'enabled_tools_json'          => [],
            'allowed_query_entities_json' => ['product'],
            'output_schema_json'          => [
                'reply' => ['type' => 'string', 'required' => true],
            ],
            'is_active'                   => true,
        ]);

        $noToolSdk = new DynamicStructuredStudioAgent(
            $noToolAgent,
            [],
            new AgentExecutionContext(userId: $user->id, variables: ['allowed_query_entities' => ['product']]),
            [],
            null,
            null,
            $registry,
        );
        $this->assertStringNotContainsString('Danh mục dữ liệu có thể tra cứu', (string) $noToolSdk->instructions());

        // 3. Chạy AgentStudioRunner::runSync() end-to-end với SalesConsultantPreset (fake response)
        $vault = app(CredentialVault::class);
        $provider = AiProvider::query()->create([
            'key'               => 'openai-phase5-test',
            'name'              => 'OpenAI Phase5 Test',
            'kind'              => AiProvider::KIND_OFFICIAL,
            'driver'            => AiProvider::DRIVER_OPENAI,
            'base_url'          => 'https://api.openai.com/v1',
            'api_key_encrypted' => $vault->encrypt('sk-phase5-test'),
            'is_active'         => true,
        ]);
        AiModel::query()->create([
            'ai_provider_id'    => $provider->id,
            'remote_model_id'   => 'gpt-4o-mini',
            'label'             => 'GPT-4o Mini Phase5',
            'capabilities_json' => [AiModel::CAP_TEXT_GENERATION, AiModel::CAP_TOOL_CALLING, AiModel::CAP_STRUCTURED_OUTPUT],
            'pricing_json'      => ['input_per_mtok' => 0.15, 'output_per_mtok' => 0.60],
            'is_enabled'        => true,
            'is_available'      => true,
        ]);

        DynamicStructuredStudioAgent::fake([
            [
                'reply_text'   => 'Dạ em gửi anh báo giá hộp kraft ạ.',
                'confidence'   => 0.95,
                'needs_human'  => false,
                'handoff_note' => '',
            ],
        ]);

        /** @var AgentStudioRunner $runner */
        $runner = app(AgentStudioRunner::class);
        $result = $runner->runSync(new AgentRunInputDto(
            agentCodeOrId: $salesAgent->code,
            prompt: 'Báo giá giúp mình hộp giấy kraft 500 cái',
            context: new AgentExecutionContext(userId: $user->id),
        ));

        $this->assertSame('Dạ em gửi anh báo giá hộp kraft ạ.', $result->structuredData['reply_text'] ?? null);
        $execution = AiAgentExecution::query()->findOrFail($result->executionId);
        $this->assertSame(AiAgentExecution::STATUS_COMPLETED, $execution->status);
    }

    public function test_executor_hardening_against_malformed_inputs_and_edge_cases(): void
    {
        $user = $this->makeUser(['product.view', 'order.view']);

        Product::query()->create([
            'name'   => 'Hộp A Giá Thấp',
            'sku'    => 'HOP-LOW',
            'price'  => 2000,
            'status' => ProductStatus::Active->value,
        ]);
        Product::query()->create([
            'name'   => 'Hộp B Giá Cao',
            'sku'    => 'HOP-HIGH',
            'price'  => 9000,
            'status' => ProductStatus::Active->value,
        ]);

        $edgeCustomer = Customer::query()->create([
            'name'      => 'Khách Test Edge',
            'phone'     => '0909111222',
            'is_active' => true,
        ]);

        Order::query()->create([
            'order_code'     => 'ORD-EDGE-01',
            'customer_id'    => $edgeCustomer->id,
            'status'         => OrderStatus::Pending->value,
            'payment_status' => OrderPaymentStatus::Unpaid->value,
            'subtotal'       => 500000,
            'total_amount'   => 500000,
            'paid_amount'    => 0,
            'internal_note'  => 'BÍ MẬT KHÔNG ĐƯỢC LỘ',
        ]);

        /** @var StudioDataQueryExecutor $executor */
        $executor = app(StudioDataQueryExecutor::class);
        $ctx = new AgentExecutionContext(
            userId: $user->id,
            variables: ['allowed_query_entities' => ['product', 'order']],
        );

        // 1. id = "0", -5, "abc" KHÔNG bị ép thành whereKey(0) -> vẫn truy vấn danh sách bình thường
        foreach (['0', -5, 'abc'] as $invalidId) {
            $res = $executor->execute([
                'entity' => 'product',
                'id'     => $invalidId,
                'fields' => ['sku'],
            ], $ctx);
            $this->assertTrue($res['ok'], "Invalid id={$invalidId} should gracefully fall back to list mode");
            $this->assertSame(2, $res['count']);
        }

        // 2. filters_json bị lỗi cú pháp JSON -> không crash, tự bỏ qua filter lỗi
        $malformedFilterRes = $executor->execute([
            'entity'       => 'product',
            'filters_json' => '{not valid json',
            'fields'       => ['sku'],
        ], $ctx);
        $this->assertTrue($malformedFilterRes['ok']);
        $this->assertSame(2, $malformedFilterRes['count']);

        // 3. sort = '--price' được chuẩn hóa thành '-price' (giảm dần); sort độc hại bị bỏ qua an toàn
        $doubleDashSort = $executor->execute([
            'entity' => 'product',
            'sort'   => '--price',
            'fields' => ['sku', 'price'],
        ], $ctx);
        $this->assertTrue($doubleDashSort['ok']);
        $this->assertSame('HOP-HIGH', $doubleDashSort['items'][0]['sku'] ?? null);
        $this->assertSame('HOP-LOW', $doubleDashSort['items'][1]['sku'] ?? null);

        $injectionSort = $executor->execute([
            'entity' => 'product',
            'sort'   => '-price; DROP TABLE products;',
            'fields' => ['sku'],
        ], $ctx);
        $this->assertTrue($injectionSort['ok']);
        $this->assertSame(2, $injectionSort['count']);

        // 4. limit <= 0 bị kẹp về tối thiểu 1
        $zeroLimit = $executor->execute([
            'entity' => 'product',
            'limit'  => 0,
            'fields' => ['sku'],
        ], $ctx);
        $this->assertTrue($zeroLimit['ok']);
        $this->assertSame(1, $zeroLimit['count']);

        // 5. Truyền toàn field cấm/không tồn tại -> fallback defaultFields, tuyệt đối không lộ internal_note
        $forbiddenFieldsRes = $executor->execute([
            'entity' => 'order',
            'fields' => ['internal_note', 'password', 'nonexistent_col'],
        ], $ctx);
        $this->assertTrue($forbiddenFieldsRes['ok']);
        $this->assertSame(1, $forbiddenFieldsRes['count']);
        $this->assertArrayNotHasKey('internal_note', $forbiddenFieldsRes['items'][0]);
        $this->assertArrayHasKey('order_code', $forbiddenFieldsRes['items'][0]);
    }

    public function test_product_query_entity_blocks_draft_and_inactive_by_default_and_allows_explicit_override(): void
    {
        $user = $this->makeUser(['product.view']);

        Product::query()->create([
            'name'   => 'Sản phẩm Active',
            'sku'    => 'SP-ACT',
            'price'  => 3000,
            'status' => ProductStatus::Active->value,
        ]);
        Product::query()->create([
            'name'   => 'Sản phẩm Draft Nội Bộ',
            'sku'    => 'SP-DRF',
            'price'  => 1000,
            'status' => ProductStatus::Draft->value,
        ]);
        Product::query()->create([
            'name'   => 'Sản phẩm Ngưng Bán',
            'sku'    => 'SP-INA',
            'price'  => 5000,
            'status' => ProductStatus::Inactive->value,
        ]);

        /** @var StudioDataQueryExecutor $executor */
        $executor = app(StudioDataQueryExecutor::class);
        $defaultCtx = new AgentExecutionContext(
            userId: $user->id,
            variables: ['allowed_query_entities' => ['product']],
        );

        // Prompt injection cố đòi status = draft / inactive / all -> vẫn khóa chặt ở active!
        foreach (['draft', 'inactive', 'all'] as $attemptedStatus) {
            $res = $executor->execute([
                'entity'  => 'product',
                'filters' => ['status' => $attemptedStatus],
                'fields'  => ['sku', 'status'],
            ], $defaultCtx);

            $this->assertTrue($res['ok']);
            $this->assertSame(1, $res['count'], "Attempted status={$attemptedStatus} must still only return active products");
            $this->assertSame('SP-ACT', $res['items'][0]['sku'] ?? null);
        }

        // Ngữ cảnh nội bộ bật tường minh allow_inactive_products = true -> được phép đọc draft
        $internalCtx = new AgentExecutionContext(
            userId: $user->id,
            variables: [
                'allowed_query_entities'  => ['product'],
                'allow_inactive_products' => true,
            ],
        );

        $draftRes = $executor->execute([
            'entity'  => 'product',
            'filters' => ['status' => 'draft'],
            'fields'  => ['sku', 'status'],
        ], $internalCtx);

        $this->assertTrue($draftRes['ok']);
        $this->assertSame(1, $draftRes['count']);
        $this->assertSame('SP-DRF', $draftRes['items'][0]['sku'] ?? null);
    }

    public function test_like_wildcards_are_escaped_literally_across_query_entities(): void
    {
        $user = $this->makeUser([
            'order.view',
            'customer.view',
            'media.view',
            'visual.style.view',
            'writing.profile.view',
        ]);

        $customer = Customer::query()->create([
            'name'      => 'Nguyễn Văn Bình',
            'phone'     => '0901234567',
            'is_active' => true,
        ]);

        Order::query()->create([
            'order_code'     => 'ORD-WILD-01',
            'customer_id'    => $customer->id,
            'status'         => OrderStatus::Pending->value,
            'payment_status' => OrderPaymentStatus::Unpaid->value,
            'subtotal'       => 100000,
            'total_amount'   => 100000,
            'paid_amount'    => 0,
        ]);

        MediaAsset::query()->create([
            'kind'            => MediaAsset::KIND_IMAGE,
            'visibility'      => MediaAsset::VISIBILITY_PUBLIC,
            'folder'          => 'products/kraft',
            'title'           => 'Giảm 50% hộp kraft',
            'tags'            => ['sale'],
            'checksum_sha256' => hash('sha256', 'wild-50-percent'),
        ]);
        MediaAsset::query()->create([
            'kind'            => MediaAsset::KIND_IMAGE,
            'visibility'      => MediaAsset::VISIBILITY_PUBLIC,
            'folder'          => 'products/kraft',
            'title'           => 'Giảm 500 hộp kraft',
            'tags'            => ['normal'],
            'checksum_sha256' => hash('sha256', 'wild-500-normal'),
        ]);

        VisualStyle::query()->create([
            'name'       => 'Clean Studio',
            'status'     => 'active',
            'is_enabled' => true,
            'dna_json'   => ['camera' => ['shot_medium' => 'studio']],
        ]);

        WritingProfile::query()->create([
            'name'         => 'Văn phong chuẩn',
            'content_type' => WritingContentType::SalesConsultation->value,
            'language'     => 'vi',
            'status'       => WritingProfileStatus::Active->value,
            'is_enabled'   => true,
            'dna_json'     => ['style_summary' => 'Ngắn gọn rõ ràng'],
        ]);

        /** @var StudioDataQueryExecutor $executor */
        $executor = app(StudioDataQueryExecutor::class);
        $ctx = new AgentExecutionContext(
            userId: $user->id,
            variables: [
                'allowed_query_entities' => ['order', 'customer', 'media', 'visual_style', 'writing_style'],
            ],
        );

        // Ký tự '%' KHÔNG được khớp hàng loạt như SQL wildcard
        $this->assertSame(0, $executor->execute(['entity' => 'order', 'filters' => ['customer_phone' => '%']], $ctx)['count']);
        $this->assertSame(0, $executor->execute(['entity' => 'customer', 'filters' => ['phone' => '%']], $ctx)['count']);
        $this->assertSame(0, $executor->execute(['entity' => 'media', 'filters' => ['folder' => '%']], $ctx)['count']);
        $this->assertSame(0, $executor->execute(['entity' => 'visual_style', 'keyword' => '%'], $ctx)['count']);
        $this->assertSame(0, $executor->execute(['entity' => 'writing_style', 'keyword' => '_'], $ctx)['count']);

        // Khớp nguyên văn '50%' chỉ trả đúng 1 ảnh có chữ '50%', không dính '500'
        $literalPercent = $executor->execute([
            'entity'  => 'media',
            'keyword' => '50%',
            'fields'  => ['title'],
        ], $ctx);
        $this->assertTrue($literalPercent['ok']);
        $this->assertSame(1, $literalPercent['count']);
        $this->assertSame('Giảm 50% hộp kraft', $literalPercent['items'][0]['title'] ?? null);
    }

    public function test_permission_boundary_denies_null_or_missing_user_and_grants_super_admin(): void
    {
        Product::query()->create([
            'name'   => 'Hộp Bảo Mật',
            'sku'    => 'HOP-SEC',
            'price'  => 7000,
            'status' => ProductStatus::Active->value,
        ]);

        /** @var StudioDataQueryExecutor $executor */
        $executor = app(StudioDataQueryExecutor::class);

        // 1. userId = null -> fail-closed
        $nullUserRes = $executor->execute(
            ['entity' => 'product'],
            new AgentExecutionContext(userId: null, variables: ['allowed_query_entities' => ['product']]),
        );
        $this->assertFalse($nullUserRes['ok']);
        $this->assertSame('permission_denied', $nullUserRes['error']);

        // 2. userId không tồn tại trong DB -> fail-closed
        $ghostUserRes = $executor->execute(
            ['entity' => 'product'],
            new AgentExecutionContext(userId: 999999, variables: ['allowed_query_entities' => ['product']]),
        );
        $this->assertFalse($ghostUserRes['ok']);
        $this->assertSame('permission_denied', $ghostUserRes['error']);

        // 3. Super-admin (không cần gán lẻ product.view) -> được phép đọc
        $superAdmin = $this->makeUser([], 'super-admin');
        $superRes = $executor->execute(
            ['entity' => 'product', 'fields' => ['sku']],
            new AgentExecutionContext(userId: $superAdmin->id, variables: ['allowed_query_entities' => ['product']]),
        );
        $this->assertTrue($superRes['ok']);
        $this->assertSame('HOP-SEC', $superRes['items'][0]['sku'] ?? null);
    }

    public function test_migration_rollback_and_reapply_is_idempotent_and_preserves_existing_agents(): void
    {
        $agent = AiAgent::query()->create([
            'code'                        => 'phase5.migration_guard',
            'name'                        => 'Migration Guard Agent',
            'module_scope'                => AiAgent::SCOPE_GENERAL,
            'system_prompt'               => 'Giữ nguyên dữ liệu qua rollback.',
            'allowed_query_entities_json' => ['product'],
            'is_active'                   => true,
        ]);

        $migration = require base_path('Modules/AiAgentStudio/database/migrations/2026_12_18_000010_add_allowed_query_entities_to_ai_agents_table.php');

        // Rollback cột
        $migration->down();
        $this->assertFalse(Schema::hasColumn('ai_agents', 'allowed_query_entities_json'));
        $this->assertDatabaseHas('ai_agents', ['id' => $agent->id, 'code' => 'phase5.migration_guard']);

        // Gọi down() lần 2 phải an toàn (idempotent)
        $migration->down();
        $this->assertFalse(Schema::hasColumn('ai_agents', 'allowed_query_entities_json'));

        // Re-apply cột & gọi up() lần 2 phải an toàn (idempotent)
        $migration->up();
        $this->assertTrue(Schema::hasColumn('ai_agents', 'allowed_query_entities_json'));
        $migration->up();
        $this->assertTrue(Schema::hasColumn('ai_agents', 'allowed_query_entities_json'));

        // Ghi lại được dữ liệu mới vào bản ghi cũ
        $agent->refresh();
        $agent->update(['allowed_query_entities_json' => ['product', 'order']]);
        $this->assertSame(['product', 'order'], $agent->fresh()->allowedQueryEntities());
    }

    public function test_legacy_read_tools_are_removed_and_cleanup_migration_upgrades_existing_agents(): void
    {
        /** @var AgentToolRegistryContract $toolRegistry */
        $toolRegistry = app(AgentToolRegistryContract::class);

        // 9 tool đọc cũ đã bị gỡ bỏ hoàn toàn khỏi Registry
        foreach ([
            'product.search',
            'product.get_detail',
            'order.search',
            'order.get_detail',
            'media.search',
            'visual_style.list_active',
            'visual_style.get_dna',
            'writing_style.list_profiles',
            'writing_style.get_dna',
        ] as $legacyKey) {
            $this->assertFalse($toolRegistry->has($legacyKey), "Legacy read tool {$legacyKey} must be removed");
        }

        // Toàn bộ tool đặc thù module & meta-tool đều được giữ nguyên
        foreach ([
            'studio.query_data',
            'studio.search_knowledge',
            'studio.save_knowledge',
            'media.generate_image',
            'omni_inbox.get_conversation_context',
            'omni_inbox.search_approved_qa',
            'omni_inbox.escalate_to_staff',
            'omni_inbox.update_contact_info',
            'omni_inbox.reply_quote',
        ] as $keptKey) {
            $this->assertTrue($toolRegistry->has($keptKey), "Module-specific tool {$keptKey} must remain registered");
        }

        // Migration dọn dữ liệu tự chuyển đổi agent cũ đang lưu key tool đọc cũ sang studio.query_data + entities
        $legacyAgent = AiAgent::query()->create([
            'code'                        => 'phase5.legacy_agent',
            'name'                        => 'Legacy Agent',
            'module_scope'                => AiAgent::SCOPE_GENERAL,
            'system_prompt'               => 'Legacy prompt.',
            'enabled_tools_json'          => ['product.search', 'media.search', 'media.generate_image', 'writing_style.get_dna'],
            'allowed_query_entities_json' => ['order'],
            'is_active'                   => true,
        ]);

        $cleanupMigration = require base_path('Modules/AiAgentStudio/database/migrations/2026_12_18_000020_cleanup_legacy_read_tools_from_ai_agents_table.php');
        $cleanupMigration->up();

        $legacyAgent->refresh();
        $this->assertSame(['studio.query_data', 'media.generate_image'], $legacyAgent->enabled_tools_json);
        $this->assertEqualsCanonicalizing(['order', 'product', 'media', 'writing_style'], $legacyAgent->allowed_query_entities_json);
    }
}
