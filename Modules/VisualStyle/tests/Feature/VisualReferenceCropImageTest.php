<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Mockery;
use Modules\Media\Actions\StoreGeneratedMediaAction;
use Modules\Media\Contracts\MediaUsageServiceContract;
use Modules\Media\DTOs\StoreGeneratedMediaDto;
use Modules\Media\Models\MediaAsset;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceSource;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\Imaging\VisualReferenceCropImageService;
use Modules\VisualStyle\Services\Imaging\VisualReferenceImageProcessor;
use Modules\VisualStyle\Services\Ingredients\VisualIngredientDiscoveryService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử route công khai ký tạm thời cho ảnh vùng đã cắt
 * (`VisualReferenceCropImageController` / `VisualReferenceCropImageService`)
 * và luồng `VisualIngredientDiscoveryService::findSimilarFromReference()`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - test_valid_signed_url_returns_cropped_jpeg_without_authentication()
 * - test_unsigned_tampered_and_expired_urls_return_403()
 * - test_stale_revision_revoked_and_uncropped_references_return_404()
 * - test_private_media_is_never_sent_outside()
 * - test_render_respects_byte_and_pixel_limits()
 * - test_find_similar_uses_signed_crop_url_for_cropped_reference_and_original_for_uncropped()
 * - test_find_similar_falls_back_to_topic_search_for_cropped_reference_on_internal_host()
 * =====================================================================
 */
class VisualReferenceCropImageTest extends TestCase
{
    use RefreshDatabase;

    /** CHỨC NĂNG: Tạo ảnh PNG thật có kích thước chỉ định để kiểm thử cắt ảnh. */
    private function createRealPngBytes(int $width = 200, int $height = 100): string
    {
        $im = imagecreatetruecolor($width, $height);
        $left = imagecolorallocate($im, 230, 80, 70);
        $right = imagecolorallocate($im, 60, 140, 220);
        imagefilledrectangle($im, 0, 0, (int) floor($width / 2) - 1, $height - 1, $left);
        imagefilledrectangle($im, (int) floor($width / 2), 0, $width - 1, $height - 1, $right);

        ob_start();
        imagepng($im);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return $bytes;
    }

    /** CHỨC NĂNG: Lưu một `MediaAsset` ảnh thật vào đĩa giả `public`. */
    private function storeRealMediaAsset(string $title, int $width = 200, int $height = 100): MediaAsset
    {
        /** @var StoreGeneratedMediaAction $action */
        $action = app(StoreGeneratedMediaAction::class);

        return $action->executeContent(
            $this->createRealPngBytes($width, $height),
            new StoreGeneratedMediaDto(
                tmpPath: '',
                kind: MediaAsset::KIND_IMAGE,
                title: $title,
                folder: 'test-reference-crops',
                visibility: 'public',
                dedupe: false,
            ),
        );
    }

    /**
     * CHỨC NĂNG: Tạo nhanh một `VisualReference` có sẵn ảnh media và cấu hình mặc định.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function createReference(array $overrides = [], int $width = 200, int $height = 100): VisualReference
    {
        $assetId = array_key_exists('media_asset_id', $overrides)
            ? $overrides['media_asset_id']
            : $this->storeRealMediaAsset('Crop Test Asset', $width, $height)->id;

        return VisualReference::query()->create(array_merge([
            'media_asset_id'      => $assetId,
            'title'               => 'Chất liệu hoa văn cổ điển',
            'ingredient_category' => VisualIngredientCategory::DecorationMotif->value,
            'source_type'         => VisualReferenceSource::Pinterest->value,
            'source_url'          => 'https://i.pinimg.com/originals/aa/bb/cc/aabbcc11.png',
            'crop_rect_json'      => [
                'x'      => 0.25,
                'y'      => 0.2,
                'width'  => 0.4,
                'height' => 0.5,
            ],
            'revision'            => 2,
            'status'              => VisualReference::STATUS_READY,
        ], $overrides));
    }

    /** CHỨC NĂNG: URL ký hợp lệ trả về JPEG đúng kích thước vùng cắt, header chuẩn và không cần đăng nhập. */
    public function test_valid_signed_url_returns_cropped_jpeg_without_authentication(): void
    {
        Storage::fake('public');

        $reference = $this->createReference([
            'crop_rect_json' => [
                'x'      => 0.25,
                'y'      => 0.2,
                'width'  => 0.4,
                'height' => 0.5,
            ],
            'revision' => 2,
        ], 200, 100);

        /** @var VisualReferenceCropImageService $service */
        $service = app(VisualReferenceCropImageService::class);
        $signedUrl = $service->temporaryUrl($reference);

        $this->assertNotNull($signedUrl);
        $this->assertStringContainsString("/api/v1/visual-style/reference-crops/{$reference->id}/2", $signedUrl);

        $response = $this->get($signedUrl);

        $response->assertOk();
        $response->assertHeader('Content-Type', 'image/jpeg');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');

        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('max-age=900', $cacheControl);

        $imageInfo = @getimagesizefromstring((string) $response->getContent());
        $this->assertIsArray($imageInfo);
        $this->assertSame('image/jpeg', $imageInfo['mime'] ?? null);
        $this->assertSame(80, $imageInfo[0] ?? null);
        $this->assertSame(50, $imageInfo[1] ?? null);
    }

