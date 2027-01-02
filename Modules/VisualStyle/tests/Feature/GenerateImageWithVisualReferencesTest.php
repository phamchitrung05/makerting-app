<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Ai\Tools\Request as ToolRequest;
use Mockery;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Tools\AuthorizedSdkToolWrapper;
use Modules\AiAgentStudio\Tools\ToolTraceCollector;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiImageRequest;
use Modules\CoreAi\DTOs\AiImageResponse;
use Modules\CoreAi\Services\CoreAiGateway;
use Modules\Identity\Models\ChannelGroup;
use Modules\Identity\Models\User;
use Modules\Media\Actions\StoreGeneratedMediaAction;
use Modules\Media\Contracts\VisualReferenceImageResolverContract;
use Modules\Media\DTOs\StoreGeneratedMediaDto;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Tests\Concerns\UsesIsolatedMediaDisks;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\Imaging\VisualReferenceGenerationResolver;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử tích hợp đa ảnh tham chiếu đã cắt `crop_rect`
 * và gắn vai trò (`visual_reference_ids`) trên Tool `media.generate_image`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - setUp() / tearDown()       : cô lập ổ đĩa Media và chuẩn bị quyền.
 * - test_resolver_contract_is_bound_one_way_by_visual_style(): kiểm chứng đăng ký 1 chiều.
 * - test_generate_image_crops_visual_references_and_appends_role_directives(): cắt JPEG + vai trò.
 * - test_generate_image_skips_disallowed_revoked_bad_crop_palette_and_cross_group_refs(): lọc bảo mật.
 * - test_generate_image_deduplicates_caps_at_three_and_validates_bad_ids(): chống trùng & trần 3 ảnh.
 * - makeManager() / createRef() / pngBinary(): helper dựng fixture tổng hợp không HTTP.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `VisualReference` tổng hợp, `MediaAsset` trên ổ đĩa cô lập và gateway giả lập.
 * - OUTPUT: Assertions trên `AiImageRequest`, kích thước JPEG đã cắt và metadata `MediaAsset`.
 * =====================================================================
 */
class GenerateImageWithVisualReferencesTest extends TestCase
{
    use RefreshDatabase;
    use UsesIsolatedMediaDisks;

    /** CHỨC NĂNG: Thiết lập đĩa Media cô lập và quyền `media.manage`. INPUT: không. OUTPUT: void. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpIsolatedMediaDisks();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('media.view', 'admin');
        Permission::findOrCreate('media.manage', 'admin');
    }

    /** CHỨC NĂNG: Dọn ổ đĩa Media cô lập. INPUT: không. OUTPUT: void. */
    protected function tearDown(): void
    {
        $this->tearDownIsolatedMediaDisks();
        parent::tearDown();
    }

    /** CHỨC NĂNG: Kiểm chứng `RegisterMedia` gắn resolver 1 chiều cho `VisualReferenceImageResolverContract`. */
    public function test_resolver_contract_is_bound_one_way_by_visual_style(): void
    {
        $this->assertTrue($this->app->bound(VisualReferenceImageResolverContract::class));
        $this->assertInstanceOf(
            VisualReferenceGenerationResolver::class,
            $this->app->make(VisualReferenceImageResolverContract::class),
        );
    }

