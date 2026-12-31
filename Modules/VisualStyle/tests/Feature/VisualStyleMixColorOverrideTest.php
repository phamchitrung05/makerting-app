<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\VisualStyle\DTOs\VisualStyleMixRequestDto;
use Modules\VisualStyle\DTOs\VisualStyleMixResultDto;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Services\Exploration\VisualExplorationPromptCompiler;
use Modules\VisualStyle\Services\Mixing\VisualStyleMixResolverService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử màu cũ (`palette_hex`, `color_roles`,
 * `background_color`) không còn lọt vào prompt khi lớp ưu tiên cao hơn
 * đổi màu, hoặc khi Print Profile giới hạn in 1 màu.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - makeStyle() / resolve() / promptOf(): dựng Style mẫu, phối và biên dịch prompt cuối.
 * - test_*(): từng tình huống đổi màu theo brief, ghi đè tường minh, ảnh chỉ định và in 1 màu.
 * =====================================================================
 */
class VisualStyleMixColorOverrideTest extends TestCase
{
    use RefreshDatabase;

    private const OLD_BACKGROUND = '#841A17';

    private const OLD_TEXT = '#FCF8F0';

    private const OLD_PRIMARY = '#A24B3D';

    /** CHỨC NĂNG: Tạo Style đã phát hành có đủ bảng màu và vai trò màu. */
    private function makeStyle(): VisualStyle
    {
        return VisualStyle::query()->create([
            'name' => 'Style nền đỏ đô',
            'design_type' => VisualDesignType::PrintLabel->value,
            'status' => VisualStyleStatus::Active->value,
            'is_enabled' => true,
            'dna_json' => ['color_mood' => [
                'temperature' => 'warm',
                'palette_hex' => [self::OLD_BACKGROUND, self::OLD_TEXT, self::OLD_PRIMARY],
                'color_roles' => [
                    ['role' => 'background', 'hex' => self::OLD_BACKGROUND, 'ratio' => 0.5],
                    ['role' => 'text', 'hex' => self::OLD_TEXT, 'ratio' => 0.3],
                    ['role' => 'primary', 'hex' => self::OLD_PRIMARY, 'ratio' => 0.2],
                ],
            ]],
        ]);
    }

    /** CHỨC NĂNG: Phối trên cùng một ca với các tham số bổ sung. */
    private function resolve(array $extra): VisualStyleMixResultDto
    {
        return app(VisualStyleMixResolverService::class)->resolve(new VisualStyleMixRequestDto(
            ...['caseId' => 'case-mau', 'designType' => VisualDesignType::PrintLabel->value, ...$extra],
        ));
    }

    /** CHỨC NĂNG: Biên dịch prompt cuối cùng gửi model tạo ảnh. */
    private function promptOf(VisualStyleMixResultDto $result): string
    {
        return app(VisualExplorationPromptCompiler::class)->compile($result->promptPayload, '', '1:1')['prompt'];
    }

    /** CHỨC NĂNG: Khẳng định prompt không còn mã màu nào của Style mẫu. */
    private function assertNoOldColors(string $prompt): void
    {
        foreach ([self::OLD_BACKGROUND, self::OLD_TEXT, self::OLD_PRIMARY] as $hex) {
            $this->assertStringNotContainsStringIgnoringCase($hex, $prompt);
        }
    }

    /** CHỨC NĂNG: Không ai đổi màu thì bảng màu và vai trò màu của Style giữ nguyên. */
    public function test_style_colors_are_kept_when_nobody_changes_color(): void
    {
        $style = $this->makeStyle();
        $result = $this->resolve(['styleId' => $style->id, 'overrides' => ['color_mood' => ['contrast' => 'high']]]);

        $this->assertSame($style->dna_json['color_mood']['palette_hex'], $result->resolvedDna['color_mood']['palette_hex']);
        $this->assertSame($style->dna_json['color_mood']['color_roles'], $result->resolvedDna['color_mood']['color_roles']);
        $this->assertSame('high', $result->resolvedDna['color_mood']['contrast']);
    }

