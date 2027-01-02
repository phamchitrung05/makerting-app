<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Container\Container;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiImageRequest;
use Modules\CoreAi\DTOs\AiImageResponse;
use Modules\Media\Actions\StoreGeneratedMediaAction;
use Modules\Media\DTOs\StoreGeneratedMediaDto;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Tests\Concerns\UsesIsolatedMediaDisks;
use Modules\VisualStyle\Models\VisualExplorationPack;
use Modules\VisualStyle\Models\VisualExplorationVariant;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualStyleMix;
use Modules\VisualStyle\Services\Exploration\VisualExplorationGenerationService;
use Modules\VisualStyle\Services\Exploration\VisualExplorationPromptCompiler;
use Modules\VisualStyle\Services\Exploration\VisualExplorationReferenceImageCollector;
use Modules\VisualStyle\Services\Exploration\VisualPromptSectionFormatter;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử prompt năm khối và ảnh tham chiếu có vai trò.
 * CÁC HÀM/METHOD TRONG FILE:
 * - setUp()/tearDown(): cô lập Media và cấu hình test.
 * - test_compact_five_blocks_keep_layout_color_roles_and_exact_text(): brief thực tế.
 * - test_geometric_ratio_lock_handles_matched_vertical_and_horizontal_formats(): khóa tỷ lệ hai chiều.
 * - test_geometric_ratio_lock_uses_strict_threshold(): kiểm tra biên lệch 1.25 lần.
 * - test_geometric_ratio_lock_skips_invalid_inputs_and_product_photos(): bỏ qua dữ liệu lỗi/ảnh sản phẩm.
 * - test_layout_map_translates_l_shape_and_preserves_long_zone_plan(): giữ đủ bố trí ruột.
 * - test_layout_pattern_directives_use_catalog_and_file_fallback(): dịch đủ 17 mã và fallback config.
 * - test_layout_patterns_work_without_laravel_config_binding(): dùng formatter trong kiểm thử cô lập.
 * - test_layout_and_color_blocks_keep_separate_length_limits(): trần riêng 1000/650 ký tự.
 * - test_scrubbing_applies_to_nested_layout_and_color_roles(): lọc nội dung mẫu.
 * - test_large_dna_preserves_required_blocks_within_hard_limit(): ưu tiên ngân sách.
 * - test_oversized_required_content_is_rejected_without_truncating_exact_text(): lỗi quá dài.
 * - test_legacy_palette_empty_brief_and_product_photo_remain_supported(): tương thích cũ.
 * - test_collector_roles_reach_gateway_as_plain_images_and_numbered_instructions(): tích hợp.
 * - test_layout_density_mismatch_skips_only_layout_references(): mật độ chữ hai chiều.
 * - test_roles_keep_permission_crop_deduplication_and_image_limit_rules(): lọc ảnh lỗi.
 * - promptPayload()/createVariant()/createReference()/pngBinary(): fixture tổng hợp.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT: dữ liệu giả. OUTPUT: assertions; DB test và Media cô lập, gateway giả lập.
 * =====================================================================
 */
class VisualExplorationPromptAndRefRoleTest extends TestCase
{
    use RefreshDatabase;
    use UsesIsolatedMediaDisks;

    /** CHỨC NĂNG: Cô lập môi trường. INPUT: không. OUTPUT: cấu hình và ổ đĩa test. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpIsolatedMediaDisks();
        config(['queue.default' => 'sync', 'visualstyle.exploration.max_reference_images' => 3]);
    }

    /** CHỨC NĂNG: Dọn fixture. INPUT: không. OUTPUT: giải phóng ổ đĩa test. */
    protected function tearDown(): void
    {
        $this->tearDownIsolatedMediaDisks();
        parent::tearDown();
    }

