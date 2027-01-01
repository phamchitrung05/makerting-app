<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\VisualStyle\DTOs\VisualStyleMixRequestDto;
use Modules\VisualStyle\DTOs\VisualStyleMixResultDto;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaBridge;
use Modules\VisualStyle\Services\Exploration\VisualExplorationPromptCompiler;
use Modules\VisualStyle\Services\Mixing\VisualBackgroundMaterialRule;
use Modules\VisualStyle\Services\Mixing\VisualStyleMixResolverService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử luật giữ màu nền qua bản phối và hàm dùng khi chốt mẫu.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - source(), mix(): tạo dữ liệu và phối trên SQLite.
 * - test_kraft_and_palette(): kiểm tra vai trò, thứ tự nguồn và prompt.
 * - test_discarded_accents(): kiểm tra chọn chữ trên kraft và cảnh báo mực sau khi rút bảng.
 * - test_customer_background(), test_customer_inks_and_avoid(): kiểm tra ưu tiên khách.
 * - test_legacy_and_ineligible_sources(): loại các trường hợp không đủ điều kiện.
 * - test_single_ink(), test_preserve_background(): kiểm tra in và chọn màu chữ.
 * - test_revoked_material(): trả màu và bề mặt về nguồn hợp lệ sau thu hồi.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Ảnh chất liệu và bảng màu giả lập.
 * - OUTPUT: Kết quả kiểm tra màu, cảnh báo và prompt.
 * =====================================================================
 */
class VisualBackgroundMaterialRuleTest extends TestCase
{
    use RefreshDatabase;

    private const PALETTE = [
        'color_roles' => [
            ['role' => 'background', 'hex' => '#0D3B66'],
            ['role' => 'text', 'hex' => '#FFFFFF', 'ratio' => 0.2],
            ['role' => 'primary', 'hex' => '#478ADA'],
            ['role' => 'secondary', 'hex' => '#75CBEC'],
            ['role' => 'accent', 'hex' => '#FCBF49'],
        ],
        'grade' => 'sepia', 'mood_group' => 'cozy', 'color_aesthetic' => 'vintage_film', 'tone_mapping' => 'obsolete',
    ];
    private const MEASURED = [
        'palette_hex' => ['#111111', '#C49A6C'],
        'color_roles' => [
            ['role' => 'primary', 'hex' => '#111111'],
            ['role' => 'background', 'hex' => '#C49A6C'],
        ],
    ];
    private const WARNING = 'background_material_recolored';

    /** CHỨC NĂNG: Tạo nguồn. INPUT: Ngăn, màu và cờ đổi màu. OUTPUT: Ảnh có bản giải mã trong CSDL test. */
    private function source(string $category = 'background_texture', array $color = self::MEASURED, mixed $flag = false): VisualReference
    {
        $ref = VisualReference::create(['ingredient_category' => $category]);
        $ingredient = ['category' => $category, 'fields' => [
            'background_type' => 'textured', 'surface_type' => 'kraft', 'roughness' => 'strong',
            'embedded_pattern' => 'vân giấy gợn nhẹ', 'recolorable' => $flag, 'tone_level' => 'dark', 'seamless' => true,
        ]];
        $dna = app(VisualIngredientDnaBridge::class)->toCanonical($category, $ingredient);
        $dna['color_mood'] = $color;
        VisualReferenceAnalysis::create([
            'visual_reference_id' => $ref->id, 'ingredient_category' => $category,
            'ingredient_dna_json' => $ingredient, 'raw_dna_json' => $dna,
        ]);

        return $ref;
    }

    /** CHỨC NĂNG: Phối thử. INPUT: Nguồn và tùy chọn. OUTPUT: Bản phối không lưu lịch sử. */
    private function mix(array $sources, array $overrides = [], array $profile = []): VisualStyleMixResultDto
    {
        return app(VisualStyleMixResolverService::class)->resolve(new VisualStyleMixRequestDto(
            caseId: 'nen', designType: 'print_label', dnaSources: $sources, overrides: $overrides,
            printProfile: $profile, persist: false, ignorePreviousMix: true,
        ));
    }

    /** CHỨC NĂNG: Ghép kraft. INPUT: Bảng nền xanh, chữ trắng. OUTPUT: Chữ xanh, nền kraft, prompt sạch. */
    public function test_kraft_and_palette(): void
    {
        $material = $this->source();
        $sources = ['environment' => "ref:{$material->id}", 'color_mood' => $this->source('color_palette', self::PALETTE)->id];
        foreach ([$sources, array_reverse($sources)] as $order) {
            $mix = $this->mix($order);
            $color = $mix->resolvedDna['color_mood'];
            $this->assertSame('#C49A6C', $color['background_color']);
            $this->assertSame([
                'background' => '#C49A6C', 'text' => '#0D3B66', 'primary' => '#478ADA',
                'secondary' => '#75CBEC', 'accent' => '#FCBF49',
            ], array_column($color['color_roles'], 'hex', 'role'));
            $this->assertSame(0.2, $color['color_roles'][1]['ratio']);
            $this->assertNotContains(self::WARNING, array_column($mix->warnings, 'code'));
            $prompt = app(VisualExplorationPromptCompiler::class)->compile($mix->promptPayload, '', '1:1')['prompt'];
            foreach (['#FFFFFF', '#111111', 'sepia', 'cozy', 'vintage_film', 'obsolete', 'recolorable', 'seamless', 'tone_level'] as $old) {
                $this->assertStringNotContainsString($old, $prompt);
            }
            foreach (['#C49A6C', '#0D3B66', 'vân giấy gợn nhẹ', 'kraft', 'strong'] as $part) {
                $this->assertStringContainsString($part, $prompt);
            }
        }
    }

