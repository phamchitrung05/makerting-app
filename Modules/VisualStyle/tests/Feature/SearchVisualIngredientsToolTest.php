<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Tools\Request;
use Mockery;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Tools\AuthorizedSdkToolWrapper;
use Modules\AiAgentStudio\Tools\ToolTraceCollector;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Identity\Models\User;
use Modules\VisualStyle\Ai\Tools\SearchVisualIngredientsTool;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;
use Modules\VisualStyle\Services\Matching\VisualIngredientMatcherService;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử tìm chất liệu, quyền ảnh, metadata theo lô và RBAC.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - setUp(), runTool(), ingredient(): thiết lập dữ liệu giả và gọi công cụ.
 * - test_categories_and_highlights_are_compact_and_correct(): một/nhiều ngăn, đủ đặc trưng.
 * - test_layout_highlights_include_patterns_frame_and_utf8_zone_summary(): ruột và vỏ trong payload gọn.
 * - test_legacy_layout_highlights_do_not_gain_empty_keys(): giữ nguyên khóa của mẫu cũ.
 * - test_density_reorders_before_limit_and_keeps_unlabelled_layouts(): ưu tiên mật độ chữ.
 * - test_avoid_colors_rejects_palette_with_forbidden_primary(): quy tắc tránh màu thật.
 * - test_matcher_excludes_revoked_private_and_stale_references(): bảo vệ lớp matcher.
 * - test_output_rechecks_permissions_in_a_constant_number_of_queries(): bảo vệ lớp đầu ra, không N+1.
 * - test_search_never_embeds_and_restores_configuration_even_on_failure(): 0-token và khôi phục cấu hình.
 * - test_validation_empty_results_and_limit_clamping(): lỗi đầu vào, kho rỗng, giới hạn.
 * - test_registry_schema_and_sdk_authorization(): đăng ký, schema và quyền SDK.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Fixture SQLite bộ nhớ → assertion; không gọi AI thật.
 * =====================================================================
 */
class SearchVisualIngredientsToolTest extends TestCase
{
    use RefreshDatabase;

    private const SECTIONS = ['typography' => 'typography', 'layout_frame' => 'composition',
        'background_texture' => 'environment', 'color_palette' => 'color_mood', 'decoration_motif' => 'decoration'];