    /** CHỨC NĂNG: Cắt JPEG theo `crop_rect_json`, gắn đúng vai trò từng ảnh và lưu `visual_reference_ids` vào meta. */
    public function test_generate_image_crops_visual_references_and_appends_role_directives(): void
    {
        $groupA = ChannelGroup::create(['code' => 'vs_gen_a', 'name' => 'VS Group A', 'is_active' => true]);
        $manager = $this->makeManager('crop_role@makerting.local');

        $typoRef = $this->createRef('typography', 40, 40, [
            'crop_rect_json' => ['x' => 0.1, 'y' => 0.1, 'width' => 0.5, 'height' => 0.5],
        ], $groupA->id);
        $layoutRef = $this->createRef('layout_frame', 36, 24, [], $groupA->id);

        /** @var list<AiImageRequest> $captured */
        $captured = [];
        $mockGateway = Mockery::mock(CoreAiGateway::class);
        $mockGateway->shouldReceive('generateImage')
            ->twice()
            ->andReturnUsing(function (AiImageRequest $req) use (&$captured): AiImageResponse {
                $captured[] = $req;

                return new AiImageResponse(
                    images: [['mime' => 'image/png', 'data' => $this->pngBinary(32, 32), 'width' => 32, 'height' => 32]],
                    revisedPrompt: null,
                    remoteModelId: 'gpt-image-1',
                    providerKey: 'openai-img',
                    latencyMs: 110,
                );
            });
        $mockGateway->shouldReceive('lastRun')->twice()->andReturn(null);
        $this->app->instance(CoreAiGatewayContract::class, $mockGateway);

        $tool = app(AgentToolRegistryContract::class)->get('media.generate_image');
        $wrapper = new AuthorizedSdkToolWrapper(
            $tool,
            new AgentExecutionContext(userId: $manager->id, channelGroupId: $groupA->id),
            new ToolTraceCollector(),
        );

        // Lần 1: truyền chuỗi JSON chuẩn từ SDK/Workflow; Lần 2: truyền mảng PHP trực tiếp.
        foreach ([json_encode([$typoRef->id, $layoutRef->id]), [$typoRef->id, $layoutRef->id]] as $rawIds) {
            $res = json_decode((string) $wrapper->handle(new ToolRequest([
                'prompt' => 'DESIGN TYPE: print label. EXACT TEXT TO RENDER: "MẬT ONG RỪNG XANH"',
                'aspect_ratio' => '1:1',
                'visual_reference_ids' => $rawIds,
            ])), true);

            $this->assertTrue($res['ok']);
            $saved = MediaAsset::query()->findOrFail($res['media_asset_id']);
            $aiMeta = $saved->mediaFile()?->getCustomProperty('ai_generation') ?? [];
            $this->assertSame([$typoRef->id, $layoutRef->id], $aiMeta['visual_reference_ids'] ?? null);
        }

        $this->assertCount(2, $captured);
        $req = $captured[0];
        $this->assertCount(2, $req->referenceImages);

        // Ảnh 1 có crop_rect 0.5×0.5 trên ảnh 40×40 -> phải là JPEG đã cắt còn 20×20.
        $this->assertSame('image/jpeg', $req->referenceImages[0]['mime']);
        $img1Size = getimagesizefromstring((string) base64_decode($req->referenceImages[0]['data'], true));
        $this->assertIsArray($img1Size);
        $this->assertSame(20, $img1Size[0]);
        $this->assertSame(20, $img1Size[1]);

        // Ảnh 2 không cắt -> giữ nguyên PNG 36×24.
        $this->assertSame('image/png', $req->referenceImages[1]['mime']);
        $img2Size = getimagesizefromstring((string) base64_decode($req->referenceImages[1]['data'], true));
        $this->assertIsArray($img2Size);
        $this->assertSame(36, $img2Size[0]);
        $this->assertSame(24, $img2Size[1]);

        // Prompt gửi sang Gateway phải gắn kèm thông báo chống sao chép và đúng thứ tự vai trò Image 1, Image 2.
        $this->assertStringContainsString('ATTACHED IMAGES: style references only.', $req->prompt);
        $this->assertStringContainsString('- Image 1 [typography_style]: lettering stroke and typography feel only', $req->prompt);
        $this->assertStringContainsString('- Image 2 [layout_structure]: framing and zone balance only', $req->prompt);
    }