    /** CHỨC NĂNG: Khách nêu màu trong brief hoặc nhân viên ghi đè bảng màu thì mất hết màu cũ. */
    public function test_new_palette_removes_all_old_colors_from_prompt(): void
    {
        $style = $this->makeStyle();

        $byBrief = $this->promptOf($this->resolve(['caseId' => 'theo-brief', 'styleId' => $style->id, 'briefText' => 'đổi nền sang xanh dương']));
        $this->assertStringContainsString('#1D4ED8', $byBrief);
        $this->assertNoOldColors($byBrief);

        $byOverride = $this->promptOf($this->resolve(['caseId' => 'ghi-de', 'styleId' => $style->id, 'overrides' => ['color_mood' => ['palette_hex' => ['#1E88E5']]]]));
        $this->assertStringContainsString('#1E88E5', $byOverride);
        $this->assertNoOldColors($byOverride);
    }

    /** CHỨC NĂNG: Đổi màu lần hai trên bản đã khóa không để sót màu nền của lần đổi trước. */
    public function test_second_color_change_drops_background_of_previous_change(): void
    {
        $style = $this->makeStyle();
        $first = $this->resolve(['styleId' => $style->id, 'briefText' => 'nền be', 'lockByUser' => true]);
        $this->assertSame('#F5EBD2', $first->resolvedDna['color_mood']['background_color']);

        $second = $this->resolve(['overrides' => ['color_mood' => ['palette_hex' => ['#1E88E5', '#FFFFFF']]]]);

        $this->assertTrue($second->lockedByUser);
        $this->assertStringNotContainsString('#F5EBD2', $this->promptOf($second));
        $this->assertSame(['#1E88E5', '#FFFFFF'], $second->resolvedDna['color_mood']['palette_hex']);
    }

    /** CHỨC NĂNG: Màu nền khách nêu trong brief vẫn giữ khi nhân viên ghi đè thêm bảng màu cùng lượt. */
    public function test_brief_background_survives_explicit_palette_in_same_request(): void
    {
        $result = $this->resolve([
            'styleId' => $this->makeStyle()->id,
            'briefText' => 'nền be',
            'overrides' => ['color_mood' => ['palette_hex' => ['#1E88E5']]],
        ]);

        $this->assertSame('#F5EBD2', $result->resolvedDna['color_mood']['background_color']);
        $this->assertSame(['#1E88E5'], $result->resolvedDna['color_mood']['palette_hex']);
        $this->assertNoOldColors($this->promptOf($result));
    }

    /** CHỨC NĂNG: Chỉ đổi màu nền thì thay đúng màu nền, giữ màu chữ và màu chủ đạo. */
    public function test_explicit_background_only_swaps_background_and_keeps_other_roles(): void
    {
        $result = $this->resolve([
            'styleId' => $this->makeStyle()->id,
            'overrides' => ['color_mood' => ['background_color' => '#0B3D2E']],
        ]);
        $color = $result->resolvedDna['color_mood'];

        $this->assertSame('#0B3D2E', $color['background_color']);
        $this->assertSame(['#0B3D2E', self::OLD_TEXT, self::OLD_PRIMARY], $color['palette_hex']);
        $this->assertSame(['#0B3D2E', self::OLD_TEXT, self::OLD_PRIMARY], array_column($color['color_roles'], 'hex'));
        $this->assertStringNotContainsString(self::OLD_BACKGROUND, $this->promptOf($result));
    }

    /** CHỨC NĂNG: Vai trò màu ghi đè tường minh được dùng nguyên, bảng màu đi theo vai trò mới. */
    public function test_explicit_color_roles_replace_old_palette(): void
    {
        $roles = [['role' => 'background', 'hex' => '#0B3D2E'], ['role' => 'text', 'hex' => '#FFFFFF']];
        $result = $this->resolve(['styleId' => $this->makeStyle()->id, 'overrides' => ['color_mood' => ['color_roles' => $roles]]]);

        $this->assertSame($roles, $result->resolvedDna['color_mood']['color_roles']);
        $this->assertSame(['#0B3D2E', '#FFFFFF'], $result->resolvedDna['color_mood']['palette_hex']);
        $this->assertNoOldColors($this->promptOf($result));
    }

