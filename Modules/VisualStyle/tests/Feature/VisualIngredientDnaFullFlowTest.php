<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\Core\Contracts\PythonEngineClientContract;
use Modules\CoreAi\Contracts\CoreAiEmbeddingContract;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Modules\Media\Actions\StoreGeneratedMediaAction;
use Modules\Media\DTOs\StoreGeneratedMediaDto;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Tests\Concerns\UsesIsolatedMediaDisks;
use Modules\VisualStyle\Ai\Presets\VisualIngredientAnalyzerPreset;
use Modules\VisualStyle\DTOs\VisualExplorationPackRequestDto;
use Modules\VisualStyle\DTOs\VisualStyleMixRequestDto;
use Modules\VisualStyle\Enums\VisualExplorationAngle;
use Modules\VisualStyle\Jobs\AnalyzeVisualReferenceJob;
use Modules\VisualStyle\Models\VisualExplorationPack;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleMix;
use Modules\VisualStyle\Services\Exploration\VisualExplorationPackService;
use Modules\VisualStyle\Services\Exploration\VisualExplorationSelectionService;
use Modules\VisualStyle\Services\Matching\VisualBriefColorReader;
use Modules\VisualStyle\Services\Mixing\VisualStyleMixResolverService;
use RuntimeException;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Theo dõi DNA tem trà xoài từ ảnh gốc tới các lần sửa sau chốt.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - setUp(), tearDown(): cô lập ảnh và các dịch vụ ngoài.
 * - reference(), analyze(), library(): tạo ảnh, chạy job và lập kho năm ngăn.
 * - assertFields(): so sánh nghiêm ngặt các trường JSON, bỏ qua thứ tự khóa của đối tượng.
 * - plan(), selectHybrid(), assertPhoneEdit(): phối, chốt và đối chiếu bản sửa.
 * - test_jobs_route_each_image(): kiểm tra agent và DNA theo ngăn.
 * - test_failed_measurement(): kiểm tra nhánh lỗi khi đo bảng màu.
 * - test_pack_preserves_material_and_style(): kiểm tra bốn công thức và khổ in.
 * - test_hybrid_tracks_color_source(): kiểm tra nguồn và giá trị sau chốt.
 * - test_recolor_then_edit_phone(): kiểm tra ưu tiên màu và lưu bản sửa.
 * - test_banned_motif_stays_removed(): kiểm tra hiệu lực lệnh cấm.
 * - test_reanalysis_respects_locked_snapshot(): tách ca cũ khỏi ca mới.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Ảnh PNG tự tạo, kết quả AI và số đo Python giả lập.
 * - OUTPUT: Đối chiếu phân tích, bản phối trong CSDL thử và nội dung gửi vẽ.
 * =====================================================================
 */
class VisualIngredientDnaFullFlowTest extends TestCase
{
    use RefreshDatabase;
    use UsesIsolatedMediaDisks;

    private const BRIEF = 'Tem trà xoài thủ công';
    private const SIZE = ['width_mm' => 40, 'height_mm' => 70];
    private const FRAME = ['frame_style' => 'double_line', 'corner_style' => 'rounded', 'layout_split' => 'arch'];
    private const THEMES = ['hoa xoài', 'lá trà'];
    private const FIELDS = [
        'typography' => ['font_group' => 'brush_script', 'weight' => 'bold', 'path_style' => 'arc_up'],
        'layout_frame' => ['layout_mode' => 'grid'] + self::FRAME + ['frame_ratio' => 'square'],
        'background_texture' => [
            'background_type' => 'textured', 'surface_type' => 'kraft', 'roughness' => 'strong',
            'embedded_pattern' => 'thớ giấy dọc', 'recolorable' => false,
        ],
        'decoration_motif' => [
            'motif_themes' => self::THEMES, 'density' => 'sparse', 'placement' => 'corners',
            'technique' => 'woodcut', 'stroke_width' => 'bold',
        ],
    ];
    private const PALETTES = [
        ['background' => '#FFFFFF', 'primary' => '#EF8622', 'text' => '#152338'],
        ['background' => '#FFFBE8', 'primary' => '#25B391', 'text' => '#281031'],
    ];

