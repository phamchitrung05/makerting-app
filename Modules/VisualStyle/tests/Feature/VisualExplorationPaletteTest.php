<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Modules\Identity\Models\User;
use Modules\VisualStyle\DTOs\VisualExplorationPackRequestDto;
use Modules\VisualStyle\Enums\VisualExplorationAngle;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualCustomerTasteProfile;
use Modules\VisualStyle\Models\VisualExplorationPack;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;
use Modules\VisualStyle\Services\Exploration\CustomerVisualTasteService;
use Modules\VisualStyle\Services\Exploration\VisualExplorationMatrixBuilder;
use Modules\VisualStyle\Services\Exploration\VisualExplorationPackService;
use Modules\VisualStyle\Services\Exploration\VisualExplorationPaletteService;
use Modules\VisualStyle\Services\Exploration\VisualExplorationSelectionService;
use Modules\VisualStyle\Services\Matching\VisualIngredientMatcherService;
use Modules\VisualStyle\Services\Matching\VisualPaletteAvoidRule;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra vòng đời bảng màu từ tìm chất liệu tới chốt và nhớ gu.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - setUp(), source(), withRed(), plan(): cô lập mạng, tạo mẫu thử và lập phương án.
 * - test_partial_palette(), test_palette_groups(): kiểm tra hạng, họ màu, lịch sử và màu cuối.
 * - test_avoid_rule(): kiểm tra vai trò, diện tích, nguồn và kiểu phối.
 * - test_matrix(), test_keywords(): so thứ tự, hạng, nhãn và ngăn nguồn.
 * - test_automatic_and_history(), test_manual(), test_invalid(): kiểm tra luật chọn bảng.
 * - test_hybrid(), test_hybrid_material(), test_legacy(): kiểm tra chốt, giữ nền vật liệu, hồ sơ gu và nguồn cũ.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu giả, không dùng AI hay HTTP ngoài.
 * - OUTPUT: Đối chiếu API, DNA, lịch sử và điểm ưu tiên trên SQLite trong bộ nhớ.
 * =====================================================================
 */
class VisualExplorationPaletteTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/admin/visual-style/explorations';
    private const AVOID_RED = [['hex' => '#DC2626']];
    private const INPUT = ['case_id' => 'mau', 'brief_text' => 'Tem nhãn cà phê rang xay', 'design_type' => 'print_label'];

    /** INPUT: Không. OUTPUT: Phiên kiểm thử có quyền và hai Style. SIDE EFFECT: Ghi SQLite. */
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->mock(VisualStyleEmbeddingService::class)->shouldReceive('isEnabled')->andReturnFalse();
        $user = User::create(['name' => 'Thử màu', 'email' => 'palette@example.test', 'password' => bin2hex(random_bytes(16))]);
        foreach (['visual.style.view', 'visual.style.create'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'admin'));
        }
        $this->actingAs($user, 'sanctum');
        foreach (['handwritten', 'sans_serif'] as $i => $font) {
            VisualStyle::create([
                'name' => self::INPUT['brief_text']." $i", 'description' => self::INPUT['brief_text'],
                'design_type' => 'print_label', 'schema_version' => '2.0',
                'is_enabled' => true, 'status' => VisualStyleStatus::Active->value,
                'dna_json' => [
                    'typography' => ['style' => $font],
                    'color_mood' => ['palette_hex' => ['#123456', '#FFFFFF']],
                ],
            ]);
        }
    }

    /** INPUT: Mã chủ đạo, ngăn và tên. OUTPUT: Mẫu chỉ có DNA chung. SIDE EFFECT: Ghi SQLite. */
    private function source(string $hex, string $category = 'color_palette', string $title = 'Cà phê rang xay'): VisualReference
    {
        $ref = VisualReference::create([
            'title' => $title, 'ingredient_category' => $category, 'usage_scope' => 'library_shared',
            'status' => VisualReference::STATUS_READY, 'allow_image_gen_ref' => false,
        ]);
        VisualReferenceAnalysis::create([
            'visual_reference_id' => $ref->id, 'reference_revision' => 1, 'is_stale' => false,
            'raw_dna_json' => [
                'environment' => ['backdrop' => 'paper'],
                'color_mood' => [
                    'mood_group' => 'cozy', 'temperature' => 'cool', 'saturation' => 'vivid',
                    'palette_hex' => [$hex, '#FFFFFF'],
                    'color_roles' => [['role' => 'primary', 'hex' => $hex], ['role' => 'text', 'hex' => '#FFFFFF']],
                ],
            ],
        ]);

        return $ref;
    }

    /** INPUT: Vai trò đỏ, diện tích, nguồn và kiểu phối. OUTPUT: Bảng thử có DNA chung và thông tin nguồn tương ứng. */
    private function withRed(string $role, ?float $ratio, ?string $source = 'image', ?string $harmony = null): VisualReference
    {
        $ref = $this->source('#1D4ED8');
        $hexes = ['primary' => '#1D4ED8', 'background' => '#FFFFFF', 'text' => '#18181B'];
        $hexes[$role] = '#DA2424';
        $rows = [];
        foreach ($hexes as $key => $hex) {
            $row = ['role' => $key, 'hex' => $hex];
            if ($ratio !== null) {
                $row['ratio'] = $role === $key ? $ratio : (1 - $ratio) / (count($hexes) - 1);
            }
            $rows[] = $row;
        }
        $color = ['color_roles' => $rows, 'palette_hex' => array_values($hexes)];
        $ref->latestAnalysis->update([
            'raw_dna_json' => ['color_mood' => $color],
            'diagnostics_json' => $source ? ['palette_source' => $source] : null,
            'ingredient_dna_json' => $source ? ['fields' => $color + ['harmony' => $harmony]] : null,
        ]);

        return $ref;
    }

    /** INPUT: Tùy chọn thay thế. OUTPUT: Bộ công thức đã tải bản phối. SIDE EFFECT: Ghi SQLite. */
    private function plan(array $options = []): VisualExplorationPack
    {
        $dto = VisualExplorationPackRequestDto::fromArray($options + ['customer_id' => 72] + self::INPUT);

        return app(VisualExplorationPackService::class)->planPack($dto)->load('variants.mix');
    }

    /** INPUT: Kho 0, 1, 2 bảng. OUTPUT: Đúng thứ tự cũ, góc mới chỉ đổi màu, không bỏ bảng khi thiếu Style. */
    public function test_matrix(): void
    {
        $styles = [['style_id' => 1], ['style_id' => 2]];
        $sections = [];
        foreach (['typography', 'composition', 'environment', 'decoration'] as $i => $key) {
            $sections[$key] = [['reference_id' => 2 * $i + 1], ['reference_id' => 2 * $i + 2]];
        }
        $matrix = new VisualExplorationMatrixBuilder();
        $old = $matrix->build($styles, $sections, 7);
        $this->assertSame($old, $matrix->build($styles, $sections + ['color_mood' => []], 7));
        $this->assertSame([
            ['A', 'best_fit', 'Đúng sát yêu cầu nhất', 1, [1, 3, 5, 7]],
            ['B', 'alt_typography', 'Đổi kiểu chữ & khung', 1, [2, 4, 5, 7]],
            ['C', 'alt_style_palette', 'Đổi phong cách nền & tông màu', 2, [1, 3, 6, 7]],
            ['D', 'alt_motif_creative', 'Đổi họa tiết nhấn', 1, [1, 3, 5, 8]],
            ['E', 'custom_hybrid', 'Ghép chéo tùy chọn', 2, [2, 3, 5, 8]],
            ['F', 'custom_hybrid', 'Ghép chéo tùy chọn', 2, [1, 4, 5, 7]],
            ['G', 'custom_hybrid', 'Ghép chéo tùy chọn', 1, [2, 3, 6, 7]],
        ], array_map(static fn ($row) => [
            $row['slot_code'], $row['angle']->value, explode(' — ', $row['label'])[1], $row['style_id'],
            array_values(array_map(static fn ($token) => (int) substr($token, 4), $row['dna_sources'])),
        ], $old));

        $sections['color_mood'] = [['reference_id' => 9]];
        $this->assertNotContains(VisualExplorationAngle::AltColorPalette, array_column($matrix->build([], $sections, 7), 'angle'));
        foreach ([null, 'ref:10'] as $second) {
            if ($second) {
                $sections['color_mood'][] = ['reference_id' => 10];
            }
            [$a, , $c, $d] = $matrix->build($styles, $sections, 4);
            $this->assertSame('ref:9', $a['dna_sources']['color_mood']);
            $this->assertSame($second ?? 'ref:9', $c['dna_sources']['color_mood']);
            $this->assertSame('Phương án D — Đổi bảng màu', $d['label']);
            $this->assertSame($a['style_id'], $d['style_id']);
            $this->assertSame($second, $d['dna_sources']['color_mood'] ?? null);
            $this->assertSame(Arr::except($a['dna_sources'], 'color_mood'), Arr::except($d['dna_sources'], 'color_mood'));
            $this->assertStringEndsWith('Khác phương án A ở: bảng màu.', $d['rationale']);
        }
    }

    /** INPUT: Cùng DNA màu ở năm ngăn. OUTPUT: Chỉ bảng màu khớp nhãn, đủ năm món khi tìm tên chung. */
    public function test_keywords(): void
    {
        foreach (['typography', 'background_texture', 'layout_frame', 'decoration_motif', 'color_palette'] as $category) {
            $ref = $this->source('#375EDD', $category, 'Bình minh');
        }
        $matcher = app(VisualIngredientMatcherService::class);
        foreach (['Ấm áp', 'Tông lạnh', 'Rực rỡ'] as $query) {
            $this->assertSame([$ref->id], array_column($matcher->matchForBrief($query), 'reference_id'));
        }
        $this->assertCount(5, $matcher->matchForBrief('Bình minh'));
        $this->assertSame([], $matcher->matchCandidatesBySection('Hoàng hôn')['color_mood']);
        $this->source('#375EDD', title: 'Hồng và xanh, in to');
        $this->assertSame([], $matcher->matchCandidatesBySection('Tem và nhãn in to cho em')['color_mood']);
    }

    /** INPUT: Gu cũ, màu cụ thể, câu hỏi hoặc chỉ tránh đỏ. OUTPUT: Lọc trước khi cắt hạng và không khôi phục màu bị cấm. */
    public function test_automatic_and_history(): void
    {
        $green = $this->source('#138B45');
        $blue = $this->source('#1D4ED8');
        $red = $this->source('#DA2424');
        $first = $this->plan();
        $a = $first->variants->first();
        $this->assertSame("ref:$red->id", $a->dna_sources_json['color_mood']);
        $alternate = $first->variants->firstWhere('angle_key', VisualExplorationAngle::AltColorPalette);
        $this->assertSame("ref:$blue->id", $alternate->dna_sources_json['color_mood']);
        $this->assertNotSame($a->mix->resolved_dna_json['color_mood'], $alternate->mix->resolved_dna_json['color_mood']);
        $this->assertSame(Arr::except($a->mix->resolved_dna_json, 'color_mood'), Arr::except($alternate->mix->resolved_dna_json, 'color_mood'));
        app(VisualExplorationSelectionService::class)->selectVariant($first, $a);
        $wide = ['strategy' => 'wide_6'];
        foreach ([
            ['brief_text' => 'Tem nhãn cà phê rang xay nền đỏ'],
            ['overrides' => ['color_intent' => ['roles' => [['role' => 'text', 'hex' => '#ABCDEF']]]]],
            ['overrides' => ['color_mood' => ['palette_hex' => ['#123456']]]],
        ] as $options) {
            foreach ($this->plan($options + $wide)->variants as $variant) {
                $this->assertArrayNotHasKey('color_mood', $variant->dna_sources_json);
                $this->assertNotSame(VisualExplorationAngle::AltColorPalette, $variant->angle_key);
            }
        }
        $questions = $this->plan(['overrides' => ['color_intent' => ['questions' => ['Xanh nào?']]]]);
        $this->assertSame("ref:$red->id", $questions->variants->first()->dna_sources_json['color_mood']);
        $pack = $this->plan($wide + ['overrides' => ['color_intent' => ['avoid' => [['hex' => '#DC2626']]]]]);
        $this->assertEqualsCanonicalizing(["ref:$blue->id", "ref:$green->id"],
            $pack->variants->pluck('dna_sources_json.color_mood')->filter()->unique()->values()->all());
        $this->assertTrue($pack->variants->contains('angle_key', VisualExplorationAngle::CustomerHistory));
        $fixed = $this->plan($wide + ['color_palette_reference_id' => $green->id]);
        foreach ($fixed->variants as $variant) {
            $this->assertSame("ref:$green->id", $variant->dna_sources_json['color_mood']);
            $this->assertNotSame(VisualExplorationAngle::AltColorPalette, $variant->angle_key);
        }
    }

    /** INPUT: Nhấn đỏ 3% hoặc 15%, nền đỏ và bảng sạch điểm thấp. OUTPUT: Ưu tiên bảng sạch, giữ nguồn phù hợp và bỏ đỏ khi phối. */
    public function test_partial_palette(): void
    {
        $clean = $this->source('#138B45');
        $partial = $this->withRed('accent', 0.03);
        $partial->update(['python_metrics_json' => ['palette' => ['#1D4ED8']]]);
        $large = $this->withRed('accent', 0.15);
        $this->withRed('background', 0.03);
        $intent = ['avoid' => self::AVOID_RED];
        $brief = ['color_intent' => $intent, 'target_colors_hex' => ['#1D4ED8']];
        $matcher = app(VisualIngredientMatcherService::class);
        $items = $matcher->matchCandidatesBySection('Cà phê rang xay', $brief, 5)['color_mood'];
        $this->assertSame([$clean->id, $partial->id], array_column($items, 'reference_id'));
        $this->assertGreaterThan($items[0]['score'], $items[1]['score']);
        $this->assertSame([$clean->id], array_column(
            $matcher->matchCandidatesBySection('Cà phê rang xay', $brief, 1)['color_mood'], 'reference_id',
        ));

        $service = app(VisualExplorationPaletteService::class);
        $dto = VisualExplorationPackRequestDto::fromArray(self::INPUT);
        foreach ([$partial, $large] as $ref) {
            $history = ['dna_sources' => ['color_mood' => "ref:$ref->id", 'typography' => 'ref:10']];
            [, $resolved] = $service->resolve(null, $dto, $intent, [], $history);
            $this->assertSame($ref === $partial ? $history['dna_sources'] : ['typography' => 'ref:10'], $resolved['dna_sources']);
        }
        $pack = $this->plan(['overrides' => ['color_intent' => $intent]]);
        $variant = $pack->variants->firstWhere('dna_sources_json.color_mood', "ref:$partial->id");
        $this->assertNotNull($variant);
        $color = $variant->mix->resolved_dna_json['color_mood'];
        $this->assertEqualsCanonicalizing(['#1D4ED8', '#FFFFFF', '#18181B'], $color['palette_hex']);
        $this->assertNotContains('#DA2424', array_column($color['color_roles'], 'hex'));
    }

    /** INPUT: Họ màu trùng giữa hai nhóm, bảng nhập tay và bảng phối. OUTPUT: Đủ số họ hợp lệ, không lọc ngăn khác. */
    public function test_palette_groups(): void
    {
        $clean = $this->source('#138B45');
        $clean->update(['duplicate_family_key' => 'palette:shared']);
        $manual = $this->withRed('secondary', 0.25, 'manual');
        $harmony = $this->withRed('accent', 0.30, 'image', 'complementary');
        $this->withRed('secondary', 0.03, 'manual', 'complementary');
        $this->withRed('accent', 0.03)->update(['duplicate_family_key' => 'palette:shared']);
        $texture = $this->source('#DA2424', 'background_texture');
        $brief = ['color_intent' => ['avoid' => self::AVOID_RED]];
        $sections = app(VisualIngredientMatcherService::class)->matchCandidatesBySection('Cà phê rang xay', $brief, 3);
        $this->assertSame([$clean->id, $harmony->id, $manual->id], array_column($sections['color_mood'], 'reference_id'));
        $this->assertSame([$texture->id], array_column($sections['environment'], 'reference_id'));
    }

    /** INPUT: Tránh đỏ theo vai trò hoặc toàn bảng. OUTPUT: Phân biệt diện tích thật, dữ liệu cũ và ưu tiên kiểu phối. */
    public function test_avoid_rule(): void
    {
        $rule = app(VisualPaletteAvoidRule::class);
        $text = $this->withRed('text', 0.03)->latestAnalysis;
        $this->assertSame(VisualPaletteAvoidRule::CLEAN, $rule->evaluate($text, [['role' => 'background'] + self::AVOID_RED[0]]));
        $this->assertSame(VisualPaletteAvoidRule::REJECT, $rule->evaluate($text, self::AVOID_RED));
        $boundary = $this->withRed('secondary', 0.10, 'reference')->latestAnalysis;
        $this->assertSame(VisualPaletteAvoidRule::REJECT, $rule->evaluate($boundary, self::AVOID_RED));
        config(['visualstyle.palette.avoid_area_ratio' => 0.11]);
        $this->assertSame(VisualPaletteAvoidRule::PARTIAL, $rule->evaluate($boundary, self::AVOID_RED));
        $legacy = $this->withRed('secondary', null, null)->latestAnalysis;
        $this->assertSame(VisualPaletteAvoidRule::PARTIAL, $rule->evaluate($legacy, self::AVOID_RED));
        foreach (['background', 'text', 'accent', 'primary', 'secondary'] as $role) {
            $analysis = $this->withRed($role, 0.30, 'image', 'complementary')->latestAnalysis;
            $expected = in_array($role, ['primary', 'secondary'], true) ? VisualPaletteAvoidRule::REJECT : VisualPaletteAvoidRule::PARTIAL;
            $this->assertSame($expected, $rule->evaluate($analysis, self::AVOID_RED), $role);
        }
        $legacy->raw_dna_json = ['color_mood' => ['color_roles' => [['role' => 'accent', 'hex' => '#DA2424']]]];
        $this->assertSame(VisualPaletteAvoidRule::REJECT, $rule->evaluate($legacy, self::AVOID_RED));
    }

    /** INPUT: Bảng không khớp từ khóa và yêu cầu màu chữ. OUTPUT: Mọi mẫu giữ chủ đạo, đổi chữ và hiển thị đúng. */
    public function test_manual(): void
    {
        $palette = $this->source('#2B7855', title: 'Rừng sâu');
        $this->source('#1D4ED8');
        $input = self::INPUT + [
            'color_palette_reference_id' => $palette->id,
            'overrides' => ['color_intent' => ['roles' => [['role' => 'text', 'hex' => '#FEDCBA']]]],
        ];
        $pack = $this->postJson(self::API.'/plan', $input)->assertCreated()->json('data.pack');
        $this->assertGreaterThan(1, count($pack['variants']));
        foreach ($pack['variants'] as $variant) {
            $this->assertSame("ref:$palette->id", $variant['dna_sources']['color_mood']);
            $this->assertSame(['#2B7855', '#FEDCBA'], $variant['palette_hex']);
            $this->assertNotSame('alt_color_palette', $variant['angle_key']);
        }
        $this->getJson(self::API.'/'.$pack['id'])->assertOk()
            ->assertJsonPath('data.pack.variants.0.palette_hex', ['#2B7855', '#FEDCBA']);
        $response = $this->postJson(self::API.'/plan', self::INPUT + [
            'overrides' => ['color_mood' => ['background_color' => '#FEDCBA']],
        ])->assertCreated();
        foreach ($response->json('data.pack.variants') as $variant) {
            $this->assertArrayNotHasKey('color_mood', $variant['dna_sources']);
        }
    }

    /** INPUT: ID sai, ngăn sai, hết quyền, phân tích cũ hoặc thiếu. OUTPUT: 422 tiếng Việt và không tạo bộ. */
    public function test_invalid(): void
    {
        $texture = $this->source('#345678', 'background_texture');
        $revoked = $this->source('#345678');
        $revoked->update(['status' => VisualReference::STATUS_REVOKED]);
        $private = $this->source('#345678');
        $private->update(['usage_scope' => 'case_only']);
        $stale = $this->source('#345678');
        $stale->latestAnalysis->update(['is_stale' => true]);
        $missing = $this->source('#345678');
        $missing->latestAnalysis->delete();
        foreach ([99999, $texture->id, $revoked->id, $private->id, $stale->id, $missing->id] as $id) {
            $response = $this->postJson(self::API.'/plan', self::INPUT + ['color_palette_reference_id' => $id])->assertUnprocessable();
            $this->assertStringContainsString('bảng màu', $response->json('message'));
        }
        $this->assertSame(0, VisualExplorationPack::count());
    }

    /** INPUT: Chốt B lấy màu A, sau đó A dùng màu Style. OUTPUT: Đúng nhóm, nguồn, trạng thái, điều cấm và gu. */
    public function test_hybrid(): void
    {
        $this->source('#138B45');
        $palette = $this->source('#1D4ED8');
        $pack = $this->plan(['overrides' => ['color_intent' => ['avoid' => [['hex' => '#DC2626', 'name' => 'đỏ']]]]]);
        [$a, $b] = $pack->variants;
        $this->assertNotSame($a->style_id, $b->style_id);
        $this->assertNotSame($a->dna_sources_json['color_mood'], $b->dna_sources_json['color_mood']);
        $dnaA = $a->mix->resolved_dna_json;
        $dnaB = $b->mix->resolved_dna_json;
        $dnaB['section_states']['color_mood'] = 'unset';
        $b->mix->update(['resolved_dna_json' => $dnaB]);
        $url = self::API."/$pack->id/select";
        $input = ['variant_id' => $b->id, 'hybrid_sections' => ['color_mood' => 'A']];
        $this->postJson($url, $input)->assertOk();
        $locked = $pack->refresh()->lockedMix;
        $expected = $dnaB;
        $expected['color_mood'] = $dnaA['color_mood'];
        $expected['section_states']['color_mood'] = $dnaA['section_states']['color_mood'];
        $this->assertSame($expected, $locked->resolved_dna_json);
        $this->assertContains('Không dùng màu đỏ', $locked->resolved_dna_json['subject_rules']['forbidden']);
        $this->assertSame("ref:$palette->id", $locked->dna_sources_json['color_mood']);
        $taste = app(CustomerVisualTasteService::class);
        $this->assertSame([$palette->id], array_keys($taste->buildBoostMapForDesignType(72, 'print_label')));
        $this->assertSame("ref:$palette->id", $taste->historyFormula(72, 'print_label')['dna_sources']['color_mood']);
        $this->source('#894ABB');
        $this->assertSame("ref:$palette->id", $this->plan()->variants->first()->dna_sources_json['color_mood']);

        $dnaA['color_mood'] = $a->mix->style->dna_json['color_mood'];
        $a->mix->update(['dna_sources_json' => [], 'resolved_dna_json' => $dnaA]);
        $a->update(['dna_sources_json' => []]);
        $this->postJson($url, $input)->assertOk();
        $locked = $pack->refresh()->lockedMix;
        $this->assertSame($dnaA['color_mood'], $locked->resolved_dna_json['color_mood']);
        $this->assertArrayNotHasKey('color_mood', $locked->dna_sources_json);
        $this->assertSame([], $taste->buildBoostMapForDesignType(72, 'print_label'));
    }

    /** INPUT: Ghép nền kraft với bảng màu theo cả hai chiều, khách nêu chữ hoặc nền. OUTPUT: Nền giữ màu vật liệu, bề mặt đi theo nền. */
    public function test_hybrid_material(): void
    {
        $this->source('#138B45');
        $this->source('#1D4ED8');
        $kraft = $this->source('#C49A6C', 'background_texture', 'Kraft');
        $raw = $kraft->latestAnalysis->raw_dna_json;
        $raw['color_mood'] = ['color_roles' => [['role' => 'background', 'hex' => '#C49A6C']]];
        $kraft->latestAnalysis->update(['ingredient_category' => 'background_texture', 'raw_dna_json' => $raw,
            'ingredient_dna_json' => ['category' => 'background_texture', 'fields' => ['recolorable' => false]]]);
        $roles = static fn (string $bg, string $text): array => ['color_roles' => [
            ['role' => 'background', 'hex' => $bg], ['role' => 'text', 'hex' => $text],
        ], 'palette_hex' => [$bg, $text], 'background_color' => $bg];
        $pick = function (string $brief, array $hybrid, string $base, array $profile = []) use ($kraft, $roles): array {
            $pack = $this->plan(['case_id' => uniqid('mau'), 'brief_text' => self::INPUT['brief_text'].$brief]);
            [$a, $b] = $pack->variants;
            $set = static fn ($variant, array $color, string $surface, array $sources) => $variant->mix->update([
                'resolved_dna_json' => ['color_mood' => $color, 'environment' => ['backdrop' => $surface],
                    'camera' => ['surface_texture' => $surface, 'render_mode' => $variant->slot_code]],
                'dna_sources_json' => $sources, 'print_profile_json' => $profile,
            ]);
            $set($a, $roles('#C49A6C', '#111111'), 'kraft', ['environment' => "ref:$kraft->id"]);
            $set($b, $roles('#0D3B66', '#FFFFFF'), 'smooth', []);

            return app(VisualExplorationSelectionService::class)
                ->selectVariant($pack, $base === 'A' ? $a : $b, null, $hybrid)->lockedMix->resolved_dna_json;
        };
        $hex = static fn (array $dna): array => array_column($dna['color_mood']['color_roles'] ?? [], 'hex', 'role');

        foreach ([['A', ['color_mood' => 'B']], ['B', ['environment' => 'A']]] as [$base, $hybrid]) {
            $dna = $pick('', $hybrid, $base);
            $this->assertSame(['background' => '#C49A6C', 'text' => '#0D3B66'], $hex($dna));
            $this->assertSame(['surface_texture' => 'kraft', 'render_mode' => $base], collect($dna['camera'])->sortKeysDesc()->all());
        }
        $this->assertSame('#FFFFFF', $hex($pick(', chữ trắng', ['color_mood' => 'B'], 'A'))['text']);
        $this->assertSame('#0D3B66', $hex($pick(', nền xanh navy', ['color_mood' => 'B'], 'A'))['background']);
        $single = $pick('', ['color_mood' => 'B'], 'A', ['max_colors' => 1])['color_mood'];
        $this->assertSame(['#C49A6C', ['#0D3B66']], [$single['background_color'], $single['palette_hex']]);
        $this->assertSame('smooth', $pick('', ['environment' => 'B'], 'A')['camera']['surface_texture']);
        $kraft->latestAnalysis->update(['ingredient_dna_json' => null]);
        $legacy = $pick('', ['environment' => 'A'], 'B');
        $this->assertSame(['#0D3B66', 'smooth'], [$hex($legacy)['background'], $legacy['camera']['surface_texture']]);
    }

    /** INPUT: Gói không có bảng, hồ sơ bốn ngăn và nguồn nền cũ. OUTPUT: Đọc, chốt, nhớ nền đúng ngăn. */
    public function test_legacy(): void
    {
        $texture = $this->source('#138B45', 'background_texture');
        $pack = $this->plan();
        $a = $pack->variants->first();
        $this->assertArrayNotHasKey('color_mood', $a->dna_sources_json);
        $this->getJson(self::API."/$pack->id")->assertOk();
        $this->postJson(self::API."/$pack->id/select", ['variant_id' => $a->id])->assertOk();
        $profile = VisualCustomerTasteProfile::firstOrFail();
        $profile->update(['preferred_ingredient_ids_json' => Arr::except($profile->preferred_ingredient_ids_json, 'color_palette')]);
        $taste = app(CustomerVisualTasteService::class);
        $this->assertSame([$texture->id], array_keys($taste->buildBoostMapForDesignType(72, 'print_label')));
        $mix = $pack->refresh()->lockedMix;
        $mix->update(['dna_sources_json' => ['color_mood' => "ref:$texture->id"]]);
        $this->assertSame([], $taste->rebuildProfile(72)->preferred_ingredient_ids_json['color_palette']);
        $this->assertSame([], $taste->historyFormula(72, 'print_label')['dna_sources']);
        $a->mix->update(['dna_sources_json' => ['color_mood' => "ref:$texture->id"]]);
        $selected = app(VisualExplorationSelectionService::class)->selectVariant($pack, $a);
        $this->assertArrayNotHasKey('color_mood', $selected->lockedMix->dna_sources_json);
        $this->postJson('/api/v1/admin/visual-style/styles/mix/resolve', self::INPUT + [
            'style_id' => $a->style_id, 'dna_sources' => ['color_mood' => "ref:$texture->id"],
        ])->assertOk()->assertJsonPath('data.resolved_dna.color_mood.palette_hex', ['#123456', '#FFFFFF']);
        $this->assertSame([], $taste->buildBoostMapForDesignType(72, 'print_label'));
    }
}