    /** CHỨC NĂNG: Kiểm tra năm khối cô đọng. INPUT: tem nước ép 7x4cm. OUTPUT: assertions. */
    public function test_compact_five_blocks_keep_layout_color_roles_and_exact_text(): void
    {
        $prompt = app(VisualExplorationPromptCompiler::class)->compile($this->promptPayload(), 'Tem nước ép 7×4cm, rõ tên sản phẩm.', '7:4')['prompt'];

        foreach (['FORMAT & PRINT:', 'DESIGN TYPE:', 'flat 2D print artwork', 'EXACT TEXT TO RENDER',
            'LAYOUT MAP:', 'COLOR ROLES:', 'ART STYLE & SURFACE:', 'MUST KEEP:',
            'product name > hero artwork > brand > hotline', 'focal role: product name',
            'text density: moderate', 'image text relation: separate zones',
            'background: #FFF8E7 (70%)', 'primary: #2E7D32 (22%)', 'text: #1B3B1E (8%)',
            'width: 70 mm', 'height: 40 mm', 'nét đôi cách đều',
            '- brand name: "Vườn Nắng"', '- phone: "0909123456"',
            "DESIGN DETAILS (for guidance, do not print):\n- subject: cam tươi",
        ] as $expected) {
            $this->assertStringContainsString($expected, $prompt);
        }
        foreach (['#FFF8E7', '#2E7D32', '#1B3B1E'] as $hex) {
            $this->assertSame(1, substr_count($prompt, $hex));
        }
        $this->assertLessThanOrEqual(2500, mb_strlen($prompt, 'UTF-8'));
        $this->assertStringNotContainsString('Trà Hoàng Kim', $prompt);
        $this->assertStringNotContainsString('0988777666', $prompt);
    }

    /**
     * CHỨC NĂNG: Khóa tỷ lệ hình học tổng quát trong FORMAT & PRINT khi lệch canvas.
     * INPUT: Khổ khớp 70×40, siêu dọc 35×120 và siêu ngang 200×30 cùng tỷ lệ canvas.
     * OUTPUT: Chỉ thêm lề trắng và lệnh chống kéo giãn đúng chiều khi cần.
     */
    public function test_geometric_ratio_lock_handles_matched_vertical_and_horizontal_formats(): void
    {
        $cases = [
            [70, 40, '7:4', null, null, null],
            [35, 120, '9:16', '1:3.42857 slender vertical proportion', 'left and right', 'do NOT stretch horizontally or widen to fill the frame'],
            [200, 30, '16:9', '6.66667:1 wide horizontal proportion', 'top and bottom', 'do NOT stretch vertically to fill the frame'],
        ];
        foreach ($cases as [$width, $height, $ratio, $proportion, $margins, $noStretch]) {
            $payload = $this->promptPayload();
            $payload['print_profile'] = ['width_mm' => $width, 'height_mm' => $height];
            $prompt = app(VisualExplorationPromptCompiler::class)->compile($payload, '', $ratio)['prompt'];
            $this->assertSame(1, preg_match('/\AFORMAT & PRINT:\n(.*?)(?:\n\n|$)/s', $prompt, $format));
            if ($proportion === null) {
                $this->assertStringNotContainsString('GEOMETRIC RATIO LOCK:', $prompt);
                $this->assertStringNotContainsString('wide clean white margins', $prompt);
                continue;
            }
            foreach (['GEOMETRIC RATIO LOCK:', $width.'×'.$height.' mm', $proportion,
                'centered on the canvas', 'wide clean white margins on '.$margins, $noStretch,
            ] as $instruction) {
                $this->assertStringContainsString($instruction, $format[1]);
            }
            $otherMargins = $margins === 'left and right' ? 'top and bottom' : 'left and right';
            $this->assertStringNotContainsString('wide clean white margins on '.$otherMargins, $prompt);
        }
    }

    /**
     * CHỨC NĂNG: Chỉ kích hoạt khóa khi độ lệch lớn hơn 1.25 lần.
     * INPUT: Khổ in ở dưới, đúng và vượt ngưỡng theo cả hai chiều.
     * OUTPUT: Không khóa tại biên; khóa khi vượt biên dù chỉ một phần nhỏ.
     */
    public function test_geometric_ratio_lock_uses_strict_threshold(): void
    {
        foreach ([[90, false], [110, false], [80, false], [125, false], [79.9, true], [125.1, true]] as [$width, $locked]) {
            $payload = ['design_type' => 'print_label', 'print_profile' => ['width_mm' => $width, 'height_mm' => 100]];
            $prompt = app(VisualExplorationPromptCompiler::class)->compile($payload, '', '1:1')['prompt'];
            $this->assertSame($locked, str_contains($prompt, 'GEOMETRIC RATIO LOCK:'), 'Khổ '.$width.'×100');
        }
    }