    private array $calls = [];
    private array $measurements = [];
    private array $palettes = [];
    private array $characters = [];

    /** CHỨC NĂNG: MySQL có thể sắp lại khóa JSON. INPUT: Hai nhóm trường. OUTPUT: So cả kiểu, giá trị và thứ tự danh sách. */
    private function assertFields(array $expected, array $actual): void
    {
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }

    /** CHỨC NĂNG: Chặn mạng, giả lập tại biên AI và Python. INPUT: Không. OUTPUT: Nhật ký gọi theo ảnh. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpIsolatedMediaDisks();
        Http::preventStrayRequests();
        config(['visualstyle.embedding.enabled' => false, 'visualstyle.color_intent.enabled' => true]);
        $this->mock(CoreAiEmbeddingContract::class)->shouldNotReceive('embed');
        $this->mock(CoreAiGatewayContract::class);
        $this->mock(PythonEngineClientContract::class)->shouldReceive('postJson')
            ->andReturnUsing(function (string $uri, array $data): array {
                if ($uri !== '/api/visual-styles/analyze-image') {
                    return ['matches' => []];
                }

                $image = $data['image_base64'];

                return ['sha256' => hash('sha256', base64_decode($image)), 'palette' => $this->measurements[$image]];
            });

        // Đọc đúng ngăn trong câu hỏi của job, không suy ra từ thứ tự tạo ảnh.
        $this->mock(AgentStudioRunner::class)->shouldReceive('runSync')
            ->andReturnUsing(function (AgentRunInputDto $input): AgentRunResultDto {
                $category = json_decode($input->prompt, true, flags: JSON_THROW_ON_ERROR)['ingredient_category'];
                $this->calls[] = [$input->agentCodeOrId, $category, count($input->attachments)];
                $payload = ['fields' => self::FIELDS[$category], 'confidence' => 0.92];

                return new AgentRunResultDto(
                    executionId: 'tem-'.count($this->calls), agentId: 1, agentCode: $input->agentCodeOrId,
                    conversationId: null, text: json_encode($payload, JSON_THROW_ON_ERROR), structuredData: $payload,
                );
            });
    }

    /** CHỨC NĂNG: Dọn ảnh tạm. INPUT: Không. OUTPUT: Xóa thư mục Media riêng của test. */
    protected function tearDown(): void
    {
        $this->tearDownIsolatedMediaDisks();
        parent::tearDown();
    }

    /** CHỨC NĂNG: Vẽ PNG với viền mang màu nền. INPUT: Ngăn và các màu. OUTPUT: Ảnh chưa phân tích trong kho. */
    private function reference(string $category, array $colors): VisualReference
    {
        $image = imagecreatetruecolor(80, 80);
        $swatches = [];
        foreach (array_values($colors) as $i => $hex) {
            $edge = $i * 16;
            imagefilledrectangle($image, $edge, $edge, 79 - $edge, 79 - $edge, hexdec(substr($hex, 1)));
            $swatches[] = ['hex' => $hex, 'ratio' => count($colors) === 1 ? 1.0 : [0.64, 0.32, 0.04][$i]];
        }
        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        $this->measurements[base64_encode($bytes)] = $swatches;
        $asset = app(StoreGeneratedMediaAction::class)->executeContent($bytes, new StoreGeneratedMediaDto(
            tmpPath: '', kind: MediaAsset::KIND_IMAGE, title: self::BRIEF, mime: 'image/png', dedupe: false,
        ));

        return VisualReference::create([
            'title' => self::BRIEF, 'search_description' => self::BRIEF, 'media_asset_id' => $asset->id,
            'usage_scope' => 'library_shared', 'ingredient_category' => $category,
            'status' => VisualReference::STATUS_PENDING, 'allow_image_gen_ref' => false, 'revision' => 1,
        ]);
    }

    /** CHỨC NĂNG: Chạy job thật. INPUT: Ảnh. OUTPUT: Bản ghi đã tải lại cùng phân tích mới nhất. */
    private function analyze(VisualReference $ref): VisualReference
    {
        $before = count($this->calls);
        $this->app->call([new AnalyzeVisualReferenceJob($ref->id), 'handle']);
        $expected = $ref->ingredient_category === 'color_palette'
            ? [] : [[VisualIngredientAnalyzerPreset::CODE, $ref->ingredient_category, 1]];
        $this->assertSame($expected, array_slice($this->calls, $before), "Lượt gọi cho ảnh #$ref->id");

        return $ref->fresh('latestAnalysis');
    }

