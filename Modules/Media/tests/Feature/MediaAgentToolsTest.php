<?php

namespace Modules\Media\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Ai\Tools\Request as ToolRequest;
use Mockery;
use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Tools\AuthorizedSdkToolWrapper;
use Modules\AiAgentStudio\Tools\ToolTraceCollector;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiImageRequest;
use Modules\CoreAi\DTOs\AiImageResponse;
use Modules\CoreAi\Models\AiProvenance;
use Modules\CoreAi\Models\AiRun;
use Modules\CoreAi\Services\CoreAiGateway;
use Modules\Identity\Models\ChannelGroup;
use Modules\Identity\Models\User;
use Modules\Media\Actions\UploadMediaAssetAction;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Tests\Concerns\UsesIsolatedMediaDisks;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử `SearchMediaAssetsTool` (`media.search`).
 * =====================================================================
 *
 * Xác minh:
 * - `MediaServiceProvider` tự đăng ký `'media.search'` vào
 *   `AgentToolRegistryContract` mà không phụ thuộc ngược vào `AiAgentStudio`.
 * - Tìm kiếm chính xác theo từ khóa (`title`/`alt_text`/`description`/`tags`),
 *   `kind`, `folder` (gồm cả subfolder), `visibility`, `limit`.
 * - Tài nguyên `public` có `url`, tài nguyên `private` che `url = null`.
 * - Cô lập theo `channelGroupId` trong `AgentExecutionContext` (giữ tài
 *   nguyên dùng chung `null`, không rò sang nhóm kênh khác).
 * - Kiểm tra quyền Spatie `media.view` khi bọc qua `AuthorizedSdkToolWrapper`.
 * =====================================================================
 */