    /**
     * CHỨC NĂNG: Bỏ qua khóa hình học khi đầu vào không hợp lệ hoặc là ảnh sản phẩm.
     * INPUT: Khổ thiếu/sai kiểu/không hữu hạn, tỷ lệ canvas lỗi và số thập phân dạng chuỗi hợp lệ.
     * OUTPUT: Không chèn khóa cho ca lỗi; vẫn xử lý được số thực dương và khoảng trắng.
     */
    public function test_geometric_ratio_lock_skips_invalid_inputs_and_product_photos(): void
    {
        $compiler = app(VisualExplorationPromptCompiler::class);
        $validProfile = ['width_mm' => 35, 'height_mm' => 120];
        $invalidProfiles = [null, '35×120', [], ['width_mm' => 35], ['height_mm' => 120]];
        foreach (['width_mm', 'height_mm'] as $key) {
            foreach ([0, -1, 'abc', true, [], INF, NAN, '1e999'] as $value) {
                $invalidProfiles[] = array_replace($validProfile, [$key => $value]);
            }
        }
        foreach ($invalidProfiles as $profile) {
            $prompt = $compiler->compile(['design_type' => 'print_label', 'print_profile' => $profile], '', '9:16')['prompt'];
            $this->assertStringNotContainsString('GEOMETRIC RATIO LOCK:', $prompt);
        }
        foreach (['', '9/16', '0:16', '9:0', '-9:16', '9:16:1', 'x:16', '1e999:16'] as $ratio) {
            $prompt = $compiler->compile(['design_type' => 'print_label', 'print_profile' => $validProfile], '', $ratio)['prompt'];
            $this->assertStringNotContainsString('GEOMETRIC RATIO LOCK:', $prompt);
        }
        $photo = $compiler->compile(['design_type' => 'product_photo', 'print_profile' => $validProfile], '', '9:16')['prompt'];
        $this->assertStringNotContainsString('GEOMETRIC RATIO LOCK:', $photo);
        $this->assertStringNotContainsString('wide clean white margins', $photo);
        $decimal = $compiler->compile(['design_type' => 'print_label', 'print_profile' => [
            'width_mm' => '35.5', 'height_mm' => '120.25',
        ]], '', ' 9.0 : 16.0 ')['prompt'];
        $this->assertStringContainsString('35.5×120.25 mm', $decimal);
        $this->assertStringContainsString('wide clean white margins on left and right', $decimal);
    }

    /**
     * CHỨC NĂNG: Dịch bố cục chữ L và giữ nguyên kế hoạch ruột vượt trần cũ 650 ký tự.
     * INPUT: Mã C12 và zone_plan đủ bốn ý, dài 460 hoặc 500 ký tự UTF-8.
     * OUTPUT: LAYOUT MAP chứa chỉ dẫn L-shaped và toàn bộ zone_plan, không vượt 1000 ký tự.
     */
    public function test_layout_map_translates_l_shape_and_preserves_long_zone_plan(): void
    {
        $zonePlan = 'Hình chính chiếm 40% diện tích, brand 10% ở đầu theo hàng ngang, product name 25% giữa bên trái xếp dọc, slogan 10% uốn cong sát hình và info 5% chia hai cột ở chân. '
            .'Cỡ chữ chính lớn gấp 2,2 lần chữ phụ và 3,3 lần thông tin liên hệ, giữ cùng trục đọc từ trên xuống. '
            .'Nền phủ liền nối các khối, không kẻ viền đóng hộp cứng; chi tiết overlapping nhẹ với hình, chữ ôm contour và 10% khoảng thở nằm quanh tiêu đề, giữa các cụm chữ để dấu tiếng Việt luôn thoáng, rõ.';
        $this->assertSame(460, mb_strlen($zonePlan, 'UTF-8'));
        foreach ([460, 500] as $length) {
            $plan = $zonePlan.str_repeat('đ', $length - 460);
            $payload = $this->promptPayload();
            $payload['dna']['composition'] = [
                'layout_mode' => 'asymmetric', 'primary_pattern' => 'C12', 'focal_role' => 'product_name',
                'hierarchy' => ['product_name', 'hero_artwork', 'brand', 'info'], 'text_density' => 'moderate',
                'image_text_relation' => 'separate_zones', 'zone_plan' => $plan,
            ];
            $prompt = app(VisualExplorationPromptCompiler::class)->compile($payload, '', '7:4')['prompt'];
            $this->assertSame(1, preg_match('/LAYOUT MAP: [^\n]+/u', $prompt, $layout));
            $this->assertStringContainsString('primary pattern: C12 (L-shaped text framing along one vertical edge and bottom bar, leaving an open inner area for hero artwork)', $layout[0]);
            $this->assertStringEndsWith('zone plan: '.$plan, $layout[0]);
            $this->assertGreaterThan(650, mb_strlen($layout[0], 'UTF-8'));
            $this->assertLessThanOrEqual(1000, mb_strlen($layout[0], 'UTF-8'));
        }
    }

