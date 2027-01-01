<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Tools\Request;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Tools\AuthorizedSdkToolWrapper;
use Modules\AiAgentStudio\Tools\ToolTraceCollector;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Identity\Models\User;
use Modules\VisualStyle\Ai\Tools\SuggestColorHarmonyTool;
use Modules\VisualStyle\DTOs\VisualColorIntentDto;
use Modules\VisualStyle\DTOs\VisualStyleMixRequestDto;
use Modules\VisualStyle\Enums\VisualColorHarmony;
use Modules\VisualStyle\Services\Harmony\VisualOklchConverter;
use Modules\VisualStyle\Services\Imaging\VisualColorMetrics;
use Modules\VisualStyle\Services\Mixing\VisualStyleMixResolverService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử phối màu 0-token, DTO, resolver và quyền SDK.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - setUp(), runTool(): chuẩn bị và gọi tool bằng dữ liệu kiểm thử.
 * - test_two_anchors_produce_nine_options_and_resolve_mix(): nối với resolver thật.
 * - test_single_anchor_handles_every_harmony_including_neutrals(): kiểm tra màu đồng hành.
 * - test_lock_modes_preserve_originals_and_cap_generated_accents(): giữ màu gốc và giới hạn nhấn.
 * - test_five_anchors_survive_dto_limit(): không mất màu do giới hạn DTO.
 * - test_dark_background_and_light_text_are_distinct_and_accessible(): WCAG nền tối.
 * - test_avoid_hex_and_vietnamese_names_filter_accents_and_warn_for_anchors(): tránh màu.
 * - test_invalid_inputs_return_errors_and_aliases_are_normalized(): validation và alias.
 * - test_registry_metadata_and_sdk_authorization(): registry, Workflow và RBAC.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Fixture SQLite bộ nhớ → assertion, không gọi HTTP thật.
 * =====================================================================
 */
class SuggestColorHarmonyToolTest extends TestCase
{
    use RefreshDatabase;

    /** CHỨC NĂNG: Chặn HTTP ngoài. INPUT: Không. OUTPUT: Môi trường test an toàn. */
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /** CHỨC NĂNG: Gọi tool thật. INPUT: Args kiểm thử. OUTPUT: JSON đã giải mã. */
    private function runTool(array $args = []): array
    {
        return json_decode((new SuggestColorHarmonyTool())->execute($args), true, 512, JSON_THROW_ON_ERROR);
    }

    /** CHỨC NĂNG: Kiểm tra chín phương án và khả năng phối trộn. INPUT: Hai màu thương hiệu. OUTPUT: Assertion DTO/WCAG/resolver. */
    public function test_two_anchors_produce_nine_options_and_resolve_mix(): void
    {
        $out = $this->runTool(['anchor_hexes_json' => '["#2E7D32", "#F57C00"]']);
        $this->assertTrue($out['ok']);
        $this->assertSame(['#2E7D32', '#F57C00'], $out['mains']);
        $this->assertFalse($out['single_anchor_derived_secondary']);
        $this->assertCount(9, $out['options']);
        $this->assertSame(array_column(VisualColorHarmony::cases(), 'value'), array_column($out['options'], 'key'));
        $this->assertSame($out['detected'], $out['selected_harmony']);
        $metrics = app(VisualColorMetrics::class);
        foreach ($out['options'] as $option) {
            $roles = array_column($option['colors'], 'hex', 'role');
            $this->assertGreaterThanOrEqual(4.5, $option['wcag_contrast_ratio']);
            $this->assertEquals($metrics->contrastRatio($roles['text'], $roles['background']), $option['wcag_contrast_ratio']);
            $this->assertTrue($option['wcag_aa_passed']);
            $this->assertEqualsWithDelta(1.0, array_sum(array_column($option['colors'], 'ratio')), 1e-8);
        }
        $intent = VisualColorIntentDto::fromArray($out['recommended_color_intent'], 'ai');
        $this->assertSame($intent->toArray(), $out['recommended_color_intent']);
        $this->assertSame('ai', $intent->source);
        $this->assertSame('#2E7D32', $intent->hex('primary'));
        $mix = app(VisualStyleMixResolverService::class)->resolve(new VisualStyleMixRequestDto(
            caseId: 'test-harmony-tool', designType: 'print_label',
            overrides: ['color_intent' => $intent->toArray()], persist: false, ignorePreviousMix: true,
        ));
        $roles = array_column($mix->resolvedDna['color_mood']['color_roles'], 'hex', 'role');
        $this->assertSame($intent->hex('primary'), $roles['primary']);
        $this->assertSame($intent->hex('background'), $roles['background']);
        $this->assertGreaterThanOrEqual(4.5, $metrics->contrastRatio($roles['text'], $roles['background']));
        Http::assertNothingSent();
    }

