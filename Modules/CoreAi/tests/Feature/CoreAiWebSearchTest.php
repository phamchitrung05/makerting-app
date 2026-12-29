<?php

namespace Modules\CoreAi\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Modules\Core\Services\CredentialVault;
use Modules\CoreAi\Contracts\CoreAiWebSearchContract;
use Modules\CoreAi\DTOs\AiImageSearchRequestDto;
use Modules\CoreAi\DTOs\AiVisualLensRequestDto;
use Modules\CoreAi\DTOs\AiWebSearchRequestDto;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\CoreAi\Models\AiProvider;
use Modules\CoreAi\Models\AiRun;
use Modules\CoreAi\Models\AiRunStep;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử toàn diện `CoreAiWebSearchContract` &
 * `SerperSearchDriver` (Giai đoạn 1 — PLAN-VISUAL-STYLE-INGREDIENTS).
 * =====================================================================
 */
class CoreAiWebSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['coreai.web_search.serper.api_key' => null]);

        foreach (['settings.ai.view', 'settings.ai.manage'] as $perm) {
            Permission::findOrCreate($perm, 'admin');
        }
    }

    public function test_encrypted_ai_settings_and_provider_key_resolution(): void
    {
        $this->artisan('migrate', ['--path' => 'Modules/Settings/database/settings', '--realpath' => true]);
        $this->artisan('migrate', ['--path' => 'Modules/CoreAi/database/settings', '--realpath' => true]);

        /** @var CoreAiWebSearchContract $search */
        $search = app(CoreAiWebSearchContract::class);
        $this->assertFalse($search->isConfigured());

        // 1. Lưu `serper_api_key` qua endpoint Settings `/api/v1/admin/settings/ai` (phải tự che thành *_configured)
        $admin = User::create([
            'name'     => 'Admin',
            'email'    => 'admin-search@test.local',
            'password' => Hash::make('secret123'),
        ]);
        $admin->givePermissionTo(['settings.ai.view', 'settings.ai.manage']);
        $headers = ['Authorization' => 'Bearer ' . $admin->createToken('t')->plainTextToken];

        $getRes = $this->getJson('/api/v1/admin/settings/ai', $headers)->assertOk();
        $this->assertFalse((bool) $getRes->json('data.values.serper_api_key_configured'));

        $putRes = $this->putJson('/api/v1/admin/settings/ai', [
            'expected_version' => $getRes->json('data.version'),
            'values'           => [
                'default_language'  => 'vi',
                'web_search_driver' => 'serper',
                'serper_api_key'    => 'serper-secret-key-123456',
                'serper_base_url'   => 'https://google.serper.dev',
            ],
        ], $headers)->assertOk();

        $this->assertTrue((bool) $putRes->json('data.values.serper_api_key_configured'));
        $this->assertNull($putRes->json('data.values.serper_api_key'));
        $this->assertTrue($search->isConfigured());
    }

    public function test_provider_table_fallback_resolves_serper_key(): void
    {
        /** @var CoreAiWebSearchContract $search */
        $search = app(CoreAiWebSearchContract::class);
        $this->assertFalse($search->isConfigured());

        AiProvider::create([
            'key'               => 'serper',
            'name'              => 'Serper Search',
            'kind'              => 'official',
            'driver'            => 'openai-compatible',
            'base_url'          => 'https://google.serper.dev',
            'api_key_encrypted' => app(CredentialVault::class)->encrypt('serper-prov-key-999'),
            'is_active'         => true,
        ]);

        $this->assertTrue($search->isConfigured());
    }

    public function test_search_web_builds_site_filter_parses_results_and_logs_ai_run_without_key_leak(): void
    {
        config(['coreai.web_search.serper.api_key' => 'serper-live-test-key']);

        Http::fake([
            'https://google.serper.dev/search' => Http::response([
                'searchParameters' => ['q' => 'xu hướng tem nhãn Tết site:behance.net'],
                'organic'          => [
                    [
                        'title'    => 'Bộ nhận diện tem nhãn Tết truyền thống',
                        'link'     => 'https://www.behance.net/gallery/1001/tet-labels',
                        'snippet'  => 'Thiết kế nhãn hộp quà Tết sang trọng.',
                        'position' => 1,
                    ],
                ],
                'credits' => 1,
            ], 200),
        ]);

        /** @var CoreAiWebSearchContract $search */
        $search = app(CoreAiWebSearchContract::class);
        $res = $search->searchWeb(new AiWebSearchRequestDto(
            query: 'xu hướng tem nhãn Tết',
            num: 5,
            siteFilter: 'https://behance.net/',
            module: 'visual_style',
            operation: 'topic_research',
        ));

        $this->assertSame('xu hướng tem nhãn Tết site:behance.net', $res->effectiveQuery);
        $this->assertCount(1, $res->items);
        $this->assertSame('behance.net', $res->items[0]->domain);
        $this->assertNotNull($res->aiRunId);

        Http::assertSent(static function (Request $req): bool {
            return $req->url() === 'https://google.serper.dev/search'
                && $req->header('X-API-KEY')[0] === 'serper-live-test-key'
                && ($req['q'] ?? '') === 'xu hướng tem nhãn Tết site:behance.net';
        });

        $run = AiRun::findOrFail($res->aiRunId);
        $this->assertSame(AiRun::STATUS_READY, $run->status);
        $this->assertSame('visual_style', $run->module);
        $this->assertStringNotContainsString('serper-live-test-key', json_encode($run->toArray()));
        $this->assertSame(1, AiRunStep::query()->where('ai_run_id', $run->id)->count());
    }

    public function test_search_images_applies_site_filter_and_exclude_terms(): void
    {
        config(['coreai.web_search.serper.api_key' => 'serper-img-key']);

        Http::fake([
            'https://google.serper.dev/images' => Http::response([
                'images' => [
                    [
                        'title'           => 'Cute floral vector doodle sheet',
                        'imageUrl'        => 'https://i.pinimg.com/originals/12/34/56.jpg',
                        'imageWidth'      => 1200,
                        'imageHeight'     => 1600,
                        'thumbnailUrl'    => 'https://i.pinimg.com/236x/12/34/56.jpg',
                        'thumbnailWidth'  => 236,
                        'thumbnailHeight' => 315,
                        'source'          => 'Pinterest',
                        'domain'          => 'pinterest.com',
                        'link'            => 'https://www.pinterest.com/pin/123456/',
                        'position'        => 1,
                    ],
                ],
                'credits' => 1,
            ], 200),
        ]);

        /** @var CoreAiWebSearchContract $search */
        $search = app(CoreAiWebSearchContract::class);
        $res = $search->searchImages(new AiImageSearchRequestDto(
            query: 'cute floral doodle vector',
            num: 20,
            siteFilter: 'pinterest.com',
            excludeTerms: ['mockup', 'bottle', '3d'],
            module: 'visual_style',
            operation: 'ingredient_search',
        ));

        $this->assertSame('cute floral doodle vector site:pinterest.com -mockup -bottle -3d', $res->effectiveQuery);
        $this->assertCount(1, $res->items);
        $this->assertSame('https://i.pinimg.com/originals/12/34/56.jpg', $res->items[0]->imageUrl);
        $this->assertSame(1200, $res->items[0]->imageWidth);
        $this->assertSame('pinterest.com', $res->items[0]->domain);
    }

    public function test_search_visual_lens_queries_similar_pins_and_blocks_ssrf_urls(): void
    {
        config(['coreai.web_search.serper.api_key' => 'serper-lens-key']);

        Http::fake([
            'https://google.serper.dev/lens' => Http::response([
                'organic' => [
                    [
                        'title'        => 'Retro puffy sticker typography',
                        'source'       => 'Pinterest',
                        'link'         => 'https://www.pinterest.com/pin/998877/',
                        'imageUrl'     => 'https://i.pinimg.com/736x/99/88/77.jpg',
                        'thumbnailUrl' => 'https://i.pinimg.com/236x/99/88/77.jpg',
                    ],
                ],
                'credits' => 2,
            ], 200),
        ]);

        /** @var CoreAiWebSearchContract $search */
        $search = app(CoreAiWebSearchContract::class);
        $res = $search->searchVisualLens(new AiVisualLensRequestDto(
            imageUrl: 'https://i.pinimg.com/originals/aa/bb/cc.jpg',
            num: 15,
            queryHint: 'retro typography',
            module: 'visual_style',
            operation: 'pin_similar_lens',
        ));

        $this->assertCount(1, $res->items);
        $this->assertSame(2, $res->creditsUsed);
        $this->assertSame('https://i.pinimg.com/736x/99/88/77.jpg', $res->items[0]->imageUrl);

        // Mặc định chạy thuần thị giác: KHÔNG gửi `q` vào Serper `/lens` để tránh trả rỗng `organic: []`
        Http::assertSent(static function (Request $req): bool {
            return $req->url() === 'https://google.serper.dev/lens'
                && ($req['url'] ?? null) === 'https://i.pinimg.com/originals/aa/bb/cc.jpg'
                && ! array_key_exists('q', $req->data());
        });

        // Chặn SSRF vào localhost / IP nội bộ
        foreach (['http://127.0.0.1:8000/secret.png', 'http://localhost/a.png', 'http://192.168.1.25/x.jpg'] as $badUrl) {
            try {
                $search->searchVisualLens(new AiVisualLensRequestDto(imageUrl: $badUrl));
                $this->fail("Phải chặn SSRF URL: {$badUrl}");
            } catch (AiGatewayException $e) {
                $this->assertSame('validation', $e->errorCode());
            }
        }
    }

    public function test_http_errors_mark_ai_run_failed_with_typed_codes(): void
    {
        config(['coreai.web_search.serper.api_key' => 'bad-key']);

        Http::fake([
            'https://google.serper.dev/search' => Http::response(['message' => 'Unauthorized API key'], 401),
        ]);

        /** @var CoreAiWebSearchContract $search */
        $search = app(CoreAiWebSearchContract::class);

        try {
            $search->searchWeb(new AiWebSearchRequestDto(query: 'typography'));
            $this->fail('Phải ném AiGatewayException khi 401.');
        } catch (AiGatewayException $e) {
            $this->assertSame('auth', $e->errorCode());
        }

        $failedRun = AiRun::query()->latest('created_at')->first();
        $this->assertNotNull($failedRun);
        $this->assertSame(AiRun::STATUS_FAILED, $failedRun->status);
        $this->assertSame('auth', $failedRun->error_code);
    }

    public function test_search_images_auto_falls_back_cleanly_on_serper_free_tier_query_restriction(): void
    {
        config(['coreai.web_search.serper.api_key' => 'serper-free-key']);

        $attempt = 0;
        Http::fake([
            'https://google.serper.dev/images' => function ($request) use (&$attempt) {
                $attempt++;
                $q = (string) ($request['q'] ?? '');
                if (str_contains($q, 'site:') || str_contains($q, '-mockup')) {
                    return Http::response(['message' => 'Query pattern not allowed for free accounts.', 'statusCode' => 400], 400);
                }

                return Http::response([
                    'images' => [
                        [
                            'title'    => 'Bottle Mockup 3D Floral',
                            'imageUrl' => 'https://example.com/bottle.jpg',
                            'domain'   => 'example.com',
                            'position' => 1,
                        ],
                        [
                            'title'    => 'Cute Flat Botanical Doodle',
                            'imageUrl' => 'https://i.pinimg.com/736x/aa/bb/cc.jpg',
                            'link'     => 'https://www.pinterest.com/pin/112233/',
                            'domain'   => 'pinterest.com',
                            'position' => 2,
                        ],
                        [
                            'title'    => 'Flat Watercolor Leaves Motif',
                            'imageUrl' => 'https://behance.net/leaves.png',
                            'domain'   => 'behance.net',
                            'position' => 3,
                        ],
                    ],
                    'credits' => 1,
                ], 200);
            },
        ]);

        /** @var CoreAiWebSearchContract $search */
        $search = app(CoreAiWebSearchContract::class);
        $res = $search->searchImages(new AiImageSearchRequestDto(
            query: 'hoa lá dễ thương flat vector doodle',
            num: 20,
            siteFilter: 'pinterest.com',
            excludeTerms: ['mockup', 'bottle', '3d'],
            module: 'visual_style',
            operation: 'ingredient_topic_search',
        ));

        $this->assertSame(2, $attempt);
        $this->assertStringNotContainsString('site:', $res->effectiveQuery);
        $this->assertStringNotContainsString('-mockup', $res->effectiveQuery);
        $this->assertStringContainsString('pinterest', strtolower($res->effectiveQuery));

        // Ảnh có từ "Mockup"/"Bottle" bị lọc bỏ và ảnh Pinterest được đẩy lên đầu
        $this->assertCount(2, $res->items);
        $this->assertSame('pinterest.com', $res->items[0]->domain);
    }

    public function test_search_images_forwards_pagination_page_parameter_to_serper(): void
    {
        config(['coreai.web_search.serper.api_key' => 'serper-page-key']);

        Http::fake([
            'https://google.serper.dev/images' => Http::response([
                'images' => [[
                    'title'    => 'Vintage Tet Typography Page 2',
                    'imageUrl' => 'https://i.pinimg.com/736x/22/33/44.jpg',
                    'domain'   => 'pinterest.com',
                    'position' => 1,
                ]],
                'credits' => 1,
            ], 200),
        ]);

        /** @var CoreAiWebSearchContract $search */
        $search = app(CoreAiWebSearchContract::class);
        $res = $search->searchImages(new AiImageSearchRequestDto(
            query: 'tết hoài cổ typography',
            num: 24,
            siteFilter: 'pinterest.com',
            page: 2,
        ));

        $this->assertCount(1, $res->items);
        Http::assertSent(static function (Request $req): bool {
            return $req->url() === 'https://google.serper.dev/images'
                && (int) ($req['page'] ?? 0) === 2
                && (int) ($req['num'] ?? 0) === 24;
        });
    }
}