    /**
     * CHỨC NĂNG: Dịch đủ 17 mã cho cấu trúc chính/phụ và đọc file khi config chưa nạp.
     * INPUT: Danh mục đã nạp hoặc null; mã hợp lệ, không biết và giá trị rỗng.
     * OUTPUT: Chỉ dẫn tiếng Anh đúng danh mục; mã lạ giữ nguyên, null không tạo khóa rỗng.
     */
    public function test_layout_pattern_directives_use_catalog_and_file_fallback(): void
    {
        $formatter = app(VisualPromptSectionFormatter::class);
        $catalog = config('visualstyle.composition_patterns');
        foreach ([$catalog, null] as $configured) {
            config(['visualstyle.composition_patterns' => $configured]);
            foreach ($catalog as $code => $pattern) {
                $block = $formatter->buildLayoutMapBlock(['primary_pattern' => $code, 'secondary_pattern' => $code], []);
                foreach (['primary pattern', 'secondary pattern'] as $key) {
                    $this->assertStringContainsString($key.': '.$code.' ('.$pattern['prompt_directive'].')', $block);
                }
            }
        }
        config(['visualstyle.composition_patterns' => ['C12' => ['prompt_directive' => 'custom spatial instruction']]]);
        $this->assertSame('LAYOUT MAP: primary pattern: C12 (custom spatial instruction)', $formatter->buildLayoutMapBlock(['primary_pattern' => 'C12'], []));
        $this->assertSame('LAYOUT MAP: primary pattern: C99', $formatter->buildLayoutMapBlock(['primary_pattern' => 'C99', 'secondary_pattern' => null], []));
        $this->assertNull($formatter->buildLayoutMapBlock(['primary_pattern' => null, 'secondary_pattern' => null], []));
    }

    /**
     * CHỨC NĂNG: Đọc danh mục dự phòng khi container chưa có binding config.
     * INPUT: Formatter đã khởi tạo, container trống như trong kiểm thử đơn vị cô lập.
     * OUTPUT: Mã C12 vẫn được dịch đúng; khôi phục container sau kiểm thử.
     */
    public function test_layout_patterns_work_without_laravel_config_binding(): void
    {
        $formatter = app(VisualPromptSectionFormatter::class);
        $container = Container::getInstance();
        try {
            Container::setInstance(new Container());
            $block = $formatter->buildLayoutMapBlock(['primary_pattern' => 'C12'], []);
            $this->assertStringContainsString('primary pattern: C12 (L-shaped text framing', $block);
        } finally {
            Container::setInstance($container);
        }
    }

    /**
     * CHỨC NĂNG: Nới riêng LAYOUT MAP, giữ nguyên giới hạn COLOR ROLES.
     * INPUT: Hai khối có nội dung UTF-8 vượt trần.
     * OUTPUT: Bố cục tối đa 1000 ký tự, màu tối đa 650 ký tự, có dấu cắt chuỗi.
     */
    public function test_layout_and_color_blocks_keep_separate_length_limits(): void
    {
        $formatter = app(VisualPromptSectionFormatter::class);
        $longText = str_repeat('ế', 1200);
        foreach ([1000 => $formatter->buildLayoutMapBlock(['zone_plan' => $longText], []),
            650 => $formatter->buildColorRolesBlock(['tone' => $longText], []),
        ] as $limit => $block) {
            $this->assertSame($limit, mb_strlen($block, 'UTF-8'));
            $this->assertStringEndsWith('...', $block);
            $this->assertTrue(mb_check_encoding($block, 'UTF-8'));
        }
    }