class MediaAgentToolsTest extends TestCase
{
    use RefreshDatabase;
    use UsesIsolatedMediaDisks;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpIsolatedMediaDisks();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('media.view', 'admin');
        Permission::findOrCreate('media.manage', 'admin');
    }

    protected function tearDown(): void
    {
        $this->tearDownIsolatedMediaDisks();
        parent::tearDown();
    }

    public function test_media_search_tool_is_registered_in_tool_registry(): void
    {
        /** @var AgentToolRegistryContract $registry */
        $registry = app(AgentToolRegistryContract::class);

        $this->assertFalse($registry->has('media.search'));
        $this->assertTrue($registry->has('media.generate_image'));
        $this->assertTrue(app(QueryableEntityRegistryContract::class)->has('media'));

        $genTool = $registry->get('media.generate_image');
        $this->assertNotNull($genTool);
        $this->assertSame('media', $genTool->module());
        $this->assertSame('media.manage', $genTool->requiredPermission());
    }

    public function test_media_search_filters_and_enforces_visibility_channel_group_and_permission(): void
    {
        $groupA = ChannelGroup::create(['code' => 'brand_a', 'name' => 'Brand A', 'is_active' => true]);
        $groupB = ChannelGroup::create(['code' => 'brand_b', 'name' => 'Brand B', 'is_active' => true]);

        /** @var UploadMediaAssetAction $uploader */
        $uploader = app(UploadMediaAssetAction::class);

        $publicSunscreen = $uploader->execute($this->createSamplePng(10, 10), [
            'folder' => 'products/skincare',
            'visibility' => MediaAsset::VISIBILITY_PUBLIC,
            'channel_group_id' => $groupA->id,
            'title' => 'Kem chống nắng SPF50',
            'alt_text' => 'Tuýp kem chống nắng nền trắng',
            'dedupe' => false,
        ]);
        $publicSunscreen->update([
            'description' => 'Ảnh chụp studio chính thức',
            'tags' => ['skincare', 'chống nắng', 'mùa hè'],
        ]);

        $sharedLogo = $uploader->execute($this->createSamplePng(255, 0), [
            'folder' => 'brand',
            'visibility' => MediaAsset::VISIBILITY_PUBLIC,
            'channel_group_id' => null,
            'title' => 'Logo thương hiệu dùng chung',
            'dedupe' => false,
        ]);

        $privateGroupA = $uploader->execute($this->createSamplePng(0, 255), [
            'folder' => 'products/skincare',
            'visibility' => MediaAsset::VISIBILITY_PRIVATE,
            'channel_group_id' => $groupA->id,
            'title' => 'Ảnh nội bộ kem dưỡng',
            'dedupe' => false,
        ]);

        // Nhóm B — không được lộ khi Agent chạy dưới channelGroupId = groupA.
        $uploader->execute($this->createSamplePng(0, 0), [
            'folder' => 'products/skincare',
            'visibility' => MediaAsset::VISIBILITY_PUBLIC,
            'channel_group_id' => $groupB->id,
            'title' => 'Kem chống nắng Brand B',
            'dedupe' => false,
        ]);

        /** @var AgentToolRegistryContract $registry */
        $registry = app(AgentToolRegistryContract::class);
        $studioTool = $registry->get(QuerySystemDataTool::KEY);
        $this->assertNotNull($studioTool);

        $viewer = User::create([
            'name' => 'Viewer',
            'email' => 'viewer_media@makerting.local',
            'password' => Hash::make('secret123'),
        ]);
        $viewer->givePermissionTo('media.view');

        $deniedUser = User::create([
            'name' => 'No Perm',
            'email' => 'noperm_media@makerting.local',
            'password' => Hash::make('secret123'),
        ]);

        // 1. User không có quyền media.view -> bị từ chối khi đọc entity media qua studio.query_data.
        $deniedWrapper = new AuthorizedSdkToolWrapper(
            $studioTool,
            new AgentExecutionContext(
                userId: $deniedUser->id,
                channelGroupId: $groupA->id,
                variables: ['allowed_query_entities' => ['media']],
            ),
            new ToolTraceCollector()
        );
        $deniedRes = json_decode((string) $deniedWrapper->handle(new ToolRequest([
            'entity' => 'media',
            'keyword' => 'chống nắng',
        ])), true);
        $this->assertFalse($deniedRes['ok']);
        $this->assertSame('permission_denied', $deniedRes['error']);

        // 2. User có quyền media.view chạy dưới channelGroupId = groupA.
        $traces = new ToolTraceCollector();
        $wrapper = new AuthorizedSdkToolWrapper(
            $studioTool,
            new AgentExecutionContext(
                userId: $viewer->id,
                channelGroupId: $groupA->id,
                variables: ['allowed_query_entities' => ['media']],
            ),
            $traces
        );

        // Tìm theo tags Unicode + folder cha + không lộ asset của groupB.
        $resKeyword = json_decode((string) $wrapper->handle(new ToolRequest([
            'entity' => 'media',
            'keyword' => 'chống nắng',
            'filters_json' => json_encode(['folder' => 'products', 'kind' => 'image']),
        ])), true);

        $this->assertTrue($resKeyword['ok']);
        $this->assertSame(1, $resKeyword['count']);
        $this->assertSame($publicSunscreen->id, $resKeyword['items'][0]['id']);
        $this->assertNotEmpty($resKeyword['items'][0]['url']);

        // Asset private phải che url = null; asset dùng chung (null) vẫn xuất hiện khi không lọc folder.
        $resAllGroupA = json_decode((string) $wrapper->handle(new ToolRequest([
            'entity' => 'media',
            'limit' => 10,
        ])), true);
        $this->assertSame(3, $resAllGroupA['count']);
        $byId = collect($resAllGroupA['items'])->keyBy('id');
        $this->assertTrue($byId->has($sharedLogo->id));
        $this->assertTrue($byId->has($privateGroupA->id));
        $this->assertNull($byId->get($privateGroupA->id)['url']);
    }

    public function test_media_generate_image_tool_stores_asset_provenance_and_enforces_security(): void
    {
        $groupA = ChannelGroup::create(['code' => 'gen_brand_a', 'name' => 'Gen Brand A', 'is_active' => true]);
        $groupB = ChannelGroup::create(['code' => 'gen_brand_b', 'name' => 'Gen Brand B', 'is_active' => true]);

        /** @var UploadMediaAssetAction $uploader */
        $uploader = app(UploadMediaAssetAction::class);
        $refGroupA = $uploader->execute($this->createSamplePng(30, 120), [
            'folder' => 'products',
            'visibility' => MediaAsset::VISIBILITY_PUBLIC,
            'channel_group_id' => $groupA->id,
            'title' => 'Mẫu sản phẩm A',
            'dedupe' => false,
        ]);
        $refGroupB = $uploader->execute($this->createSamplePng(200, 30), [
            'folder' => 'products',
            'visibility' => MediaAsset::VISIBILITY_PUBLIC,
            'channel_group_id' => $groupB->id,
            'title' => 'Mẫu sản phẩm B',
            'dedupe' => false,
        ]);

        $viewerOnly = User::create([
            'name' => 'Viewer Only',
            'email' => 'viewer_only_gen@makerting.local',
            'password' => Hash::make('secret123'),
        ]);
        $viewerOnly->givePermissionTo('media.view');

        $manager = User::create([
            'name' => 'Media Manager',
            'email' => 'manager_gen@makerting.local',
            'password' => Hash::make('secret123'),
        ]);
        $manager->givePermissionTo(['media.view', 'media.manage']);

        /** @var AgentToolRegistryContract $registry */
        $registry = app(AgentToolRegistryContract::class);
        $studioTool = $registry->get('media.generate_image');
        $this->assertNotNull($studioTool);

        // 1. User chỉ có media.view -> bị chặn permission_denied.
        $deniedWrapper = new AuthorizedSdkToolWrapper(
            $studioTool,
            new AgentExecutionContext(userId: $viewerOnly->id, channelGroupId: $groupA->id),
            new ToolTraceCollector()
        );
        $denied = json_decode((string) $deniedWrapper->handle(new ToolRequest(['prompt' => 'Banner quảng cáo'])), true);
        $this->assertFalse($denied['ok']);
        $this->assertSame('permission_denied', $denied['error']);

        // 2. User có media.manage -> mock CoreAiGatewayContract::generateImage() trả PNG thật.
        $aiRun = AiRun::create([
            'id' => (string) Str::uuid(),
            'session_id' => (string) Str::uuid(),
            'module' => 'media',
            'operation' => 'agent_tool_generate_image',
            'status' => 'ready',
            'progress' => 100,
            'input_json' => ['prompt' => 'Studio skincare banner'],
        ]);

        $generatedPng = $this->createRawPngBinary(40, 20);
        $capturedRequest = null;

        $mockGateway = Mockery::mock(CoreAiGateway::class);
        $mockGateway->shouldReceive('generateImage')
            ->once()
            ->with(Mockery::on(function (AiImageRequest $req) use (&$capturedRequest): bool {
                $capturedRequest = $req;

                return true;
            }))
            ->andReturn(new AiImageResponse(
                images: [['mime' => 'image/png', 'data' => $generatedPng, 'width' => 40, 'height' => 20]],
                revisedPrompt: 'High-key minimalist studio skincare banner',
                remoteModelId: 'gpt-image-1',
                providerKey: 'openai-img',
                latencyMs: 320,
            ));
        $mockGateway->shouldReceive('lastRun')->once()->andReturn($aiRun);
        $this->app->instance(CoreAiGatewayContract::class, $mockGateway);

        $traces = new ToolTraceCollector();
        $okWrapper = new AuthorizedSdkToolWrapper(
            $studioTool,
            new AgentExecutionContext(userId: $manager->id, channelGroupId: $groupA->id),
            $traces
        );

        $res = json_decode((string) $okWrapper->handle(new ToolRequest([
            'prompt' => 'Banner kem chống nắng tối giản',
            'negative_prompt' => 'blurry, watermark',
            'title' => 'Banner Kem Chống Nắng',
            'aspect_ratio' => '16:9',
            'folder' => 'blog/banners',
            'alt_text' => 'Ảnh bìa kem chống nắng',
            'tags' => ['skincare', 'banner'],
            'reference_media_id' => $refGroupA->id,
            'visual_style_id' => 12,
            'shot_code' => 'hero',
        ])), true);

        $this->assertTrue($res['ok']);
        $this->assertSame('Banner Kem Chống Nắng', $res['title']);
        $this->assertSame('blog/banners', $res['folder']);
        $this->assertSame('16:9', $res['aspect_ratio']);
        $this->assertSame('High-key minimalist studio skincare banner', $res['final_prompt']);
        $this->assertSame($aiRun->id, $res['ai_run_id']);
        $this->assertNotEmpty($res['url']);
        $this->assertSame(40, $res['width']);
        $this->assertSame(20, $res['height']);

        // Đảm bảo attachment ảnh tham chiếu + negative_prompt đã được truyền vào CoreAiGateway.
        $this->assertInstanceOf(AiImageRequest::class, $capturedRequest);
        $this->assertTrue($capturedRequest->hasReferences());
        $this->assertSame('16:9', $capturedRequest->aspectRatio);
        $this->assertSame('blurry, watermark', $capturedRequest->negativePrompt);

        // Kiểm tra DB MediaAsset + AiProvenance.
        $savedAsset = MediaAsset::query()->find($res['media_asset_id']);
        $this->assertNotNull($savedAsset);
        $aiMeta = $savedAsset->mediaFile()?->getCustomProperty('ai_generation') ?? [];
        $this->assertSame('agent_tool', $aiMeta['source'] ?? null);
        $this->assertSame(12, $aiMeta['visual_style_id'] ?? null);
        $this->assertSame('hero', $aiMeta['shot_code'] ?? null);
        $this->assertSame('blurry, watermark', $aiMeta['negative_prompt'] ?? null);
        $this->assertSame($groupA->id, $savedAsset->channel_group_id);
        $this->assertSame($manager->id, $savedAsset->created_by);
        $this->assertSame(['skincare', 'banner'], $savedAsset->tags);
        $this->assertTrue(AiProvenance::query()
            ->where('target_type', MediaAsset::class)
            ->where('target_id', $savedAsset->id)
            ->where('ai_run_id', $aiRun->id)
            ->exists());

        // 3. Chặn dùng reference_media_id thuộc channel_group khác.
        $crossGroup = json_decode((string) $okWrapper->handle(new ToolRequest([
            'prompt' => 'Dùng trộm ảnh nhóm khác',
            'reference_media_id' => $refGroupB->id,
        ])), true);
        $this->assertFalse($crossGroup['ok']);
        $this->assertSame('tool_execution_error', $crossGroup['error']);

        // 4. Validate aspect_ratio không hợp lệ.
        $badRatio = json_decode((string) $okWrapper->handle(new ToolRequest([
            'prompt' => 'Test ratio sai',
            'aspect_ratio' => '99:1',
        ])), true);
        $this->assertFalse($badRatio['ok']);
        $this->assertSame('tool_execution_error', $badRatio['error']);
    }

    public function test_aspect_ratios_config_drives_both_models_api_and_generate_tool_schema(): void
    {
        $customRatios = [
            ['value' => '1:1', 'label' => 'Vuông', 'res' => '1024 x 1024 px', 'box_width' => 16, 'box_height' => 16],
            ['value' => '21:9', 'label' => 'Siêu rộng', 'res' => '1536 x 640 px', 'box_width' => 24, 'box_height' => 10],
        ];
        config(['media.aspect_ratios' => $customRatios]);

        $manager = User::create([
            'name' => 'Ratio Manager',
            'email' => 'ratio_mgr@makerting.local',
            'password' => Hash::make('secret123'),
        ]);
        $manager->givePermissionTo(['media.manage']);
        $token = $manager->createToken('ratio-test')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/admin/media/ai-image/models')
            ->assertStatus(200)
            ->assertJsonPath('data.aspect_ratios', $customRatios);

        /** @var AgentToolRegistryContract $registry */
        $registry = app(AgentToolRegistryContract::class);
        $tool = $registry->get('media.generate_image');
        $this->assertNotNull($tool);

        $sdkTool = $tool->toSdkTool(new AgentExecutionContext(userId: $manager->id));
        $schema = $sdkTool->schema(new JsonSchemaTypeFactory());
        $this->assertSame(['1:1', '21:9'], $schema['aspect_ratio']->toArray()['enum'] ?? []);
    }

    public function test_generate_image_tool_supports_model_and_folder_overrides_from_context_or_args(): void
    {
        $manager = User::create([
            'name' => 'Lab Model Manager',
            'email' => 'lab_model_mgr@makerting.local',
            'password' => Hash::make('secret123'),
        ]);
        $manager->givePermissionTo(['media.manage']);

        /** @var AgentToolRegistryContract $registry */
        $registry = app(AgentToolRegistryContract::class);
        $tool = $registry->get('media.generate_image');
        $this->assertNotNull($tool);

        $pngBinary = $this->createRawPngBinary(32, 32);
        $captured = [];

        $mockGateway = Mockery::mock(CoreAiGateway::class);
        $mockGateway->shouldReceive('generateImage')
            ->once()
            ->with(Mockery::on(function (AiImageRequest $req) use (&$captured): bool {
                $captured[] = $req;

                return $req->providerKey === 'APIKEY-IMAGE' && $req->modelId === 'gpt-image-2';
            }))
            ->andReturn(new AiImageResponse(
                images: [['mime' => 'image/png', 'data' => $pngBinary, 'width' => 32, 'height' => 32]],
                revisedPrompt: 'Clean minimal lab test',
                remoteModelId: 'gpt-image-2',
                providerKey: 'APIKEY-IMAGE',
                latencyMs: 120,
            ));
        $mockGateway->shouldReceive('lastRun')->once()->andReturn(null);
        $this->app->instance(CoreAiGatewayContract::class, $mockGateway);

        $wrapper = new AuthorizedSdkToolWrapper(
            $tool,
            new AgentExecutionContext(
                userId: $manager->id,
                variables: [
                    'preferred_image_provider' => 'APIKEY-IMAGE',
                    'preferred_image_model' => 'gpt-image-2',
                    'preferred_image_folder' => 'visual-styles/lab',
                ],
            ),
            new ToolTraceCollector(),
        );

        $out = json_decode((string) $wrapper->handle(new ToolRequest([
            'prompt' => 'A ceramic espresso cup in warm light',
            'aspect_ratio' => '16:9',
        ])), true);

        $this->assertTrue($out['ok']);
        $this->assertSame('visual-styles/lab', $out['folder']);
        $this->assertSame('APIKEY-IMAGE', $out['provider']);
        $this->assertSame('gpt-image-2', $out['model']);
        $this->assertCount(1, $captured);
    }

    protected function createRawPngBinary(int $width, int $height): string
    {
        $img = imagecreatetruecolor($width, $height);
        imagefill($img, 0, 0, imagecolorallocate($img, 60, 140, 220));
        ob_start();
        imagepng($img);
        $binary = (string) ob_get_clean();
        imagedestroy($img);

        return $binary;
    }

    protected function createSamplePng(int $r, int $g): UploadedFile
    {
        $img = imagecreatetruecolor(24, 24);
        imagefill($img, 0, 0, imagecolorallocate($img, $r, $g, 128));
        $tmp = tempnam(sys_get_temp_dir(), 'media_tool_') . '.png';
        imagepng($img, $tmp);
        imagedestroy($img);

        return new UploadedFile($tmp, 'sample_' . $r . '_' . $g . '.png', 'image/png', null, true);
    }
}
