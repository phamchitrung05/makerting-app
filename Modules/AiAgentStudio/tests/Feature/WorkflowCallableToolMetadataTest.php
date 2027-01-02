<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use Modules\AiAgentStudio\Ai\Tools\AggregateDataTool;
use Modules\AiAgentStudio\Ai\Tools\DelegateToAgentTool;
use Modules\AiAgentStudio\Ai\Tools\DescribeResourceTool;
use Modules\AiAgentStudio\Ai\Tools\ExecutiveSummaryTool;
use Modules\AiAgentStudio\Ai\Tools\ListResourcesTool;
use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\Ai\Tools\SaveStudioKnowledgeTool;
use Modules\AiAgentStudio\Ai\Tools\SearchStudioKnowledgeTool;
use Modules\AiAgentStudio\Ai\Tools\SearchWebImagesTool;
use Modules\AiAgentStudio\Ai\Tools\SearchWebTool;
use Modules\AiAgentStudio\Ai\Tools\SystemHealthCheckTool;
use Modules\AiAgentStudio\Registries\AgentToolRegistry;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Media\Ai\Tools\AttachLibraryImageTool;
use Modules\Media\Ai\Tools\GenerateDirectAiImageTool;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Support\MediaMetadataHelper;
use Modules\OmniInbox\Ai\Tools\UpdateContactInfoTool;
use Modules\Product\Ai\Tools\MatchProductCatalogTool;
use PHPUnit\Framework\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử metadata Workflow và schema SDK của 10 Tool.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - setUp() / tearDown(): cô lập cấu hình, không boot ứng dụng hay truy cập DB.
 * - workflowTools(): cung cấp Tool, key, loại, nhóm và danh sách trường kỳ vọng.
 * - test_ten_tools_expose_workflow_metadata_and_valid_sdk_schema(): kiểm tra 10 Tool.
 * - test_internal_chat_tools_are_not_workflow_callable(): loại 5 Tool Nhóm C.
 * - test_registry_keeps_legacy_defaults_and_reindexes_workflow_fields(): kiểm tra tương thích.
 * - test_sdk_preserves_constraints_and_llm_only_fields(): giữ ràng buộc SDK cũ.
 * - test_image_choices_follow_media_configuration(): kiểm tra cấu hình động.
 * - test_workflow_validation_rejects_invalid_static_arguments(): kiểm tra nhánh lỗi.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT: Tool thật, context giả và cấu hình trong bộ nhớ.
 * - OUTPUT: Assertion metadata/schema; không gọi AI, HTTP hoặc migration.
 * =====================================================================
 */
class WorkflowCallableToolMetadataTest extends TestCase
{
    private Container $previousContainer;