    /** CHỨC NĂNG: Chặn tên mẫu trong dữ liệu lồng. INPUT: DNA nhiễm tên/SĐT/URL. OUTPUT: assertions. */
    public function test_scrubbing_applies_to_nested_layout_and_color_roles(): void
    {
        $payload = $this->promptPayload();
        $payload['dna']['composition']['hierarchy'] = ['product_name', 'Trà_Hoàng_Kim', 'hotline'];
        $payload['dna']['composition']['zone_plan'] = ['top' => 'Trà Hoàng Kim', 'bottom' => '0988777666 https://old.test'];
        $payload['dna']['composition']['notes'] = 'khung cong Trà Hoàng Kim';
        $payload['dna']['color_mood']['color_roles'][] = ['role' => 'accent Trà Hoàng Kim', 'hex' => '#EEAA11'];
        $payload['dna']['color_mood']['tone'] = 'ấm old@example.test';
        $payload['dna']['color_mood']['warnings'] = 'bí mật nội bộ';
        $compiled = app(VisualExplorationPromptCompiler::class)->compile($payload, '', '7:4');

        foreach (['Trà Hoàng Kim', 'Trà_Hoàng_Kim', '0988777666', 'old.test', 'old@example.test', 'bí mật nội bộ'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $compiled['prompt']);
            $this->assertStringNotContainsString($forbidden, $compiled['negative_prompt']);
        }
        $this->assertStringContainsString('product name > hotline', $compiled['prompt']);
        $this->assertStringContainsString('accent: #EEAA11', $compiled['prompt']);
        $this->assertStringContainsString('- phone: "0909123456"', $compiled['prompt']);
    }

    /** CHỨC NĂNG: Giữ khối ưu tiên khi DNA lớn. INPUT: DNA và hướng dẫn in dài. OUTPUT: assertions. */
    public function test_large_dna_preserves_required_blocks_within_hard_limit(): void
    {
        $payload = $this->promptPayload();
        for ($i = 0; $i < 20; $i++) {
            $payload['dna']['section_' . $i] = ['detail' => str_repeat('hoa văn tinh tế ', 100)];
        }
        $compiler = app(VisualExplorationPromptCompiler::class);
        $baseline = $compiler->compile($this->promptPayload(), 'Yêu cầu phải giữ nguyên.', '7:4')['prompt'];
        foreach ([false, true] as $hugePrint) {
            if ($hugePrint) {
                $payload['print_profile']['notes'] = str_repeat('giấy mỹ thuật ', 900);
                $payload['subject_rules']['preserve'] = str_repeat('giữ đường viền ', 900);
            }
            $prompt = $compiler->compile($payload, 'Yêu cầu phải giữ nguyên.', '7:4')['prompt'];
            $this->assertLessThanOrEqual(6000, mb_strlen($prompt, 'UTF-8'));
            foreach (['Yêu cầu phải giữ nguyên.', '- brand name: "Vườn Nắng"', '- phone: "0909123456"', '- subject: cam tươi'] as $text) {
                $this->assertStringContainsString($text, $prompt);
            }
            foreach (['LAYOUT MAP:', 'COLOR ROLES:'] as $header) {
                preg_match('/' . preg_quote($header, '/') . '[^\n]+/u', $baseline, $match);
                $this->assertStringContainsString($match[0], $prompt);
            }
        }
    }

    /** CHỨC NĂNG: Không âm thầm cắt chữ in. INPUT: chữ in quá 6000 ký tự. OUTPUT: lỗi rõ ràng. */
    public function test_oversized_required_content_is_rejected_without_truncating_exact_text(): void
    {
        $payload = $this->promptPayload();
        $payload['customer_brief']['extra_texts'] = [str_repeat('Nội dung có dấu ', 500)];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Nội dung bắt buộc vượt 6000 ký tự');
        app(VisualExplorationPromptCompiler::class)->compile($payload, '', '7:4');
    }