    /** CHỨC NĂNG: Yêu cầu không chữ ký, sửa tham số trên URL đã ký hoặc hết hạn đều bị chặn 403. */
    public function test_unsigned_tampered_and_expired_urls_return_403(): void
    {
        Storage::fake('public');

        $reference = $this->createReference(['revision' => 2]);

        /** @var VisualReferenceCropImageService $service */
        $service = app(VisualReferenceCropImageService::class);
        $signedUrl = $service->temporaryUrl($reference);
        $this->assertNotNull($signedUrl);

        // 1. Không chữ ký -> 403
        $this->get("/api/v1/visual-style/reference-crops/{$reference->id}/{$reference->revision}")
            ->assertForbidden();

        // 2. Sửa tham số revision sau khi đã ký -> 403
        $tamperedUrl = str_replace(
            "/reference-crops/{$reference->id}/2?",
            "/reference-crops/{$reference->id}/3?",
            $signedUrl,
        );
        $this->assertNotSame($signedUrl, $tamperedUrl);
        $this->get($tamperedUrl)->assertForbidden();

        // 3. Quá thời hạn 15 phút -> 403
        $this->travel(16)->minutes();
        $this->get($signedUrl)->assertForbidden();
    }

    /** CHỨC NĂNG: Revision cũ, chất liệu đã thu hồi hoặc không có vùng cắt thật đều trả 404, không lộ ảnh gốc. */
    public function test_stale_revision_revoked_and_uncropped_references_return_404(): void
    {
        Storage::fake('public');

        /** @var VisualReferenceCropImageService $service */
        $service = app(VisualReferenceCropImageService::class);

        // 1. Revision cũ -> 404
        $reference = $this->createReference(['revision' => 2]);
        $oldRevisionUrl = $service->temporaryUrl($reference);
        $this->assertNotNull($oldRevisionUrl);

        $reference->update(['revision' => 3]);
        $this->get($oldRevisionUrl)->assertNotFound();

        // 2. Đã thu hồi -> temporaryUrl() trả null và URL cũ trả 404
        $revokedRef = $this->createReference(['revision' => 1]);
        $revokedUrl = $service->temporaryUrl($revokedRef);
        $this->assertNotNull($revokedUrl);

        $revokedRef->update(['status' => VisualReference::STATUS_REVOKED]);
        $this->assertNull($service->temporaryUrl($revokedRef->fresh()));
        $this->get($revokedUrl)->assertNotFound();

        // 3. Không có vùng cắt (`null`) và vùng cắt toàn ảnh -> temporaryUrl() trả null và URL ký tay trả 404
        $uncroppedRef = $this->createReference(['crop_rect_json' => null, 'revision' => 1]);
        $this->assertNull($service->temporaryUrl($uncroppedRef));
        $manualUncroppedUrl = URL::temporarySignedRoute(
            VisualReferenceCropImageService::ROUTE_NAME,
            now()->addMinutes(15),
            ['reference' => $uncroppedRef->id, 'revision' => $uncroppedRef->revision],
            absolute: false,
        );
        $this->get($manualUncroppedUrl)->assertNotFound();

        $fullFrameRef = $this->createReference([
            'crop_rect_json' => ['x' => 0.0, 'y' => 0.0, 'width' => 1.0, 'height' => 1.0],
            'revision'       => 1,
        ]);
        $this->assertNull($service->temporaryUrl($fullFrameRef));
        $manualFullFrameUrl = URL::temporarySignedRoute(
            VisualReferenceCropImageService::ROUTE_NAME,
            now()->addMinutes(15),
            ['reference' => $fullFrameRef->id, 'revision' => $fullFrameRef->revision],
            absolute: false,
        );
        $this->get($manualFullFrameUrl)->assertNotFound();
    }

