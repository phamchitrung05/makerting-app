<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Mockery\MockInterface;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\CoreAi\Contracts\CoreAiEmbeddingContract;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\Contracts\CoreAiWebSearchContract;
use Modules\CoreAi\DTOs\AiImageSearchResponseDto;
use Modules\Identity\Models\User;
use Modules\Media\Actions\StoreGeneratedMediaAction;
use Modules\Media\DTOs\StoreGeneratedMediaDto;
use Modules\Media\Models\MediaAsset;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\VisualStyle\DTOs\VisualStyleMixRequestDto;
use Modules\VisualStyle\Enums\VisualColorHarmony;
use Modules\VisualStyle\Jobs\AnalyzeVisualReferenceJob;
use Modules\VisualStyle\Jobs\SyncVisualReferenceVectorJob;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;
use Modules\VisualStyle\Services\Imaging\VisualPaletteRoleAssigner;
use Modules\VisualStyle\Services\Imaging\VisualPaletteRoleDetector;
use Modules\VisualStyle\Services\Ingredients\VisualColorPaletteMeasurer;
use Modules\VisualStyle\Services\Ingredients\VisualColorPaletteService;
use Modules\VisualStyle\Services\Matching\VisualBriefSignalParser;
use Modules\VisualStyle\Services\Matching\VisualPaletteAvoidRule;
use Modules\VisualStyle\Services\Mixing\VisualStyleMixResolverService;
use Modules\VisualStyle\Services\VisualReferenceService;
use Modules\VisualStyle\Services\VisualStylePythonClient;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra API bảng màu và đường đo không gọi LLM.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - setUp(), asset(), runJob(): Chuẩn bị kho giả, ảnh hai vùng và chạy job thật.
 * - test_preview_sources(), test_validation(), test_permissions(): Kiểm tra cổng vào.
 * - test_harmonies(), test_harmony_inputs(): Kiểm tra gợi ý, quyền và cặp màu chính.
 * - test_harmony_throttle(): Kiểm tra giới hạn gợi ý mỗi phút.
 * - test_harmony_validation(), test_harmony_changes(): Kiểm tra lưu, sửa, đọc và tránh màu.
 * - test_harmony_remeasurement(), test_legacy_palette(): Kiểm tra đo lại, nạp ảnh và bảng cũ.
 * - test_border_noise(), test_area_threshold(): Kiểm tra lọc trước khi đo viền và lưu DNA.
 * - test_manual_and_mix(), test_update(), test_reference(): Kiểm tra lưu, sửa và ghép.
 * - test_job_and_crop(), test_stale_measurement(), test_manual_without_analysis(): Đo lại.
 * - test_batch(), test_import(), test_measurement_failure(): Nạp và xử lý lỗi.
 * - test_missing_image(), test_revoked_job_and_permissions(): Kiểm tra giới hạn sử dụng.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu giả trên SQLite, ảnh PNG và số đo giả lập.
 * - OUTPUT: Kiểm chứng HTTP, phiên bản DNA, quyền ảnh và hàng đợi.
 * =====================================================================
 */
class VisualColorPaletteApiTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/admin/visual-style';
    private const ING = self::API.'/ingredients';
    private const STORE = self::ING.'/palettes';
    private const PREVIEW = self::STORE.'/preview';
    private const HARMONIES = self::STORE.'/harmonies';
    private const MIXED = [
        'colors' => [
            ['role' => 'primary', 'hex' => '#133458'],
            ['role' => 'secondary', 'hex' => '#86C79A'],
            ['role' => 'background', 'hex' => '#FFFFFF'],
        ],
        'harmony' => 'complementary',
        'source_colors' => [['role' => 'primary', 'hex' => '#133458', 'ratio' => null]],
    ];
    private const REFS = self::API.'/visual-references';
    private const COLORS = [
        ['role' => 'primary', 'hex' => '#ffeedd'],
        ['role' => 'background', 'hex' => '#134578'],
    ];
    private const CROP = ['x' => 0.25, 'y' => 0.25, 'width' => 0.5, 'height' => 0.5];
    private const METRICS = [
        'sha256' => '123abc', 'phash' => '456def', 'dhash' => '789abc',
        'palette' => [
            ['hex' => '#FFFFFF', 'ratio' => 0.75],
            ['hex' => '#000000', 'ratio' => 0.25],
        ],
    ];

    private MockInterface $python;
    private User $user;

    /** CHỨC NĂNG: Cô lập dịch vụ và xác thực. INPUT: Không có. OUTPUT: Mỗi test có một người dùng giả. */
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Queue::fake();
        Http::preventStrayRequests();
        $this->mock(CoreAiGatewayContract::class)->shouldNotReceive('executeStructured', 'generateImage', 'synthesizeSpeech', 'transcribeAudio');
        $this->mock(AgentStudioRunner::class)->shouldNotReceive('runSync', 'executePrepared');
        $this->mock(CoreAiEmbeddingContract::class)->shouldNotReceive('embed');
        $this->python = $this->mock(VisualStylePythonClient::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->user = User::query()->create(['name' => 'Thử màu', 'email' => 'palette@example.test', 'password' => bin2hex(random_bytes(16))]);
        foreach (['visual.style.view', 'visual.style.create', 'visual.style.manage'] as $name) {
            $this->user->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'admin']));
        }
        $this->actingAs($this->user, 'sanctum');
    }

    /** CHỨC NĂNG: Tạo ảnh nền trắng có lõi đen. INPUT: Không có. OUTPUT: Mã ảnh và dữ liệu gốc. */
    private function asset(): array
    {
        $image = imagecreatetruecolor(80, 80);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagefilledrectangle($image, 20, 20, 59, 59, imagecolorallocate($image, 0, 0, 0));
        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        $asset = app(StoreGeneratedMediaAction::class)->executeContent($bytes, new StoreGeneratedMediaDto(
            tmpPath: '', kind: MediaAsset::KIND_IMAGE, title: 'Thử viền', dedupe: false,
        ));

        return [$asset->id, $bytes];
    }

    /** CHỨC NĂNG: Chạy job qua container. INPUT: Mã bảng. OUTPUT: Chất liệu đọc lại. */
    private function runJob(int $id): VisualReference
    {
        $this->app->call([new AnalyzeVisualReferenceJob($id), 'handle']);

        return VisualReference::findOrFail($id);
    }

    /** CHỨC NĂNG: Xem thử các nguồn. INPUT: Mã, URL và ảnh. OUTPUT: Viền đúng vùng, không ghi kho. */
    public function test_preview_sources(): void
    {
        [$asset, $bytes] = $this->asset();
        $ref = VisualReference::create(['title' => 'Mẫu', 'media_asset_id' => $asset, 'crop_rect_json' => self::CROP]);
        $before = $ref->fresh()->getRawOriginal();
        $this->python->shouldReceive('analyzeImageBase64')->once()->with(base64_encode($bytes), null, 8)->andReturn(self::METRICS);
        $this->python->shouldReceive('analyzeImageBase64')->once()->with(base64_encode($bytes), self::CROP, 8)->andReturn(self::METRICS);
        $this->postJson(self::PREVIEW, ['text' => '#fff #000'])->assertOk()->assertJsonPath('data', [
            'source' => 'manual', 'colors' => [
                ['role' => 'background', 'hex' => '#FFFFFF', 'ratio' => null],
                ['role' => 'primary', 'hex' => '#000000', 'ratio' => null],
            ], 'suggested_title' => null,
        ]);
        $this->postJson(self::PREVIEW, ['text' => 'https://colorhunt.co/palette/abcdef112233445566aabbcc'])
            ->assertOk()->assertJsonCount(4, 'data.colors')->assertJsonPath('data.colors.0.hex', '#ABCDEF');
        $this->postJson(self::PREVIEW, ['media_asset_id' => $asset])->assertOk()
            ->assertJsonPath('data.source', 'image')->assertJsonPath('data.colors.0.role', 'background');
        $this->postJson(self::PREVIEW, ['source_reference_id' => $ref->id])->assertOk()
            ->assertJsonPath('data.source', 'reference')->assertJsonPath('data.colors.1.role', 'background')
            ->assertJsonPath('data.suggested_title', 'Bảng màu từ Mẫu');
        $this->assertDatabaseCount('visual_references', 1);
        $this->assertDatabaseCount('visual_reference_analyses', 0);
        $this->assertSame($before, $ref->fresh()->getRawOriginal());
    }

    /** INPUT: Tám nhóm có bốn màu viền. OUTPUT: Số đo gốc đủ tám, vai trò lưu giống bảng bốn màu. */
    public function test_border_noise(): void
    {
        [$asset, $bytes] = $this->asset();
        $palette = [
            ['hex' => '#133458', 'ratio' => 0.4129], ['hex' => '#4F8D9C', 'ratio' => 0.306],
            ['hex' => '#86C79A', 'ratio' => 0.2125], ['hex' => '#EDF7BD', 'ratio' => 0.0622],
            ['hex' => '#386680', 'ratio' => 0.0031], ['hex' => '#6AAA9B', 'ratio' => 0.0028],
            ['hex' => '#3E5773', 'ratio' => 0.0003], ['hex' => '#788A9F', 'ratio' => 0.0003],
        ];
        $four = array_slice($palette, 0, 4);
        $expected = app(VisualPaletteRoleAssigner::class)->assign($four, '#133458');
        $this->mock(VisualPaletteRoleDetector::class)->shouldReceive('dominantBorderHex')->twice()
            ->with($bytes, array_column($four, 'hex'))->andReturn('#133458');
        $this->python->shouldReceive('analyzeImageBase64')->once()->with(base64_encode($bytes), null, 8)
            ->andReturn(['palette' => $palette]);
        $result = app(VisualColorPaletteMeasurer::class)->measure($asset, null);
        $this->assertSame($palette, $result['python_metrics']['palette']);
        $this->assertSame($expected, $result['colors']);

        $ref = VisualReference::create(['media_asset_id' => $asset, 'ingredient_category' => 'color_palette']);
        app(VisualColorPaletteService::class)->analyzeFromMetrics($ref, $result['python_metrics'], $bytes);
        $saved = $ref->latestAnalysis->raw_dna_json['color_mood'];
        $this->assertCount(4, $saved['palette_hex']);
        $this->assertSame(array_column($expected, 'role', 'hex'), array_column($saved['color_roles'], 'role', 'hex'));
        $this->assertSame(array_column($four, 'ratio'), array_column($saved['color_roles'], 'ratio'));
    }

    /** INPUT: Tám màu rõ, tỷ lệ sát ngưỡng, thiếu hoặc sai. OUTPUT: Giữ màu hợp lệ, báo lỗi tỷ lệ âm. */
    public function test_area_threshold(): void
    {
        $measurer = app(VisualColorPaletteMeasurer::class);
        $palette = array_map(static fn ($i) => ['hex' => "#12345$i", 'ratio' => 0.125], range(0, 7));
        $this->assertCount(8, $measurer->assignFromMetrics(['palette' => $palette], null));
        $palette = [['hex' => '#114477', 'ratio' => 0.002], ['hex' => '#225588', 'ratio' => 0.01]];
        $rows = $measurer->assignFromMetrics(['palette' => [...$palette, ['hex' => '#336699']]], null);
        $this->assertSame(['#225588', '#336699'], array_column($rows, 'hex'));
        config(['visualstyle.palette.min_area_ratio' => 0.001]);
        $this->assertCount(2, $measurer->assignFromMetrics(['palette' => $palette], null));
        config(['visualstyle.palette.min_area_ratio' => 0.02]);
        $this->assertSame(['primary' => '#225588'], array_column(
            $measurer->assignFromMetrics(['palette' => $palette], null), 'hex', 'role',
        ));
        $palette[0]['ratio'] = -0.01;
        $this->expectException(\RuntimeException::class);
        $measurer->assignFromMetrics(['palette' => $palette], null);
    }

    /** CHỨC NĂNG: Kiểm tra dữ liệu sai. INPUT: Nguồn và màu lỗi. OUTPUT: 422, có đoạn mã sai. */
    public function test_validation(): void
    {
        [$asset] = $this->asset();
        $ref = VisualReference::create(['media_asset_id' => $asset]);
        foreach ([[], ['text' => '#fff', 'media_asset_id' => $asset], ['text' => str_repeat('a', 1001)],
            ['source_reference_id' => 99999], ['media_asset_id' => 99999]] as $invalid) {
            $this->postJson(self::PREVIEW, $invalid)->assertUnprocessable()->assertJsonPath('success', false);
        }
        $this->postJson(self::PREVIEW, ['text' => '#abc xyz'])->assertUnprocessable()->assertJsonPath(
            'message', 'Mã màu không hợp lệ: xyz. Hãy tách riêng từng mã 3 hoặc 6 ký tự hex.'
        );
        foreach ([
            ['media_asset_id' => $asset, 'source_reference_id' => $ref->id],
            ['colors' => []], ['colors' => array_fill(0, 9, self::COLORS[0])],
            ['colors' => [['role' => 'primary', 'hex' => '#abc']]],
            ['colors' => [['role' => 'invalid', 'hex' => '#FFEE00']]],
            ['colors' => [self::COLORS[0], ['role' => 'primary', 'hex' => '#FFFFFF']]],
            ['colors' => [self::COLORS[0], ['role' => 'text', 'hex' => '#FFEEDD']]],
            ['colors' => [self::COLORS[0] + ['ratio' => 2]]],
            ['mood_group' => 'unknown'], ['title' => str_repeat('a', 181)],
        ] as $invalid) {
            $error = $this->postJson(self::STORE, $invalid + ['colors' => self::COLORS])->assertUnprocessable();
            $this->assertSame(collect($error->json('errors'))->first()[0], $error->json('message'));
        }
        $this->postJson(self::STORE, ['colors' => [
            ['role' => 'accent', 'hex' => '#123456'], ['role' => 'accent', 'hex' => '#ABCDEF'],
        ]])->assertCreated();
    }

    /** CHỨC NĂNG: Chặn thiếu quyền. INPUT: Người chỉ xem. OUTPUT: Cả ba API trả 403. */
    public function test_permissions(): void
    {
        $ref = VisualReference::create(['ingredient_category' => 'color_palette']);
        $this->user->syncPermissions(['visual.style.view']);
        $this->postJson(self::PREVIEW, ['text' => '#fff'])->assertForbidden();
        $this->postJson(self::STORE, ['colors' => self::COLORS])->assertForbidden();
        $this->putJson(self::ING."/{$ref->id}/palette", ['colors' => self::COLORS])->assertForbidden();
    }

    /** CHỨC NĂNG: Kiểm tra gợi ý. INPUT: Một hoặc nhiều màu. OUTPUT: Đúng chín bảng, không ghi kho hay gọi ngoài. */
    public function test_harmonies(): void
    {
        Http::fake();
        $this->python->shouldNotReceive('analyzeImageBase64');
        $colors = [
            ['role' => 'background', 'hex' => '#133458', 'ratio' => 0.4129],
            ['role' => 'primary', 'hex' => '#4F8D9C', 'ratio' => 0.306],
            ['role' => 'secondary', 'hex' => '#86C79A', 'ratio' => 0.2125],
            ['role' => 'accent', 'hex' => '#EDF7BD', 'ratio' => 0.0622],
        ];
        $mains = ['#133458', '#86C79A'];
        $options = $this->postJson(self::HARMONIES, compact('colors'))->assertOk()
            ->assertJsonPath('data.mains', $mains)->assertJsonPath('data.hue_difference', 99)
            ->assertJsonPath('data.detected', 'square')->assertJsonCount(9, 'data.options')->json('data.options');
        foreach (VisualColorHarmony::cases() as $index => $type) {
            $option = $options[$index];
            $this->assertSame([$type->value, $type->label(), $type->description()],
                [$option['key'], $option['label'], $option['description']]);
            $this->assertCount(8, $option['colors']);
            $this->assertSame($mains, array_column(array_slice($option['colors'], 0, 2), 'hex'));
            $this->assertSame(['primary', 'secondary', 'background', 'text', 'accent', 'accent', 'accent', 'accent'],
                array_column($option['colors'], 'role'));
            $this->assertSame(1.0, array_sum(array_column($option['colors'], 'ratio')));
        }
        $colors = [self::COLORS[0]];
        $auto = $this->postJson(self::HARMONIES, compact('colors'))->assertOk()
            ->assertJsonCount(9, 'data.options')->assertJsonCount(8, 'data.options.8.colors')->json('data.mains');
        $this->assertSame('#FFEEDD', $auto[0]);
        $this->assertNotSame($auto[0], $auto[1]);
        $this->postJson(self::HARMONIES, compact('colors', 'mains'))->assertOk()
            ->assertJsonPath('data.mains', $mains)->assertJsonPath('data.options', $options);
        $this->assertDatabaseCount('visual_references', 0);
        $this->assertDatabaseCount('visual_reference_analyses', 0);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    /** CHỨC NĂNG: Kiểm tra cổng gợi ý. INPUT: Cặp sai, bảng sai, thiếu quyền. OUTPUT: 422 tiếng Việt hoặc 403. */
    public function test_harmony_inputs(): void
    {
        foreach ([null, [], ['#112233'], ['#112233', '#AABBCC', '#FFFFFF'], 'sai', ['a' => '#112233', 'b' => '#AABBCC']] as $mains) {
            $this->postJson(self::HARMONIES, ['colors' => self::COLORS, 'mains' => $mains])
                ->assertUnprocessable()->assertJsonPath('message', 'Hãy chọn đúng hai màu chính.');
        }
        foreach (['#fff', 'AABBCC', '#ABCDEG', null, []] as $hex) {
            $this->postJson(self::HARMONIES, ['colors' => self::COLORS, 'mains' => ['#112233', $hex]])
                ->assertUnprocessable()->assertJsonPath('message', 'Mã màu chính phải có dạng #RRGGBB.');
        }
        $this->postJson(self::HARMONIES, ['colors' => self::COLORS, 'mains' => ['#AABBCC', '#aAbBcC']])
            ->assertUnprocessable()->assertJsonPath('message', 'Hai màu chính phải khác nhau.');
        foreach ([[], array_fill(0, 9, self::COLORS[0]), [['hex' => '#FF0000']], [self::COLORS[0], self::COLORS[0]]] as $colors) {
            $this->postJson(self::HARMONIES, compact('colors'))->assertUnprocessable();
        }
        $this->user->syncPermissions(['visual.style.view']);
        $this->postJson(self::HARMONIES, ['colors' => self::COLORS])->assertForbidden();
    }

    /** CHỨC NĂNG: Giới hạn tần suất. INPUT: 61 yêu cầu trong một phút. OUTPUT: Chặn lượt 61 rồi cho phép sau một phút. */
    public function test_harmony_throttle(): void
    {
        $this->freezeTime();
        $data = ['colors' => self::COLORS];
        for ($i = 0; $i < 60; $i++) {
            $this->postJson(self::HARMONIES, $data)->assertOk();
        }
        $this->postJson(self::HARMONIES, $data)->assertTooManyRequests();
        $this->travel(61)->seconds();
        $this->postJson(self::HARMONIES, $data)->assertOk();
    }

    /** CHỨC NĂNG: Chặn bảng phối thiếu dữ liệu. INPUT: Mã, vai trò hoặc màu gốc sai. OUTPUT: 422, không lưu. */
    public function test_harmony_validation(): void
    {
        $this->postJson(self::STORE, ['harmony' => 'square', 'colors' => self::MIXED['colors']])
            ->assertUnprocessable()->assertJsonValidationErrors('source_colors');
        foreach ([
            ['harmony' => 'unknown'], ['colors' => self::COLORS], ['colors' => [self::MIXED['colors'][1]]],
            ['source_colors' => []], ['source_colors' => array_fill(0, 9, self::COLORS[0])],
            ['source_colors' => [self::COLORS[0] + ['ratio' => -1]]],
            ['source_colors' => [['role' => 'accent', 'hex' => '#fff']]],
            ['source_colors' => [self::COLORS[0], ['role' => 'text', 'hex' => '#FFEEDD']]],
            ['source_colors' => [self::COLORS[0], ['role' => 'primary', 'hex' => '#FFFFFF']]],
        ] as $invalid) {
            $this->postJson(self::STORE, $invalid + self::MIXED)->assertUnprocessable();
        }
        $this->assertDatabaseCount('visual_references', 0);
    }

    /** CHỨC NĂNG: Lưu bảng chỉnh tay rồi sửa. INPUT: Kiểu, màu gốc và màu tránh. OUTPUT: Đọc đúng, giữ hoặc xóa cả cặp. */
    public function test_harmony_changes(): void
    {
        Http::fake();
        $path = 'data.reference.latest_analysis';
        $id = $this->postJson(self::STORE, self::MIXED)->assertCreated()
            ->assertJsonPath("$path.ingredient_dna.fields.harmony", 'complementary')
            ->assertJsonPath("$path.palette_source_colors", self::MIXED['source_colors'])
            ->assertJsonMissingPath("$path.raw_dna_json.color_mood.harmony")->json('data.reference.id');
        $this->getJson(self::ING.'?ingredient_category=color_palette')->assertOk()
            ->assertJsonPath('data.items.0.latest_analysis.ingredient_dna.fields.harmony', 'complementary')
            ->assertJsonPath('data.items.0.latest_analysis.palette_source_colors', self::MIXED['source_colors']);
        $ref = VisualReference::findOrFail($id);
        $this->assertStringContainsString('phối kiểu đối lập', $ref->search_description);
        $rule = app(VisualPaletteAvoidRule::class);
        $secondary = [self::MIXED['colors'][1]];
        $this->assertSame(VisualPaletteAvoidRule::REJECT, $rule->evaluate($ref->latestAnalysis, $secondary));
        $this->assertSame(VisualPaletteAvoidRule::PARTIAL, $rule->evaluate($ref->latestAnalysis, [self::MIXED['colors'][2]]));
        $url = self::ING."/$id/palette";
        $this->putJson($url, ['colors' => self::COLORS])->assertUnprocessable();
        $colors = self::MIXED['colors'];
        $colors[0]['hex'] = '#112233';
        $this->putJson($url, ['colors' => $colors, 'source_colors' => self::COLORS])->assertOk()
            ->assertJsonPath("$path.ingredient_dna.fields.harmony", 'complementary')
            ->assertJsonPath("$path.palette_source_colors", self::MIXED['source_colors']);
        $this->putJson($url, ['colors' => $colors, 'harmony' => 'triad'])->assertUnprocessable();
        $this->putJson($url, ['colors' => $colors, 'harmony' => 'triad', 'source_colors' => self::COLORS])->assertOk()
            ->assertJsonPath("$path.ingredient_dna.fields.harmony", 'triad')
            ->assertJsonPath("$path.palette_source_colors", self::COLORS);
        $this->putJson($url, ['colors' => $colors, 'harmony' => null, 'source_colors' => 'bỏ qua'])->assertOk()
            ->assertJsonMissingPath("$path.ingredient_dna.fields.harmony")->assertJsonPath("$path.palette_source_colors", null);
        $latest = $ref->fresh()->latestAnalysis;
        $this->assertArrayNotHasKey('palette_source_colors', $latest->diagnostics_json);
        $this->assertSame(VisualPaletteAvoidRule::PARTIAL, $rule->evaluate($latest, $secondary));
        Http::assertNothingSent();
    }

    /** CHỨC NĂNG: Đo lại và nạp số đo. INPUT: Bảng đã phối có hoặc không có ảnh. OUTPUT: Màu gốc, bỏ kiểu phối. */
    public function test_harmony_remeasurement(): void
    {
        $id = $this->postJson(self::STORE, self::MIXED)->assertCreated()->json('data.reference.id');
        $beforeEdit = VisualReference::findOrFail($id);
        $this->putJson(self::ING."/$id/palette", ['harmony' => 'square'] + self::MIXED)->assertOk();
        $current = app(VisualColorPaletteService::class)->remeasure($beforeEdit);
        $this->assertSame('square', $current->ingredient_dna_json['fields']['harmony']);
        $manual = $this->runJob($id)->latestAnalysis;
        $this->assertSame(['#133458'], $manual->ingredient_dna_json['fields']['palette_hex']);
        [$asset] = $this->asset();
        $this->python->shouldReceive('analyzeImageBase64')->twice()->andReturn(self::METRICS);
        $id = $this->postJson(self::STORE, ['media_asset_id' => $asset] + self::MIXED)->assertCreated()->json('data.reference.id');
        $image = $this->runJob($id)->latestAnalysis;
        $this->putJson(self::ING."/$id/palette", self::MIXED)->assertOk();
        $ref = VisualReference::findOrFail($id);
        app(VisualColorPaletteService::class)->analyzeFromMetrics($ref, self::METRICS);
        foreach ([$manual, $image, $ref->latestAnalysis] as $analysis) {
            $this->assertArrayNotHasKey('harmony', $analysis->ingredient_dna_json['fields']);
            $this->assertArrayNotHasKey('palette_source_colors', $analysis->diagnostics_json);
            $this->assertStringNotContainsString('phối kiểu', $analysis->ingredient_dna_json['style_summary']);
        }
    }

    /** CHỨC NĂNG: Đọc bản cũ. INPUT: Chỉ có tám nhóm DNA chung. OUTPUT: Không có kiểu, màu gốc riêng trả null. */
    public function test_legacy_palette(): void
    {
        $id = $this->postJson(self::STORE, ['colors' => self::COLORS, 'harmony' => null, 'source_colors' => 'bỏ qua'])
            ->assertCreated()->assertJsonMissingPath('data.reference.latest_analysis.ingredient_dna.fields.harmony')
            ->assertJsonPath('data.reference.latest_analysis.palette_source_colors', null)->json('data.reference.id');
        VisualReference::findOrFail($id)->latestAnalysis->update(['ingredient_dna_json' => null, 'diagnostics_json' => null]);
        $this->getJson(self::ING.'?ingredient_category=color_palette')->assertOk()
            ->assertJsonPath('data.items.0.latest_analysis.palette_source_colors', null)
            ->assertJsonPath('data.items.0.latest_analysis.raw_dna_json.color_mood.palette_hex', ['#FFEEDD', '#134578']);
        $this->putJson(self::ING."/$id/palette", ['colors' => self::COLORS])->assertOk()
            ->assertJsonMissingPath('data.reference.latest_analysis.ingredient_dna.fields.harmony')
            ->assertJsonPath('data.reference.latest_analysis.palette_source_colors', null);
    }

    /** CHỨC NĂNG: Kiểm tra nhập tay, xem kho và ghép. INPUT: Vai trò tự sửa. OUTPUT: DNA đúng, không gửi ảnh. */
    public function test_manual_and_mix(): void
    {
        $response = $this->postJson(self::STORE, ['title' => 'Kem', 'colors' => self::COLORS, 'mood_group' => 'cozy'])
            ->assertCreated()->assertJsonPath('data.created', true)->assertJsonPath('data.reference.media', null)
            ->assertJsonPath('data.reference.status', 'ready')->assertJsonPath('data.reference.allow_image_gen_ref', false);
        $id = $response->json('data.reference.id');
        $ref = VisualReference::findOrFail($id);
        $this->assertNull($ref->media_asset_id);
        $this->assertNotEmpty($ref->search_description);
        $this->assertNotEmpty($ref->tags_json);
        $analysis = $ref->latestAnalysis;
        $this->assertSame('manual', $analysis->diagnostics_json['palette_source']);
        $this->assertSame('measured', $analysis->provider_key);
        $this->assertNull($analysis->model_name);
        $this->assertNull($analysis->confidence);
        $this->assertSame('applicable', $analysis->section_states_json['color_mood']);
        $mood = $analysis->raw_dna_json['color_mood'];
        $this->assertSame($analysis->ingredient_dna_json['fields'], $mood);
        $this->assertSame('primary', $mood['color_roles'][0]['role']);
        $this->assertSame(['#FFEEDD', '#134578'], $mood['palette_hex']);
        $this->assertSame(['#FFEEDD', '#134578'], array_column($ref->python_metrics_json['palette'], 'hex'));
        $this->assertSame([0.5, 0.5], array_column($ref->python_metrics_json['palette'], 'ratio'));
        $this->assertEquals(app(VisualBriefSignalParser::class)->hexToLab('#FFEEDD'), $ref->python_metrics_json['palette'][0]['lab']);
        Queue::assertPushed(SyncVisualReferenceVectorJob::class, fn ($job) => $job->visualReferenceId === $id);
        $this->getJson(self::ING.'?ingredient_category=color_palette')->assertOk()->assertJsonPath('data.items.0.id', $id);
        $mix = app(VisualStyleMixResolverService::class)->resolve(new VisualStyleMixRequestDto(
            caseId: 'palette', dnaSources: ['color_mood' => "ref:$id"], persist: false,
        ));
        $this->assertSame($mood['color_roles'], $mix->resolvedDna['color_mood']['color_roles']);
        $this->assertNotContains($id, $mix->promptPayload['allowed_reference_ids']);
        $this->postJson(self::REFS."/$id/analyze")->assertAccepted()->assertJsonPath('message', 'Đã xếp hàng đo bảng màu.');
        Queue::assertPushed(AnalyzeVisualReferenceJob::class, fn ($job) => $job->visualReferenceId === $id);
        $ref->update(['status' => 'pending']);
        $fresh = $this->runJob($id);
        $this->assertSame('ready', $fresh->status);
        $this->assertSame($analysis->id, $fresh->latestAnalysis->id);
        $this->assertSame('cozy', $fresh->latestAnalysis->ingredient_dna_json['fields']['mood_group']);
    }

    /** CHỨC NĂNG: Kiểm tra sửa màu. INPUT: Màu mới, sai ngăn hoặc đã thu hồi. OUTPUT: Đồng bộ bản mới hoặc 422. */
    public function test_update(): void
    {
        $first = $this->postJson(self::STORE, ['colors' => self::COLORS])->assertCreated()->json('data.reference');
        $ref = VisualReference::findOrFail($first['id']);
        $ref->update(['indexed_at' => now()]);
        $data = ['colors' => [['role' => 'text', 'hex' => '#112233']], 'mood_group' => 'modern'];
        $this->putJson(self::ING."/{$ref->id}/palette", $data)->assertOk()
            ->assertJsonPath('data.reference.python_metrics_json.palette.0.hex', '#112233')
            ->assertJsonPath('data.reference.latest_analysis.ingredient_dna.fields.mood_group', 'modern')
            ->assertJsonPath('data.reference.latest_analysis.raw_dna_json.color_mood.color_roles.0.role', 'text');
        $ref->refresh();
        $this->assertNull($ref->indexed_at);
        $this->assertNotSame($first['duplicate_family_key'], $ref->duplicate_family_key);
        $this->assertSame($ref->revision, $ref->latestAnalysis->reference_revision);
        $this->assertTrue($ref->analyses()->find($first['latest_analysis']['id'])->is_stale);
        $this->postJson(self::STORE, $data)->assertOk()->assertJsonPath('data.created', false);
        $other = VisualReference::create(['ingredient_category' => 'typography']);
        $this->putJson(self::ING."/{$other->id}/palette", $data)->assertUnprocessable();
        $ref->update(['status' => 'revoked']);
        $this->putJson(self::ING."/{$ref->id}/palette", $data)->assertUnprocessable();
        $this->postJson(self::STORE, $data)->assertCreated();
    }

    /** CHỨC NĂNG: Kiểm tra nguồn riêng. INPUT: Ảnh khách có cắt. OUTPUT: Cùng quyền, không hash, chống trùng. */
    public function test_reference(): void
    {
        [$asset] = $this->asset();
        $source = VisualReference::create([
            'media_asset_id' => $asset, 'source_type' => 'customer', 'usage_scope' => 'case_only',
            'crop_rect_json' => self::CROP, 'sha256' => 'abc', 'phash' => 'def', 'dhash' => '123',
        ]);
        $data = ['colors' => self::COLORS, 'source_reference_id' => $source->id];
        $first = $this->postJson(self::STORE, $data)->assertCreated()->json('data.reference');
        $ref = VisualReference::findOrFail($first['id']);
        $this->assertSame($asset, $ref->media_asset_id);
        $this->assertSame(self::CROP, $ref->crop_rect_json);
        $this->assertSame("Lấy màu từ chất liệu #{$source->id}", $ref->source_note);
        $this->assertSame('case_only', $ref->usage_scope);
        $this->assertSame('customer', $ref->source_type);
        $this->assertFalse($ref->allow_image_gen_ref);
        $this->assertSame([null, null, null], [$ref->sha256, $ref->phash, $ref->dhash]);
        $this->assertSame('reference', $ref->latestAnalysis->diagnostics_json['palette_source']);
        $this->assertSame($source->id, $ref->latestAnalysis->diagnostics_json['source_reference_id']);
        $this->python->shouldReceive('analyzeImageBase64')->once()->with(\Mockery::type('string'), self::CROP, 8)->andReturn(self::METRICS);
        $measured = $this->runJob($ref->id);
        $this->assertSame([null, null, null], [$measured->sha256, $measured->phash, $measured->dhash]);
        $this->assertSame($source->id, $measured->latestAnalysis->diagnostics_json['source_reference_id']);
        $this->putJson(self::ING."/{$ref->id}/palette", ['colors' => self::COLORS])->assertOk();
        $this->postJson(self::STORE, ['colors' => array_reverse(self::COLORS)] + $data)->assertOk()
            ->assertJsonPath('message', 'Bảng màu này đã có trong kho.')->assertJsonPath('data.created', false)
            ->assertJsonPath('data.reference.id', $ref->id);
        $data['colors'][0]['role'] = 'accent';
        $this->postJson(self::STORE, $data)->assertCreated();
        Queue::assertNotPushed(SyncVisualReferenceVectorJob::class);
        $this->postJson(self::STORE, ['colors' => self::COLORS])->assertCreated();
        $source->update(['status' => 'revoked']);
        $this->postJson(self::PREVIEW, ['source_reference_id' => $source->id])->assertUnprocessable();
        $this->postJson(self::STORE, $data)->assertUnprocessable();
    }

    /** CHỨC NĂNG: Đo lại qua hàng đợi. INPUT: Bảng có ảnh đổi vùng cắt. OUTPUT: Giữ cảm xúc và nguồn. */
    public function test_job_and_crop(): void
    {
        [$asset, $bytes] = $this->asset();
        $this->python->shouldReceive('analyzeImageBase64')->once()->with(base64_encode($bytes), null, 8)->andReturn(self::METRICS);
        $this->python->shouldReceive('analyzeImageBase64')->once()->with(base64_encode($bytes), self::CROP, 8)->andReturn(self::METRICS);
        $id = $this->postJson(self::STORE, ['media_asset_id' => $asset, 'colors' => self::COLORS, 'mood_group' => 'fresh'])
            ->assertCreated()->assertJsonPath('data.reference.sha256', '123abc')
            ->assertJsonPath('data.reference.phash', '456def')->assertJsonPath('data.reference.dhash', '789abc')
            ->assertJsonPath('data.reference.python_metrics_json.palette.0.hex', '#FFEEDD')->json('data.reference.id');
        $this->postJson(self::STORE, ['media_asset_id' => $asset, 'colors' => self::COLORS])
            ->assertOk()->assertJsonPath('data.created', false)->assertJsonPath('data.reference.id', $id);
        $this->patchJson(self::REFS."/$id/crop", ['crop_rect' => self::CROP, 'reanalyze' => true])->assertOk();
        $this->postJson(self::ING.'/batch-analyze', ['reference_ids' => [$id]])->assertAccepted();
        Queue::assertPushed(AnalyzeVisualReferenceJob::class, 2);
        $this->assertSame(2, SystemTaskRun::where('title', 'like', 'Đo bảng màu%')->count());
        $ref = $this->runJob($id);
        $this->assertSame('ready', $ref->status);
        $this->assertSame('fresh', $ref->latestAnalysis->ingredient_dna_json['fields']['mood_group']);
        $this->assertSame('image', $ref->latestAnalysis->diagnostics_json['palette_source']);
        $this->assertSame('background', $ref->latestAnalysis->raw_dna_json['color_mood']['color_roles'][1]['role']);
        $this->assertSame(2, $ref->latestAnalysis->reference_revision);
    }

    /** CHỨC NĂNG: Mô phỏng cắt khi đo. INPUT: Phiên bản đổi giữa chừng. OUTPUT: Chỉ lưu lịch sử cũ. */
    public function test_stale_measurement(): void
    {
        [$asset] = $this->asset();
        $ref = VisualReference::create(['media_asset_id' => $asset, 'ingredient_category' => 'color_palette']);
        $this->python->shouldReceive('analyzeImageBase64')->once()->andReturnUsing(function () use ($ref) {
            app(VisualReferenceService::class)->updateCrop($ref->fresh(), self::CROP);

            return self::METRICS;
        });
        $fresh = $this->runJob($ref->id);
        $this->assertSame('pending', $fresh->status);
        $this->assertNull($fresh->python_metrics_json);
        $this->assertNull($fresh->latestAnalysis);
        $this->assertTrue($fresh->analyses()->firstOrFail()->is_stale);
        Queue::assertNotPushed(SyncVisualReferenceVectorJob::class);
    }

    /** CHỨC NĂNG: Kiểm tra thiếu DNA. INPUT: Bảng không ảnh, không phân tích. OUTPUT: Lỗi rõ. */
    public function test_manual_without_analysis(): void
    {
        $ref = VisualReference::create(['ingredient_category' => 'color_palette']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Bảng màu nhập tay chưa có bản phân tích.');
        app(VisualColorPaletteService::class)->remeasure($ref);
    }

    /** CHỨC NĂNG: Kiểm tra nạp lô. INPUT: Hai ảnh, một lần đo lỗi. OUTPUT: Ảnh lỗi còn chờ, ảnh tốt không đo hai lần. */
    public function test_batch(): void
    {
        [$asset] = $this->asset();
        $this->python->shouldReceive('analyzeImageBase64')->times(3)->andReturn(self::METRICS, null, ['palette' => [['hex' => 'sai']]]);
        $data = ['media_asset_ids' => [$asset], 'ingredient_category' => 'color_palette'];
        $this->postJson(self::ING.'/batch', $data + ['run_analysis' => true])->assertCreated()
            ->assertJsonPath('data.items.0.status', 'ready')->assertJsonPath('data.items.0.allow_image_gen_ref', false)
            ->assertJsonPath('data.items.0.latest_analysis.provider_key', 'measured')->assertJsonPath('data.task_run_ids', []);
        $this->postJson(self::ING.'/batch', $data)->assertCreated()->assertJsonPath('data.items.0.status', 'pending')
            ->assertJsonPath('data.items.0.latest_analysis', null)->assertJsonPath('data.items.0.allow_image_gen_ref', false);
        $this->postJson(self::ING.'/batch', $data)->assertCreated()->assertJsonPath('data.items.0.status', 'pending')
            ->assertJsonPath('data.items.0.latest_analysis', null);
        Queue::assertNotPushed(AnalyzeVisualReferenceJob::class);
    }

    /** CHỨC NĂNG: Kiểm tra nhập từ web. INPUT: Ảnh Pinterest giả. OUTPUT: Một lần đo và có ngay DNA. */
    public function test_import(): void
    {
        [, $bytes] = $this->asset();
        $url = 'https://i.pinimg.com/originals/abc.png';
        Http::fake([$url => Http::response($bytes, 200, ['Content-Type' => 'image/png'])]);
        $this->python->shouldReceive('analyzeImageBase64')->once()->with(base64_encode($bytes), null, 8)->andReturn(self::METRICS);
        $this->postJson(self::ING.'/discover/import', ['ingredient_category' => 'color_palette', 'items' => [['image_url' => $url]]])
            ->assertCreated()->assertJsonPath('data.imported_count', 1)->assertJsonPath('data.imported.0.status', 'ready')
            ->assertJsonPath('data.imported.0.source_type', 'pinterest')->assertJsonPath('data.imported.0.latest_analysis.provider_key', 'measured');
    }

    /** CHỨC NĂNG: Kiểm tra lỗi Python. INPUT: Không có số đo. OUTPUT: 503 và không lưu dở. */
    public function test_measurement_failure(): void
    {
        [$asset] = $this->asset();
        $this->python->shouldReceive('analyzeImageBase64')->twice()->andReturn(null, ['palette' => []]);
        $this->postJson(self::PREVIEW, ['media_asset_id' => $asset])->assertStatus(503)
            ->assertJsonPath('message', 'Chưa đo được màu của ảnh, vui lòng thử lại.');
        $this->postJson(self::STORE, ['media_asset_id' => $asset, 'colors' => self::COLORS])->assertStatus(503);
        $this->assertDatabaseCount('visual_references', 0);
    }

    /** CHỨC NĂNG: Kiểm tra các thao tác cần ảnh. INPUT: Bảng nhập tay. OUTPUT: Báo lỗi hoặc tìm theo chủ đề. */
    public function test_missing_image(): void
    {
        $search = $this->mock(CoreAiWebSearchContract::class);
        $search->shouldReceive('searchImages')->once()->andReturn(new AiImageSearchResponseDto('màu', 'màu'));
        $search->shouldNotReceive('searchVisualLens');
        $id = $this->postJson(self::STORE, ['colors' => self::COLORS])->assertCreated()->json('data.reference.id');
        $this->patchJson(self::REFS."/$id/crop", ['crop_rect' => self::CROP])->assertUnprocessable()
            ->assertJsonPath('message', 'Bảng màu nhập tay không có ảnh để cắt.');
        $this->patchJson(self::ING."/$id", ['ingredient_category' => 'typography'])->assertUnprocessable()
            ->assertJsonPath('message', 'Bảng màu nhập tay không có ảnh nên không chuyển sang ngăn khác được.');
        $this->postJson(self::PREVIEW, ['source_reference_id' => $id])->assertUnprocessable();
        $this->postJson(self::STORE, ['source_reference_id' => $id, 'colors' => self::COLORS])->assertUnprocessable();
        $this->getJson(self::REFS."/$id/duplicates")->assertOk()->assertJsonPath('data.exact_duplicates', []);
        $this->postJson(self::ING.'/discover/similar', ['visual_reference_id' => $id])->assertOk()
            ->assertJsonPath('data.mode', 'topic_fallback');
    }

    /** CHỨC NĂNG: Kiểm tra quyền ảnh. INPUT: Đổi ngăn, bật quyền và thu hồi. OUTPUT: Không mở ảnh hoặc khôi phục bảng. */
    public function test_revoked_job_and_permissions(): void
    {
        $this->mock(VisualStyleEmbeddingService::class)->shouldReceive('handleReferencePermissionChanged')->once()->andReturn(0);
        [$asset] = $this->asset();
        $ref = VisualReference::create(['media_asset_id' => $asset]);
        $this->patchJson(self::ING."/{$ref->id}", ['ingredient_category' => 'color_palette'])->assertOk()
            ->assertJsonPath('data.reference.allow_image_gen_ref', false);
        $this->patchJson(self::REFS."/{$ref->id}/permissions", ['allow_image_gen_ref' => true])->assertOk()
            ->assertJsonPath('data.reference.allow_image_gen_ref', false);
        $ref->update(['status' => 'revoked']);
        $this->patchJson(self::REFS."/{$ref->id}/crop", ['crop_rect' => self::CROP])->assertUnprocessable();
        $this->assertSame('revoked', $this->runJob($ref->id)->status);
    }
}