    /** CHỨC NĂNG: Giải mã sáu ảnh. INPUT: Không. OUTPUT: Bốn ảnh theo ngăn và hai bảng màu theo mã nguồn. */
    private function library(): array
    {
        $refs = [];
        foreach (['typography' => '#112233', 'layout_frame' => '#DDCCBB', 'background_texture' => '#C49A6C',
            'decoration_motif' => '#AABBCC'] as $category => $hex) {
            $refs[$category] = $this->analyze($this->reference($category, [$hex]));
        }
        foreach (self::PALETTES as $colors) {
            $palette = $this->analyze($this->reference('color_palette', $colors));
            $this->palettes["ref:$palette->id"] = $colors;
            $refs["ref:$palette->id"] = $palette;
        }

        return $refs;
    }

    /** CHỨC NĂNG: Bắt lỗi định tuyến job và ghi nhầm ngăn. INPUT: Sáu ảnh. OUTPUT: Bốn lượt agent, hai lần đo thuần. */
    public function test_jobs_route_each_image(): void
    {
        $refs = $this->library();
        $this->assertCount(6, $refs);
        foreach (self::FIELDS as $category => $fields) {
            $this->assertFields($fields, $refs[$category]->latestAnalysis->ingredient_dna_json['fields']);
        }
        $this->assertCount(4, $this->calls);
        foreach ($refs as $key => $ref) {
            $analysis = $ref->latestAnalysis;
            $this->assertSame(VisualReference::STATUS_READY, $ref->status);
            $this->assertSame($ref->ingredient_category, $analysis->ingredient_category);
            $this->assertSame($ref->ingredient_category, $analysis->ingredient_dna_json['category']);
            if (isset($this->palettes[$key])) {
                $this->assertSame('measured', $analysis->provider_key);
                $this->assertSame('image', $analysis->diagnostics_json['palette_source']);
                $roles = $analysis->ingredient_dna_json['fields']['color_roles'];
                $this->assertSame($this->palettes[$key], array_column($roles, 'hex', 'role'));
            }
        }
        $kraft = $refs['background_texture']->latestAnalysis->raw_dna_json['color_mood'];
        $this->assertSame(['background' => '#C49A6C'], array_column($kraft['color_roles'], 'hex', 'role'));
    }

    /** CHỨC NĂNG: Bắt lỗi job nhận bảng rỗng. INPUT: Python đo hụt. OUTPUT: Báo lỗi, không lưu DNA hay gọi agent. */
    public function test_failed_measurement(): void
    {
        $ref = $this->reference('color_palette', self::PALETTES[0]);
        $this->measurements[array_key_first($this->measurements)] = [];
        try {
            $this->analyze($ref);
            $this->fail('Job phải từ chối bảng màu không đo được.');
        } catch (RuntimeException $e) {
            $this->assertSame('Chưa đo được màu của ảnh, vui lòng thử lại.', $e->getMessage());
        }
        $this->assertSame(VisualReference::STATUS_FAILED, $ref->fresh()->status);
        $this->assertNull($ref->fresh()->latestAnalysis);
        $this->assertSame([], $this->calls);
    }

    /** CHỨC NĂNG: Lập bộ mẫu với hai Style khác nhân vật. INPUT: Mã ca. OUTPUT: Gói đã lưu cùng DNA từng nhánh. */
    private function plan(string $case = 'tra-xoai'): VisualExplorationPack
    {
        if ($this->characters === []) {
            foreach (['ink_wash' => 'chibi', 'vector_flat' => 'minimal_stylized'] as $technique => $stylization) {
                $character = compact('technique', 'stylization') + ['head_body_ratio' => '1:2'];
                $style = VisualStyle::create([
                    'name' => self::BRIEF." $technique", 'description' => self::BRIEF, 'design_type' => 'print_label',
                    'status' => 'active', 'is_enabled' => true, 'schema_version' => '2.0', 'active_version_number' => 1,
                    'dna_json' => [
                        'color_mood' => ['palette_hex' => ['#CC1122', '#EEEEEE']],
                        'illustration' => $character, 'typography' => ['font_group' => 'clean_sans'],
                    ],
                ]);
                $this->characters[$style->id] = $character;
            }
        }

        return app(VisualExplorationPackService::class)->planPack(new VisualExplorationPackRequestDto(
            caseId: $case, briefText: self::BRIEF, designType: 'print_label', printProfile: self::SIZE,
            brief: ['phone' => '0000000000'],
        ))->load('variants.mix');
    }

