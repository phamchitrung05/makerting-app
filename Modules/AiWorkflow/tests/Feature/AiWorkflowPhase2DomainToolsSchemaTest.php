<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Http;
use Modules\AiWorkflow\Services\Graph\WorkflowGraphValidator;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\SystemWorkflowRegistryContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Imposition\Ai\Tools\ImpositionAnalyzeAndQuoteTool;
use Modules\Imposition\Ai\Tools\ImpositionQuoteTool;
use Modules\Order\Ai\Tools\ListDueDebtsTool;
use Modules\Order\Ai\Tools\RenderOrderQuoteImageTool;
use Modules\Order\Ai\Tools\SendOrderDebtAlertTool;
use Modules\Order\Ai\Tools\UpsertChatDraftOrderTool;
use Modules\Order\Services\CustomerNotice\OrderNoticeConfig;
use Modules\VisualStyle\Ai\Tools\ProposeVisualExplorationPackTool;
use Modules\VisualStyle\Ai\Tools\ResolveVisualStyleMixTool;
use Modules\VisualStyle\Ai\Tools\SearchVisualStyleTool;
use Modules\VisualStyle\Ai\Tools\SelectVisualTasteVariantTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm chứng schema Workflow của 10 Tool nghiệp vụ giai đoạn 2B.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - setUp(): chặn HTTP ngoài; không chạy migration hoặc nghiệp vụ Tool.
 * - domainTools(): danh sách key, loại, nhóm và tham số bắt buộc đã công bố.
 * - test_domain_tools_expose_shared_sdk_schema_and_keep_their_keys(): contract và SDK.
 * - test_sdk_keeps_legacy_bounds_and_nullable_fields(): ràng buộc chat Agent.
 * - missingArguments(), test_publish_rejects_missing_required_arguments(): tham số thiếu.
 * - validArguments(), test_publish_accepts_literals_and_interpolated_arguments(): nội suy.
 * - test_publish_rejects_invalid_select_and_json_arguments(): tham số tĩnh sai.
 * - test_publish_routes_ai_tools_only_to_ai_nodes(): tách node PHP và AI.
 * - test_daily_debt_alert_system_workflow_still_validates(): quy trình báo nợ thật.
 * - sdkSchema(), graph(): dựng schema SDK và đồ thị tối thiểu.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): khai báo Tool/registry → assertion tương thích.
 * SIDE EFFECT: Chỉ dựng schema và kiểm định; mock cài đặt, không gọi AI/HTTP/DB.
 * =====================================================================
 */
class AiWorkflowPhase2DomainToolsSchemaTest extends TestCase
{
    /** CHỨC NĂNG: Chặn HTTP ngoài trong kiểm thử. INPUT: Không có. OUTPUT: Môi trường test. */
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /** CHỨC NĂNG: Liệt kê hợp đồng của 8 Tool PHP và 2 Tool AI. INPUT: Không có. OUTPUT: Dataset. */
    public static function domainTools(): array
    {
        return [
            'upsert' => [UpsertChatDraftOrderTool::class, 'order.upsert_draft_from_chat', 'php', 'Đơn hàng & Công nợ', ['items_json'], 12],
            'quote_image' => [RenderOrderQuoteImageTool::class, 'order.render_quote_image', 'php', 'Đơn hàng & Công nợ', [], 14],
            'list_debts' => [ListDueDebtsTool::class, 'order.list_due_debts', 'php', 'Đơn hàng & Công nợ', [], 2],
            'send_debt' => [SendOrderDebtAlertTool::class, 'order.send_debt_alert', 'php', 'Đơn hàng & Công nợ', [], 1],
            'imposition_quote' => [ImpositionQuoteTool::class, 'imposition.calculate_and_quote', 'php', 'Bình trang & Tính giá in', ['shape', 'width_mm'], 11],
            'imposition_image' => [ImpositionAnalyzeAndQuoteTool::class, 'imposition.analyze_and_quote_image', 'ai', 'Bình trang & Tính giá in', ['width_mm'], 13],
            'search_style' => [SearchVisualStyleTool::class, 'visual_style.search', 'php', 'Thiết kế & Visual Style', [], 7],
            'resolve_mix' => [ResolveVisualStyleMixTool::class, 'visual_style.resolve_mix', 'php', 'Thiết kế & Visual Style', ['case_id'], 10],
            'select_variant' => [SelectVisualTasteVariantTool::class, 'visual_style.select_taste_variant', 'php', 'Thiết kế & Visual Style', ['case_id', 'slot_code'], 5],
            'propose_pack' => [ProposeVisualExplorationPackTool::class, 'visual_style.propose_exploration_pack', 'ai', 'Thiết kế & Visual Style', ['case_id', 'brief_text'], 10],
        ];
    }

