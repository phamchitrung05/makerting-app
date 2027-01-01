<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualExplorationAngle;
use Modules\VisualStyle\Enums\VisualExplorationPackStatus;
use Modules\VisualStyle\Enums\VisualStyleMixStatus;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualExplorationPack;
use Modules\VisualStyle\Models\VisualExplorationVariant;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleMix;
use Modules\VisualStyle\Services\Exploration\CustomerVisualTasteService;
use Modules\VisualStyle\Services\Exploration\VisualExplorationSelectionService;
use RuntimeException;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test Task 2.3a — Kiểm tra dịch vụ chốt mẫu và
 * khóa công thức `VisualExplorationSelectionService` (chốt đơn, ghép nhóm
 * DNA giữa các slot, gột sạch tên khách cũ, bấm trùng, đổi mẫu, lỗi đầu vào
 * và gọi/bỏ qua `CustomerVisualTasteService::rebuildProfile`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - test_select_variant_locks_mix_supersedes_previous_and_rebuilds_customer_taste(): chốt B, khóa mix gốc, superseded bản cũ.
 * - test_select_variant_merges_hybrid_sections_and_removes_missing_donor_sources(): ghép typography & color_mood từ A.
 * - test_select_variant_scrubs_exclusions_from_style_and_references_without_mutating_branch_mix(): xóa tên khách cũ, giữ hex/số.
 * - test_hybrid_frame_fields_follow_composition_not_background(): kiểu khung đi theo mẫu cho bố cục, không theo mẫu cho nền.
 * - test_variant_using_revoked_reference_cannot_be_selected(): chặn chốt ảnh thu hồi.
 * - test_switching_between_hybrid_and_plain_formula_of_same_variant_relocks(): đổi cách ghép trên cùng mẫu.
 * - test_duplicate_selection_is_idempotent_and_switching_to_other_variant_relocks(): bấm trùng không tạo mix, đổi C tạo mix mới.
 * - test_invalid_inputs_throw_exception_and_leave_pack_and_mixes_unchanged(): mọi lỗi đầu vào đều ném ngoại lệ, không sửa DB.
 * - test_skips_taste_rebuild_without_customer_and_ignores_taste_rebuild_failure(): không có customer_id hoặc rebuild lỗi vẫn chốt.
 * - createStyle(): helper tạo VisualStyle test.
 * - createPack(): helper tạo VisualExplorationPack test.
 * - createVariantWithMix(): helper tạo biến thể kèm mix nhánh.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Phương án mẫu và các nhóm DNA được chọn.
 * - OUTPUT: Kiểm tra bản phối đã chốt và dữ liệu liên quan.
 * =====================================================================
 */
class VisualExplorationSelectionServiceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * CHỨC NĂNG: Chốt phương án B -> tạo mix khóa trên case gốc với DNA giống hệt B,
     * chuyển mix cũ sang superseded, giữ nguyên mix nhánh, chỉ 1 is_selected và gọi rebuildProfile 1 lần.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: ghi DB SQLite test.
     */
    public function test_select_variant_locks_mix_supersedes_previous_and_rebuilds_customer_taste(): void
    {
        $style = $this->createStyle('Phong cách Mộc Ấm');
        $pack = $this->createPack('CASE-SEL-001', 42);

        $previousCaseMix = VisualStyleMix::query()->create([
            'case_id'           => $pack->case_id,
            'brief_version'     => 1,
            'style_id'          => $style->id,
            'style_version'     => 1,
            'design_type'       => VisualDesignType::PrintLabel->value,
            'resolved_dna_json' => ['composition' => ['layout' => 'old_grid']],
            'status'            => VisualStyleMixStatus::Resolved->value,
        ]);

        $dnaA = [
            'composition'    => ['layout' => 'centered'],
            'color_mood'     => ['palette' => ['#111111', '#EEEEEE']],
            'section_states' => ['composition' => 'applicable', 'color_mood' => 'applicable'],
        ];
        $dnaB = [
            'composition'    => ['layout' => 'asymmetric_split'],
            'typography'     => ['font_family' => 'serif_editorial', 'weight' => 700],
            'color_mood'     => ['palette' => ['#C81E1E', '#F59E0B']],
            'section_states' => [
                'composition' => 'applicable',
                'typography'  => 'applicable',
                'color_mood'  => 'applicable',
            ],
        ];

        [$variantA, $mixA] = $this->createVariantWithMix($pack, 'A', $style, $dnaA, ['typography' => 'ref:10'], 1);
        [$variantB, $mixB] = $this->createVariantWithMix($pack, 'B', $style, $dnaB, ['typography' => 'ref:22'], 2);

        $this->mock(CustomerVisualTasteService::class, function ($mock): void {
            $mock->shouldReceive('rebuildProfile')->once()->with(42)->andReturn(null);
        });

        $service = app(VisualExplorationSelectionService::class);
        $updated = $service->selectVariant($pack, $variantB, '  Ưng bố cục và chữ mẫu B  ', [], 7);

        $this->assertSame(VisualExplorationPackStatus::Selected, $updated->status);
        $this->assertSame($variantB->id, $updated->selected_variant_id);
        $this->assertSame('Ưng bố cục và chữ mẫu B', $updated->selected_feedback);
        $this->assertNotNull($updated->selected_at);
        $this->assertTrue($updated->relationLoaded('variants'));
        $this->assertTrue($updated->relationLoaded('selectedVariant'));
        $this->assertTrue($updated->relationLoaded('lockedMix'));

        $lockedMix = $updated->lockedMix;
        $this->assertNotNull($lockedMix);
        $this->assertSame($pack->case_id, $lockedMix->case_id);
        $this->assertSame(2, $lockedMix->brief_version);
        $this->assertSame(VisualStyleMixStatus::Locked, $lockedMix->status);
        $this->assertTrue($lockedMix->locked_by_user);
        $this->assertSame(7, $lockedMix->locked_by);
        $this->assertSame($dnaB, $lockedMix->resolved_dna_json);
        $this->assertSame(['typography' => 'ref:22'], $lockedMix->dna_sources_json);

        $previousCaseMix->refresh();
        $this->assertSame(VisualStyleMixStatus::Superseded, $previousCaseMix->status);

        $mixA->refresh();
        $mixB->refresh();
        $this->assertSame(VisualStyleMixStatus::Draft, $mixA->status);
        $this->assertSame(VisualStyleMixStatus::Draft, $mixB->status);

        $variantA->refresh();
        $variantB->refresh();
        $this->assertFalse($variantA->is_selected);
        $this->assertTrue($variantB->is_selected);
        $this->assertSame(1, VisualExplorationVariant::query()->where('pack_id', $pack->id)->where('is_selected', true)->count());
    }

    /**
     * CHỨC NĂNG: Ghép `['typography'=>'a','color_mood'=>'A']` vào B -> 2 nhóm lấy trọn từ A,
     * nhóm còn lại giữ từ B; `dna_sources` cập nhật đúng và xóa khóa khi A không có nguồn mà B có.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: ghi DB SQLite test.
     */
    public function test_select_variant_merges_hybrid_sections_and_removes_missing_donor_sources(): void
    {
        $style = $this->createStyle('Phong cách Tạp chí');
        $pack = $this->createPack('CASE-SEL-002', null);

        $dnaA = [
            'composition'    => ['layout' => 'grid_a'],
            'typography'     => ['font_family' => 'handwritten_brush', 'tracking' => 'wide'],
            'color_mood'     => ['palette' => ['#0F766E', '#FEF3C7']],
            'section_states' => [
                'composition' => 'applicable',
                'typography'  => 'applicable',
                'color_mood'  => 'applicable',
            ],
        ];
        $dnaB = [
            'composition'    => ['layout' => 'poster_b'],
            'typography'     => ['font_family' => 'sans_bold'],
            'color_mood'     => ['palette' => ['#991B1B', '#FFFFFF']],
            'decoration'     => ['border' => 'gold_foil'],
            'section_states' => [
                'composition' => 'applicable',
                'typography'  => 'unset',
                'color_mood'  => 'unset',
                'decoration'  => 'applicable',
            ],
        ];

        [$variantA] = $this->createVariantWithMix($pack, 'A', $style, $dnaA, ['typography' => 'ref:11'], 1);
        [$variantB] = $this->createVariantWithMix(
            $pack,
            'B',
            $style,
            $dnaB,
            ['typography' => 'ref:22', 'color_mood' => 'ref:23', 'composition' => 'ref:24'],
            2,
        );

        $this->mock(CustomerVisualTasteService::class, function ($mock): void {
            $mock->shouldNotReceive('rebuildProfile');
        });

        $updated = app(VisualExplorationSelectionService::class)->selectVariant(
            $pack,
            $variantB,
            null,
            ['typography' => 'a', 'color_mood' => 'A', 'decoration' => 'b'],
        );

        $lockedMix = $updated->lockedMix;
        $this->assertNotNull($lockedMix);
        $this->assertSame($dnaB['composition'], $lockedMix->resolved_dna_json['composition']);
        $this->assertSame($dnaB['decoration'], $lockedMix->resolved_dna_json['decoration']);
        $this->assertSame($dnaA['typography'], $lockedMix->resolved_dna_json['typography']);
        $this->assertSame($dnaA['color_mood'], $lockedMix->resolved_dna_json['color_mood']);
        $this->assertSame('applicable', $lockedMix->resolved_dna_json['section_states']['typography']);
        $this->assertSame('applicable', $lockedMix->resolved_dna_json['section_states']['color_mood']);

        $this->assertSame([
            'typography'  => 'ref:11',
            'composition' => 'ref:24',
        ], $lockedMix->dna_sources_json);
        $this->assertArrayNotHasKey('color_mood', $lockedMix->dna_sources_json);
        $this->assertSame($variantB->id, $updated->selected_variant_id);
        $this->assertFalse($variantA->fresh()->is_selected);
        $this->assertTrue($variantB->fresh()->is_selected);
    }

    /**
     * CHỨC NĂNG: Tên khách cũ từ Style và từ ảnh `ref:N` bị xóa sạch trong mix đã khóa;
     * chuỗi rỗng bị bỏ; mã hex, số, bool và `section_states` còn nguyên; mix nhánh không đổi.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: ghi DB SQLite test.
     */
    public function test_select_variant_scrubs_exclusions_from_style_and_references_without_mutating_branch_mix(): void
    {
        $style = $this->createStyle('Phong cách Trà Cổ Điển', [
            'content_exclusions' => [
                'brand_names'  => ['Tiệm Trà Cũ'],
                'contact_info' => ['0901234567'],
            ],
        ]);

        $reference = VisualReference::query()->create([
            'title' => 'Ảnh mẫu chữ cũ',
        ]);
        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $reference->id,
            'raw_dna_json'        => [
                'content_exclusions' => [
                    'brand_names' => ['Xưởng Bánh Minh Anh'],
                ],
            ],
            'is_stale'            => false,
        ]);

        $pack = $this->createPack('CASE-SEL-003', null);

        $branchDna = [
            'typography'     => [
                'headline_note' => 'Chữ viết tay Tiệm Trà Cũ nổi bật',
                'only_brand'    => 'Xưởng Bánh Minh Anh',
                'font_size'     => 24,
                'uppercase'     => true,
            ],
            'color_mood'     => [
                'palette' => ['#C81E1E', 'Tiệm Trà Cũ', '#F59E0B'],
                'ratio'   => 0.75,
            ],
            'section_states' => [
                'typography' => 'applicable',
                'color_mood' => 'applicable',
            ],
        ];

        [$variantB, $branchMix] = $this->createVariantWithMix(
            $pack,
            'B',
            $style,
            $branchDna,
            ['typography' => 'ref:'.$reference->id],
            1,
        );

        $this->mock(CustomerVisualTasteService::class, function ($mock): void {
            $mock->shouldNotReceive('rebuildProfile');
        });

        $updated = app(VisualExplorationSelectionService::class)->selectVariant($pack, $variantB);
        $lockedDna = $updated->lockedMix?->resolved_dna_json;

        $this->assertIsArray($lockedDna);
        $this->assertSame('Chữ viết tay nổi bật', $lockedDna['typography']['headline_note']);
        $this->assertArrayNotHasKey('only_brand', $lockedDna['typography']);
        $this->assertSame(24, $lockedDna['typography']['font_size']);
        $this->assertTrue($lockedDna['typography']['uppercase']);
        $this->assertSame(['#C81E1E', '#F59E0B'], $lockedDna['color_mood']['palette']);
        $this->assertSame(0.75, $lockedDna['color_mood']['ratio']);
        $this->assertSame($branchDna['section_states'], $lockedDna['section_states']);

        $branchMix->refresh();
        $this->assertSame($branchDna, $branchMix->resolved_dna_json);
    }

    /**
     * CHỨC NĂNG: Bấm trùng cùng variant không ghép/không feedback mới -> không tạo mix mới;
     * đổi sang C -> tạo mix mới, B hết `is_selected` và C thành `is_selected`.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: ghi DB SQLite test.
     */
    public function test_duplicate_selection_is_idempotent_and_switching_to_other_variant_relocks(): void
    {
        $style = $this->createStyle('Phong cách Tối Giản');
        $pack = $this->createPack('CASE-SEL-004', 55);

        [$variantA] = $this->createVariantWithMix($pack, 'A', $style, ['composition' => ['layout' => 'a']], [], 1);
        [$variantB] = $this->createVariantWithMix($pack, 'B', $style, ['composition' => ['layout' => 'b']], [], 2);
        [$variantC] = $this->createVariantWithMix($pack, 'C', $style, ['composition' => ['layout' => 'c']], [], 3);

        $this->mock(CustomerVisualTasteService::class, function ($mock): void {
            $mock->shouldReceive('rebuildProfile')->twice()->with(55)->andReturn(null);
        });

        $service = app(VisualExplorationSelectionService::class);

        $first = $service->selectVariant($pack, $variantB);
        $firstMixId = $first->locked_case_mix_id;
        $this->assertSame(1, VisualStyleMix::query()->where('case_id', $pack->case_id)->count());

        $duplicate = $service->selectVariant($pack, $variantB);
        $this->assertSame($firstMixId, $duplicate->locked_case_mix_id);
        $this->assertSame(1, VisualStyleMix::query()->where('case_id', $pack->case_id)->count());

        $switched = $service->selectVariant($pack, $variantC, 'Đổi sang mẫu C');
        $this->assertNotSame($firstMixId, $switched->locked_case_mix_id);
        $this->assertSame($variantC->id, $switched->selected_variant_id);
        $this->assertSame(2, VisualStyleMix::query()->where('case_id', $pack->case_id)->count());
        $this->assertFalse($variantA->fresh()->is_selected);
        $this->assertFalse($variantB->fresh()->is_selected);
        $this->assertTrue($variantC->fresh()->is_selected);
    }

    /**
     * CHỨC NĂNG: Chốt "B ghép chữ A" rồi đổi lại B gốc phải khóa lại; bấm trùng bản ghép kèm góp ý chỉ lưu góp ý.
     */
    public function test_switching_between_hybrid_and_plain_formula_of_same_variant_relocks(): void
    {
        $style = $this->createStyle('Phong cách Ghép');
        $pack = $this->createPack('CASE-SEL-HYB', null);
        $this->createVariantWithMix($pack, 'A', $style, ['typography' => ['style' => 'a']], [], 1);
        [$variantB] = $this->createVariantWithMix($pack, 'B', $style, ['typography' => ['style' => 'b']], [], 2);
        $service = app(VisualExplorationSelectionService::class);
        $mixCount = static fn (): int => VisualStyleMix::query()->where('case_id', $pack->case_id)->count();

        $service->selectVariant($pack, $variantB, null, ['typography' => 'A']);
        $again = $service->selectVariant($pack, $variantB, 'Thích chữ mẫu A', ['typography' => 'A']);
        $this->assertSame(1, $mixCount());
        $this->assertSame('Thích chữ mẫu A', $again->selected_feedback);
        $this->assertSame('a', $again->lockedMix->resolved_dna_json['typography']['style']);

        $plain = $service->selectVariant($pack, $variantB);
        $this->assertSame(2, $mixCount());
        $this->assertSame('b', $plain->lockedMix->resolved_dna_json['typography']['style']);
    }

    /**
     * CHỨC NĂNG: Chốt ghép chéo giữ đủ bốn trường khung theo bố cục, kể cả khi thay nền.
     * INPUT : Ba mẫu có khung khác nhau. OUTPUT: Kiểm tra từng trường của bản đã khóa.
     */
    public function test_hybrid_frame_fields_follow_composition_not_background(): void
    {
        $style = $this->createStyle('Style ghép khung');
        $pack = $this->createPack('case-ghep-khung', null);
        $this->createVariantWithMix($pack, 'A', $style, [
            'composition' => ['framing' => 'bo_cuc_a'],
            'environment' => ['frame_style' => 'khung_a', 'surface_texture' => 'nen_a'],
        ], [], 1);
        [$variantB] = $this->createVariantWithMix($pack, 'B', $style, [
            'composition' => ['framing' => 'bo_cuc_b'],
            'environment' => [
                'frame_style' => 'khung_b', 'corner_style' => 'goc_b', 'surface_texture' => 'nen_b',
                'layout_split' => 'arch', 'frame_details' => ['viền kép'],
            ],
        ], [], 2);
        $this->createVariantWithMix($pack, 'C', $style, ['composition' => ['framing' => 'bo_cuc_c']], [], 3);

        // [phần mượn, bố cục, kiểu khung, góc, nền]
        $cases = [
            [['composition' => 'A'], 'bo_cuc_a', 'khung_a', null, 'nen_b'],
            [['environment' => 'A'], 'bo_cuc_b', 'khung_b', 'goc_b', 'nen_a'],
            [['composition' => 'A', 'environment' => 'A'], 'bo_cuc_a', 'khung_a', null, 'nen_a'],
            [['environment' => 'A', 'composition' => 'C'], 'bo_cuc_c', null, null, 'nen_a'],
            [['environment' => 'C'], 'bo_cuc_b', 'khung_b', 'goc_b', null],
            [['typography' => 'A'], 'bo_cuc_b', 'khung_b', 'goc_b', 'nen_b'],
        ];

        foreach ($cases as [$hybrid, $framing, $frame, $corner, $surface]) {
            $dna = app(VisualExplorationSelectionService::class)
                ->selectVariant($pack->fresh(), $variantB, null, $hybrid)
                ->lockedMix->resolved_dna_json;

            $label = json_encode($hybrid);
            $this->assertSame($framing, $dna['composition']['framing'], $label);
            $this->assertSame($frame, $dna['environment']['frame_style'] ?? null, $label);
            $this->assertSame($corner, $dna['environment']['corner_style'] ?? null, $label);
            $this->assertSame($framing === 'bo_cuc_b' ? 'arch' : null, $dna['environment']['layout_split'] ?? null, $label);
            $this->assertSame($framing === 'bo_cuc_b' ? ['viền kép'] : null, $dna['environment']['frame_details'] ?? null, $label);
            $this->assertSame($surface, $dna['environment']['surface_texture'] ?? null, $label);
        }
    }

    /** CHỨC NĂNG: Chặn chốt khi ảnh bị thu hồi. INPUT: Ảnh đã thu hồi. OUTPUT: Lỗi hoặc chốt bằng mẫu thay thế. */
    public function test_variant_using_revoked_reference_cannot_be_selected(): void
    {
        $style = $this->createStyle('Phong cách Thu Hồi');
        $pack = $this->createPack('CASE-SEL-REV', null);
        $ref = VisualReference::query()->create(['title' => 'Chữ bị thu hồi', 'status' => VisualReference::STATUS_REVOKED]);
        $this->createVariantWithMix($pack, 'A', $style, ['typography' => ['style' => 'a']], [], 1);
        [$variantB] = $this->createVariantWithMix($pack, 'B', $style, ['typography' => ['style' => 'b']], ['typography' => "ref:{$ref->id}"], 2);
        $service = app(VisualExplorationSelectionService::class);

        try {
            $service->selectVariant($pack, $variantB);
            $this->fail('Kỳ vọng chặn chốt mẫu dùng ảnh đã bị thu hồi.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString("#{$ref->id}", $e->getMessage());
        }
        $this->assertSame(VisualExplorationPackStatus::Ready, $pack->fresh()->status);

        $selected = $service->selectVariant($pack, $variantB, null, ['typography' => 'A']);
        $this->assertSame(VisualExplorationPackStatus::Selected, $selected->status);
    }

    /**
     * CHỨC NĂNG: Mỗi lỗi đầu vào ở bước 1 đều ném `InvalidArgumentException` tiếng Việt
     * và giữ nguyên trạng thái pack cùng tổng số mix trong DB.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: ghi DB SQLite test.
     */
    public function test_invalid_inputs_throw_exception_and_leave_pack_and_mixes_unchanged(): void
    {
        $style = $this->createStyle('Phong cách Kiểm Thử');
        $pack = $this->createPack('CASE-SEL-005', 10);
        $otherPack = $this->createPack('CASE-SEL-OTHER', 10);

        [$variantA] = $this->createVariantWithMix($pack, 'A', $style, ['composition' => ['layout' => 'a']], [], 1);
        [$variantForeign] = $this->createVariantWithMix($otherPack, 'A', $style, ['composition' => ['layout' => 'other']], [], 1);

        $variantNoMix = VisualExplorationVariant::query()->create([
            'pack_id'        => $pack->id,
            'slot_code'      => 'B',
            'branch_case_id' => VisualExplorationVariant::makeBranchCaseId($pack->case_id, $pack->id, 'B'),
            'label'          => 'Phương án B mất mix',
            'angle_key'      => VisualExplorationAngle::AltTypography,
            'style_id'       => $style->id,
            'sort_order'     => 2,
        ]);

        $this->mock(CustomerVisualTasteService::class, function ($mock): void {
            $mock->shouldNotReceive('rebuildProfile');
        });

        $service = app(VisualExplorationSelectionService::class);
        $initialMixCount = VisualStyleMix::query()->count();

        $cases = [
            'variant không thuộc pack' => fn () => $service->selectVariant($pack, $variantForeign),
            'variant không còn mix'    => fn () => $service->selectVariant($pack, $variantNoMix),
            'slot ghép không còn mix'  => fn () => $service->selectVariant($pack, $variantA, null, ['typography' => 'B']),
            'nhóm DNA lạ'              => fn () => $service->selectVariant($pack, $variantA, null, ['unknown_section' => 'A']),
            'slot không tồn tại'       => fn () => $service->selectVariant($pack, $variantA, null, ['typography' => 'Z']),
        ];

        foreach ($cases as $label => $callback) {
            try {
                $callback();
                $this->fail("Kỳ vọng ném InvalidArgumentException cho trường hợp: {$label}");
            } catch (InvalidArgumentException) {
                $this->assertSame(VisualExplorationPackStatus::Ready, $pack->fresh()->status, $label);
                $this->assertSame($initialMixCount, VisualStyleMix::query()->count(), $label);
            }
        }

        $pack->forceFill(['status' => VisualExplorationPackStatus::Generating->value])->save();

        try {
            $service->selectVariant($pack, $variantA);
            $this->fail('Kỳ vọng ném InvalidArgumentException khi pack đang Generating.');
        } catch (InvalidArgumentException) {
            $this->assertSame(VisualExplorationPackStatus::Generating, $pack->fresh()->status);
            $this->assertSame($initialMixCount, VisualStyleMix::query()->count());
        }
    }

    /**
     * CHỨC NĂNG: Không có `customer_id` thì không gọi `rebuildProfile`; khi `rebuildProfile`
     * ném lỗi thì việc chốt mẫu vẫn thành công và trả về pack đã khóa.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: ghi DB SQLite test.
     */
    public function test_skips_taste_rebuild_without_customer_and_ignores_taste_rebuild_failure(): void
    {
        $style = $this->createStyle('Phong cách Tự Nhiên');

        $packWithoutCustomer = $this->createPack('CASE-SEL-006A', null);
        [$variantNoCust] = $this->createVariantWithMix($packWithoutCustomer, 'A', $style, ['composition' => ['layout' => 'a']], [], 1);

        $packWithCustomer = $this->createPack('CASE-SEL-006B', 99);
        [$variantWithCust] = $this->createVariantWithMix($packWithCustomer, 'A', $style, ['composition' => ['layout' => 'b']], [], 1);

        $this->mock(CustomerVisualTasteService::class, function ($mock): void {
            $mock->shouldReceive('rebuildProfile')
                ->once()
                ->with(99)
                ->andThrow(new RuntimeException('Lỗi tạm thời khi dựng hồ sơ gu'));
        });

        $service = app(VisualExplorationSelectionService::class);

        $resNoCust = $service->selectVariant($packWithoutCustomer, $variantNoCust);
        $this->assertSame(VisualExplorationPackStatus::Selected, $resNoCust->status);
        $this->assertNotNull($resNoCust->locked_case_mix_id);

        $resWithCust = $service->selectVariant($packWithCustomer, $variantWithCust);
        $this->assertSame(VisualExplorationPackStatus::Selected, $resWithCust->status);
        $this->assertSame($variantWithCust->id, $resWithCust->selected_variant_id);
        $this->assertNotNull($resWithCust->locked_case_mix_id);
    }

    /** Tạo nhanh `VisualStyle` hoạt động phục vụ test chốt mẫu. */
    private function createStyle(string $name, array $dnaJson = []): VisualStyle
    {
        return VisualStyle::query()->create([
            'name'                  => $name,
            'schema_version'        => '2.0',
            'design_type'           => VisualDesignType::PrintLabel->value,
            'status'                => VisualStyleStatus::Active->value,
            'is_enabled'            => true,
            'active_version_number' => 1,
            'dna_json'              => $dnaJson,
        ]);
    }

    /** Tạo nhanh `VisualExplorationPack` ở trạng thái sẵn sàng chốt. */
    private function createPack(string $caseId, ?int $customerId): VisualExplorationPack
    {
        return VisualExplorationPack::query()->create([
            'case_id'     => $caseId,
            'customer_id' => $customerId,
            'design_type' => VisualDesignType::PrintLabel->value,
            'brief_text'  => 'Tem nhãn sản phẩm thử nghiệm.',
            'status'      => VisualExplorationPackStatus::Ready->value,
        ]);
    }

    /**
     * Tạo nhanh biến thể kèm mix nhánh riêng ở trạng thái Draft.
     *
     * @param  array<string, mixed>  $resolvedDna
     * @param  array<string, mixed>  $dnaSources
     * @return array{0: VisualExplorationVariant, 1: VisualStyleMix}
     */
    private function createVariantWithMix(
        VisualExplorationPack $pack,
        string $slotCode,
        VisualStyle $style,
        array $resolvedDna,
        array $dnaSources,
        int $sortOrder,
    ): array {
        $branchCaseId = VisualExplorationVariant::makeBranchCaseId($pack->case_id, $pack->id, $slotCode);

        $mix = VisualStyleMix::query()->create([
            'case_id'           => $branchCaseId,
            'brief_version'     => 1,
            'style_id'          => $style->id,
            'style_version'     => 1,
            'design_type'       => VisualDesignType::PrintLabel->value,
            'dna_sources_json'  => $dnaSources,
            'resolved_dna_json' => $resolvedDna,
            'status'            => VisualStyleMixStatus::Draft->value,
        ]);

        $variant = VisualExplorationVariant::query()->create([
            'pack_id'             => $pack->id,
            'slot_code'           => $slotCode,
            'branch_case_id'      => $branchCaseId,
            'label'               => "Phương án {$slotCode}",
            'angle_key'           => VisualExplorationAngle::BestFit,
            'visual_style_mix_id' => $mix->id,
            'style_id'            => $style->id,
            'dna_sources_json'    => $dnaSources,
            'sort_order'          => $sortOrder,
        ]);

        return [$variant, $mix];
    }
}
