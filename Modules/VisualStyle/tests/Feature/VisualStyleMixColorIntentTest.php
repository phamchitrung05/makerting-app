<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Validator;
use Modules\Identity\Models\User;
use Modules\VisualStyle\DTOs\VisualExplorationPackRequestDto;
use Modules\VisualStyle\DTOs\VisualStyleMixRequestDto;
use Modules\VisualStyle\DTOs\VisualStyleMixResultDto;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualExplorationVariant;
use Modules\VisualStyle\Models\VisualMatch;
use Modules\VisualStyle\Http\Requests\PlanVisualExplorationRequest;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleMix;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;
use Modules\VisualStyle\Services\Exploration\VisualExplorationPackService;
use Modules\VisualStyle\Services\Exploration\VisualExplorationPromptCompiler;
use Modules\VisualStyle\Services\Exploration\VisualExplorationSelectionService;
use Modules\VisualStyle\Services\Mixing\VisualColorRoleResolver;
use Modules\VisualStyle\Services\Mixing\VisualStyleMixResolverService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm chứng màu từ brief tới bản phối, prompt và API.
 * CÁC HÀM/METHOD TRONG FILE:
 * - style() / source() / mix() / compile() / login(): chuẩn bị và chạy ca giả lập.
 * - test_priority() / test_locked_palette(): kiểm tra lớp màu, khóa và thu hồi.
 * - test_palette_accents() / test_palette_scope(): kiểm tra chọn nhấn, bảng cũ và phạm vi nguồn.
 * - test_palette_hybrid() / test_old_locked_palette(): kiểm tra prompt và màu đã lưu.
 * - test_legacy_and_missing_roles() / test_prompt_and_metrics(): kiểm tra đồng bộ DNA.
 * - test_avoid_and_restore() / test_contrast() / test_ink_limits(): kiểm tra quy tắc in.
 * - test_minor_edits() / test_staff_api() / test_rules_outside_http() / test_invalid_api(): kiểm tra sửa và xác thực.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu mẫu trên SQLite trong bộ nhớ.
 * - OUTPUT: Kết quả đối chiếu với DNA, cảnh báo, lịch sử và JSON.
 * SIDE EFFECT: Chỉ ghi dữ liệu kiểm thử.
 * =====================================================================
 */
class VisualStyleMixColorIntentTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/admin/visual-style/';
    private const ROLES = [
        ['role' => 'background', 'hex' => '#FFFFFF', 'ratio' => 0.5],
        ['role' => 'text', 'hex' => '#18181B', 'ratio' => 0.2],
        ['role' => 'primary', 'hex' => '#DC2626', 'ratio' => 0.1],
        ['role' => 'secondary', 'hex' => '#2E7D32'],
        ['role' => 'accent', 'hex' => '#F59E0B'],
        ['role' => 'accent', 'hex' => '#78350F'],
    ];
    private const EIGHT = [
        ['role' => 'accent', 'hex' => '#DA2424', 'ratio' => 0.02],
        ['role' => 'primary', 'hex' => '#1D4ED8'],
        ['role' => 'accent', 'hex' => '#F59E0B', 'ratio' => 0.04],
        ['role' => 'secondary', 'hex' => '#2E7D32'],
        ['role' => 'accent', 'hex' => '#78350F'],
        ['role' => 'background', 'hex' => '#FFFFFF'],
        ['role' => 'accent', 'hex' => '#7C3AED'],
        ['role' => 'text', 'hex' => '#18181B'],
    ];

    /** CHỨC NĂNG: Tạo mẫu. INPUT: Nhóm màu. OUTPUT: Style. SIDE EFFECT: Ghi SQLite. */
    private function style(?array $color = null): VisualStyle
    {
        return VisualStyle::create([
            'name' => 'Tem nhãn cà phê rang xay '.uniqid(), 'design_type' => 'print_label',
            'description' => 'Tem nhãn cà phê màu nước viết tay', 'schema_version' => '2.0',
            'status' => VisualStyleStatus::Active->value, 'is_enabled' => true,
            'dna_json' => [
                'typography' => ['style' => 'handwritten'], 'illustration' => ['medium' => 'watercolor'],
                'color_mood' => $color ?? [
                    'color_roles' => self::ROLES, 'palette_hex' => array_column(self::ROLES, 'hex'),
                    'temperature' => 'warm', 'grade' => 'sepia', 'mood_group' => 'cozy',
                    'color_aesthetic' => 'vintage_film', 'tone_mapping' => 'obsolete',
                ],
            ],
        ]);
    }

    /** CHỨC NĂNG: Tạo nguồn đã đo. INPUT: Nhóm màu, ngăn. OUTPUT: Ảnh. SIDE EFFECT: Ghi SQLite. */
    private function source(array $color, string $category = 'color_palette'): VisualReference
    {
        $ref = VisualReference::create([
            'usage_scope' => VisualReferenceUsageScope::LibraryShared->value, 'ingredient_category' => $category,
            'status' => VisualReference::STATUS_READY, 'allow_image_gen_ref' => false,
        ]);
        VisualReferenceAnalysis::create([
            'visual_reference_id' => $ref->id, 'reference_revision' => 1, 'is_stale' => false,
            'raw_dna_json' => ['color_mood' => $color, 'environment' => ['backdrop' => 'paper']],
        ]);

        return $ref;
    }

    /** CHỨC NĂNG: Phối. INPUT: Câu, cấu hình. OUTPUT: Kết quả. SIDE EFFECT: Lưu bản phối thử. */
    private function mix(string $text, array $options = []): VisualStyleMixResultDto
    {
        return app(VisualStyleMixResolverService::class)->resolve(new VisualStyleMixRequestDto(
            ...['caseId' => 'mau', 'designType' => 'print_label', 'briefText' => $text, ...$options],
        ));
    }

    /** CHỨC NĂNG: Biên dịch. INPUT: Bản phối. OUTPUT: Prompt và câu cấm. */
    private function compile(VisualStyleMixResultDto $result): array
    {
        return app(VisualExplorationPromptCompiler::class)->compile($result->promptPayload, '', '1:1');
    }

    /** CHỨC NĂNG: Kiểm tra bốn lớp. INPUT: Các nguồn đảo thứ tự. OUTPUT: Màu theo quyền. SIDE EFFECT: Ghi SQLite. */
    public function test_priority(): void
    {
        $style = $this->style();
        $texture = $this->source(['palette_hex' => ['#123456', '#EEEEEE']], 'background_texture');
        $palette = $this->source(['color_roles' => self::ROLES]);
        $options = ['styleId' => $style->id, 'ignorePreviousMix' => true];
        $this->assertSame(self::ROLES, $this->mix('', $options)->resolvedDna['color_mood']['color_roles']);
        $sources = ['environment' => $texture->id];
        $base = $this->mix('', $options + ['dnaSources' => $sources]);
        // Chất liệu nền chỉ đổi màu nền, giữ màu chữ và các màu còn lại của Style.
        $this->assertSame(['#123456', ...array_column(array_slice(self::ROLES, 1), 'hex')], $base->resolvedDna['color_mood']['palette_hex']);
        $this->assertSame('#123456', $base->resolvedDna['color_mood']['background_color']);
        $empty = $this->source(['contrast' => 'high']);
        $only = $this->mix('màu tím', $options + ['dnaSources' => $sources + ['color_mood' => $empty->id]]);
        $this->assertSame(['background' => '#123456', 'primary' => '#7C3AED'], array_column($only->resolvedDna['color_mood']['color_roles'], 'hex', 'role'));
        $white = $this->mix('màu tím, nền trắng', $options + ['dnaSources' => $sources]);
        $this->assertSame(['#7C3AED', '#FFFFFF'], $white->resolvedDna['color_mood']['palette_hex']);
        $avoid = $this->mix('màu tím, tránh nền #123456', $options + ['dnaSources' => $sources]);
        $this->assertSame(['#7C3AED'], $avoid->resolvedDna['color_mood']['palette_hex']);
        $this->assertContains('color_role_missing_after_avoid', array_column($avoid->warnings, 'code'));
        $sources['color_mood'] = "ref:{$palette->id}";
        foreach ([$sources, array_reverse($sources)] as $order) {
            $mix = $this->mix('màu tím, viền bạc', $options + ['dnaSources' => $order]);
            $this->assertSame(['#FFFFFF', '#18181B', '#7C3AED', '#2E7D32', '#C0C0C0'], $mix->resolvedDna['color_mood']['palette_hex']);
            $this->assertSame(0.1, $mix->resolvedDna['color_mood']['color_roles'][2]['ratio']);
        }
        $this->mix('', ['caseId' => 'vat-lieu', 'styleId' => $style->id, 'dnaSources' => ['environment' => $texture->id], 'lockByUser' => true]);
        $texture->update(['status' => VisualReference::STATUS_REVOKED]);
        $restored = $this->mix('chữ đỏ', ['caseId' => 'vat-lieu']);
        $this->assertNotContains('#123456', $restored->resolvedDna['color_mood']['palette_hex']);
    }

    /** CHỨC NĂNG: Kiểm tra nguồn đã khóa. INPUT: Các lượt đổi. OUTPUT: Chỉ giữ màu còn quyền. SIDE EFFECT: Ghi SQLite. */
    public function test_locked_palette(): void
    {
        $palette = $this->source(['color_roles' => self::ROLES]);
        $this->mix('nền be', ['styleId' => $this->style()->id, 'dnaSources' => ['color_mood' => $palette->id], 'lockByUser' => true]);
        $next = $this->mix('chữ xanh dương');
        $this->assertSame(['#F5EBD2', '#1D4ED8', '#DC2626', '#2E7D32', '#F59E0B'], $next->resolvedDna['color_mood']['palette_hex']);
        $this->assertSame(0.2, $next->resolvedDna['color_mood']['color_roles'][1]['ratio']);
        $this->assertSame('#F5EBD2', $this->mix('màu tím')->resolvedDna['color_mood']['background_color']);
        $palette->update(['status' => VisualReference::STATUS_REVOKED]);
        $blocked = $this->mix('màu tím');
        $this->assertSame(['#7C3AED'], $blocked->resolvedDna['color_mood']['palette_hex']);
        $this->assertContains('reference_revoked_blocked', array_column($blocked->warnings, 'code'));
    }

    /** INPUT: Tám hàng xen kẽ và lệnh tránh theo vai trò. OUTPUT: Chỉ giữ nhấn hợp lệ đầu tiên, không rò mã thừa. */
    public function test_palette_accents(): void
    {
        $palette = ['color_roles' => self::EIGHT, 'palette_hex' => array_column(self::EIGHT, 'hex')];
        $ref = $this->source($palette);
        $options = ['dnaSources' => ['color_mood' => $ref->id], 'persist' => false];
        foreach ([
            [[], [0, 1, 3, 5, 7]],
            [[['role' => 'text', 'hex' => '#DC2626']], [0, 1, 3, 5, 7]],
            [[['hex' => '#DC2626']], [1, 2, 3, 5, 7]],
            [array_intersect_key(self::EIGHT, array_flip([0, 2, 4, 6])), [1, 3, 5, 7]],
        ] as [$avoid, $indices]) {
            $mix = $this->mix('', $options + ['overrides' => ['color_intent' => ['avoid' => array_values($avoid)]]]);
            $expected = array_values(array_intersect_key(self::EIGHT, array_flip($indices)));
            $this->assertSame($expected, $mix->resolvedDna['color_mood']['color_roles']);
            $this->assertSame(array_column($expected, 'hex'), $mix->resolvedDna['color_mood']['palette_hex']);
            $output = json_encode([$mix->resolvedDna, $mix->promptPayload, $mix->warnings, $this->compile($mix)], JSON_THROW_ON_ERROR);
            foreach (array_diff($palette['palette_hex'], array_column($expected, 'hex')) as $hex) {
                $this->assertStringNotContainsStringIgnoringCase($hex, $output);
            }
        }
        $this->assertSame($palette, $ref->fresh()->latestAnalysis->raw_dna_json['color_mood']);
        $changed = $this->mix('nền be', $options)->resolvedDna['color_mood'];
        $this->assertSame('#F5EBD2', $changed['background_color']);
        $this->assertSame(['#DA2424', '#1D4ED8', '#2E7D32', '#F5EBD2', '#18181B'], $changed['palette_hex']);
    }

    /** INPUT: Bảng ngắn, bảng cũ, ảnh, Style và ghi đè. OUTPUT: Chỉ rút gọn nguồn Bảng màu trong kho. */
    public function test_palette_scope(): void
    {
        $full = ['color_roles' => self::EIGHT, 'palette_hex' => array_column(self::EIGHT, 'hex')];
        $short = array_slice(self::ROLES, 0, 4);
        $ref = $this->source(['color_roles' => $short, 'palette_hex' => ['#DC2626', '#2E7D32', '#FFFFFF', '#18181B']]);
        $from = fn (VisualReference $ref) => $this->mix('', ['dnaSources' => ['color_mood' => $ref->id], 'persist' => false])->resolvedDna['color_mood'];
        $this->assertSame($short, $from($ref)['color_roles']);
        $this->assertSame($ref->latestAnalysis->raw_dna_json['color_mood']['palette_hex'], $from($ref)['palette_hex']);
        $legacy = $from($this->source(['palette_hex' => $full['palette_hex']]));
        $this->assertEqualsCanonicalizing(['primary', 'secondary', 'background', 'text', 'accent'], array_column($legacy['color_roles'], 'role'));
        $this->assertSame(array_column($legacy['color_roles'], 'hex'), $legacy['palette_hex']);
        $customer = $this->source($full);
        $customer->update(['source_type' => 'customer']);
        $this->assertSame(self::EIGHT, $from($customer)['color_roles']);
        $this->assertSame(self::EIGHT, $from($this->source($full, 'full_design'))['color_roles']);
        $this->assertSame(self::EIGHT, $this->mix('', ['styleId' => $this->style($full)->id])->resolvedDna['color_mood']['color_roles']);
        $manual = $this->mix('', ['dnaSources' => ['color_mood' => $ref->id], 'overrides' => ['color_mood' => $full]]);
        $this->assertSame(self::EIGHT, $manual->resolvedDna['color_mood']['color_roles']);
    }

    /** INPUT: Hai nguồn khác nhau. OUTPUT: Prompt sạch, chốt mượn đúng màu và nguồn A dù kho đã đổi. */
    public function test_palette_hybrid(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $this->mock(VisualStyleEmbeddingService::class)->shouldReceive('isEnabled')->andReturnFalse();
        $this->style();
        $ref = $this->source(['color_roles' => self::EIGHT, 'palette_hex' => array_column(self::EIGHT, 'hex')]);
        $ref->update(['title' => 'Tem nhãn cà phê rang xay']);
        $pack = app(VisualExplorationPackService::class)->planPack(new VisualExplorationPackRequestDto(
            caseId: 'ghep-mau', briefText: 'Tem nhãn cà phê rang xay', designType: 'print_label',
        ))->load('variants.mix');
        $a = $pack->variants->firstWhere('slot_code', 'A');
        $base = $pack->variants->first(fn ($variant) => ! isset($variant->dna_sources_json['color_mood']));
        $this->assertNotNull($base);
        $color = $a->mix->resolved_dna_json['color_mood'];
        $this->assertSame(['#DA2424', '#1D4ED8', '#2E7D32', '#FFFFFF', '#18181B'], $color['palette_hex']);
        $this->assertStringContainsString('#DA2424', $a->compiled_prompt_text);
        foreach (['#F59E0B', '#78350F', '#7C3AED'] as $hex) {
            $this->assertStringNotContainsStringIgnoringCase($hex, $a->compiled_prompt_text);
        }
        $ref->latestAnalysis->update(['raw_dna_json' => ['color_mood' => ['palette_hex' => ['#123456']]]]);
        $locked = app(VisualExplorationSelectionService::class)->selectVariant($pack, $base, hybridSections: ['color_mood' => 'A'])->lockedMix;
        $this->assertSame("ref:$ref->id", $locked->dna_sources_json['color_mood']);
        $this->assertSame($color, $locked->resolved_dna_json['color_mood']);
    }

    /** INPUT: Bản chốt cũ có bốn màu nhấn. OUTPUT: Sửa nội dung không rút lại bảng đã lưu. */
    public function test_old_locked_palette(): void
    {
        $full = ['color_roles' => self::EIGHT, 'palette_hex' => array_column(self::EIGHT, 'hex')];
        $ref = $this->source($full);
        $old = $this->mix('', ['dnaSources' => ['color_mood' => $ref->id], 'lockByUser' => true]);
        $saved = VisualStyleMix::findOrFail($old->mixId);
        $saved->update(['resolved_dna_json' => ['color_mood' => $full] + $old->resolvedDna]);
        $this->assertSame($full, $this->mix('Thêm họa tiết lá')->resolvedDna['color_mood']);
        $this->assertSame($full, $saved->fresh()->resolved_dna_json['color_mood']);
    }

    /** CHỨC NĂNG: Kiểm tra bảng cũ. INPUT: Mã không vai trò. OUTPUT: Suy hoặc thêm đúng vai trò. SIDE EFFECT: Ghi SQLite. */
    public function test_legacy_and_missing_roles(): void
    {
        $style = $this->style(['palette_hex' => ['#000000', '#FFFFFF', '#DC2626'], 'background_color' => '#000000']);
        $mix = $this->mix('chữ vàng', ['styleId' => $style->id]);
        $this->assertSame(['#000000', '#F59E0B', '#DC2626'], $mix->resolvedDna['color_mood']['palette_hex']);
        $sparse = $this->style(['palette_hex' => ['#111111']]);
        $color = $this->mix('nền trắng chữ đỏ', ['styleId' => $sparse->id])->resolvedDna['color_mood'];
        $this->assertSame(['primary' => '#111111', 'background' => '#FFFFFF', 'text' => '#DC2626'], array_column($color['color_roles'], 'hex', 'role'));
    }

    /** CHỨC NĂNG: Soát prompt thật. INPUT: Đổi bảng và đổi riêng mô tả. OUTPUT: Không lọt tông cũ. SIDE EFFECT: Ghi SQLite. */
    public function test_prompt_and_metrics(): void
    {
        $style = $this->style();
        $mix = $this->mix('đổi sang màu xanh dương', ['styleId' => $style->id]);
        $prompt = $this->compile($mix)['prompt'];
        foreach ([...array_column(self::ROLES, 'hex'), 'warm', 'sepia', 'cozy', 'vintage_film', 'obsolete'] as $old) {
            $this->assertStringNotContainsStringIgnoringCase($old, $prompt);
        }
        $this->assertStringContainsString('#1D4ED8', $prompt);
        $this->assertSame('cool', $mix->resolvedDna['color_mood']['temperature']);
        $this->assertSame('vivid', $mix->resolvedDna['color_mood']['saturation']);
        $this->assertSame('low', $mix->resolvedDna['color_mood']['contrast']);
        $resolver = app(VisualColorRoleResolver::class);
        $initial = $style->dna_json['color_mood'];
        $this->assertSame($initial, $resolver->mergeLayer($initial, ['palette_hex' => $initial['palette_hex']]));
        $changed = $resolver->mergeLayer($initial, ['palette_hex' => ['#1D4ED8'], 'grade' => 'pastel']);
        $this->assertSame('pastel', $changed['grade']);
        $this->assertSame('cool', $changed['temperature']);
        $this->assertArrayNotHasKey('mood_group', $changed);
    }

    /** CHỨC NĂNG: Kiểm tra lệnh cấm. INPUT: Màu gần, cùng tên, chọn lại. OUTPUT: Câu cấm chính xác. SIDE EFFECT: Ghi SQLite. */
    public function test_avoid_and_restore(): void
    {
        $mix = $this->mix('nền trắng chữ đỏ, bỏ màu vàng', ['styleId' => $this->style()->id, 'lockByUser' => true]);
        $this->assertContains('Màu theo yêu cầu: Nền trắng (#FFFFFF), Chữ đỏ (#DC2626)', $mix->overriddenSummary);
        $this->assertContains('Không dùng: vàng', $mix->excludedSummary);
        $this->assertStringContainsString('Không dùng màu vàng', $this->compile($mix)['negative_prompt']);
        $this->assertNotContains('#F59E0B', $mix->resolvedDna['color_mood']['palette_hex']);
        $next = $this->mix('viền vàng, đừng dùng nền trắng');
        $this->assertContains('color_role_missing_after_avoid', array_column($next->warnings, 'code'));
        $this->assertArrayNotHasKey('background_color', $next->resolvedDna['color_mood']);
        $this->assertContains('Không dùng nền trắng', $next->resolvedDna['subject_rules']['forbidden']);
        $this->assertNotContains('Không dùng màu vàng', $next->resolvedDna['subject_rules']['forbidden']);
        $this->assertNotContains('Không dùng nền trắng', $this->mix('nền trắng')->resolvedDna['subject_rules']['forbidden']);
        $style = $this->style(['color_roles' => [
            ['role' => 'background', 'hex' => '#F0F0F0'], ['role' => 'text', 'hex' => '#F0F0F0'],
            ['role' => 'primary', 'hex' => '#FF0000'],
        ]]);
        $match = $this->mix('tránh nền trắng, bỏ màu đỏ, chữ đỏ', ['caseId' => 'gan', 'styleId' => $style->id]);
        $this->assertSame(['#DC2626', '#FF0000'], $match->resolvedDna['color_mood']['palette_hex']);
        $banned = $this->mix('tránh nền trắng, bỏ màu đỏ', ['caseId' => 'gan']);
        $this->assertSame(['text' => '#F0F0F0'], array_column($banned->resolvedDna['color_mood']['color_roles'], 'hex', 'role'));
    }

    /** CHỨC NĂNG: Kiểm tra tương phản. INPUT: Màu gần nhau. OUTPUT: Mã, tỷ số và gợi ý. SIDE EFFECT: Ghi SQLite. */
    public function test_contrast(): void
    {
        $mix = $this->mix('nền trắng chữ vàng, viền đen');
        $warning = array_column($mix->warnings, 'message', 'code')['color_contrast_low'];
        foreach (['#FFFFFF', '#F59E0B', '#18181B', ':1'] as $text) {
            $this->assertStringContainsString($text, $warning);
        }
        $this->assertSame(['#FFFFFF', '#F59E0B', '#18181B'], $mix->resolvedDna['color_mood']['palette_hex']);
        $alternative = $this->mix('nền trắng chữ vàng, viền #123456');
        $this->assertStringContainsString('Gợi ý dùng chữ #123456', array_column($alternative->warnings, 'message', 'code')['color_contrast_low']);
        $limited = $this->mix('nền trắng chữ vàng, in màu hồng, viền #123456', ['printProfile' => ['max_colors' => 2]]);
        $this->assertStringContainsString('Gợi ý dùng chữ #18181B', array_column($limited->warnings, 'message', 'code')['color_contrast_low']);
        $single = $this->mix('nền trắng, in màu vàng', ['printProfile' => ['max_colors' => 1]]);
        $this->assertContains('color_contrast_low', array_column($single->warnings, 'code'));
    }

    /** CHỨC NĂNG: Kiểm tra số mực. INPUT: Bảng đảo thứ tự. OUTPUT: Ưu tiên chữ, chủ đạo và phụ. SIDE EFFECT: Ghi SQLite. */
    public function test_ink_limits(): void
    {
        $roles = array_reverse(self::ROLES);
        $style = $this->style(['color_roles' => $roles, 'palette_hex' => array_column($roles, 'hex')]);
        foreach ([2, 3, 4] as $max) {
            $mix = $this->mix('', ['styleId' => $style->id, 'printProfile' => ['max_colors' => $max]]);
            $warnings = array_column($mix->warnings, 'message', 'code');
            $color = $mix->resolvedDna['color_mood'];
            if ($max === 4) {
                $this->assertSame($roles, $color['color_roles']);
                $this->assertArrayNotHasKey('print_profile_color_limit_applied', $warnings);
                continue;
            }
            $this->assertSame(array_slice(array_column(self::ROLES, 'hex'), 0, $max + 1), $color['palette_hex']);
            foreach (['#18181B', '#78350F', 'nếu in cả màu nền thì nền cũng tính là một màu mực'] as $part) {
                $this->assertStringContainsString($part, $warnings['print_profile_color_limit_applied']);
            }
        }
    }

    /** CHỨC NĂNG: Phân biệt sửa chữ và đổi màu chữ. INPUT: Brief nối tiếp. OUTPUT: Nhánh và cảnh báo. SIDE EFFECT: Ghi SQLite. */
    public function test_minor_edits(): void
    {
        $mix = $this->mix('nền xanh, nền nhạt hơn', ['styleId' => $this->style()->id, 'lockByUser' => true]);
        $this->assertCount(1, array_keys(array_column($mix->warnings, 'code'), 'color_intent_unclear'));
        $minor = $this->mix('giữ nguyên, chỉ sửa chữ, nền nhạt hơn');
        $this->assertTrue($minor->preservedPreviousLayout);
        $this->assertNotContains('color_intent_unclear', array_column($minor->warnings, 'code'));
        $changed = $this->mix('giữ nguyên, chỉ đổi chữ sang màu đỏ');
        $this->assertFalse($changed->preservedPreviousLayout);
        $this->assertSame('#DC2626', $changed->resolvedDna['color_mood']['color_roles'][1]['hex']);
        $this->assertFalse($this->mix('giữ nguyên, chỉ sửa chữ, bỏ màu vàng')->preservedPreviousLayout);
    }

    /** CHỨC NĂNG: Cô lập API. INPUT: Không. OUTPUT: Phiên có quyền. SIDE EFFECT: Tạo tài khoản thử SQLite. */
    private function login(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $this->mock(VisualStyleEmbeddingService::class)->shouldReceive('isEnabled')->andReturnFalse();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user = User::create(['name' => 'Kiểm thử', 'email' => 'mau@example.test', 'password' => bin2hex(random_bytes(16))]);
        foreach (['visual.style.view', 'visual.style.create'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'admin'));
        }
        $this->actingAs($user, 'sanctum');
    }

    /** CHỨC NĂNG: Kiểm tra ba API. INPUT: Xác nhận nhân viên. OUTPUT: JSON và mọi nhánh đúng màu. SIDE EFFECT: Ghi SQLite. */
    public function test_staff_api(): void
    {
        $this->login();
        $style = $this->style();
        $this->style(['palette_hex' => ['#123456', '#ABCDEF']]);
        $intent = ['roles' => [['role' => 'primary', 'hex' => '#1D4ED8']], 'avoid' => [['hex' => '#F59E0B', 'name' => 'vàng']]];
        $input = [
            'case_id' => 'staff', 'brief_text' => 'Tem nhãn cà phê màu nước viết tay, nền đỏ',
            'design_type' => 'print_label', 'overrides' => ['color_intent' => $intent],
        ];
        $match = $this->postJson(self::API.'styles/match', $input)->assertOk()
            ->assertJsonPath('data.parsed_brief.color_intent.source', 'staff')
            ->assertJsonPath('data.parsed_brief.target_colors_hex', ['#1D4ED8']);
        $parsed = $match->json('data.parsed_brief.color_intent');
        $this->assertSame(['role' => 'primary', 'hex' => '#1D4ED8', 'name' => null], $parsed['roles'][0]);
        $this->assertNull($parsed['avoid'][0]['role']);
        $this->assertSame([], $parsed['questions']);
        $this->assertSame($parsed, VisualMatch::findOrFail($match->json('data.match_id'))->query_constraints_json['color_intent']);

        $request = $input + ['style_id' => $style->id];
        $request['overrides']['color_mood'] = ['grade' => 'pastel'];
        $response = $this->postJson(self::API.'styles/mix/resolve', $request)->assertOk()
            ->assertJsonPath('data.resolved_dna.color_mood.palette_hex', ['#1D4ED8'])
            ->assertJsonPath('data.resolved_dna.color_mood.grade', 'pastel');
        $saved = VisualStyleMix::findOrFail($response->json('data.mix_id'));
        $this->assertSame($intent, $saved->overrides_json['color_intent']);
        $request['overrides']['color_mood'] = ['palette_hex' => ['#123456']];
        $this->postJson(self::API.'styles/mix/resolve', $request)->assertOk()
            ->assertJsonPath('data.resolved_dna.color_mood.palette_hex', ['#123456']);
        $request['overrides'] = ['color_intent' => []];
        $this->postJson(self::API.'styles/mix/resolve', $request)->assertOk()
            ->assertJsonPath('data.resolved_dna.color_mood.palette_hex', array_column(self::ROLES, 'hex'));
        $packId = $this->postJson(self::API.'explorations/plan', $input + ['strategy' => 'quick_3'])
            ->assertCreated()->json('data.pack.id');
        $ids = VisualExplorationVariant::where('pack_id', $packId)->pluck('visual_style_mix_id');
        $this->assertGreaterThan(1, $ids->count());
        foreach ($ids as $id) {
            $branch = VisualStyleMix::findOrFail($id);
            $this->assertSame($intent, $branch->overrides_json['color_intent']);
            $this->assertSame(['#1D4ED8'], $branch->resolved_dna_json['color_mood']['palette_hex']);
        }
    }

    /** CHỨC NĂNG: Rules dùng được ngoài HTTP như công cụ AI gọi. INPUT: Vai trò trùng và hợp lệ. OUTPUT: Lỗi đúng chỗ. */
    public function test_rules_outside_http(): void
    {
        $row = ['role' => 'text', 'hex' => '#123456'];
        $check = static fn (array $roles) => Validator::make([
            'case_id' => 'tool', 'brief_text' => 'tem', 'overrides' => ['color_intent' => ['roles' => $roles]],
        ], (new PlanVisualExplorationRequest())->rules());
        $this->assertTrue($check([$row])->passes());
        $this->assertTrue($check([$row, $row])->fails());
        $this->assertTrue($check([['role' => 'accent'] + $row, ['role' => 'accent', 'hex' => '#654321']])->passes());
    }

    /** CHỨC NĂNG: Kiểm tra lỗi API. INPUT: Mã sai, khóa thừa, vai trò trùng. OUTPUT: 422. SIDE EFFECT: Ghi SQLite. */
    public function test_invalid_api(): void
    {
        $this->login();
        $row = ['role' => 'text', 'hex' => '#123456'];
        $input = ['case_id' => 'bad', 'brief_text' => 'tem nhãn', 'overrides' => ['color_intent' => [
            'roles' => [$row, $row, ['role' => 'other', 'hex' => '#abc']],
            'avoid' => array_fill(0, 9, ['hex' => '123456', 'role' => 'invalid']),
            'questions' => [str_repeat('á', 201)],
        ]]];
        foreach (['styles/mix/resolve', 'styles/match', 'explorations/plan'] as $endpoint) {
            $error = $this->postJson(self::API.$endpoint, $input)->assertUnprocessable()->assertJsonValidationErrors([
                'overrides.color_intent.roles.0.role', 'overrides.color_intent.roles.2.role', 'overrides.color_intent.roles.2.hex',
                'overrides.color_intent.avoid', 'overrides.color_intent.avoid.0.hex', 'overrides.color_intent.avoid.0.role',
                'overrides.color_intent.questions.0',
            ])->json('errors');
            $this->assertSame('Mã màu phải có dạng #RRGGBB.', $error['overrides.color_intent.roles.2.hex'][0]);
        }
        $input['overrides'] = ['color_mood' => ['palette_hex' => ['#123456']]];
        $this->assertTrue(Validator::make($input, (new PlanVisualExplorationRequest())->rules())->passes());
        $input['overrides']['color_mood']['palette_hex'] = ['sai'];
        $this->postJson(self::API.'explorations/plan', $input)->assertUnprocessable()->assertJsonValidationErrors('overrides.color_mood.palette_hex.0');
        $input['overrides'] = ['other' => []];
        $this->postJson(self::API.'explorations/plan', $input)->assertUnprocessable()->assertJsonValidationErrors('overrides');
        $input['overrides'] = ['color_intent' => ['roles' => array_slice(self::ROLES, -2)]];
        $this->postJson(self::API.'styles/mix/resolve', $input)->assertOk();
    }
}