    /** CHỨC NĂNG: Bắt lỗi truyền DNA từ kho vào ma trận. INPUT: Năm ngăn. OUTPUT: Bốn mẫu đúng khổ, có góc chỉ đổi màu. */
    public function test_pack_preserves_material_and_style(): void
    {
        $refs = $this->library();
        $variants = $this->plan()->variants;
        $this->assertCount(4, $variants);
        $a = $variants->firstWhere('slot_code', 'A');
        $dna = $a->mix->resolved_dna_json;
        $this->assertFields([
            'typography' => 'ref:'.$refs['typography']->id,
            'composition' => 'ref:'.$refs['layout_frame']->id,
            'environment' => 'ref:'.$refs['background_texture']->id,
            'decoration' => 'ref:'.$refs['decoration_motif']->id,
        ], Arr::except($a->dna_sources_json, 'color_mood'));
        $this->assertSame('grid', $dna['composition']['layout_mode']);
        $this->assertFields(self::FRAME, Arr::only($dna['environment'], array_keys(self::FRAME)));
        $this->assertSame('thớ giấy dọc', $dna['environment']['texture_pattern']);
        $this->assertSame('kraft', $dna['camera']['surface_texture']);
        $this->assertSame(self::THEMES, $dna['decoration']['motif_groups']);
        $this->assertFields(self::FIELDS['typography'], Arr::only($dna['typography'], array_keys(self::FIELDS['typography'])));

        foreach ($variants as $variant) {
            $mix = $variant->mix;
            $actual = $mix->resolved_dna_json;
            $this->assertFields(self::SIZE, $mix->print_profile_json);
            $this->assertStringContainsString('width: 40 mm', $variant->compiled_prompt_text);
            $this->assertStringContainsString('height: 70 mm', $variant->compiled_prompt_text);
            $this->assertStringNotContainsString('frame_ratio', json_encode($actual));
            $this->assertFields($this->characters[$variant->style_id], $actual['illustration']);
            $this->assertSame('#C49A6C', $actual['color_mood']['background_color'] ?? null, "Nền mẫu $variant->slot_code");
            $source = $variant->dna_sources_json['color_mood'];
            $this->assertArrayHasKey($source, $this->palettes);
            $this->assertFields(['background' => '#C49A6C'] + $this->palettes[$source],
                array_column($actual['color_mood']['color_roles'], 'hex', 'role'));
        }

        $alt = $variants->sole('angle_key', VisualExplorationAngle::AltColorPalette);
        $this->assertStringEndsWith('Đổi bảng màu', $alt->label);
        $this->assertSame($a->style_id, $alt->style_id);
        $this->assertNotSame($a->dna_sources_json['color_mood'], $alt->dna_sources_json['color_mood']);
        $other = $alt->mix->resolved_dna_json;
        $this->assertNotSame($dna['color_mood'], $other['color_mood']);
        $this->assertSame(Arr::except($dna, 'color_mood'), Arr::except($other, 'color_mood'));
    }

    /** CHỨC NĂNG: Ghép hai mẫu khác cả màu và nhân vật. INPUT: Gói mẫu. OUTPUT: Bản khóa trên ca gốc. */
    private function selectHybrid(VisualExplorationPack $pack): VisualStyleMix
    {
        $base = $pack->variants->sole('angle_key', VisualExplorationAngle::AltStylePalette);

        return app(VisualExplorationSelectionService::class)
            ->selectVariant($pack, $base, hybridSections: ['color_mood' => 'A'])->lockedMix;
    }