    /** INPUT: Ba nhấn thừa, trong đó có màu đen dễ đọc nhất. OUTPUT: Không dùng lại làm chữ hay đưa vào cảnh báo mực. */
    public function test_discarded_accents(): void
    {
        $palette = self::PALETTE;
        $discarded = ['#000000', '#174B31', '#662266'];
        foreach ($discarded as $hex) {
            $palette['color_roles'][] = ['role' => 'accent', 'hex' => $hex];
        }
        $palette['palette_hex'] = array_column($palette['color_roles'], 'hex');
        $sources = ['color_mood' => $this->source('color_palette', $palette)->id, 'environment' => $this->source()->id];
        $mix = $this->mix($sources, profile: ['max_colors' => 2]);
        $this->assertSame(['#C49A6C', '#0D3B66', '#478ADA'], $mix->resolvedDna['color_mood']['palette_hex']);
        $warning = array_column($mix->warnings, 'message', 'code')['print_profile_color_limit_applied'];
        $this->assertStringContainsString('#FCBF49', $warning);
        foreach ($discarded as $hex) {
            $this->assertStringNotContainsStringIgnoringCase($hex, $warning);
        }
    }

    /** CHỨC NĂNG: Đổi nền. INPUT: Ý màu hoặc ghi đè. OUTPUT: Dùng nền khách yêu cầu và cảnh báo đúng một lần. */
    public function test_customer_background(): void
    {
        $material = $this->source();
        $sources = ['environment' => $material->id, 'color_mood' => $this->source('color_palette', self::PALETTE)->id];
        $role = ['role' => 'background', 'hex' => '#224466'];
        foreach ([
            ['color_intent' => ['roles' => [$role]]],
            ['color_mood' => ['background_color' => '#224466']],
            ['color_mood' => ['color_roles' => [$role]]],
        ] as $overrides) {
            $mix = $this->mix($sources, $overrides);
            $this->assertSame('#224466', array_column($mix->resolvedDna['color_mood']['color_roles'], 'hex', 'role')['background']);
            $this->assertSame([[
                'code' => self::WARNING, 'severity' => 'warning',
                'message' => "Chất liệu nền #{$material->id} khó đổi màu (ví dụ gỗ, giấy kraft). Bản phối đang đổi nền theo yêu cầu khách, hãy kiểm tra lại.",
            ]], array_values(array_filter($mix->warnings, fn ($row) => $row['code'] === self::WARNING)));
        }
    }

    /** CHỨC NĂNG: Khách nêu đúng màu vật liệu đang có. INPUT: Ý màu và ghi đè trùng nền. OUTPUT: Giữ chữ dễ đọc, không cảnh báo. */
    public function test_customer_background_same_as_material(): void
    {
        $sources = ['environment' => $this->source()->id, 'color_mood' => $this->source('color_palette', self::PALETTE)->id];
        $mix = $this->mix($sources, ['color_intent' => ['roles' => [['role' => 'background', 'hex' => '#C49A6C']]]]);
        $roles = array_column($mix->resolvedDna['color_mood']['color_roles'], 'hex', 'role');
        $this->assertSame(['#C49A6C', '#0D3B66'], [$roles['background'], $roles['text']]);
        $this->assertNotContains(self::WARNING, array_column($mix->warnings, 'code'));
    }

    /** CHỨC NĂNG: Xét mực và màu tránh. INPUT: Yêu cầu theo vai trò. OUTPUT: Giữ chữ khách, để luật tránh bỏ nền. */
    public function test_customer_inks_and_avoid(): void
    {
        $sources = ['environment' => $this->source()->id, 'color_mood' => $this->source('color_palette', self::PALETTE)->id];
        foreach (['text', 'primary'] as $role) {
            $roles = [['role' => $role, 'hex' => '#F8F8F8']];
            foreach ([['color_intent' => ['roles' => $roles]], ['color_mood' => ['color_roles' => $roles]]] as $overrides) {
                $mix = $this->mix($sources, $overrides);
                $color = $mix->resolvedDna['color_mood'];
                $this->assertSame('#C49A6C', $color['background_color']);
                $this->assertSame('#F8F8F8', array_column($color['color_roles'], 'hex', 'role')[$role]);
                $this->assertNotContains(self::WARNING, array_column($mix->warnings, 'code'));
            }
        }
        $avoid = $this->mix($sources, ['color_intent' => ['avoid' => [['role' => 'background', 'hex' => '#C49A6C']]]]);
        $this->assertArrayNotHasKey('background_color', $avoid->resolvedDna['color_mood']);
        $this->assertNotContains('#C49A6C', $avoid->resolvedDna['color_mood']['palette_hex']);
        $this->assertContains('color_role_missing_after_avoid', array_column($avoid->warnings, 'code'));
        $this->assertNotContains(self::WARNING, array_column($avoid->warnings, 'code'));
    }