    /** CHỨC NĂNG: Chặn dịch vụ ngoài. INPUT: Không. OUTPUT: Cấu hình test. */
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['visualstyle.embedding.enabled' => false]);
    }

    /** CHỨC NĂNG: Gọi tool với brief mặc định. INPUT: Args. OUTPUT: Payload JSON. */
    private function runTool(array $args = []): array
    {
        return json_decode((new SearchVisualIngredientsTool())->execute($args + ['query_text' => 'chất liệu thủ công']), true, 512, JSON_THROW_ON_ERROR);
    }

    /** CHỨC NĂNG: Tạo nguồn giả có phân tích hiện hành. INPUT: Ngăn, DNA, thuộc tính nguồn, stale, extraRaw, ingredientFields. OUTPUT: Model fixture. */
    private function ingredient(string $category, array $dna = [], array $attributes = [], bool $stale = false, array $extraRaw = [], array $ingredientFields = []): VisualReference
    {
        $ref = VisualReference::query()->create($attributes + [
            'title' => 'Chất liệu thủ công', 'search_description' => 'Chất liệu thủ công rõ ràng',
            'ingredient_category' => $category, 'tags_json' => ['thủ công'],
            'usage_scope' => 'library_shared', 'status' => VisualReference::STATUS_READY,
        ]);
        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $ref->id, 'ingredient_category' => $category,
            'raw_dna_json' => array_merge($extraRaw, [self::SECTIONS[$category] => $dna]),
            'ingredient_dna_json' => ['fields' => array_merge(['recolorable' => false], $ingredientFields)], 'is_stale' => $stale,
        ]);

        return $ref;
    }

    /** CHỨC NĂNG: Kiểm tra ánh xạ ngăn/DNA và đặc trưng đủ năm ngăn (gồm cả trường companion thật). INPUT: Nguồn giả. OUTPUT: Kết quả chỉ có ngăn yêu cầu. */
    public function test_categories_and_highlights_are_compact_and_correct(): void
    {
        $fixtures = [
            'typography' => ['font_group' => 'handwritten', 'weight' => 'bold', 'readability' => 'easy', 'lettering_mood' => ['playful']],
            'layout_frame' => ['layout_mode' => 'centered', 'focal_role' => 'brand', 'text_density' => 'dense', 'image_text_relation' => 'separate_zones', 'hierarchy' => ['brand', 'info']],
            'background_texture' => ['surface_texture' => 'kraft', 'background_type' => 'paper'],
            'color_palette' => ['palette_hex' => ['#2E7D32', '#F57C00', '#FFFFFF', '#000000', '#1565C0', '#FFFF00'], 'temperature' => 'warm', 'contrast' => 'high'],
            'decoration_motif' => ['motif_groups' => ['leaves'], 'density' => 'sparse', 'technique' => 'watercolor'],
        ];
        // Khớp đúng vị trí thực tế từ VisualIngredientDnaBridge (readability ở ingredient_dna_json, surface_texture ở camera, technique ở illustration).
        $this->ingredient('typography', ['font_group' => 'handwritten', 'weight' => 'bold', 'lettering_mood' => ['playful']], ingredientFields: ['readability' => 'easy']);
        $this->ingredient('layout_frame', $fixtures['layout_frame']);
        $this->ingredient('background_texture', ['background_type' => 'paper'], extraRaw: ['camera' => ['surface_texture' => 'kraft']]);
        $this->ingredient('color_palette', $fixtures['color_palette']);
        $this->ingredient('decoration_motif', ['motif_groups' => ['leaves'], 'density' => 'sparse'], extraRaw: ['illustration' => ['technique' => 'watercolor']]);
        foreach ([['typography'], ['layout_frame', 'background_texture'], array_keys($fixtures)] as $categories) {
            $out = $this->runTool(['categories' => $categories]);
            $this->assertTrue($out['ok']);
            $this->assertSame($categories, array_keys($out['ingredients_by_category']));
            $this->assertSame(count($categories), $out['total_candidates']);
            foreach ($out['ingredients_by_category'] as $category => $items) {
                $item = $items[0];
                $this->assertSame('ref:'.$item['ref_id'], $item['dna_source_token']);
                $this->assertSame(self::SECTIONS[$category], $item['recommended_dna_section']);
                $this->assertSame($category, $item['ingredient_category']);
                $this->assertTrue($item['allow_image_gen']);
                $this->assertNotEmpty($item['matched_keywords']);
                $this->assertArrayNotHasKey('raw_dna_json', $item);
                $this->assertArrayNotHasKey('channel_scores', $item);
                foreach ($fixtures[$category] as $key => $value) {
                    $this->assertSame($key === 'palette_hex' ? array_slice($value, 0, 5) : $value, $item['highlights'][$key]);
                }
                if ($category === 'background_texture') {
                    $this->assertFalse($item['highlights']['recolorable']);
                }
            }
        }
    }

    /**
     * CHỨC NĂNG: Xuất mã ruột, vỏ khung và tóm tắt bố trí đúng UTF-8.
     * INPUT: Mẫu có vỏ trong raw/DNA riêng, zone_plan ngắn, đúng 200 và dài hơn 200 ký tự.
     * OUTPUT: Hai mã giữ nguyên, vỏ có fallback khi raw rỗng và zone_plan tối đa 200 ký tự.
     */
    public function test_layout_highlights_include_patterns_frame_and_utf8_zone_summary(): void
    {
        $cases = [
            ['Hình chiếm 40%, chữ xếp dọc và ôm contour.', 'double_line', 'dashed', 'double_line'],
            [str_repeat('ế', 200), null, 'dashed', 'dashed'],
            [str_repeat('Bố trí thoáng, chữ ôm hình. ', 20), '   ', 'double_line', 'double_line'],
        ];
        $expected = [];
        foreach ($cases as [$zonePlan, $rawFrame, $ingredientFrame, $frame]) {
            $composition = ['layout_mode' => 'asymmetric', 'primary_pattern' => 'C12', 'secondary_pattern' => 'C08', 'zone_plan' => $zonePlan];
            $ref = $this->ingredient('layout_frame', $composition,
                extraRaw: ['environment' => ['frame_style' => $rawFrame]],
                ingredientFields: ['frame_style' => $ingredientFrame],
            );
            $expected[$ref->id] = array_replace($composition, ['zone_plan' => mb_substr($zonePlan, 0, 200, 'UTF-8')]) + ['frame_style' => $frame];
        }
        $items = $this->runTool(['categories' => ['layout_frame'], 'limit' => 5])['ingredients_by_category']['layout_frame'];
        $this->assertCount(count($expected), $items);
        foreach ($items as $item) {
            $this->assertSame($expected[$item['ref_id']], $item['highlights']);
            $this->assertTrue(mb_check_encoding($item['highlights']['zone_plan'], 'UTF-8'));
            $this->assertLessThanOrEqual(200, mb_strlen($item['highlights']['zone_plan'], 'UTF-8'));
        }
    }

    /**
     * CHỨC NĂNG: Giữ nguyên payload bố cục đời cũ, không thêm khóa mới rỗng.
     * INPUT: Mẫu chỉ có layout_mode và dữ liệu vỏ thiếu, rỗng hoặc sai kiểu.
     * OUTPUT: Highlights chỉ chứa trường cũ đã tồn tại.
     */
    public function test_legacy_layout_highlights_do_not_gain_empty_keys(): void
    {
        foreach ([[null, null], [' ', []], [false, '']] as [$rawFrame, $ingredientFrame]) {
            $this->ingredient('layout_frame', ['layout_mode' => 'badge'],
                extraRaw: ['environment' => ['frame_style' => $rawFrame]],
                ingredientFields: ['frame_style' => $ingredientFrame],
            );
        }
        $items = $this->runTool(['categories' => ['layout_frame'], 'limit' => 5])['ingredients_by_category']['layout_frame'];
        $this->assertCount(3, $items);
        foreach ($items as $item) {
            $this->assertSame(['layout_mode' => 'badge'], $item['highlights']);
        }
    }

    /** CHỨC NĂNG: Cắt limit sau khi ưu tiên mật độ, giữ bố cục thiếu nhãn. INPUT: Dense, minimal, chưa gắn nhãn. OUTPUT: Dense lên đầu. */
    public function test_density_reorders_before_limit_and_keeps_unlabelled_layouts(): void
    {
        $dense = $this->ingredient('layout_frame', ['text_density' => 'dense']);
        $minimal = $this->ingredient('layout_frame', ['text_density' => 'minimal']);
        $unknown = $this->ingredient('layout_frame', ['layout_mode' => 'centered']);
        $out = $this->runTool(['categories_json' => 'layout_frame', 'text_density' => 'dense', 'limit' => 1]);
        $items = $out['ingredients_by_category']['layout_frame'];
        $this->assertCount(1, $items);
        $this->assertSame($dense->id, $items[0]['ref_id']);
        $this->assertTrue($items[0]['highlights']['text_density_matched']);
        $out = $this->runTool(['categories' => ['layout_frame'], 'text_density' => 'dense', 'limit' => 3]);
        $items = array_column($out['ingredients_by_category']['layout_frame'], null, 'ref_id');
        $this->assertFalse($items[$minimal->id]['highlights']['text_density_matched']);
        $this->assertFalse($items[$unknown->id]['highlights']['text_density_matched']);
    }

    /** CHỨC NĂNG: Tái dùng quy tắc màu cấm trong matcher thật. INPUT: Bảng đỏ và bảng xanh. OUTPUT: Không trả bảng có màu chính cấm. */
    public function test_avoid_colors_rejects_palette_with_forbidden_primary(): void
    {
        $clean = $this->ingredient('color_palette', ['color_roles' => [
            ['role' => 'primary', 'hex' => '#2E7D32', 'ratio' => 0.5], ['role' => 'background', 'hex' => '#FFFFFF', 'ratio' => 0.5],
        ], 'palette_hex' => ['#2E7D32', '#FFFFFF']]);
        $bad = $this->ingredient('color_palette', ['color_roles' => [
            ['role' => 'primary', 'hex' => '#FF0000', 'ratio' => 0.5], ['role' => 'background', 'hex' => '#FFFFFF', 'ratio' => 0.5],
        ], 'palette_hex' => ['#FF0000', '#FFFFFF']]);
        foreach ([['avoid_colors' => ['đỏ']], ['avoid_colors_json' => '["#FF0000"]']] as $args) {
            $out = $this->runTool($args + ['categories' => ['color_palette']]);
            $ids = array_column($out['ingredients_by_category']['color_palette'], 'ref_id');
            $this->assertContains($clean->id, $ids);
            $this->assertNotContains($bad->id, $ids);
        }
    }

    /** CHỨC NĂNG: Kiểm tra lọc an toàn với matcher thật. INPUT: Nguồn thu hồi, riêng tư, stale, cấm tạo ảnh. OUTPUT: Chỉ nguồn còn dùng được. */
    public function test_matcher_excludes_revoked_private_and_stale_references(): void
    {
        $this->ingredient('typography', [], ['status' => VisualReference::STATUS_REVOKED]);
        $this->ingredient('typography', [], ['usage_scope' => 'case_only']);
        $this->ingredient('typography', [], ['usage_scope' => 'reference_only']);
        $this->ingredient('typography', [], [], true);
        $safe = $this->ingredient('typography', ['font_group' => 'serif'], ['allow_image_gen_ref' => false]);
        $out = $this->runTool(['categories' => ['typography'], 'limit' => 5]);
        $this->assertSame([$safe->id], array_column($out['ingredients_by_category']['typography'], 'ref_id'));
        $this->assertFalse($out['ingredients_by_category']['typography'][0]['allow_image_gen']);
    }

    /** CHỨC NĂNG: Giả lập matcher trả nguồn không an toàn để kiểm tra lớp bảo vệ thứ hai. INPUT: Ứng viên cả tốt/xấu. OUTPUT: Hai query metadata cố định. */
    public function test_output_rechecks_permissions_in_a_constant_number_of_queries(): void
    {
        $safe = $this->ingredient('typography', ['font_group' => 'serif'], ['allow_image_gen_ref' => false]);
        $safe2 = $this->ingredient('typography', ['font_group' => 'handwritten']);
        $refs = [$safe, $safe2,
            $this->ingredient('typography', [], ['status' => VisualReference::STATUS_REVOKED]),
            $this->ingredient('typography', [], ['usage_scope' => 'case_only']),
            $this->ingredient('typography', [], [], true),
        ];
        $candidates = array_map(static fn ($ref) => ['reference_id' => $ref->id, 'title' => 'ứng viên', 'section_preview' => []], $refs);
        $candidates[] = ['reference_id' => 999999, 'title' => 'không tồn tại'];
        $mock = Mockery::mock(VisualIngredientMatcherService::class);
        $mock->shouldReceive('matchCandidatesBySection')->once()->andReturn(['typography' => $candidates]);
        $this->app->instance(VisualIngredientMatcherService::class, $mock);
        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            if (str_starts_with(strtolower($query->sql), 'select')) {
                $queries[] = $query->sql;
            }
        });
        $out = $this->runTool(['categories' => ['typography'], 'limit' => 5]);
        $this->assertSame([$safe->id, $safe2->id], array_column($out['ingredients_by_category']['typography'], 'ref_id'));
        $this->assertCount(2, $queries);
        $this->assertFalse($out['ingredients_by_category']['typography'][0]['allow_image_gen']);
    }

    /** CHỨC NĂNG: Không gọi embedding dù cấu hình bật, khôi phục kể cả matcher lỗi. INPUT: Config bật và lỗi giả. OUTPUT: Không có lời gọi model/cấu hình rò rỉ. */
    public function test_search_never_embeds_and_restores_configuration_even_on_failure(): void
    {
        $this->ingredient('typography', ['font_group' => 'serif']);
        config(['visualstyle.embedding.enabled' => true]);
        $embedding = Mockery::mock(VisualStyleEmbeddingService::class)->makePartial();
        $embedding->shouldNotReceive('embedQueryText');
        $embedding->shouldNotReceive('searchTopK');
        $this->app->instance(VisualStyleEmbeddingService::class, $embedding);
        $out = $this->runTool(['categories' => ['typography']]);
        $this->assertSame(1, $out['total_candidates']);
        $this->assertTrue(config('visualstyle.embedding.enabled'));
        Http::assertNothingSent();
        $matcher = Mockery::mock(VisualIngredientMatcherService::class);
        $matcher->shouldReceive('matchCandidatesBySection')->once()->andThrow(new RuntimeException('Lỗi kiểm thử'));
        $this->app->instance(VisualIngredientMatcherService::class, $matcher);
        try {
            $this->runTool();
            $this->fail('Lỗi hạ tầng phải được chuyển đến wrapper SDK.');
        } catch (RuntimeException $e) {
            $this->assertSame('Lỗi kiểm thử', $e->getMessage());
        }
        $this->assertTrue(config('visualstyle.embedding.enabled'));
    }

    /** CHỨC NĂNG: Kiểm tra lỗi, kho rỗng và kẹp limit. INPUT: Payload lỗi/giới hạn. OUTPUT: Lỗi rõ ràng hoặc danh sách rỗng đúng ngăn. */
    public function test_validation_empty_results_and_limit_clamping(): void
    {
        foreach ([['query_text' => ' '], ['query_text' => []], ['categories' => ['full_design']],
            ['categories_json' => '{bad'], ['categories' => ['bad']], ['text_density' => 'bad'],
            ['avoid_colors_json' => '['], ['avoid_colors' => ['xanh']], ['limit' => []], ['limit' => 1.5],
        ] as $args) {
            $out = $this->runTool($args);
            $this->assertFalse($out['ok'], json_encode($args));
            $this->assertNotEmpty($out['error']);
        }
        $out = $this->runTool();
        $this->assertTrue($out['ok']);
        $this->assertSame(0, $out['total_candidates']);
        $this->assertSame(array_fill_keys(array_keys(self::SECTIONS), []), $out['ingredients_by_category']);
        foreach (range(1, 6) as $i) {
            $this->ingredient('typography', ['font_group' => 'serif']);
        }
        foreach ([0 => 1, 99 => 5] as $limit => $count) {
            $out = $this->runTool(['limit' => $limit, 'categories_json' => 'typography,layout_frame']);
            $this->assertSame(['typography', 'layout_frame'], $out['categories']);
            $this->assertCount($count, $out['ingredients_by_category']['typography']);
        }
        $this->assertSame(['typography'], $this->runTool(['categories_json' => '["typography"]'])['categories']);
    }

    /** CHỨC NĂNG: Kiểm tra đăng ký và quyền gọi qua wrapper. INPUT: User giả có/không quyền. OUTPUT: Chặn hoặc thực thi thành công. */
    public function test_registry_schema_and_sdk_authorization(): void
    {
        $registry = app(AgentToolRegistryContract::class);
        $this->assertTrue($registry->has(SearchVisualIngredientsTool::KEY));
        $tool = $registry->get(SearchVisualIngredientsTool::KEY);
        $this->assertInstanceOf(WorkflowCallableToolContract::class, $tool);
        $this->assertSame(WorkflowCallableToolContract::KIND_PHP, $tool->workflowExecutionKind());
        $this->assertSame('visualstyle', $tool->module());
        $this->assertSame('visual.style.view', $tool->requiredPermission());
        $this->assertSame('specific', $tool->toolType());
        $this->assertSame('read', $tool->impactLevel());
        $fields = array_column($tool->workflowFieldsSchema(), null, 'key');
        $this->assertTrue($fields['query_text']['required']);
        $this->assertSame(3, $fields['limit']['default']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('visual.style.view', 'admin');
        foreach ([false, true] as $allowed) {
            $user = User::query()->create(['name' => 'Test công cụ', 'email' => 'ingredients-'.(int) $allowed.'@example.test', 'password' => Hash::make('test-only')]);
            if ($allowed) {
                $user->givePermissionTo('visual.style.view');
            }
            $wrapper = new AuthorizedSdkToolWrapper($tool, new AgentExecutionContext(userId: $user->id), new ToolTraceCollector());
            $out = json_decode((string) $wrapper->handle(new Request(['query_text' => 'chữ thủ công', 'categories_json' => '["typography"]'])), true);
            $this->assertSame($allowed, $out['ok']);
            if (! $allowed) {
                $this->assertSame('permission_denied', $out['error']);
            }
        }
    }
}