    /** CHỨC NĂNG: Không sinh cặp trùng màu ở các biên sRGB. INPUT: Một màu và chín kiểu phối. OUTPUT: Assertion cặp khác nhau, WCAG. */
    public function test_single_anchor_handles_every_harmony_including_neutrals(): void
    {
        foreach (['#2E7D32', '#000000', '#FFFFFF', '#808080'] as $hex) {
            foreach (VisualColorHarmony::cases() as $type) {
                $out = $this->runTool(['anchor_hexes' => [$hex], 'harmony_type' => $type->value]);
                $this->assertTrue($out['ok'], json_encode($out));
                $this->assertTrue($out['single_anchor_derived_secondary']);
                $this->assertNotSame(...$out['mains']);
                $this->assertSame($type->value, $out['selected_harmony']);
                $this->assertCount(1, $out['options']);
                $this->assertTrue($out['wcag_aa_passed']);
                $this->assertGreaterThanOrEqual(4.5, $out['wcag_contrast_ratio']);
            }
        }
        $default = $this->runTool(['anchor_hexes' => ['#2E7D32']]);
        $this->assertSame('monochromatic', $default['selected_harmony']);
        $this->assertCount(9, $default['options']);
    }

    /** CHỨC NĂNG: Phân biệt nhấn gốc với nhấn sinh thêm. INPUT: Ba màu, ba khóa. OUTPUT: Số nhấn mới 0/1/3 và giữ màu gốc. */
    public function test_lock_modes_preserve_originals_and_cap_generated_accents(): void
    {
        $anchors = ['#2E7D32', '#F57C00', '#1565C0'];
        foreach (['strict_palette' => 0, 'brand_preservation' => 1, 'expand_neutral' => 3] as $lock => $count) {
            $out = $this->runTool(['anchor_hexes' => $anchors, 'harmony_type' => 'square', 'lock_mode' => $lock]);
            $this->assertTrue($out['ok'], json_encode($out));
            $roles = $out['recommended_color_intent']['roles'];
            $this->assertSame([], array_diff($anchors, array_column($roles, 'hex')));
            $generated = array_filter($roles, static fn ($row) => $row['role'] === 'accent' && ! in_array($row['hex'], $anchors, true));
            $this->assertCount($count, $generated);
            $this->assertEqualsWithDelta(1.0, array_sum(array_column($out['options'][0]['colors'], 'ratio')), 1e-8);
        }
    }

    /** CHỨC NĂNG: Không để DTO cắt mất màu khóa hoặc nền/chữ. INPUT: Năm màu. OUTPUT: Đủ màu gốc trong tám vai trò. */
    public function test_five_anchors_survive_dto_limit(): void
    {
        $anchors = ['#2E7D32', '#F57C00', '#1565C0', '#FFFFFF', '#000000'];
        $out = $this->runTool(['anchor_hexes' => $anchors, 'lock_mode' => 'expand_neutral']);
        $this->assertTrue($out['ok']);
        $intent = VisualColorIntentDto::fromArray($out['recommended_color_intent'], 'ai');
        $this->assertSame([], array_diff($anchors, array_column($intent->roles, 'hex')));
        $this->assertNotNull($intent->hex('text'));
        $this->assertNotNull($intent->hex('background'));
        $this->assertLessThanOrEqual(8, count($intent->roles));
    }

    /** CHỨC NĂNG: Kiểm tra màu thực sau đổi sRGB. INPUT: Nền tối. OUTPUT: Dải L và tương phản đúng. */
    public function test_dark_background_and_light_text_are_distinct_and_accessible(): void
    {
        $out = $this->runTool(['anchor_hexes' => ['#2E7D32', '#F57C00'], 'prefer_light_background' => false]);
        $converter = app(VisualOklchConverter::class);
        $this->assertFalse($out['prefer_light_background']);
        foreach ($out['options'] as $option) {
            $roles = array_column($option['colors'], 'hex', 'role');
            $this->assertLessThanOrEqual(0.22, $converter->fromHex($roles['background'])['l']);
            $this->assertGreaterThanOrEqual(0.92, $converter->fromHex($roles['text'])['l']);
            $this->assertNotContains($roles['background'], $out['anchor_hexes']);
            $this->assertNotContains($roles['text'], $out['anchor_hexes']);
            $this->assertTrue($option['wcag_aa_passed']);
        }
    }

