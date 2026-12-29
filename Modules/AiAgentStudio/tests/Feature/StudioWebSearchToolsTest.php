<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Http;
use Modules\AiAgentStudio\Ai\Tools\SearchWebImagesTool;
use Modules\AiAgentStudio\Ai\Tools\SearchWebTool;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\OmniInbox\Ai\Presets\SalesConsultantPreset;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử 2 Tool `studio.search_web` & `studio.search_web_images`
 * (Giai đoạn 1 — PLAN-VISUAL-STYLE-INGREDIENTS).
 * =====================================================================
 */
class StudioWebSearchToolsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['coreai.web_search.serper.api_key' => null]);
    }

    public function test_tools_are_registered_as_external_integrations_and_off_on_sales_consultant(): void
    {
        /** @var AgentToolRegistryContract $registry */
        $registry = app(AgentToolRegistryContract::class);

        $webTool = $registry->get(SearchWebTool::KEY);
        $imgTool = $registry->get(SearchWebImagesTool::KEY);

        $this->assertInstanceOf(SearchWebTool::class, $webTool);
        $this->assertInstanceOf(SearchWebImagesTool::class, $imgTool);
        $this->assertSame(HasToolMetadataContract::TYPE_INTEGRATION, $webTool->toolType());
        $this->assertSame(HasToolMetadataContract::IMPACT_EXTERNAL, $webTool->impactLevel());
        $this->assertSame(HasToolMetadataContract::TYPE_INTEGRATION, $imgTool->toolType());
        $this->assertSame(HasToolMetadataContract::IMPACT_EXTERNAL, $imgTool->impactLevel());

        // Schema SDK hợp lệ
        $ctx = new AgentExecutionContext(userId: 1);
        $schemaFactory = new JsonSchemaTypeFactory();
        $this->assertArrayHasKey('query', $webTool->toSdkTool($ctx)->schema($schemaFactory));
        $this->assertArrayHasKey('mode', $imgTool->toSdkTool($ctx)->schema($schemaFactory));

        // Bảo đảm mặc định TẮT trên Agent trực chat bán hàng
        if (class_exists(SalesConsultantPreset::class)) {
            $salesTools = (new SalesConsultantPreset())->definition()['enabled_tools_json'] ?? [];
            $this->assertNotContains(SearchWebTool::KEY, $salesTools);
            $this->assertNotContains(SearchWebImagesTool::KEY, $salesTools);
        }
    }

    public function test_tools_fail_gracefully_when_unconfigured_and_execute_all_modes_when_configured(): void
    {
        $webTool = app(AgentToolRegistryContract::class)->get(SearchWebTool::KEY);
        $imgTool = app(AgentToolRegistryContract::class)->get(SearchWebImagesTool::KEY);
        $ctx = new AgentExecutionContext(userId: null);

        // 1. Khi chưa điền Serper API Key -> trả JSON báo rõ, không văng exception
        $unconf = json_decode($webTool->execute(['query' => 'retro font'], $ctx), true);
        $this->assertFalse($unconf['ok']);
        $this->assertSame('web_search_unconfigured', $unconf['error_code']);

        // 2. Khi đã cấu hình -> chạy đủ cả 3 chế độ (Web, Keyword Image, Visual Lens)
        config(['coreai.web_search.serper.api_key' => 'serper-studio-test-key']);

        Http::fake([
            'https://google.serper.dev/search' => Http::response([
                'organic' => [
                    ['title' => 'Typography Trends', 'link' => 'https://dribbble.com/shots/1', 'snippet' => 'Retro sans'],
                ],
                'credits' => 1,
            ], 200),
            'https://google.serper.dev/images' => Http::response([
                'images' => [
                    [
                        'title'        => 'Pastel leaves doodle',
                        'imageUrl'     => 'https://i.pinimg.com/originals/aa/11/22.png',
                        'thumbnailUrl' => 'https://i.pinimg.com/236x/aa/11/22.png',
                        'link'         => 'https://www.pinterest.com/pin/1122/',
                    ],
                ],
                'credits' => 1,
            ], 200),
            'https://google.serper.dev/lens' => Http::response([
                'organic' => [
                    [
                        'title'        => 'Similar floral motif',
                        'imageUrl'     => 'https://i.pinimg.com/736x/bb/33/44.png',
                        'thumbnailUrl' => 'https://i.pinimg.com/236x/bb/33/44.png',
                        'link'         => 'https://www.pinterest.com/pin/3344/',
                    ],
                ],
                'credits' => 1,
            ], 200),
        ]);

        $webOut = json_decode($webTool->execute([
            'query'       => 'retro typography',
            'site_filter' => 'dribbble.com',
            'limit'       => 3,
        ], $ctx), true);
        $this->assertTrue($webOut['ok']);
        $this->assertSame(1, $webOut['count']);
        $this->assertSame('dribbble.com', $webOut['items'][0]['domain']);

        $imgOut = json_decode($imgTool->execute([
            'mode'          => 'keyword',
            'query'         => 'pastel leaves doodle',
            'site_filter'   => 'pinterest.com',
            'exclude_terms' => ['mockup', '3d'],
            'limit'         => 5,
        ], $ctx), true);
        $this->assertTrue($imgOut['ok']);
        $this->assertSame('keyword', $imgOut['mode']);
        $this->assertSame('https://i.pinimg.com/originals/aa/11/22.png', $imgOut['items'][0]['image_url']);

        $lensOut = json_decode($imgTool->execute([
            'mode'                => 'visual_lens',
            'reference_image_url' => 'https://i.pinimg.com/originals/aa/11/22.png',
            'limit'               => 5,
        ], $ctx), true);
        $this->assertTrue($lensOut['ok']);
        $this->assertSame('visual_lens', $lensOut['mode']);
        $this->assertSame('https://i.pinimg.com/736x/bb/33/44.png', $lensOut['items'][0]['image_url']);
    }
}
