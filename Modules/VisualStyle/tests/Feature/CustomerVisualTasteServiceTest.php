<?php

namespace Modules\VisualStyle\Tests\Feature;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualExplorationPackStatus;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Enums\VisualStyleMixStatus;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualCustomerTasteProfile;
use Modules\VisualStyle\Models\VisualExplorationPack;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleMix;
use Modules\VisualStyle\Services\Exploration\CustomerVisualTasteService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Task 2.3b — `CustomerVisualTasteService`
 * (tính lại hồ sơ gu từ nhiều pack và nhiều loại ấn phẩm, không cộng dồn
 * khi đổi lựa chọn, điểm boost có suy giảm 90 ngày + kẹp trần, công thức
 * gu cũ lọc Style tắt / ảnh thu hồi / ảnh đã xóa, nhận diện brief đổi
 * phong cách mới và xóa hồ sơ khi không còn pack nào).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - test_rebuild_profile_aggregates_two_design_types_scores_palette_and_summary()
 * - test_rebuild_profile_recomputes_from_scratch_when_pack_selection_changes()
 * - test_build_boost_map_filters_design_type_decays_at_90_days_and_caps_at_config()
 * - test_history_formula_handles_inactive_style_revoked_and_deleted_references()
 * - test_brief_requests_fresh_style_matches_expected_phrases_only()
 * - test_rebuild_profile_deletes_existing_profile_and_returns_null_when_no_packs()
 * - createStyle() / createReference() / createSelectedPack(): tiện ích dựng fixture.
 * =====================================================================
 */
class CustomerVisualTasteServiceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * CHỨC NĂNG: Tính hồ sơ gu từ nhiều pack thuộc 2 loại ấn phẩm (`print_label`, `poster`),
     *            kiểm tra score, thứ tự, 5 ngăn chất liệu, palette viết hoa tối đa 6 màu,
     *            câu tóm tắt tiếng Việt và giữ nguyên `disliked_traits_json`.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: ghi/đọc DB test.
     */
    public function test_rebuild_profile_aggregates_two_design_types_scores_palette_and_summary(): void
    {
        $customerId = 101;
        $styleClassic = $this->createStyle('Trà cổ điển', 'print_label');
        $styleModern = $this->createStyle('Trà hiện đại', 'print_label');
        $stylePoster = $this->createStyle('Poster sự kiện', 'poster');

        $typoA = $this->createReference(VisualIngredientCategory::Typography->value, 'Chữ thư pháp A');
        $typoB = $this->createReference(VisualIngredientCategory::Typography->value, 'Chữ serif B');
        $compA = $this->createReference(VisualIngredientCategory::LayoutFrame->value, 'Khung vòm A');
        $envA = $this->createReference(VisualIngredientCategory::BackgroundTexture->value, 'Nền giấy A');
        $decoA = $this->createReference(VisualIngredientCategory::DecorationMotif->value, 'Họa tiết sen A');

        // Tạo sẵn hồ sơ cũ có disliked_traits_json để xác nhận được giữ nguyên.
        VisualCustomerTasteProfile::query()->create([
            'customer_id'          => $customerId,
            'disliked_traits_json' => ['neon', 'qua_roi'],
            'selection_count'      => 99,
        ]);

        $t1 = Carbon::parse('2026-05-01 09:00:00');
        $t2 = Carbon::parse('2026-05-10 09:00:00');
        $t3 = Carbon::parse('2026-05-20 09:00:00');
        $t4 = Carbon::parse('2026-05-25 09:00:00');

        $this->createSelectedPack($customerId, 'print_label', $styleClassic, [
            'typography'  => 'ref:' . $typoA->id,
            'composition' => 'ref:' . $compA->id,
            'environment' => 'ref:' . $envA->id,
            'decoration'  => 'ref:' . $decoA->id,
        ], ['#111111', '#222222', '#333333', '#444444', 'invalid-hex'], $t1);

        $this->createSelectedPack($customerId, 'print_label', $styleClassic, [
            'typography' => 'ref:' . $typoA->id,
        ], ['#555555', '#666666'], $t2);

        $latestLabelPack = $this->createSelectedPack($customerId, 'print_label', $styleModern, [
            'typography' => 'ref:' . $typoB->id,
        ], ['#c81e1e', '#f59e0b', '#C81E1E'], $t3);

        $latestPack = $this->createSelectedPack($customerId, 'poster', $stylePoster, [
            'typography' => 'ref:' . $typoB->id,
        ], ['#0ea5e9'], $t4);

        // Pack chưa chốt và pack của khách khác phải bị bỏ qua.
        VisualExplorationPack::query()->create([
            'case_id'     => 'case-planned-ignored',
            'customer_id' => $customerId,
            'design_type' => 'print_label',
            'brief_text'  => 'brief planned',
            'status'      => VisualExplorationPackStatus::Planned,
        ]);
        $this->createSelectedPack(999, 'print_label', $styleModern, ['typography' => 'ref:' . $typoB->id], ['#ffffff'], $t4);

        /** @var CustomerVisualTasteService $service */
        $service = $this->app->make(CustomerVisualTasteService::class);
        $profile = $service->rebuildProfile($customerId);

        $this->assertNotNull($profile);
        $this->assertSame(4, $profile->selection_count);
        $this->assertSame($latestPack->id, $profile->last_selected_pack_id);
        $this->assertSame($t4->toIso8601String(), $profile->last_selected_at?->toIso8601String());
        $this->assertSame(['neon', 'qua_roi'], $profile->disliked_traits_json);
        $this->assertSame(['print_label' => 3, 'poster' => 1], $profile->preferred_design_types_json);

        // Kiểm tra điểm và thứ tự Style: poster (1.0, t4) > classic label (1.0, t2) > modern label (0.5, t3).
        $styles = $profile->preferred_style_ids_json;
        $this->assertCount(3, $styles);
        $this->assertSame($stylePoster->id, $styles[0]['style_id']);
        $this->assertSame(1.0, (float) $styles[0]['score']);
        $this->assertSame($styleClassic->id, $styles[1]['style_id']);
        $this->assertSame(1.0, (float) $styles[1]['score']);
        $this->assertSame(2, $styles[1]['selected_count']);
        $this->assertSame($t2->toIso8601String(), $styles[1]['last_selected_at']);
        $this->assertSame($styleModern->id, $styles[2]['style_id']);
        $this->assertSame(0.5, (float) $styles[2]['score']);
        $this->assertSame($latestLabelPack->selected_at?->toIso8601String(), $styles[2]['last_selected_at']);

        // Kiểm tra 5 khóa ngăn chất liệu và điểm chữ.
        $ingredients = $profile->preferred_ingredient_ids_json;
        $this->assertSame(
            ['typography', 'layout_frame', 'background_texture', 'decoration_motif', 'color_palette'],
            array_keys($ingredients),
        );
        $typoEntries = $ingredients['typography'];
        $this->assertCount(3, $typoEntries);
        $this->assertSame($typoB->id, $typoEntries[0]['reference_id']); // poster score 1.0, t4 mới nhất
        $this->assertSame('poster', $typoEntries[0]['design_type']);
        $this->assertSame($typoA->id, $typoEntries[1]['reference_id']); // print_label score 1.0 (2/2)
        $this->assertSame(1.0, (float) $typoEntries[1]['score']);
        $this->assertSame($typoB->id, $typoEntries[2]['reference_id']); // print_label score 0.5 (1/2)
        $this->assertSame(0.5, (float) $typoEntries[2]['score']);

        // Palette: tối đa 6 mã viết hoa, không trùng, ưu tiên lần chốt mới nhất.
        $this->assertSame(
            ['#C81E1E', '#F59E0B', '#555555', '#666666', '#111111', '#222222'],
            $profile->preferred_palette_hex_json['print_label'],
        );
        $this->assertSame(['#0EA5E9'], $profile->preferred_palette_hex_json['poster']);

        // Tóm tắt tự ghép bằng tiếng Việt, <= 1000 ký tự.
        $summary = (string) $profile->taste_summary;
        $this->assertLessThanOrEqual(1000, mb_strlen($summary, 'UTF-8'));
        $labelText = VisualDesignType::tryFrom('print_label')?->label() ?? 'print_label';
        $this->assertStringContainsString($labelText . ': đã chốt 3 lần', $summary);
        $this->assertStringContainsString('hay chọn nền "Trà cổ điển"', $summary);
        $this->assertStringContainsString('#C81E1E', $summary);
    }

    /**
     * CHỨC NĂNG: Đổi lựa chọn (`locked_case_mix_id`) của 1 pack rồi tính lại hồ sơ
     *            không bị cộng đôi số lần chọn cũ và mới.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: cập nhật pack và rebuild hồ sơ.
     */
    public function test_rebuild_profile_recomputes_from_scratch_when_pack_selection_changes(): void
    {
        $customerId = 102;
        $styleOld = $this->createStyle('Nền cũ', 'print_label');
        $styleNew = $this->createStyle('Nền mới', 'print_label');
        $typoOld = $this->createReference(VisualIngredientCategory::Typography->value, 'Chữ cũ');
        $typoNew = $this->createReference(VisualIngredientCategory::Typography->value, 'Chữ mới');

        $pack = $this->createSelectedPack($customerId, 'print_label', $styleOld, [
            'typography' => 'ref:' . $typoOld->id,
        ], ['#112233'], Carbon::parse('2026-05-01 10:00:00'));

        /** @var CustomerVisualTasteService $service */
        $service = $this->app->make(CustomerVisualTasteService::class);
        $first = $service->rebuildProfile($customerId);
        $this->assertSame(1, $first?->selection_count);
        $this->assertSame($styleOld->id, $first?->preferred_style_ids_json[0]['style_id']);

        // Khách đổi ý sang bản phối khác trên cùng pack.
        $newMix = VisualStyleMix::query()->create([
            'case_id'           => 'case-reselect-new',
            'style_id'          => $styleNew->id,
            'design_type'       => 'print_label',
            'dna_sources_json'  => ['typography' => 'ref:' . $typoNew->id],
            'resolved_dna_json' => ['color_mood' => ['palette_hex' => ['#AABBCC']]],
            'status'            => VisualStyleMixStatus::Locked,
            'locked_by_user'    => true,
        ]);
        $pack->update(['locked_case_mix_id' => $newMix->id]);

        $rebuilt = $service->rebuildProfile($customerId);
        $this->assertNotNull($rebuilt);
        $this->assertSame(1, $rebuilt->selection_count);
        $this->assertCount(1, $rebuilt->preferred_style_ids_json);
        $this->assertSame($styleNew->id, $rebuilt->preferred_style_ids_json[0]['style_id']);
        $this->assertCount(1, $rebuilt->preferred_ingredient_ids_json['typography']);
        $this->assertSame($typoNew->id, $rebuilt->preferred_ingredient_ids_json['typography'][0]['reference_id']);
        $this->assertSame(['#AABBCC'], $rebuilt->preferred_palette_hex_json['print_label']);
    }

    /**
     * CHỨC NĂNG: Boost lọc đúng loại ấn phẩm, đạt 0.15 khi vừa chốt, giảm còn 0.075
     *            sau 90 ngày, không vượt trần config và bỏ qua mục sai định dạng / quá nhỏ.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: dùng `travelTo()` và config tạm.
     */
    public function test_build_boost_map_filters_design_type_decays_at_90_days_and_caps_at_config(): void
    {
        $baseTime = Carbon::parse('2026-06-01 12:00:00');
        $this->travelTo($baseTime);

        $customerId = 103;
        $style = $this->createStyle('Trà sen', 'print_label');
        $typo = $this->createReference(VisualIngredientCategory::Typography->value, 'Chữ sen');

        $this->createSelectedPack($customerId, 'print_label', $style, [
            'typography' => 'ref:' . $typo->id,
        ], ['#C81E1E'], $baseTime);

        /** @var CustomerVisualTasteService $service */
        $service = $this->app->make(CustomerVisualTasteService::class);
        $service->rebuildProfile($customerId);

        // Chưa có hồ sơ -> [].
        $this->assertSame([], $service->buildBoostMapForDesignType(99999, 'print_label'));

        // Vừa chốt -> 0.15; loại ấn phẩm khác -> [].
        $this->assertSame([$typo->id => 0.15], $service->buildBoostMapForDesignType($customerId, 'print_label'));
        $this->assertSame([], $service->buildBoostMapForDesignType($customerId, 'poster'));

        // Sau 90 ngày -> còn đúng một nửa (0.075).
        $this->travelTo($baseTime->copy()->addDays(90));
        $this->assertSame([$typo->id => 0.075], $service->buildBoostMapForDesignType($customerId, 'print_label'));

        // Đổi chu kỳ trong config có tác dụng; giá trị sai (0) quay về 90 ngày thay vì chia cho 0.
        config()->set('visualstyle.exploration.taste_half_life_days', 45);
        $this->assertSame([$typo->id => 0.0375], $service->buildBoostMapForDesignType($customerId, 'print_label'));
        config()->set('visualstyle.exploration.taste_half_life_days', 0);
        $this->assertSame([$typo->id => 0.075], $service->buildBoostMapForDesignType($customerId, 'print_label'));

        // Kẹp theo trần config và bỏ qua mục sai định dạng / điểm quá nhỏ (< 0.005).
        $this->travelTo($baseTime);
        config()->set('visualstyle.matching.ingredients.max_taste_boost', 0.10);
        VisualCustomerTasteProfile::query()->forCustomer($customerId)->update([
            'preferred_ingredient_ids_json' => [
                'typography' => [
                    [
                        'reference_id'     => $typo->id,
                        'design_type'      => 'print_label',
                        'score'            => 5.0, // vượt 1.0 vẫn phải bị kẹp trần 0.10
                        'last_selected_at' => $baseTime->toIso8601String(),
                    ],
                    [
                        'reference_id'     => 888,
                        'design_type'      => 'print_label',
                        'score'            => 0.01,
                        'last_selected_at' => $baseTime->copy()->subDays(900)->toIso8601String(), // < 0.005
                    ],
                    [
                        'reference_id'     => 'bad',
                        'design_type'      => 'print_label',
                        'score'            => 1.0,
                        'last_selected_at' => 'not-a-date',
                    ],
                ],
            ],
        ]);

        $this->assertSame([$typo->id => 0.1], $service->buildBoostMapForDesignType($customerId, 'print_label'));
    }

    /**
     * CHỨC NĂNG: `historyFormula()` lấy lần chốt mới nhất cùng loại ấn phẩm, loại bỏ ảnh
     *            đã thu hồi / đã xóa / nhóm ngoài 5 ngăn và trả null khi Style không còn active.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: tạo/cập nhật/xóa bản ghi test.
     */
    public function test_history_formula_handles_inactive_style_revoked_and_deleted_references(): void
    {
        $customerId = 104;
        $styleOld = $this->createStyle('Style cũ', 'print_label');
        $styleLatest = $this->createStyle('Style mới nhất', 'print_label');

        $typoActive = $this->createReference(VisualIngredientCategory::Typography->value, 'Chữ còn dùng');
        $compRevoked = $this->createReference(VisualIngredientCategory::LayoutFrame->value, 'Khung bị thu hồi', VisualReference::STATUS_REVOKED);
        $envDeleted = $this->createReference(VisualIngredientCategory::BackgroundTexture->value, 'Nền bị xóa');
        $envDeletedId = $envDeleted->id;

        $this->createSelectedPack($customerId, 'print_label', $styleOld, [
            'typography' => 'ref:' . $typoActive->id,
        ], [], Carbon::parse('2026-05-01 08:00:00'));

        $this->createSelectedPack($customerId, 'print_label', $styleLatest, [
            'typography'  => 'ref:' . $typoActive->id,
            'composition' => 'ref:' . $compRevoked->id,
            'environment' => 'ref:' . $envDeletedId,
            'lighting'    => 'ref:' . $typoActive->id,
        ], [], Carbon::parse('2026-05-15 08:00:00'));

        $envDeleted->delete();

        /** @var CustomerVisualTasteService $service */
        $service = $this->app->make(CustomerVisualTasteService::class);
        $formula = $service->historyFormula($customerId, 'print_label');

        $this->assertSame([
            'style_id'    => $styleLatest->id,
            'name'        => 'Style mới nhất',
            'dna_sources' => ['typography' => 'ref:' . $typoActive->id],
        ], $formula);

        // Style bị tắt -> trả null.
        $styleLatest->update(['is_enabled' => false]);
        $this->assertNull($service->historyFormula($customerId, 'print_label'));
    }

    /**
     * CHỨC NĂNG: `briefRequestsFreshStyle()` nhận diện đúng các cụm từ đổi phong cách
     *            (không phân biệt dấu/hoa thường) và không bắt nhầm "khách mới"/"sản phẩm mới".
     * INPUT : không. OUTPUT: void. SIDE EFFECT: không.
     */
    public function test_brief_requests_fresh_style_matches_expected_phrases_only(): void
    {
        /** @var CustomerVisualTasteService $service */
        $service = $this->app->make(CustomerVisualTasteService::class);

        $shouldBeTrue = [
            'Muốn ĐỔI MỚI HOÀN TOÀN mẫu nhãn trà này',
            'làm mới hoàn toàn giúp mình',
            'Thiết kế khac mau cu nhé',
            'Làm không giống mẫu cũ',
            'Muốn khác hẳn lần trước',
            'Thử phong cách mới xem sao',
            'Đổi phong cách cho bộ tem mới',
            'Cho mình STYLE MỚI hiện đại hơn',
            'Nhãn trà sen đổi phong cách mới',
            'Lần này dùng phong cách mới',
            'Không thích mẫu cũ, đổi phong cách',
        ];
        foreach ($shouldBeTrue as $brief) {
            $this->assertTrue($service->briefRequestsFreshStyle($brief), "Phải là true cho: {$brief}");
        }

        $shouldBeFalse = [
            'Giữ mẫu cũ, không đổi phong cách, chỉ đổi số điện thoại',
            'Đừng thay đổi phong cách nhé',
            'Chưa muốn đổi phong cách',
            'Khách mới đặt in tem nhãn trà sen',
            'Thiết kế nhãn cho sản phẩm mới ra mắt',
            'Nhãn trà sen cổ điển thư pháp vàng kem',
            '   ',
        ];
        foreach ($shouldBeFalse as $brief) {
            $this->assertFalse($service->briefRequestsFreshStyle($brief), "Phải là false cho: {$brief}");
        }
    }

    /**
     * CHỨC NĂNG: Khách không có pack đã chốt nào -> xóa hồ sơ cũ (nếu có) và trả `null`.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: xóa bản ghi `visual_customer_taste_profiles`.
     */
    public function test_rebuild_profile_deletes_existing_profile_and_returns_null_when_no_packs(): void
    {
        $customerId = 105;
        VisualCustomerTasteProfile::query()->create([
            'customer_id'     => $customerId,
            'selection_count' => 2,
        ]);

        /** @var CustomerVisualTasteService $service */
        $service = $this->app->make(CustomerVisualTasteService::class);
        $this->assertNull($service->rebuildProfile($customerId));
        $this->assertSame(0, VisualCustomerTasteProfile::query()->forCustomer($customerId)->count());
    }

    /** Tạo 1 `VisualStyle` active cho kiểm thử. */
    private function createStyle(string $name, string $designType): VisualStyle
    {
        return VisualStyle::query()->create([
            'name'                  => $name,
            'description'           => $name,
            'design_type'           => $designType,
            'schema_version'        => '2.0',
            'dna_json'              => [],
            'version'               => 1,
            'active_version_number' => 1,
            'status'                => VisualStyleStatus::Active->value,
            'is_enabled'            => true,
        ]);
    }

    /** Tạo 1 `VisualReference` với trạng thái chỉ định cho kiểm thử. */
    private function createReference(
        string $category,
        string $title,
        string $status = VisualReference::STATUS_READY,
    ): VisualReference {
        return VisualReference::query()->create([
            'title'               => $title,
            'ingredient_category' => $category,
            'search_description'  => $title,
            'tags_json'           => ['test'],
            'usage_scope'         => VisualReferenceUsageScope::LibraryShared->value,
            'allow_image_gen_ref' => false,
            'revision'            => 1,
            'status'              => $status,
        ]);
    }

    /** Tạo 1 `VisualExplorationPack` trạng thái `Selected` gắn với `VisualStyleMix` đã khóa. */
    private function createSelectedPack(
        int $customerId,
        string $designType,
        VisualStyle $style,
        array $dnaSources,
        array $paletteHex,
        Carbon $selectedAt,
    ): VisualExplorationPack {
        $caseId = 'case-taste-' . uniqid();
        $mix = VisualStyleMix::query()->create([
            'case_id'           => $caseId,
            'style_id'          => $style->id,
            'design_type'       => $designType,
            'dna_sources_json'  => $dnaSources,
            'resolved_dna_json' => $paletteHex !== [] ? ['color_mood' => ['palette_hex' => $paletteHex]] : [],
            'status'            => VisualStyleMixStatus::Locked,
            'locked_by_user'    => true,
            'locked_at'         => $selectedAt,
        ]);

        return VisualExplorationPack::query()->create([
            'case_id'            => $caseId,
            'customer_id'        => $customerId,
            'design_type'        => $designType,
            'brief_text'         => 'Brief kiểm thử gu khách',
            'status'             => VisualExplorationPackStatus::Selected,
            'locked_case_mix_id' => $mix->id,
            'selected_at'        => $selectedAt,
        ]);
    }
}