    /** CHỨC NĂNG: Giữ fallback cũ. INPUT: palette không role, brief rỗng, ảnh sản phẩm. OUTPUT: assertions. */
    public function test_legacy_palette_empty_brief_and_product_photo_remain_supported(): void
    {
        $payload = ['design_type' => 'product_photo', 'dna' => [
            'composition' => ['framing' => 'arched_frame'],
            'color_mood' => ['palette_hex' => ['#F5EBD2', '#6B4C35'], 'background_color' => '#FFFFFF'],
        ]];
        $prompt = app(VisualExplorationPromptCompiler::class)->compile($payload, '', '3:4')['prompt'];
        $this->assertStringContainsString('DESIGN TYPE: product photo. Aspect ratio: 3:4.', $prompt);
        $this->assertStringContainsString('palette: #F5EBD2, #6B4C35', $prompt);
        $this->assertStringContainsString('background: #FFFFFF', $prompt);
        $this->assertStringContainsString('arched frame', $prompt);
        $this->assertStringNotContainsString('CUSTOMER REQUEST', $prompt);
        $this->assertStringNotContainsString('flat 2D print artwork', $prompt);
    }

    /** CHỨC NĂNG: Kiểm tra hợp đồng ảnh và chỉ dẫn từng ảnh qua gateway giả. INPUT: 2 ảnh. OUTPUT: assertions. */
    public function test_collector_roles_reach_gateway_as_plain_images_and_numbered_instructions(): void
    {
        $type = $this->createReference('typography');
        $texture = $this->createReference('full_design');
        $variant = $this->createVariant(['typography' => "ref:$type->id", 'decoration' => "ref:$texture->id"]);
        $collector = app(VisualExplorationReferenceImageCollector::class);
        $refs = $collector->collectWithRoles($variant);
        $this->assertSame(['typography_style', 'style_texture'], array_column($refs, 'role'));
        $this->assertSame(['typography', 'decoration'], array_column($refs, 'section'));
        $plain = $collector->collect($variant);
        foreach ($plain as $image) {
            $this->assertSame(['mime', 'data'], array_keys($image));
        }
        $captured = [];
        $this->mock(CoreAiGatewayContract::class)->shouldReceive('generateImage')->twice()
            ->andReturnUsing(function (AiImageRequest $request) use (&$captured): AiImageResponse {
                $captured[] = $request;

                return new AiImageResponse(images: [['mime' => 'image/png', 'data' => $this->pngBinary()]]);
            });
        $service = app(VisualExplorationGenerationService::class);
        $service->requestGeneration($variant->pack);
        $emptyVariant = $this->createVariant([]);
        $service->requestGeneration($emptyVariant->pack);

        $this->assertCount(2, $captured);
        $this->assertSame($plain, $captured[0]->referenceImages);
        $this->assertStringContainsString('ATTACHED IMAGES: style references only.', $captured[0]->prompt);
        foreach ($refs as $index => $ref) {
            $this->assertStringContainsString(sprintf('Image %d [%s]: %s', $index + 1, $ref['role'], $ref['instruction']), $captured[0]->prompt);
        }
        $this->assertSame([], $captured[1]->referenceImages);
        $this->assertSame($emptyVariant->compiled_prompt_text, $captured[1]->prompt);
    }