    /** CHỨC NĂNG: Kiểm tra registry, contract và SDK thật. INPUT: Dataset Tool. OUTPUT: Assertion. */
    #[DataProvider('domainTools')]
    public function test_domain_tools_expose_shared_sdk_schema_and_keep_their_keys(
        string $class, string $key, string $kind, string $category, array $required, int $fieldCount,
    ): void {
        $tool = app(AgentToolRegistryContract::class)->get($key);
        $this->assertInstanceOf($class, $tool);
        $this->assertInstanceOf(StudioToolContract::class, $tool);
        $this->assertInstanceOf(HasToolMetadataContract::class, $tool);
        $this->assertInstanceOf(WorkflowCallableToolContract::class, $tool);
        $this->assertSame($key, $tool->key());
        $this->assertSame($kind, $tool->workflowExecutionKind());
        $this->assertSame($category, $tool->workflowCategoryLabel());

        $fields = $tool->workflowFieldsSchema();
        $this->assertCount($fieldCount, $fields);
        $schema = $this->sdkSchema($tool);
        $this->assertCount($fieldCount, $schema['properties']);
        $this->assertEqualsCanonicalizing($required, $schema['required'] ?? []);
        $this->assertEqualsCanonicalizing(array_column($fields, 'key'), array_keys($schema['properties']));
        $this->assertJson(json_encode($schema, JSON_THROW_ON_ERROR));

        foreach ($fields as $field) {
            $property = $schema['properties'][$field['key']];
            $type = match ($field['type']) {
                'number', 'integer', 'boolean' => $field['type'],
                default => 'string',
            };
            $this->assertContains($type, (array) $property['type'], $field['key']);
            $this->assertSame($field['label'], $property['title']);
            $this->assertSame($field['description'], $property['description']);
            if (array_key_exists('default', $field)) {
                $this->assertSame($field['default'], $property['default']);
            }
            if ($field['type'] === 'select') {
                $this->assertSame(array_column($field['options'], 'value'), $property['enum']);
            }
        }
    }

    /** CHỨC NĂNG: Bảo vệ min/max/nullable cũ của SDK. INPUT: Tool thật. OUTPUT: Assertion. */
    public function test_sdk_keeps_legacy_bounds_and_nullable_fields(): void
    {
        $bounds = [
            [UpsertChatDraftOrderTool::class, ['inbox_conversation_id' => [0, null], 'customer_id' => [0, null], 'order_id' => [0, null], 'shipping_method_id' => [0, null]]],
            [RenderOrderQuoteImageTool::class, ['order_id' => [0, null], 'discount_amount' => [0, null], 'shipping_fee' => [0, null]]],
            [ListDueDebtsTool::class, ['days' => [1, 365], 'limit' => [1, 50]]],
            [SendOrderDebtAlertTool::class, ['days' => [1, 365]]],
            [SearchVisualStyleTool::class, ['query_reference_id' => [1, null], 'top_k' => [1, 3]]],
            [ResolveVisualStyleMixTool::class, ['style_id' => [1, null], 'style_version' => [1, null]]],
            [SelectVisualTasteVariantTool::class, ['pack_id' => [1, null]]],
            [ProposeVisualExplorationPackTool::class, ['customer_id' => [1, null]]],
        ];
        foreach ($bounds as [$class, $fields]) {
            $properties = $this->sdkSchema(new $class())['properties'];
            foreach ($fields as $key => [$min, $max]) {
                $this->assertSame($min, $properties[$key]['minimum']);
                $this->assertSame($max, $properties[$key]['maximum'] ?? null);
            }
        }

        $upsert = $this->sdkSchema(new UpsertChatDraftOrderTool())['properties'];
        foreach (array_diff(array_keys($upsert), ['items_json']) as $key) {
            $this->assertContains('null', (array) $upsert[$key]['type'], $key);
        }
        $quote = $this->sdkSchema(new RenderOrderQuoteImageTool())['properties'];
        foreach (['order_id', 'order_code'] as $key) {
            $this->assertContains('null', (array) $quote[$key]['type'], $key);
        }
    }