    /** CHỨC NĂNG: Kiểm tra tránh HEX, tên màu và bảo toàn tỷ lệ. INPUT: Nhấn đã sinh dùng làm màu cấm. OUTPUT: Nhấn sạch và cảnh báo màu khóa. */
    public function test_avoid_hex_and_vietnamese_names_filter_accents_and_warn_for_anchors(): void
    {
        $args = ['anchor_hexes' => ['#2E7D32', '#F57C00'], 'harmony_type' => 'square', 'lock_mode' => 'expand_neutral'];
        $base = $this->runTool($args);
        $accents = array_values(array_filter($base['options'][0]['colors'], static fn ($row) => $row['role'] === 'accent'));
        $hex = $accents[0]['hex'];
        $metrics = app(VisualColorMetrics::class);
        $converter = app(VisualOklchConverter::class);
        foreach ([$hex, $metrics->colorName($hex)] as $avoid) {
            $out = $this->runTool($args + ['avoid_colors_json' => json_encode([$avoid, '#2E7D32'], JSON_UNESCAPED_UNICODE)]);
            $this->assertTrue($out['ok']);
            $this->assertContains('anchor_conflicts_with_avoid', array_column($out['warnings'], 'code'));
            $this->assertContains('#2E7D32', array_column($out['recommended_color_intent']['roles'], 'hex'));
            foreach ($out['options'][0]['colors'] as $row) {
                if ($row['role'] === 'accent') {
                    if ($avoid === $hex) {
                        $this->assertGreaterThanOrEqual(0.12, $converter->distance($hex, $row['hex']));
                    } else {
                        $this->assertNotSame($avoid, $metrics->colorName($row['hex']));
                    }
                }
            }
            $this->assertEqualsWithDelta(1, array_sum(array_column($out['options'][0]['colors'], 'ratio')), 1e-8);
            $this->assertGreaterThan(
                array_column($base['options'][0]['colors'], 'ratio', 'role')['background'],
                array_column($out['options'][0]['colors'], 'ratio', 'role')['background'],
            );
        }
    }

    /** CHỨC NĂNG: Chặn các dạng nhập lỗi. INPUT: Payload sai và alias hợp lệ. OUTPUT: ok=false hoặc HEX chuẩn. */
    public function test_invalid_inputs_return_errors_and_aliases_are_normalized(): void
    {
        foreach ([[], ['anchor_hexes' => 42], ['anchor_hexes' => ['#GG0000']], ['anchor_hexes' => ['x' => '#123456']],
            ['anchor_hexes_json' => '["#123456"'], ['anchor_hexes' => ['#111111', '#222222', '#333333', '#444444', '#555555', '#666666']],
            ['harmony_type' => 'bad'], ['harmony_type' => []], ['lock_mode' => 'bad'], ['avoid_colors_json' => '{bad'],
            ['prefer_light_background' => 'maybe'], ['avoid_colors' => ['không phải tên màu']],
        ] as $args) {
            if ($args !== [] && ! array_key_exists('anchor_hexes', $args) && ! array_key_exists('anchor_hexes_json', $args)) {
                $args['anchor_hexes'] = ['#2E7D32'];
            }
            $out = $this->runTool($args);
            $this->assertFalse($out['ok'], json_encode($args));
            $this->assertNotEmpty($out['error']);
        }
        $out = $this->runTool(['anchor_hexes_json' => '#abc, AABBCC, #2e7d32', 'avoid_colors' => ['đỏ', '#FF0000']]);
        $this->assertTrue($out['ok']);
        $this->assertSame(['#AABBCC', '#2E7D32'], $out['anchor_hexes']);
    }

    /** CHỨC NĂNG: Kiểm chứng registry và wrapper chặn trước nghiệp vụ. INPUT: User có/không quyền. OUTPUT: Kết quả RBAC và metadata. */
    public function test_registry_metadata_and_sdk_authorization(): void
    {
        $registry = app(AgentToolRegistryContract::class);
        $this->assertTrue($registry->has(SuggestColorHarmonyTool::KEY));
        $tool = $registry->get(SuggestColorHarmonyTool::KEY);
        $this->assertInstanceOf(WorkflowCallableToolContract::class, $tool);
        $this->assertSame('php', $tool->workflowExecutionKind());
        $this->assertSame('visualstyle', $tool->module());
        $this->assertSame('visual.style.view', $tool->requiredPermission());
        $this->assertSame('specific', $tool->toolType());
        $this->assertSame('read', $tool->impactLevel());
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('visual.style.view', 'admin');
        foreach ([false, true] as $allowed) {
            $user = User::query()->create(['name' => 'Test công cụ', 'email' => 'harmony-'.(int) $allowed.'@example.test', 'password' => Hash::make('test-only')]);
            if ($allowed) {
                $user->givePermissionTo('visual.style.view');
            }
            $wrapper = new AuthorizedSdkToolWrapper($tool, new AgentExecutionContext(userId: $user->id), new ToolTraceCollector());
            $out = json_decode((string) $wrapper->handle(new Request(['anchor_hexes_json' => '["#2E7D32"]'])), true);
            $this->assertSame($allowed, $out['ok']);
            if (! $allowed) {
                $this->assertSame('permission_denied', $out['error']);
            }
        }
    }
}