    /** CHỨC NĂNG: Cấp cấu hình cô lập cho schema. INPUT: không. OUTPUT: void; thay Container tạm thời. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $container = new Container();
        $container->instance('config', new Repository([
            'aiagentstudio' => ['generic_tools' => ['max_limit' => 73]],
            'media' => ['aspect_ratios' => ['4:3', '1:1']],
        ]));
        Container::setInstance($container);
    }

    /** CHỨC NĂNG: Khôi phục Container sau test. INPUT: không. OUTPUT: void. */
    protected function tearDown(): void
    {
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    /** CHỨC NĂNG: Khai báo kỳ vọng độc lập cho 10 Tool. INPUT: không. OUTPUT: mảng Tool và metadata. */
    private function workflowTools(): array
    {
        return [
            [new QuerySystemDataTool(), 'studio.query_data', 'php', 'Dữ liệu & Tri thức', ['entity', 'id', 'code', 'keyword', 'filters_json', 'fields', 'includes', 'sort', 'cursor', 'limit']],
            [new AggregateDataTool(), 'studio.aggregate_data', 'php', 'Dữ liệu & Tri thức', ['resource', 'operation', 'field', 'group_by']],
            [new SearchStudioKnowledgeTool(), 'studio.search_knowledge', 'php', 'Dữ liệu & Tri thức', ['query', 'types', 'limit']],
            [new ExecutiveSummaryTool(), 'studio.executive_summary', 'ai', 'Báo cáo & Tìm kiếm AI', ['domains', 'from', 'to']],
            [new SearchWebTool(), 'studio.search_web', 'ai', 'Báo cáo & Tìm kiếm AI', ['query', 'site_filter', 'limit', 'country', 'language']],
            [new SearchWebImagesTool(), 'studio.search_web_images', 'ai', 'Báo cáo & Tìm kiếm AI', ['mode', 'query', 'reference_image_url', 'site_filter', 'exclude_terms', 'limit']],
            [new AttachLibraryImageTool(), 'media.attach_library_image', 'php', 'Thư viện Media', ['media_asset_id', 'media_asset_ids', 'reason']],
            [new GenerateDirectAiImageTool(), 'media.generate_image', 'ai', 'Sinh ảnh & Media AI', ['prompt', 'negative_prompt', 'aspect_ratio', 'reference_media_id', 'visual_reference_ids', 'visual_style_id', 'shot_code', 'title', 'folder', 'visibility', 'alt_text', 'description', 'tags', 'provider_key', 'model_id']],
            [new UpdateContactInfoTool(), 'omni_inbox.update_contact_info', 'php', 'Khách hàng & Hội thoại', ['phone', 'display_name', 'address', 'email', 'notes', 'inbox_conversation_id']],
            [new MatchProductCatalogTool(), 'product.match_catalog', 'ai', 'Sản phẩm & Báo giá AI', ['query', 'size', 'limit']],
        ];
    }

    /** CHỨC NĂNG: Kiểm tra key, metadata cũ/mới và dựng schema không TypeError. INPUT: không. OUTPUT: assertion. */
    public function test_ten_tools_expose_workflow_metadata_and_valid_sdk_schema(): void
    {
        $registry = new AgentToolRegistry();
        $context = $this->createMock(AgentExecutionContextContract::class);
        foreach ($this->workflowTools() as [$tool]) {
            $registry->register($tool);
        }
        $metadata = array_column($registry->toMetadataList(), null, 'key');
        $this->assertCount(10, $metadata);

        foreach ($this->workflowTools() as [$tool, $key, $kind, $category, $fieldKeys]) {
            $this->assertInstanceOf(WorkflowCallableToolContract::class, $tool);
            $this->assertSame($key, $tool->key());
            $fields = $tool->workflowFieldsSchema();
            $this->assertNotEmpty($fields);
            $this->assertSame($fieldKeys, array_column($fields, 'key'));
            $this->assertSame([
                'key' => $key,
                'module' => $tool->module(),
                'label' => $tool->label(),
                'description' => $tool->description(),
                'required_permission' => $tool->requiredPermission(),
                'tool_type' => $tool->toolType(),
                'impact_level' => $tool->impactLevel(),
                'is_workflow_callable' => true,
                'workflow_kind' => $kind,
                'workflow_category' => $category,
                'workflow_fields' => array_values($fields),
            ], $metadata[$key]);

            $schema = $tool->toSdkTool($context)->schema(new JsonSchemaTypeFactory());
            foreach ($fieldKeys as $fieldKey) {
                $this->assertArrayHasKey($fieldKey, $schema, $key);
                $this->assertInstanceOf(Type::class, $schema[$fieldKey]);
            }
            $this->assertJson(json_encode($schema, JSON_THROW_ON_ERROR));
        }
    }

    /** CHỨC NĂNG: Giữ Tool nội bộ Chat Agent ngoài Workflow. INPUT: không. OUTPUT: assertion cho 5 Tool Nhóm C. */
    public function test_internal_chat_tools_are_not_workflow_callable(): void
    {
        $registry = new AgentToolRegistry();
        $tools = [
            'studio.list_resources' => new ListResourcesTool(),
            'studio.describe_resource' => new DescribeResourceTool(),
            'studio.save_knowledge' => new SaveStudioKnowledgeTool(),
            'system.health_check' => new SystemHealthCheckTool(),
            'studio.delegate_agent' => new DelegateToAgentTool(),
        ];
        foreach ($tools as $key => $tool) {
            $this->assertSame($key, $tool->key());
            $this->assertNotInstanceOf(WorkflowCallableToolContract::class, $tool);
            $registry->register($tool);
        }
        $this->assertCount(5, $registry->toMetadataList());
        foreach ($registry->toMetadataList() as $item) {
            $this->assertFalse($item['is_workflow_callable']);
            $this->assertNull($item['workflow_kind']);
            $this->assertNull($item['workflow_category']);
            $this->assertSame([], $item['workflow_fields']);
        }
    }

    /** CHỨC NĂNG: Giữ mặc định Tool cũ và chuẩn hóa chỉ số trường. INPUT: không. OUTPUT: assertion. */
    public function test_registry_keeps_legacy_defaults_and_reindexes_workflow_fields(): void
    {
        $legacy = $this->createMock(StudioToolContract::class);
        $legacy->method('key')->willReturn('legacy.demo');
        $registry = new AgentToolRegistry();
        $registry->register($legacy);
        $item = $registry->toMetadataList()[0];
        $this->assertSame('unclassified', $item['tool_type']);
        $this->assertSame('unknown', $item['impact_level']);
        $this->assertFalse($item['is_workflow_callable']);
        $this->assertNull($item['workflow_kind']);
        $this->assertNull($item['workflow_category']);
        $this->assertSame([], $item['workflow_fields']);

        $fields = [7 => ['key' => 'entity', 'type' => 'text', 'label' => 'Nguồn dữ liệu']];
        $tool = $this->getMockBuilder(QuerySystemDataTool::class)
            ->onlyMethods(['workflowFieldsSchema'])->getMock();
        $tool->method('workflowFieldsSchema')->willReturn($fields);
        $registry->register($tool);
        $this->assertSame(array_values($fields), $registry->toMetadataList()[1]['workflow_fields']);
    }

    /** CHỨC NĂNG: Bảo toàn min/max/nullable và các mảng riêng của LLM. INPUT: không. OUTPUT: assertion. */
    public function test_sdk_preserves_constraints_and_llm_only_fields(): void
    {
        $factory = new JsonSchemaTypeFactory();
        $context = $this->createMock(AgentExecutionContextContract::class);
        $constraints = [
            QuerySystemDataTool::class => ['id' => ['min' => 0, 'nullable' => null], 'keyword' => ['nullable' => null], 'filters_json' => ['nullable' => null], 'cursor' => ['nullable' => null], 'limit' => ['min' => 1, 'max' => 73]],
            AggregateDataTool::class => ['field' => ['nullable' => null]],
            SearchStudioKnowledgeTool::class => ['limit' => ['min' => 1, 'max' => 10]],
            SearchWebTool::class => ['limit' => ['min' => 1, 'max' => 15]],
            SearchWebImagesTool::class => ['limit' => ['min' => 1, 'max' => 30]],
            AttachLibraryImageTool::class => ['media_asset_id' => ['min' => 1]],
            GenerateDirectAiImageTool::class => ['visual_style_id' => ['min' => 1], 'reference_media_id' => ['min' => 1]],
            UpdateContactInfoTool::class => ['phone' => ['max' => 32], 'address' => ['max' => 500], 'email' => ['max' => 160], 'display_name' => ['max' => 160], 'notes' => ['max' => 500]],
        ];
        foreach ($constraints as $class => $fields) {
            $tool = new $class();
            $expected = $tool->buildSdkSchemaFromWorkflowFields($factory);
            $actual = $tool->toSdkTool($context)->schema($factory);
            foreach ($fields as $key => $rules) {
                foreach ($rules as $method => $value) {
                    $value === null ? $expected[$key]->{$method}() : $expected[$key]->{$method}($value);
                }
                $this->assertEquals($expected[$key], $actual[$key], $class . ':' . $key);
            }
        }
        foreach ([new QuerySystemDataTool(), new AggregateDataTool()] as $tool) {
            $this->assertArrayNotHasKey('filters', array_column($tool->workflowFieldsSchema(), null, 'key'));
            $schema = $tool->toSdkTool($context)->schema($factory);
            $this->assertInstanceOf(get_class($factory->array()), $schema['filters']);
        }
        $tool = new AttachLibraryImageTool();
        $expected = $tool->buildSdkSchemaFromWorkflowFields($factory);
        $expected['media_asset_ids']->items($factory->integer()->min(1));
        $this->assertEquals($expected['media_asset_ids'], $tool->toSdkTool($context)->schema($factory)['media_asset_ids']);
    }

    /** CHỨC NĂNG: Theo cấu hình Media thay vì ghi cứng lựa chọn ảnh. INPUT: không. OUTPUT: assertion. */
    public function test_image_choices_follow_media_configuration(): void
    {
        $tool = new GenerateDirectAiImageTool();
        $fields = array_column($tool->workflowFieldsSchema(), null, 'key');
        $this->assertSame(['4:3', '1:1'], $fields['aspect_ratio']['options']);
        $this->assertSame(MediaMetadataHelper::defaultAspectRatio(), $fields['aspect_ratio']['default']);
        $this->assertSame(MediaAsset::VISIBILITIES, $fields['visibility']['options']);
        $this->assertSame('public', $fields['visibility']['default']);
        $this->assertSame('ai-generated', $fields['folder']['default']);
        config(['media.aspect_ratios' => ['16:9']]);
        $fields = array_column($tool->workflowFieldsSchema(), null, 'key');
        $this->assertSame(['16:9'], $fields['aspect_ratio']['options']);
        $this->assertSame('16:9', $fields['aspect_ratio']['default']);
        $tool->toSdkTool($this->createMock(AgentExecutionContextContract::class))->schema(new JsonSchemaTypeFactory());
    }

    /** CHỨC NĂNG: Từ chối thiếu trường, sai lựa chọn hoặc JSON lỗi; chấp nhận nội suy. INPUT: không. OUTPUT: assertion. */
    public function test_workflow_validation_rejects_invalid_static_arguments(): void
    {
        $tool = new QuerySystemDataTool();
        $this->assertSame('MISSING_TOOL_ARGUMENT', $tool->validateWorkflowToolArguments([])[0]['code']);
        $this->assertSame('INVALID_TOOL_ARGUMENT', $tool->validateWorkflowToolArguments(['entity' => 'product', 'filters_json' => '{broken'])[0]['code']);
        $this->assertSame([], $tool->validateWorkflowToolArguments(['entity' => '{{ slots.entity }}', 'filters_json' => '{{ slots.filters }}']));
        $this->assertSame('INVALID_TOOL_ARGUMENT', (new AggregateDataTool())->validateWorkflowToolArguments(['resource' => 'order', 'operation' => 'average'])[0]['code']);
        $this->assertSame('INVALID_TOOL_ARGUMENT', (new SearchWebImagesTool())->validateWorkflowToolArguments(['mode' => 'unknown'])[0]['code']);
        $this->assertSame('MISSING_TOOL_ARGUMENT', (new GenerateDirectAiImageTool())->validateWorkflowToolArguments([])[0]['code']);
    }
}