    /** CHỨC NĂNG: Các trường hợp thiếu tham số bắt buộc. INPUT: Không có. OUTPUT: Dataset. */
    public static function missingArguments(): array
    {
        return [
            ['tool_action', 'order.upsert_draft_from_chat', [], ['items_json']],
            ['tool_action', 'order.upsert_draft_from_chat', ['items_json' => '  '], ['items_json']],
            ['tool_action', 'imposition.calculate_and_quote', [], ['shape', 'width_mm']],
            ['tool_action', 'imposition.calculate_and_quote', ['shape' => 'circle'], ['width_mm']],
            ['tool_action', 'imposition.calculate_and_quote', ['width_mm' => 50], ['shape']],
            ['tool_action', 'visual_style.resolve_mix', [], ['case_id']],
            ['tool_action', 'visual_style.resolve_mix', ['case_id' => null], ['case_id']],
            ['tool_action', 'visual_style.select_taste_variant', [], ['case_id', 'slot_code']],
            ['ai_tool_action', 'imposition.analyze_and_quote_image', [], ['width_mm']],
            ['ai_tool_action', 'visual_style.propose_exploration_pack', [], ['case_id', 'brief_text']],
        ];
    }

    /** CHỨC NĂNG: Publish từ chối tham số thiếu kể cả có default. INPUT: Dataset. OUTPUT: Lỗi đúng trường/node. */
    #[DataProvider('missingArguments')]
    public function test_publish_rejects_missing_required_arguments(string $type, string $key, array $arguments, array $missing): void
    {
        $errors = app(WorkflowGraphValidator::class)->validateForPublish($this->graph($type, $key, $arguments));
        $this->assertCount(count($missing), $errors);
        foreach ($errors as $index => $error) {
            $this->assertSame('MISSING_TOOL_ARGUMENT', $error['code']);
            $this->assertSame('action', $error['node_id']);
            $this->assertStringContainsString($missing[$index], $error['message']);
        }
    }

    /** CHỨC NĂNG: Fixture hợp lệ gồm literal và nội suy. INPUT: Không có. OUTPUT: Dataset cho 10 Tool. */
    public static function validArguments(): array
    {
        return [
            ['tool_action', 'order.upsert_draft_from_chat', ['items_json' => '[{"product_id":1,"quantity":500}]']],
            ['tool_action', 'order.upsert_draft_from_chat', ['items_json' => '{{ state.items_json }}']],
            ['tool_action', 'order.render_quote_image', []],
            ['tool_action', 'order.list_due_debts', []],
            ['tool_action', 'order.send_debt_alert', []],
            ['tool_action', 'imposition.calculate_and_quote', ['shape' => 'circle', 'width_mm' => 50]],
            ['tool_action', 'imposition.calculate_and_quote', ['shape' => '{{ slots.shape }}', 'width_mm' => '{{ slots.width_mm }}']],
            ['ai_tool_action', 'imposition.analyze_and_quote_image', ['width_mm' => '{{ slots.width_mm }}']],
            ['tool_action', 'visual_style.search', ['query_text' => '{{ message }}']],
            ['tool_action', 'visual_style.resolve_mix', ['case_id' => 'conv_{{ state.trigger_payload.inbox_conversation_id }}']],
            ['tool_action', 'visual_style.select_taste_variant', ['case_id' => '{{ state.case_id }}', 'slot_code' => '{{ slots.selected_slot }}']],
            ['ai_tool_action', 'visual_style.propose_exploration_pack', ['case_id' => '{{ state.case_id }}', 'brief_text' => '{{ message }}']],
        ];
    }

    /** CHỨC NĂNG: Chấp nhận nội suy trên trường required. INPUT: Dataset. OUTPUT: Không lỗi publish. */
    #[DataProvider('validArguments')]
    public function test_publish_accepts_literals_and_interpolated_arguments(string $type, string $key, array $arguments): void
    {
        $this->assertSame([], app(WorkflowGraphValidator::class)->validateForPublish($this->graph($type, $key, $arguments)));
    }