    /** CHỨC NĂNG: Kiểm tra lệch mật độ hai chiều và nguồn brief. INPUT: các tình huống. OUTPUT: assertions. */
    public function test_layout_density_mismatch_skips_only_layout_references(): void
    {
        $layout = $this->createReference('layout_frame');
        $type = $this->createReference('typography');
        $analysis = $layout->analyses()->create(['raw_dna_json' => ['composition' => ['text_density' => 'minimal']]]);
        $short = ['brand_name' => 'Vườn Nắng', 'product_name' => 'Nước cam'];
        $long = $short + ['slogan' => 'Tươi mỗi ngày', 'phone' => '0909123456', 'address' => 'Địa chỉ thử nghiệm'];
        $variant = $this->createVariant(['composition' => "ref:$layout->id", 'typography' => "ref:$type->id"], $long);
        $collector = app(VisualExplorationReferenceImageCollector::class);
        config(['visualstyle.exploration.max_reference_images' => 1]);
        $this->assertSame(['typography_style'], array_column($collector->collectWithRoles($variant), 'role'));

        config(['visualstyle.exploration.max_reference_images' => 3]);
        $variant->pack->update(['brief_json' => $short]);
        $this->assertSame(['layout_structure', 'typography_style'], array_column($collector->collectWithRoles($variant), 'role'));
        $variant->setRelation('mix', new VisualStyleMix(['brief_json' => $short, 'resolved_dna_json' => ['composition' => ['text_density' => 'dense']]]));
        $this->assertSame(['typography_style'], array_column($collector->collectWithRoles($variant), 'role'));

        // DNA riêng ưu tiên hơn raw DNA; mẫu dense phải bị bỏ khi yêu cầu minimal.
        $analysis->update(['ingredient_dna_json' => ['fields' => ['text_density' => 'dense']]]);
        $variant->mix->resolved_dna_json = ['composition' => ['text_density' => 'minimal']];
        $this->assertSame(['typography_style'], array_column($collector->collectWithRoles($variant), 'role'));

        $analysis->update(['ingredient_dna_json' => null]);
        $variant->mix->resolved_dna_json = [];
        foreach ([['extra_texts' => ['Dòng ba', ' ', 'Dòng bốn']], ['slogan' => "Dòng ba\n\nDòng bốn"]] as $extra) {
            $variant->mix->brief_json = $short + $extra;
            $this->assertSame(['typography_style'], array_column($collector->collectWithRoles($variant), 'role'));
        }
        // Hướng dẫn không phải chữ in; mix ít chữ được ưu tiên hơn pack nhiều chữ.
        $variant->pack->update(['brief_json' => $long]);
        $variant->mix->brief_json = $short + ['subject' => 'cam', 'notes' => 'nhiều hướng dẫn', 'extra_texts' => [false, [], ' ']];
        $this->assertSame(['layout_structure', 'typography_style'], array_column($collector->collectWithRoles($variant), 'role'));
        $analysis->delete();
        $variant->setRelation('mix', null);
        $this->assertCount(2, $collector->collectWithRoles($variant));
    }

    /** CHỨC NĂNG: Giữ lọc quyền/crop/trùng/giới hạn. INPUT: ảnh hợp lệ và ảnh lỗi. OUTPUT: assertions. */
    public function test_roles_keep_permission_crop_deduplication_and_image_limit_rules(): void
    {
        $denied = $this->createReference('typography', ['allow_image_gen_ref' => false]);
        $badCrop = $this->createReference('full_design', ['crop_rect_json' => ['x' => 0, 'y' => 0, 'w' => 0.5, 'h' => 0.5]]);
        $layout = $this->createReference('layout_frame');
        $type = $this->createReference('typography');
        $duplicate = VisualReference::create([
            'media_asset_id' => $type->media_asset_id, 'allow_image_gen_ref' => true, 'status' => VisualReference::STATUS_READY,
        ]);
        $variant = $this->createVariant([
            'typography' => "ref:$denied->id", 'decoration' => "ref:$badCrop->id", 'environment' => "ref:$layout->id",
            'illustration' => "ref:$type->id", 'lighting' => "ref:$duplicate->id",
        ]);
        $collector = app(VisualExplorationReferenceImageCollector::class);
        $this->assertSame(['layout_structure', 'typography_style'], array_column($collector->collectWithRoles($variant), 'role'));
        config(['visualstyle.exploration.max_reference_images' => 1]);
        $this->assertCount(1, $collector->collectWithRoles($variant));
        config(['visualstyle.exploration.max_reference_images' => 0]);
        $this->assertSame([], $collector->collect($variant));
    }