    /** CHỨC NĂNG: Mượn màu từ ảnh giải mã đời cũ (chưa có vai trò màu) không trộn vai trò của Style nền. */
    public function test_designated_reference_without_roles_does_not_mix_with_style_roles(): void
    {
        $ref = VisualReference::query()->create([
            'usage_scope' => VisualReferenceUsageScope::LibraryShared->value,
            'status' => VisualReference::STATUS_READY,
        ]);
        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $ref->id,
            'reference_revision' => 1,
            'is_stale' => false,
            'raw_dna_json' => ['color_mood' => ['palette_hex' => ['#0B3D2E', '#D4AF37']]],
        ]);

        $result = $this->resolve(['styleId' => $this->makeStyle()->id, 'dnaSources' => ['color_mood' => "ref:{$ref->id}"]]);

        $this->assertSame(['#0B3D2E', '#D4AF37'], $result->resolvedDna['color_mood']['palette_hex']);
        $this->assertNoOldColors($this->promptOf($result));
    }

    /** CHỨC NĂNG: "đổi sang màu đỏ" là đổi màu, không phải đổi chủ thể; "đổi sang mẫu đó" thì không phải đổi màu. */
    public function test_change_to_color_phrase_is_color_not_subject(): void
    {
        $style = $this->makeStyle();
        $red = $this->resolve(['caseId' => 'mau-do', 'styleId' => $style->id, 'briefText' => 'đổi sang màu đỏ']);

        $this->assertSame(['#DC2626'], $red->resolvedDna['color_mood']['palette_hex']);
        $this->assertArrayNotHasKey('subject', $red->brief);
        $this->assertNoOldColors($this->promptOf($red));

        $sample = $this->resolve(['caseId' => 'mau-khac', 'styleId' => $style->id, 'briefText' => 'đổi sang mẫu đó']);
        $this->assertSame($style->dna_json['color_mood']['palette_hex'], $sample->resolvedDna['color_mood']['palette_hex']);

        $mango = $this->resolve(['caseId' => 'xoai', 'styleId' => $style->id, 'briefText' => 'đổi sang xoài']);
        $this->assertSame('xoài', $mango->brief['subject']);
    }

    /** CHỨC NĂNG: In 1 màu chỉ còn đúng một màu mực, là màu chữ chứ không phải màu nền của mẫu. */
    public function test_single_color_print_keeps_exactly_one_ink(): void
    {
        $result = $this->resolve(['styleId' => $this->makeStyle()->id, 'printProfile' => ['max_colors' => 1]]);
        $color = $result->resolvedDna['color_mood'];

        $this->assertSame([self::OLD_TEXT], $color['palette_hex']);
        $this->assertArrayNotHasKey('color_roles', $color);
        $prompt = $this->promptOf($result);
        $this->assertStringNotContainsString(self::OLD_BACKGROUND, $prompt);
        $this->assertStringNotContainsString(self::OLD_PRIMARY, $prompt);
    }

    /** CHỨC NĂNG: In 1 màu trên nền khách chọn thì mực là màu còn lại, không trùng màu nền. */
    public function test_single_color_print_uses_customer_ink_on_customer_background(): void
    {
        $result = $this->resolve([
            'styleId' => $this->makeStyle()->id,
            'briefText' => 'nền trắng, in màu đỏ',
            'printProfile' => ['max_colors' => 1],
        ]);

        $this->assertSame(['#DC2626'], $result->resolvedDna['color_mood']['palette_hex']);
        $this->assertSame('#FFFFFF', $result->resolvedDna['color_mood']['background_color']);
        $this->assertNoOldColors($this->promptOf($result));

        $onlyInk = $this->resolve([
            'caseId' => 'chi-muc',
            'styleId' => $result->styleId,
            'briefText' => 'đổi sang màu đỏ',
            'printProfile' => ['max_colors' => 1],
        ]);
        $this->assertSame(['#DC2626'], $onlyInk->resolvedDna['color_mood']['palette_hex']);
        $this->assertArrayNotHasKey('background_color', $onlyInk->resolvedDna['color_mood']);
    }
}