    /** CHỨC NĂNG: Chặn JSON hỏng và select ngoài danh sách. INPUT: Tham số tĩnh sai. OUTPUT: Lỗi kiểm định. */
    public function test_publish_rejects_invalid_select_and_json_arguments(): void
    {
        $cases = [
            ['tool_action', 'order.upsert_draft_from_chat', ['items_json' => '{broken']],
            ['tool_action', 'imposition.calculate_and_quote', ['shape' => 'unknown', 'width_mm' => 50]],
            ['tool_action', 'visual_style.search', ['design_type' => 'unknown']],
            ['ai_tool_action', 'visual_style.propose_exploration_pack', ['case_id' => 'test', 'brief_text' => 'Tem trà', 'strategy' => 'unknown']],
        ];
        foreach ($cases as [$type, $key, $arguments]) {
            $errors = app(WorkflowGraphValidator::class)->validateForPublish($this->graph($type, $key, $arguments));
            $this->assertSame(['INVALID_TOOL_ARGUMENT'], array_column($errors, 'code'), $key);
        }
    }

    /** CHỨC NĂNG: Chặn Tool AI trong node PHP và cho phép node AI. INPUT: Hai Tool AI. OUTPUT: Đúng phân loại. */
    public function test_publish_routes_ai_tools_only_to_ai_nodes(): void
    {
        $validator = app(WorkflowGraphValidator::class);
        $cases = [
            ['imposition.analyze_and_quote_image', ['width_mm' => 50]],
            ['visual_style.propose_exploration_pack', ['case_id' => 'test', 'brief_text' => 'Tem trà']],
        ];
        foreach ($cases as [$key, $arguments]) {
            $errors = $validator->validateForPublish($this->graph('tool_action', $key, $arguments));
            $this->assertSame(['mismatched_tool_kind'], array_column($errors, 'code'));
            $this->assertSame([], $validator->validateForPublish($this->graph('ai_tool_action', $key, $arguments)));
        }
        $errors = $validator->validateForPublish($this->graph('ai_tool_action', 'order.send_debt_alert', []));
        $this->assertSame(['mismatched_tool_kind'], array_column($errors, 'code'));
    }

    /** CHỨC NĂNG: Kiểm định đồ thị báo nợ thật từ registry. INPUT: Cài đặt giả. OUTPUT: Publish hợp lệ, không gửi tin. */
    public function test_daily_debt_alert_system_workflow_still_validates(): void
    {
        $config = $this->createMock(OrderNoticeConfig::class);
        $config->expects($this->once())->method('debtAlertEnabled')->willReturn(true);
        $config->expects($this->once())->method('debtAlertDays')->willReturn(5);
        $this->app->instance(OrderNoticeConfig::class, $config);

        $definitions = app(SystemWorkflowRegistryContract::class)->all();
        $this->assertArrayHasKey('order_debt_alert_daily', $definitions);
        $definition = $definitions['order_debt_alert_daily']();
        $this->assertSame('schedule_cron', $definition['trigger_type']);
        $graph = $definition['graph_json'];
        $nodes = array_column($graph['nodes'], null, 'id');
        $this->assertSame('tool_action', $nodes['debt_send']['type']);
        $this->assertSame('order.send_debt_alert', $nodes['debt_send']['data']['tool_key']);
        $this->assertSame(['days' => 5], $nodes['debt_send']['data']['arguments']);
        $this->assertSame([], app(WorkflowGraphValidator::class)->validateForPublish($graph));
    }

    /** CHỨC NĂNG: Dựng schema bằng adapter SDK thật. INPUT: StudioToolContract. OUTPUT: Mảng JSON Schema. */
    private function sdkSchema(StudioToolContract $tool): array
    {
        $factory = new JsonSchemaTypeFactory();
        $context = $this->createMock(AgentExecutionContextContract::class);

        return $factory->object($tool->toSdkTool($context)->schema($factory))->toArray();
    }

    /** CHỨC NĂNG: Dựng đồ thị tối thiểu không node mồ côi. INPUT: Loại node, key, arguments. OUTPUT: Đồ thị. */
    private function graph(string $type, string $key, array $arguments): array
    {
        return [
            'nodes' => [
                ['id' => 'trigger', 'type' => 'trigger', 'data' => ['trigger_type' => 'inbox_message']],
                ['id' => 'action', 'type' => $type, 'data' => ['tool_key' => $key, 'arguments' => $arguments]],
            ],
            'edges' => [
                ['id' => 'start', 'source' => 'trigger', 'sourceHandle' => 'out', 'target' => 'action'],
            ],
        ];
    }
}
