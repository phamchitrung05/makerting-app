<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Support\Facades\Http;
use Modules\VisualStyle\Services\VisualStylePythonClient;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Test giao tiếp `VisualStylePythonClient` qua
 * `PythonEngineClientContract` (bao gồm fallback an toàn khi Python tắt).
 * =====================================================================
 */
class VisualStylePythonClientTest extends TestCase
{
    public function test_analyze_image_base64_delegates_to_core_python_engine(): void
    {
        Http::fake([
            '*/api/visual-styles/analyze-image' => Http::response([
                'width'            => 400,
                'height'           => 200,
                'cropped_width'    => 200,
                'cropped_height'   => 200,
                'aspect_ratio'     => 1.0,
                'has_transparency' => false,
                'opaque_ratio'     => 1.0,
                'brightness'       => 0.72,
                'saturation'       => 0.34,
                'edge_density'     => 0.12,
                'palette'          => [
                    ['hex' => '#F5EBD2', 'rgb' => [245, 235, 210], 'ratio' => 0.65],
                    ['hex' => '#E66414', 'rgb' => [230, 100, 20], 'ratio' => 0.35],
                ],
                'sha256'           => str_repeat('a', 64),
                'phash'            => '0123456789abcdef',
                'dhash'            => 'fedcba9876543210',
                'elapsed_ms'       => 11.4,
            ], 200),
        ]);

        /** @var VisualStylePythonClient $client */
        $client = app(VisualStylePythonClient::class);
        $res = $client->analyzeImageBase64('FAKE_BASE64', ['x' => 0.25, 'y' => 0.0, 'width' => 0.5, 'height' => 1.0], 5);

        $this->assertNotNull($res);
        $this->assertSame('#F5EBD2', $res['palette'][0]['hex']);
        $this->assertSame(0.65, $res['palette'][0]['ratio']);

        Http::assertSent(static fn ($request): bool => str_contains($request->url(), '/api/visual-styles/analyze-image')
            && $request['palette_size'] === 5
            && $request['crop_rect']['x'] === 0.25);
    }

    public function test_graceful_fallback_when_python_engine_is_offline(): void
    {
        Http::fake([
            '*/api/visual-styles/*' => Http::response('Service Unavailable', 503),
        ]);

        /** @var VisualStylePythonClient $client */
        $client = app(VisualStylePythonClient::class);

        $this->assertNull($client->analyzeImageBase64('FAKE_BASE64'));

        $dup = $client->checkDuplicates(
            ['sha256' => 'abc123', 'phash' => '0000', 'dhash' => '0000'],
            [
                ['id' => 10, 'sha256' => 'abc123', 'phash' => '0000', 'dhash' => '0000'],
                ['id' => 11, 'sha256' => 'def456', 'phash' => '0000', 'dhash' => '0000'],
            ],
        );

        $this->assertCount(1, $dup['exact_duplicates']);
        $this->assertSame(10, $dup['exact_duplicates'][0]['id']);
        $this->assertSame([], $dup['near_duplicates']);
    }
}