    /** CHỨC NĂNG: Ảnh riêng tư, dù đã cắt hay chưa, không được có URL công khai và chỉ tìm theo chủ đề. */
    public function test_private_media_is_never_sent_outside(): void
    {
        Storage::fake('public');
        config(['coreai.web_search.serper.api_key' => 'test-serper-key']);
        Http::preventStrayRequests();
        Http::fake(['google.serper.dev/images' => Http::response(['credits' => 1, 'images' => []], 200)]);

        $service = app(VisualReferenceCropImageService::class);
        foreach ([['x' => 0.2, 'y' => 0.2, 'width' => 0.5, 'height' => 0.5], null] as $crop) {
            $reference = $this->createReference(['source_url' => null, 'crop_rect_json' => $crop]);
            $signedUrl = $service->temporaryUrl($reference);
            $reference->mediaAsset->update(['visibility' => MediaAsset::VISIBILITY_PRIVATE]);
            $reference = $reference->fresh();

            $this->assertNull($service->temporaryUrl($reference));
            if ($signedUrl !== null) {
                $this->get($signedUrl)->assertNotFound();
            }

            $result = app(VisualIngredientDiscoveryService::class)->findSimilarFromReference($reference, 'hoa văn', 10);
            $this->assertSame('topic_fallback', $result['mode']);
            $this->assertNull($result['lens_image_url']);
        }

        Http::assertNotSent(static fn (HttpClientRequest $req): bool => str_contains($req->url(), '/lens'));
    }

    /** CHỨC NĂNG: `render()` trả null (và route trả 404) khi ảnh vượt giới hạn dung lượng hoặc 25 triệu điểm ảnh. */
    public function test_render_respects_byte_and_pixel_limits(): void
    {
        Storage::fake('public');

        $reference = $this->createReference(['revision' => 1]);

        /** @var VisualReferenceCropImageService $service */
        $service = app(VisualReferenceCropImageService::class);
        $signedUrl = $service->temporaryUrl($reference);
        $this->assertNotNull($signedUrl);

        // Vượt giới hạn dung lượng đọc
        config(['visualstyle.analysis.max_reference_bytes' => 16]);
        $this->assertNull($service->render($reference));
        $this->get($signedUrl)->assertNotFound();

        // Vượt 25 triệu điểm ảnh (header PNG 8000x5001 = 40,008,000 px) không được giải mã GD
        config(['visualstyle.analysis.max_reference_bytes' => 8 * 1024 * 1024]);
        $fakeHugePng = "\x89PNG\r\n\x1a\n"
            . pack('N', 13) . 'IHDR'
            . pack('NNCCCCC', 8000, 5001, 8, 2, 0, 0, 0)
            . pack('N', 0);

        $stream = fopen('php://memory', 'r+');
        $this->assertIsResource($stream);
        fwrite($stream, $fakeHugePng);
        rewind($stream);

        $mediaUsageMock = Mockery::mock(MediaUsageServiceContract::class);
        $mediaUsageMock->shouldReceive('openReadStream')
            ->once()
            ->with((int) $reference->media_asset_id)
            ->andReturn($stream);

        $isolatedService = new VisualReferenceCropImageService(
            $mediaUsageMock,
            app(VisualReferenceImageProcessor::class),
        );

        $this->assertNull($isolatedService->render($reference));
    }