    /** CHỨC NĂNG: Tạo brief chuẩn. INPUT: không. OUTPUT: payload tem nước ép tổng hợp. */
    private function promptPayload(): array
    {
        return [
            'design_type' => 'print_label',
            'dna' => [
                'composition' => [
                    'layout_mode' => 'vertical_stack', 'focal_role' => 'product_name',
                    'hierarchy' => ['product_name', 'hero_artwork', 'brand', 'hotline'],
                    'text_density' => 'moderate', 'image_text_relation' => 'separate_zones',
                    'title_position' => 'top', 'subject_position' => 'center', 'info_position' => 'bottom',
                    'zone_plan' => ['top' => 'tên sản phẩm', 'middle' => 'minh họa cam', 'bottom' => 'liên hệ'],
                    'negative_space' => 'thoáng quanh chữ', 'framing' => 'nét đôi cách đều',
                ],
                'color_mood' => [
                    'color_roles' => [
                        ['role' => 'background', 'hex' => '#FFF8E7', 'ratio' => 0.70],
                        ['role' => 'primary', 'hex' => '#2E7D32', 'ratio' => 0.22],
                        ['role' => 'text', 'hex' => '#1B3B1E', 'ratio' => 8],
                        ['role' => 'accent', 'hex' => '#FF9900'],
                    ],
                    'background_color' => '#FFF8E7', 'palette_hex' => ['#FFF8E7', '#2E7D32', '#1B3B1E'], 'contrast' => 'clear',
                    'dominant_color' => '#FFF8E7', 'tone' => 'warm #2E7D32',
                ],
                'typography' => ['style' => 'rounded_sans', 'weight' => 'bold'],
                'environment' => ['material' => 'vân giấy gân nhẹ', 'texture' => 'kraft', 'strength' => 'strong'],
            ],
            'print_profile' => ['width_mm' => 70, 'height_mm' => 40, 'bleed_mm' => 2],
            'customer_brief' => ['brand_name' => 'Vườn Nắng', 'product_name' => 'Nước cam', 'phone' => '0909123456', 'subject' => 'cam tươi'],
            'subject_rules' => ['preserve' => ['đường viền sạch'], 'forbidden' => ['logo Trà Hoàng Kim']],
            'do_not_copy_from_samples' => ['Trà Hoàng Kim', '0988777666'],
        ];
    }

    /** CHỨC NĂNG: Tạo biến thể có pack. INPUT: nguồn DNA, brief. OUTPUT: variant được lưu DB test. */
    private function createVariant(array $sources, array $brief = []): VisualExplorationVariant
    {
        $pack = VisualExplorationPack::create([
            'case_id' => 'phase3-' . uniqid(), 'design_type' => 'sticker', 'brief_json' => $brief,
            'brief_text' => 'Tem thử nghiệm', 'variant_count' => 1, 'aspect_ratio' => '7:4',
        ]);

        return VisualExplorationVariant::create([
            'pack_id' => $pack->id, 'slot_code' => 'A', 'label' => 'Phương án A', 'angle_key' => 'best_fit',
            'branch_case_id' => VisualExplorationVariant::makeBranchCaseId($pack->case_id, $pack->id, 'A'),
            'compiled_prompt_text' => 'Prompt mới đã biên dịch.', 'dna_sources_json' => $sources,
        ]);
    }

    /** CHỨC NĂNG: Lưu ảnh giả qua Media. INPUT: ngăn, ghi đè. OUTPUT: reference trong DB test. */
    private function createReference(string $category, array $overrides = []): VisualReference
    {
        $asset = app(StoreGeneratedMediaAction::class)->executeContent($this->pngBinary(), new StoreGeneratedMediaDto(
            tmpPath: '', kind: MediaAsset::KIND_IMAGE, title: 'Phase 3 test', folder: 'visual-refs',
            visibility: MediaAsset::VISIBILITY_PUBLIC, mime: 'image/png', dedupe: false,
        ));

        return VisualReference::create(array_merge([
            'media_asset_id' => $asset->id, 'ingredient_category' => $category,
            'allow_image_gen_ref' => true, 'status' => VisualReference::STATUS_READY,
        ], $overrides));
    }

    /** CHỨC NĂNG: Tạo PNG nhỏ. INPUT: không. OUTPUT: binary ảnh tổng hợp, không HTTP. */
    private function pngBinary(): string
    {
        $image = imagecreatetruecolor(16, 12);
        imagefill($image, 0, 0, imagecolorallocate($image, 40, 160, 90));
        ob_start();
        imagepng($image);
        $binary = (string) ob_get_clean();
        imagedestroy($image);

        return $binary;
    }
}