    /** CHỨC NĂNG: Bắt lỗi chốt nhầm cả mẫu A. INPUT: Ghép chéo màu. OUTPUT: DNA khóa và nguồn theo từng nhóm. */
    public function test_hybrid_tracks_color_source(): void
    {
        $this->library();
        $pack = $this->plan();
        $a = $pack->variants->firstWhere('slot_code', 'A');
        $base = $pack->variants->sole('angle_key', VisualExplorationAngle::AltStylePalette);
        $expected = $base->mix->resolved_dna_json;
        $donor = $a->mix->resolved_dna_json;
        $this->assertNotSame($donor['illustration'], $expected['illustration']);
        $this->assertNotSame($donor['color_mood'], $expected['color_mood']);
        $this->assertNotSame($a->dna_sources_json['color_mood'], $base->dna_sources_json['color_mood']);
        $expected['color_mood'] = $donor['color_mood'];
        $expected['section_states']['color_mood'] = $donor['section_states']['color_mood'];

        $locked = $this->selectHybrid($pack);
        $this->assertTrue($locked->locked_by_user);
        $this->assertSame('tra-xoai', $locked->case_id);
        $this->assertSame($base->style_id, $locked->style_id);
        $this->assertSame('#C49A6C', $locked->resolved_dna_json['color_mood']['background_color']);
        $this->assertSame($expected, $locked->resolved_dna_json);
        $this->assertFields(['color_mood' => $a->dna_sources_json['color_mood']] + $base->dna_sources_json,
            $locked->dna_sources_json);
    }

    /** CHỨC NĂNG: Bắt lỗi dựng lại DNA khi sửa liên hệ. INPUT: Mã ca, DNA trước sửa. OUTPUT: So cả kết quả và bản lưu. */
    private function assertPhoneEdit(string $case, array $expected): void
    {
        $edited = app(VisualStyleMixResolverService::class)->resolve(new VisualStyleMixRequestDto(
            caseId: $case, briefText: 'Giữ nguyên mẫu, chỉ sửa số điện thoại thành 0000000001',
        ));
        $this->assertTrue($edited->preservedPreviousLayout);
        $this->assertTrue($edited->lockedByUser);
        $this->assertSame('0000000001', $edited->promptPayload['customer_brief']['phone']);
        $this->assertSame($expected, $edited->resolvedDna);
        $this->assertSame($expected, VisualStyleMix::findOrFail($edited->mixId)->resolved_dna_json);
    }

    /** CHỨC NĂNG: Bắt lỗi mất màu qua hai lần sửa. INPUT: Mã nền khác màu AI đoán. OUTPUT: Cảnh báo kraft, giữ các nhóm khác. */
    public function test_recolor_then_edit_phone(): void
    {
        $this->library();
        $locked = $this->selectHybrid($this->plan());
        $brief = 'Đổi nền xanh dương #1679BA';
        app(CoreAiGatewayContract::class)->shouldReceive('executeStructured')->once()->andReturn(new AiStructuredResponse('', [
            'roles' => [['role' => 'background', 'color_name' => 'xanh dương', 'hex' => '#1D4ED8']],
            'avoid' => [], 'questions' => [],
        ]));
        $reading = app(VisualBriefColorReader::class)->read($brief);
        $this->assertFalse($reading->fallback);
        $this->assertSame('#1679BA', $reading->intent->hex('background'));
        $edited = app(VisualStyleMixResolverService::class)->resolve(new VisualStyleMixRequestDto(
            caseId: $locked->case_id, briefText: $brief, overrides: ['color_intent' => $reading->intent->toArray()],
        ));
        $dna = $edited->resolvedDna;
        $this->assertSame('#1679BA', $dna['color_mood']['background_color']);
        $this->assertSame('#1679BA', array_column($dna['color_mood']['color_roles'], 'hex', 'role')['background']);
        $this->assertContains('background_material_recolored', array_column($edited->warnings, 'code'));
        foreach (['composition', 'environment', 'decoration', 'typography', 'illustration', 'camera'] as $section) {
            $this->assertSame($locked->resolved_dna_json[$section], $dna[$section], $section);
        }
        $saved = VisualStyleMix::findOrFail($edited->mixId);
        $this->assertEquals($dna, $saved->resolved_dna_json);
        $this->assertSame('#1679BA', $saved->resolved_dna_json['color_mood']['background_color']);
        $this->assertPhoneEdit($locked->case_id, $saved->resolved_dna_json);
    }