    /** CHỨC NĂNG: `findSimilarFromReference()` gửi URL ký vùng cắt cho chất liệu có cắt và giữ URL cũ cho chất liệu không cắt. */
    public function test_find_similar_uses_signed_crop_url_for_cropped_reference_and_original_for_uncropped(): void
    {
        Storage::fake('public');
        config([
            'coreai.web_search.serper.api_key' => 'test-serper-key',
            'app.url'                          => 'https://example.com',
        ]);
        URL::forceRootUrl('https://example.com');

        try {
            Http::preventStrayRequests();
            Http::fake([
                'google.serper.dev/lens' => Http::response([
                    'credits'        => 1,
                    'visual_matches' => [
                        [
                            'title'  => 'Related Botanical Motif',
                            'image'  => 'https://i.pinimg.com/originals/dd/ee/ff/ddeeff22.png',
                            'link'   => 'https://www.pinterest.com/pin/987654321098765/',
                            'source' => 'Pinterest',
                        ],
                    ],
                ], 200),
            ]);

            $sourceUrl = 'https://i.pinimg.com/originals/aa/bb/cc/aabbcc11.png';
            $croppedRef = $this->createReference([
                'source_url'     => $sourceUrl,
                'crop_rect_json' => ['x' => 0.2, 'y' => 0.15, 'width' => 0.5, 'height' => 0.6],
                'revision'       => 4,
            ]);
            $uncroppedRef = $this->createReference([
                'source_url'     => $sourceUrl,
                'crop_rect_json' => null,
                'revision'       => 1,
            ]);

            /** @var VisualIngredientDiscoveryService $discovery */
            $discovery = app(VisualIngredientDiscoveryService::class);

            $croppedRes = $discovery->findSimilarFromReference($croppedRef, 'hoa văn cổ điển', 10);
            $this->assertSame('visual_lens', $croppedRes['mode']);
            $this->assertIsString($croppedRes['lens_image_url']);
            $this->assertStringContainsString(
                "https://example.com/api/v1/visual-style/reference-crops/{$croppedRef->id}/4",
                $croppedRes['lens_image_url'],
            );
            $this->assertNotSame($sourceUrl, $croppedRes['lens_image_url']);

            $uncroppedRes = $discovery->findSimilarFromReference($uncroppedRef, 'hoa văn cổ điển', 10);
            $this->assertSame('visual_lens', $uncroppedRes['mode']);
            $this->assertSame($sourceUrl, $uncroppedRes['lens_image_url']);

            Http::assertSent(static function (HttpClientRequest $req) use ($sourceUrl): bool {
                $sentUrl = (string) ($req['url'] ?? '');

                return str_contains($req->url(), 'google.serper.dev/lens')
                    && str_contains($sentUrl, 'reference-crops')
                    && $sentUrl !== $sourceUrl;
            });

            Http::assertSent(static function (HttpClientRequest $req) use ($sourceUrl): bool {
                return str_contains($req->url(), 'google.serper.dev/lens')
                    && ($req['url'] ?? null) === $sourceUrl;
            });
        } finally {
            URL::forceRootUrl(null);
        }
    }

    /** CHỨC NĂNG: Trên host nội bộ (hoặc `.test`), chất liệu có vùng cắt rơi về `topic_fallback`, tuyệt đối không gửi ảnh gốc. */
    public function test_find_similar_falls_back_to_topic_search_for_cropped_reference_on_internal_host(): void
    {
        Storage::fake('public');
        config(['coreai.web_search.serper.api_key' => 'test-serper-key']);

        Http::preventStrayRequests();
        Http::fake([
            'google.serper.dev/images' => Http::response([
                'credits' => 1,
                'images'  => [
                    [
                        'title'        => 'Fallback Floral Motif',
                        'imageUrl'     => 'https://i.pinimg.com/originals/11/22/33/11223344.png',
                        'thumbnailUrl' => 'https://i.pinimg.com/236x/11/22/33/11223344.jpg',
                        'link'         => 'https://www.pinterest.com/pin/112233445566778/',
                        'domain'       => 'pinterest.com',
                        'imageWidth'   => 800,
                        'imageHeight'  => 800,
                    ],
                ],
            ], 200),
            'google.serper.dev/lens' => Http::response([
                'credits'        => 1,
                'visual_matches' => [],
            ], 200),
        ]);

        $croppedRef = $this->createReference([
            'source_url'     => 'https://i.pinimg.com/originals/aa/bb/cc/aabbcc11.png',
            'crop_rect_json' => ['x' => 0.1, 'y' => 0.1, 'width' => 0.5, 'height' => 0.5],
            'revision'       => 2,
        ]);

        /** @var VisualIngredientDiscoveryService $discovery */
        $discovery = app(VisualIngredientDiscoveryService::class);

        try {
            foreach (['http://localhost', 'https://studio.test'] as $internalRoot) {
                config(['app.url' => $internalRoot]);
                URL::forceRootUrl($internalRoot);

                $res = $discovery->findSimilarFromReference($croppedRef, 'hoa văn truyền thống', 10);

                $this->assertSame('topic_fallback', $res['mode']);
                $this->assertNull($res['lens_image_url']);
                $this->assertCount(1, $res['items']);
            }

            Http::assertNotSent(static fn (HttpClientRequest $req): bool => str_contains($req->url(), 'google.serper.dev/lens'));
            Http::assertSent(static fn (HttpClientRequest $req): bool => str_contains($req->url(), 'google.serper.dev/images'));
        } finally {
            URL::forceRootUrl(null);
        }
    }
}