    /** CHỨC NĂNG: Chặn mẫu `allow_image_gen_ref=false`, `revoked`, `crop_rect` hỏng, `color_palette` và khác `channel_group_id`. */
    public function test_generate_image_skips_disallowed_revoked_bad_crop_palette_and_cross_group_refs(): void
    {
        $groupA = ChannelGroup::create(['code' => 'vs_sec_a', 'name' => 'Sec A', 'is_active' => true]);
        $groupB = ChannelGroup::create(['code' => 'vs_sec_b', 'name' => 'Sec B', 'is_active' => true]);
        $manager = $this->makeManager('sec_check@makerting.local');

        $disallowed = $this->createRef('typography', 30, 30, ['allow_image_gen_ref' => false], $groupA->id);
        $revoked = $this->createRef('decoration_motif', 30, 30, ['status' => VisualReference::STATUS_REVOKED], $groupA->id);
        $badCrop = $this->createRef('typography', 30, 30, ['crop_rect_json' => ['x' => 0, 'y' => 0, 'w' => 0.5, 'h' => 0.5]], $groupA->id);
        $palette = $this->createRef('color_palette', 30, 30, [], $groupA->id);
        $crossGroup = $this->createRef('background_texture', 30, 30, [], $groupB->id);
        $validTexture = $this->createRef('background_texture', 28, 28, [], $groupA->id);

        $capturedRequest = null;
        $mockGateway = Mockery::mock(CoreAiGateway::class);
        $mockGateway->shouldReceive('generateImage')
            ->once()
            ->andReturnUsing(function (AiImageRequest $req) use (&$capturedRequest): AiImageResponse {
                $capturedRequest = $req;

                return new AiImageResponse(
                    images: [['mime' => 'image/png', 'data' => $this->pngBinary(24, 24), 'width' => 24, 'height' => 24]],
                );
            });
        $mockGateway->shouldReceive('lastRun')->once()->andReturn(null);
        $this->app->instance(CoreAiGatewayContract::class, $mockGateway);

        $tool = app(AgentToolRegistryContract::class)->get('media.generate_image');
        $wrapper = new AuthorizedSdkToolWrapper(
            $tool,
            new AgentExecutionContext(userId: $manager->id, channelGroupId: $groupA->id),
            new ToolTraceCollector(),
        );

        $res = json_decode((string) $wrapper->handle(new ToolRequest([
            'prompt' => 'Flat 2D label artwork',
            'visual_reference_ids' => json_encode([
                $disallowed->id,
                $revoked->id,
                $badCrop->id,
                $palette->id,
                $crossGroup->id,
                $validTexture->id,
            ]),
        ])), true);

        $this->assertTrue($res['ok']);
        $this->assertInstanceOf(AiImageRequest::class, $capturedRequest);
        $this->assertCount(1, $capturedRequest->referenceImages);
        $this->assertStringContainsString('- Image 1 [style_texture]: brush style, surface texture and motif rendering only', $capturedRequest->prompt);

        $saved = MediaAsset::query()->findOrFail($res['media_asset_id']);
        $aiMeta = $saved->mediaFile()?->getCustomProperty('ai_generation') ?? [];
        $this->assertSame([$validTexture->id], $aiMeta['visual_reference_ids'] ?? null);
    }