    /** CHỨC NĂNG: Kiểm tra tương thích. INPUT: Ảnh cũ, sai ngăn, thiếu màu hoặc hết hiệu lực. OUTPUT: Bảng màu thắng. */
    public function test_legacy_and_ineligible_sources(): void
    {
        $palette = $this->source('color_palette', self::PALETTE);
        $legacy = $this->source();
        $legacy->latestAnalysis->update(['ingredient_category' => null, 'ingredient_dna_json' => null]);
        $this->assertSame('#C49A6C', $this->mix(['environment' => $legacy->id])->resolvedDna['color_mood']['background_color']);
        $this->assertSame([], $this->mix(['environment' => $legacy->id])->resolvedDna['camera']);
        $stale = $this->source();
        $stale->latestAnalysis->update(['is_stale' => true]);
        $wrong = $this->source();
        $wrong->latestAnalysis->update(['ingredient_dna_json' => ['category' => 'typography', 'fields' => ['recolorable' => false]]]);
        $revised = $this->source();
        $revised->update(['revision' => 2]);
        foreach ([$legacy, $wrong, $stale, $revised, $this->source('full_design'), $this->source(color: []),
            $this->source(flag: null), $this->source(flag: true), $this->source(flag: 0)] as $material) {
            $sources = ['environment' => $material->id, 'color_mood' => $palette->id];
            $this->assertSame(self::PALETTE['color_roles'], $this->mix($sources)->resolvedDna['color_mood']['color_roles']);
            $changed = $this->mix($sources, ['color_mood' => ['background_color' => '#123456']]);
            $this->assertNotContains(self::WARNING, array_column($changed->warnings, 'code'));
        }
    }

    /** CHỨC NĂNG: Thu hồi ảnh nền. INPUT: Bản đã chốt có bảng màu. OUTPUT: Gỡ màu và vân kraft, dùng lại bảng. */
    public function test_revoked_material(): void
    {
        $material = $this->source();
        $sources = ['environment' => $material->id, 'color_mood' => $this->source('color_palette', self::PALETTE)->id];
        $resolver = app(VisualStyleMixResolverService::class);
        $resolver->resolve(new VisualStyleMixRequestDto(caseId: 'thu-hoi', dnaSources: $sources, lockByUser: true));
        $material->update(['status' => VisualReference::STATUS_REVOKED]);
        $next = $resolver->resolve(new VisualStyleMixRequestDto(caseId: 'thu-hoi', briefText: 'Thêm họa tiết lá'));
        $this->assertSame(self::PALETTE['color_roles'], $next->resolvedDna['color_mood']['color_roles']);
        $this->assertArrayNotHasKey('surface_texture', $next->resolvedDna['camera']);
        $this->assertContains('reference_revoked_blocked', array_column($next->warnings, 'code'));
    }

    /** CHỨC NĂNG: Kiểm tra giới hạn in. INPUT: Nền kraft, bảng màu và một mực. OUTPUT: Chỉ còn mực chữ. */
    public function test_single_ink(): void
    {
        $sources = ['environment' => $this->source()->id, 'color_mood' => $this->source('color_palette', self::PALETTE)->id];
        $color = $this->mix($sources, profile: ['max_colors' => 1])->resolvedDna['color_mood'];
        $this->assertSame(['#0D3B66'], $color['palette_hex']);
        $this->assertSame('#C49A6C', $color['background_color']);
        $this->assertArrayNotHasKey('color_roles', $color);
    }

    /** CHỨC NĂNG: Kiểm tra hàm chốt mẫu. INPUT: Chữ đủ hoặc thiếu tương phản. OUTPUT: Chỉ thay khi cần, không thêm màu ngoài bảng. */
    public function test_preserve_background(): void
    {
        $rule = app(VisualBackgroundMaterialRule::class);
        $material = $this->source();
        $this->assertSame('#C49A6C', $rule->preserveBackground([], $material)['background_color']);
        $palette = self::PALETTE;
        $palette['color_roles'][2]['hex'] = '#000000';
        $this->assertSame('#000000', $rule->preserveBackground($palette, $material)['color_roles'][1]['hex']);
        $palette['color_roles'][1]['hex'] = '#111111';
        $this->assertSame('#111111', $rule->preserveBackground($palette, $material)['color_roles'][1]['hex']);
        $this->assertSame($palette, $rule->preserveBackground($palette, $this->source(flag: true)));
    }
}