    /** CHỨC NĂNG: Bắt lỗi hồi sinh họa tiết từ ảnh gốc. INPUT: Cấm hoa xoài sau chốt. OUTPUT: Chỉ còn lá trà qua lần sửa SĐT. */
    public function test_banned_motif_stays_removed(): void
    {
        $this->library();
        $locked = $this->selectHybrid($this->plan());
        $this->assertSame(self::THEMES, $locked->resolved_dna_json['decoration']['motif_groups']);
        $edited = app(VisualStyleMixResolverService::class)->resolve(new VisualStyleMixRequestDto(
            caseId: $locked->case_id, briefText: 'Bỏ họa tiết hoa xoài',
            overrides: ['decoration' => ['excluded_motifs' => ['hoa xoài']]],
        ));
        $this->assertSame(['lá trà'], $edited->resolvedDna['decoration']['motif_groups']);
        $this->assertContains('hoa xoài', $edited->resolvedDna['decoration']['excluded_motifs']);
        $saved = VisualStyleMix::findOrFail($edited->mixId);
        $this->assertEquals($edited->resolvedDna, $saved->resolved_dna_json);
        $this->assertSame(['lá trà'], $saved->resolved_dna_json['decoration']['motif_groups']);
        $this->assertPhoneEdit($locked->case_id, $saved->resolved_dna_json);
    }

    /** CHỨC NĂNG: Bắt lỗi nạp lại khung sau chốt. INPUT: Khung tám nhóm cũ. OUTPUT: Chỉ ca mới nhận DNA vừa giải mã. */
    public function test_reanalysis_respects_locked_snapshot(): void
    {
        $ref = $this->reference('layout_frame', ['#DDCCBB']);
        $ref->update(['status' => VisualReference::STATUS_READY]);
        $old = $ref->analyses()->create([
            'reference_revision' => 1, 'schema_version' => '2.0', 'ingredient_dna_json' => null, 'is_stale' => false,
            'raw_dna_json' => [
                'composition' => ['layout_mode' => 'badge'], 'environment' => ['frame_style' => 'dashed'],
                'camera' => [], 'lighting' => [], 'decoration' => [], 'illustration' => [],
                'typography' => ['font_group' => 'handwritten'], 'color_mood' => ['palette_hex' => ['#ABCDEF']],
            ],
        ]);
        $pack = $this->plan('ca-cu');
        $a = $pack->variants->firstWhere('slot_code', 'A');
        $locked = app(VisualExplorationSelectionService::class)->selectVariant($pack, $a)->lockedMix;
        $snapshot = $locked->resolved_dna_json;
        $this->assertSame($a->mix->resolved_dna_json, $snapshot);
        $this->assertTrue($locked->locked_by_user);
        $this->assertSame("ref:$ref->id", $locked->dna_sources_json['composition']);
        $this->assertSame('badge', $snapshot['composition']['layout_mode']);
        $this->assertSame('dashed', $snapshot['environment']['frame_style']);
        $this->assertSame('clean_sans', $snapshot['typography']['font_group']);
        $this->assertSame(['#CC1122', '#EEEEEE'], $snapshot['color_mood']['palette_hex']);

        $new = $this->analyze($ref)->latestAnalysis;
        $this->assertTrue($old->fresh()->is_stale);
        $this->assertFields(self::FIELDS['layout_frame'], $new->ingredient_dna_json['fields']);
        $this->assertSame($snapshot, $locked->fresh()->resolved_dna_json);
        $this->assertPhoneEdit('ca-cu', $snapshot);

        $next = $this->plan('ca-moi')->variants->firstWhere('slot_code', 'A')->mix;
        $this->assertSame("ref:$ref->id", $next->dna_sources_json['composition']);
        $this->assertSame('grid', $next->resolved_dna_json['composition']['layout_mode']);
        $this->assertFields(self::FRAME, Arr::only($next->resolved_dna_json['environment'], array_keys(self::FRAME)));
    }
}