    /** CHỨC NĂNG: Chống trùng cùng `(media_asset_id, crop)`, giới hạn tối đa 3 ảnh và báo lỗi định dạng ID sai. */
    public function test_generate_image_deduplicates_caps_at_three_and_validates_bad_ids(): void
    {
        $manager = $this->makeManager('cap_dedupe@makerting.local');
        $ref1 = $this->createRef('typography', 24, 24);
        $dupOfRef1 = VisualReference::query()->create([
            'media_asset_id'      => $ref1->media_asset_id,
            'ingredient_category' => 'typography',
            'allow_image_gen_ref' => true,
            'status'              => VisualReference::STATUS_READY,
        ]);
        $ref2 = $this->createRef('layout_frame', 24, 24);
        $ref3 = $this->createRef('decoration_motif', 24, 24);
        $ref4 = $this->createRef('background_texture', 24, 24);

        $capturedRequest = null;
        $mockGateway = Mockery::mock(CoreAiGateway::class);
        $mockGateway->shouldReceive('generateImage')
            ->once()
            ->andReturnUsing(function (AiImageRequest $req) use (&$capturedRequest): AiImageResponse {
                $capturedRequest = $req;

                return new AiImageResponse(
                    images: [['mime' => 'image/png', 'data' => $this->pngBinary(24, 24), 'width' => 24, 'height' => 24]],
                );
            });
        $mockGateway->shouldReceive('lastRun')->once()->andReturn(null);
        $this->app->instance(CoreAiGatewayContract::class, $mockGateway);

        $tool = app(AgentToolRegistryContract::class)->get('media.generate_image');
        $wrapper = new AuthorizedSdkToolWrapper(
            $tool,
            new AgentExecutionContext(userId: $manager->id),
            new ToolTraceCollector(),
        );

        $res = json_decode((string) $wrapper->handle(new ToolRequest([
            'prompt' => 'Three references max test',
            'visual_reference_ids' => "{$ref1->id}, {$dupOfRef1->id}, {$ref2->id}, {$ref3->id}, {$ref4->id}",
            'reference_media_id' => $ref1->media_asset_id,
        ])), true);

        $this->assertTrue($res['ok']);
        $this->assertInstanceOf(AiImageRequest::class, $capturedRequest);
        $this->assertCount(3, $capturedRequest->referenceImages);

        $saved = MediaAsset::query()->findOrFail($res['media_asset_id']);
        $aiMeta = $saved->mediaFile()?->getCustomProperty('ai_generation') ?? [];
        $this->assertSame([$ref1->id, $ref2->id, $ref3->id], $aiMeta['visual_reference_ids'] ?? null);

        // Truyền JSON hỏng hoặc chuỗi chữ rác -> wrapper bắt lỗi thực thi rõ ràng, không gọi AI.
        foreach (['[broken', '["abc"]'] as $badInput) {
            $err = json_decode((string) $wrapper->handle(new ToolRequest([
                'prompt' => 'Bad reference ids',
                'visual_reference_ids' => $badInput,
            ])), true);
            $this->assertFalse($err['ok']);
            $this->assertSame('tool_execution_error', $err['error']);
        }
    }

    /** CHỨC NĂNG: Tạo user có quyền `media.manage`. INPUT: email. OUTPUT: User. */
    private function makeManager(string $email): User
    {
        $user = User::query()->create([
            'name'     => 'Visual Gen Manager',
            'email'    => $email,
            'password' => Hash::make('secret123'),
        ]);
        $user->givePermissionTo(['media.view', 'media.manage']);

        return $user;
    }

    /**
     * CHỨC NĂNG: Tạo `MediaAsset` tổng hợp và bản ghi `VisualReference` tương ứng.
     * INPUT: ngăn, kích thước ảnh, thuộc tính ghi đè và nhóm kênh. OUTPUT: VisualReference.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function createRef(
        string $category,
        int $width,
        int $height,
        array $overrides = [],
        ?int $channelGroupId = null,
    ): VisualReference {
        $asset = app(StoreGeneratedMediaAction::class)->executeContent(
            $this->pngBinary($width, $height),
            new StoreGeneratedMediaDto(
                tmpPath: '',
                kind: MediaAsset::KIND_IMAGE,
                title: "Ref {$category}",
                folder: 'visual-refs',
                visibility: MediaAsset::VISIBILITY_PUBLIC,
                channelGroupId: $channelGroupId,
                mime: 'image/png',
                dedupe: false,
            ),
        );

        return VisualReference::query()->create(array_merge([
            'media_asset_id'      => $asset->id,
            'ingredient_category' => $category,
            'allow_image_gen_ref' => true,
            'status'              => VisualReference::STATUS_READY,
        ], $overrides));
    }

    /** CHỨC NĂNG: Dựng ảnh PNG tổng hợp trong bộ nhớ. INPUT: rộng, cao. OUTPUT: chuỗi binary PNG. */
    private function pngBinary(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 50, 140, 95));
        ob_start();
        imagepng($image);
        $binary = (string) ob_get_clean();
        imagedestroy($image);

        return $binary;
    }
}
