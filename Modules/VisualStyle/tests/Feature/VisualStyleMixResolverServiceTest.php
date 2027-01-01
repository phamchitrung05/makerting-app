<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Media\Models\MediaAsset;
use Modules\VisualStyle\DTOs\VisualStyleMixRequestDto;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Enums\VisualStyleMixStatus;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleMix;
use Modules\VisualStyle\Models\VisualStyleVersion;
use Modules\VisualStyle\Services\Mixing\VisualStyleMixResolverService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test Task 2.3 — `VisualStyleMixResolverService`
 * (phối trộn DNA 3 lớp theo ưu tiên 1→4, tự cắt camera cho 2D, khóa bố
 * cục khi sửa SĐT, kiểm tra quyền ảnh & cảnh báo OCR tiếng Việt có dấu).
 * CÁC HÀM/METHOD TRONG FILE:
 * - makeAsset(), makeRefWithDna(): tạo ảnh và DNA giả lập.
 * - test_four_layer_priority_merge_strips_2d_camera_and_never_mutates_base_style(): kiểm tra thứ tự phối.
 * - test_resolve_reads_published_version_dna_json_instead_of_current_style_draft(): kiểm tra phiên bản và fallback.
 * - test_minor_phone_edit_preserves_style_and_layout_from_previous_mix(): giữ bố cục khi sửa liên hệ.
 * - test_ignore_previous_mix_resolves_independently_without_superseding(): phối độc lập với bản cũ.
 * - test_adopted_locked_mix_is_kept_when_customer_changes_only_color(): giữ bản chốt khi đổi màu.
 * - test_locked_mix_drops_section_of_reference_revoked_after_locking(): bỏ nguồn đã thu hồi.
 * - test_layer1_enforces_revoked_reference_block_image_gen_permission_single_color_and_decoration_conflict(): kiểm tra ràng buộc.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Style, phiên bản, nguồn ảnh và yêu cầu khách giả lập.
 * - OUTPUT: Xác nhận DNA và prompt trên SQLite trong bộ nhớ, không gọi dịch vụ ngoài.
 * =====================================================================
 */
class VisualStyleMixResolverServiceTest extends TestCase
{
    use RefreshDatabase;

    /** CHỨC NĂNG: Tạo ảnh giả lập. INPUT: Tiêu đề. OUTPUT: MediaAsset được lưu trong CSDL test. */
    private function makeAsset(string $title): MediaAsset
    {
        return MediaAsset::query()->create([
            'kind'            => MediaAsset::KIND_IMAGE,
            'visibility'      => MediaAsset::VISIBILITY_PUBLIC,
            'folder'          => 'visual-styles',
            'title'           => $title,
            'checksum_sha256' => hash('sha256', uniqid($title, true)),
        ]);
    }

    /** CHỨC NĂNG: Tạo nguồn DNA. INPUT: Tiêu đề, DNA, quyền và trạng thái. OUTPUT: Ảnh kèm phân tích trong CSDL test. */
    private function makeRefWithDna(string $title, array $dna, bool $allowImageGen = true, string $status = VisualReference::STATUS_READY): VisualReference
    {
        $asset = $this->makeAsset($title);
        $ref = VisualReference::query()->create([
            'media_asset_id'      => $asset->id,
            'usage_scope'         => VisualReferenceUsageScope::LibraryShared->value,
            'allow_image_gen_ref' => $allowImageGen,
            'status'              => $status,
        ]);

        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $ref->id,
            'reference_revision'  => 1,
            'is_stale'            => false,
            'raw_dna_json'        => $dna,
        ]);

        return $ref;
    }

    /** CHỨC NĂNG: Kiểm tra ưu tiên bốn lớp. INPUT: Style, nguồn và brief giả lập. OUTPUT: DNA đúng, Style gốc giữ nguyên. */
    public function test_four_layer_priority_merge_strips_2d_camera_and_never_mutates_base_style(): void
    {
        $baseStyle = VisualStyle::query()->create([
            'name'                  => 'Nhãn Cà Phê Màu Nước',
            'schema_version'        => '2.0',
            'design_type'           => VisualDesignType::PrintLabel->value,
            'status'                => VisualStyleStatus::Active->value,
            'is_enabled'            => true,
            'active_version_number' => 2,
            'dna_json'              => [
                'composition'        => ['framing' => 'centered_label', 'depth_of_field' => 'shallow'],
                'camera'             => ['lens_type' => '85mm', 'photography_style' => 'editorial'],
                'color_mood'         => ['temperature' => 'warm', 'palette_hex' => ['#8B5E3C', '#E8D6BE']],
                'typography'         => ['style' => 'serif', 'weight' => 'regular'],
                'illustration'       => ['medium' => 'watercolor', 'line_style' => 'soft_brush'],
                'decoration'         => ['density' => 'botanical'],
                'content_exclusions' => ['brand_names' => ['Cà Phê Mộc'], 'contact_info' => ['0901112222']],
            ],
        ]);
        $originalDna = $baseStyle->dna_json;

        VisualStyleVersion::query()->create([
            'visual_style_id'   => $baseStyle->id,
            'version_number'    => 2,
            'dna_json'          => $baseStyle->dna_json,
            'change_note'       => 'Bản phát hành v2',
        ]);

        // Lớp 3: 3 ảnh tham khảo chỉ định cho từng nhóm
        $refComp = $this->makeRefWithDna('Ref Composition', [
            'composition' => ['framing' => 'arched_frame', 'balance' => 'symmetrical'],
        ]);
        $refTypo = $this->makeRefWithDna('Ref Typography', [
            'typography'         => ['style' => 'handwritten', 'weight' => 'bold'],
            'content_exclusions' => ['brand_names' => ['Sữa Dâu Cute']],
        ]);
        $refIllus = $this->makeRefWithDna('Ref Illustration', [
            'illustration' => ['medium' => 'watercolor', 'line_style' => 'delicate_ink'],
        ]);

        /** @var VisualStyleMixResolverService $resolver */
        $resolver = app(VisualStyleMixResolverService::class);
        $result = $resolver->resolve(new VisualStyleMixRequestDto(
            caseId: 'case-chut-01',
            styleId: $baseStyle->id,
            styleVersion: 2,
            designType: VisualDesignType::PrintLabel->value,
            briefText: 'Đổi sang xoài, nền be, bỏ nhân vật, tên CHÚT lớn hơn, khổ 4x7cm',
            brief: ['brand_name' => 'CHÚT', 'product_name' => 'TRÀ SỮA HẠT'],
            dnaSources: [
                'composition'  => "ref:{$refComp->id}",
                'typography'   => "ref_{$refTypo->id}",
                'illustration' => ['reference_id' => $refIllus->id],
                'color_mood'   => 'brief_v3',
            ],
            overrides: [
                'color_mood' => ['background_color' => '#F5EBD2', 'palette_hex' => ['#F5EBD2', '#F59E0B']],
            ],
            printProfile: ['width_mm' => 40, 'height_mm' => 70, 'bleed_mm' => 2],
        ));

        $this->assertNotNull($result->mixId);
        $this->assertSame(1, $result->briefVersion);
        $this->assertSame(VisualStyleMixStatus::Resolved->value, $result->status);
        // Lớp 3 thắng Lớp 4
        $this->assertSame('arched_frame', $result->resolvedDna['composition']['framing']);
        $this->assertSame('handwritten', $result->resolvedDna['typography']['style']);
        $this->assertSame('delicate_ink', $result->resolvedDna['illustration']['line_style']);
        // Lớp 2 thắng Lớp 3 & 4
        $this->assertSame('#F5EBD2', $result->resolvedDna['color_mood']['background_color']);
        $this->assertSame('layer_2_customer_override', $result->provenance['color_mood']);
        // Lớp 1: tự cắt trường camera/lens cho thiết kế 2D & gắn kích thước 40x70 mm
        $this->assertArrayNotHasKey('lens_type', $result->resolvedDna['camera'] ?? []);
        $this->assertArrayNotHasKey('photography_style', $result->resolvedDna['camera'] ?? []);
        $this->assertSame('40x70', $result->resolvedDna['composition']['target_size_mm']);
        $this->assertSame('portrait', $result->resolvedDna['composition']['orientation']);
        // Không rò rỉ content_exclusions vào resolved_dna & ghi nhận vào do_not_copy_from_samples
        $this->assertArrayNotHasKey('content_exclusions', $result->resolvedDna);
        $this->assertContains('Cà Phê Mộc', $result->promptPayload['do_not_copy_from_samples']);
        $this->assertContains('Sữa Dâu Cute', $result->promptPayload['do_not_copy_from_samples']);
        // Cảnh báo OCR cho tên riêng tiếng Việt có dấu (CHÚT, TRÀ SỮA HẠT)
        $warningCodes = array_column($result->warnings, 'code');
        $this->assertContains('vietnamese_diacritics_ocr_check', $warningCodes);
        // Tuyệt đối không làm biến đổi VisualStyle gốc trong DB
        $this->assertSame($originalDna, $baseStyle->fresh()->dna_json);
    }

    /**
     * CHỨC NĂNG: Đọc đúng DNA phiên bản yêu cầu và fallback an toàn khi bản chụp rỗng hoặc thiếu.
     * INPUT : Style nháp v2 và phiên bản phát hành v1 khác nhau.
     * OUTPUT: DNA, prompt và nội dung loại trừ thuộc đúng nguồn; không sửa DNA gốc.
     */
    public function test_resolve_reads_published_version_dna_json_instead_of_current_style_draft(): void
    {
        $draft = [
            'composition' => ['layout_mode' => 'grid', 'focal_role' => 'brand'],
            'content_exclusions' => ['brand_names' => ['Nhãn nháp']],
        ];
        $published = [
            'composition' => ['layout_mode' => 'badge', 'focal_role' => 'product_name'],
            'content_exclusions' => ['brand_names' => ['Nhãn phát hành']],
        ];
        $style = VisualStyle::query()->create([
            'name' => 'Style kiểm thử phiên bản',
            'schema_version' => '2.0',
            'design_type' => VisualDesignType::PrintLabel->value,
            'status' => VisualStyleStatus::Active->value,
            'is_enabled' => true,
            'active_version_number' => 2,
            'dna_json' => $draft,
        ]);
        $version = VisualStyleVersion::query()->create([
            'visual_style_id' => $style->id,
            'version_number' => 1,
            'status' => 'published',
            'dna_json' => $published,
        ]);
        $request = new VisualStyleMixRequestDto(
            caseId: 'case-phien-ban-dna',
            styleId: $style->id,
            styleVersion: 1,
            designType: VisualDesignType::PrintLabel->value,
            persist: false,
        );
        $resolver = app(VisualStyleMixResolverService::class);
        $result = $resolver->resolve($request);
        $this->assertSame(1, $result->styleVersion);
        $this->assertSame(1, $result->promptPayload['base_style']['version']);
        $this->assertSame($published['composition'], $result->resolvedDna['composition']);
        $this->assertSame($published['composition'], $result->promptPayload['dna']['composition']);
        $this->assertContains('Nhãn phát hành', $result->promptPayload['do_not_copy_from_samples']);
        $this->assertNotContains('Nhãn nháp', $result->promptPayload['do_not_copy_from_samples']);

        $version->update(['dna_json' => []]);
        $empty = $resolver->resolve($request);
        $version->delete();
        $missing = $resolver->resolve($request);
        foreach ([$empty, $missing] as $fallback) {
            $this->assertSame(1, $fallback->styleVersion);
            $this->assertSame($draft['composition'], $fallback->resolvedDna['composition']);
            $this->assertSame($draft['composition'], $fallback->promptPayload['dna']['composition']);
            $this->assertContains('Nhãn nháp', $fallback->promptPayload['do_not_copy_from_samples']);
            $this->assertNotContains('Nhãn phát hành', $fallback->promptPayload['do_not_copy_from_samples']);
        }
        $this->assertSame($draft, $style->fresh()->dna_json);
    }

    /** CHỨC NĂNG: Giữ Style và bố cục khi sửa SĐT. INPUT: Bản phối đã khóa. OUTPUT: Chỉ thông tin liên hệ đổi. */
    public function test_minor_phone_edit_preserves_style_and_layout_from_previous_mix(): void
    {
        $style = VisualStyle::query()->create([
            'name'                  => 'Nhãn Vintage Thủ Công',
            'schema_version'        => '2.0',
            'design_type'           => VisualDesignType::PrintLabel->value,
            'status'                => VisualStyleStatus::Active->value,
            'is_enabled'            => true,
            'active_version_number' => 3,
            'dna_json'              => [
                'composition'  => ['framing' => 'oval_badge'],
                'color_mood'   => ['temperature' => 'warm', 'palette_hex' => ['#F5EBD2']],
                'typography'   => ['style' => 'handwritten'],
                'illustration' => ['medium' => 'watercolor'],
            ],
        ]);

        /** @var VisualStyleMixResolverService $resolver */
        $resolver = app(VisualStyleMixResolverService::class);
        $v1 = $resolver->resolve(new VisualStyleMixRequestDto(
            caseId: 'case-bep-nha-mo',
            styleId: $style->id,
            designType: VisualDesignType::PrintLabel->value,
            brief: ['brand_name' => 'BẾP NHÀ MỠ', 'phone' => '0901234567'],
            printProfile: ['width_mm' => 50, 'height_mm' => 50],
            lockByUser: true,
        ));

        $this->assertSame(1, $v1->briefVersion);
        $this->assertTrue($v1->lockedByUser);
        $this->assertSame(VisualStyleMixStatus::Locked->value, $v1->status);

        // Khách nhắn chỉ sửa số điện thoại — không truyền styleId hay overrides
        $v2 = $resolver->resolve(new VisualStyleMixRequestDto(
            caseId: 'case-bep-nha-mo',
            briefText: 'giữ nguyên bố cục, chỉ sửa số điện thoại thành 0988777666',
        ));

        $this->assertSame(2, $v2->briefVersion);
        $this->assertTrue($v2->preservedPreviousLayout);
        $this->assertTrue($v2->lockedByUser);
        $this->assertSame($style->id, $v2->styleId);
        $this->assertSame(3, $v2->styleVersion);
        $this->assertSame($v1->resolvedDna, $v2->resolvedDna);
        $this->assertSame('0988777666', $v2->brief['phone']);
        $this->assertSame('BẾP NHÀ MỠ', $v2->brief['brand_name']);

        // Bản v1 cũ chuyển sang superseded, giữ nguyên lịch sử audit
        $this->assertSame(VisualStyleMixStatus::Superseded, VisualStyleMix::query()->find($v1->mixId)?->status);
        $this->assertCount(2, $resolver->listByCase('case-bep-nha-mo'));

        $warningCodes = array_column($v2->warnings, 'code');
        $this->assertContains('vietnamese_diacritics_ocr_check', $warningCodes);
        $this->assertContains('phone_number_verification_required', $warningCodes);
    }

    /**
     * CHỨC NĂNG: `ignorePreviousMix = true` phối độc lập — không kế thừa bản cũ, không thay thế bản cũ
     * và vẫn nối tiếp `brief_version` để không trùng khóa duy nhất.
     * INPUT: Yêu cầu bỏ qua bản cũ. OUTPUT: Bản cũ không bị thay thế.
     */
    public function test_ignore_previous_mix_resolves_independently_without_superseding(): void
    {
        $lockedStyle = VisualStyle::query()->create([
            'name'        => 'Style đã khóa',
            'design_type' => VisualDesignType::PrintLabel->value,
            'status'      => VisualStyleStatus::Active->value,
            'is_enabled'  => true,
            'dna_json'    => ['typography' => ['style' => 'serif']],
        ]);
        $refTypo = $this->makeRefWithDna('Ref chữ cũ', ['typography' => ['style' => 'handwritten']]);

        /** @var VisualStyleMixResolverService $resolver */
        $resolver = app(VisualStyleMixResolverService::class);
        $locked = $resolver->resolve(new VisualStyleMixRequestDto(
            caseId: 'case-doc-lap',
            styleId: $lockedStyle->id,
            designType: VisualDesignType::PrintLabel->value,
            brief: ['brand_name' => 'QUÁN CŨ'],
            dnaSources: ['typography' => "ref:{$refTypo->id}"],
            lockByUser: true,
        ));

        // Câu sửa chi tiết nhỏ bình thường sẽ giữ nguyên bản cũ; ở chế độ độc lập thì không.
        $request = new VisualStyleMixRequestDto(
            caseId: 'case-doc-lap',
            designType: VisualDesignType::PrintLabel->value,
            briefText: 'giữ nguyên bố cục, chỉ sửa số điện thoại thành 0988777666',
            ignorePreviousMix: true,
        );
        $second = $resolver->resolve($request);
        $third = $resolver->resolve($request);

        $this->assertFalse($second->preservedPreviousLayout);
        $this->assertFalse($second->lockedByUser);
        $this->assertNull($second->styleId);
        $this->assertSame([], $second->dnaSources);
        $this->assertArrayNotHasKey('brand_name', $second->brief);
        $this->assertSame([1, 2, 3], [$locked->briefVersion, $second->briefVersion, $third->briefVersion]);
        $this->assertSame(VisualStyleMixStatus::Locked, VisualStyleMix::query()->find($locked->mixId)?->status);
        $this->assertSame(VisualStyleMixStatus::Resolved, VisualStyleMix::query()->find($second->mixId)?->status);

        // API và công cụ AI không bật được cờ nội bộ này.
        $this->assertFalse(VisualStyleMixRequestDto::fromArray(['case_id' => 'x', 'ignore_previous_mix' => true])->ignorePreviousMix);
    }

    /**
     * CHỨC NĂNG: Sau khi chốt phương án ghép chéo, yêu cầu đổi màu vẫn giữ chữ/khung đã chốt
     * dù Style gốc bị sửa; bản cũ của case thành `superseded`.
     * INPUT: Bản phối ghép chéo đã khóa. OUTPUT: Giữ chữ và khung, chỉ đổi màu theo yêu cầu.
     */
    public function test_adopted_locked_mix_is_kept_when_customer_changes_only_color(): void
    {
        $style = VisualStyle::query()->create([
            'name'        => 'Style nền B',
            'design_type' => VisualDesignType::PrintLabel->value,
            'status'      => VisualStyleStatus::Active->value,
            'is_enabled'  => true,
            'dna_json'    => ['typography' => ['style' => 'serif'], 'composition' => ['framing' => 'oval_badge']],
        ]);

        /** @var VisualStyleMixResolverService $resolver */
        $resolver = app(VisualStyleMixResolverService::class);
        $old = $resolver->resolve(new VisualStyleMixRequestDto(caseId: 'case-chot', designType: 'print_label', brief: ['phone' => '0901234567']));
        $branch = $resolver->resolve(new VisualStyleMixRequestDto(
            caseId: 'case-chot:pack-1:slot-B',
            styleId: $style->id,
            designType: 'print_label',
            brief: ['brand_name' => 'CHÚT'],
            ignorePreviousMix: true,
        ));

        $source = VisualStyleMix::query()->findOrFail($branch->mixId);
        $hybridDna = $source->resolved_dna_json;
        $hybridDna['typography'] = ['style' => 'handwritten_from_a'];
        $locked = $resolver->adoptLockedMix('case-chot', $source, $hybridDna, [], 7);

        $this->assertTrue($locked->isLocked());
        $this->assertSame(2, $locked->brief_version);
        $this->assertSame('0901234567', $locked->brief_json['phone']);
        $this->assertSame('CHÚT', $locked->brief_json['brand_name']);
        $this->assertSame(VisualStyleMixStatus::Superseded, VisualStyleMix::query()->find($old->mixId)?->status);

        $style->update(['dna_json' => ['typography' => ['style' => 'da_bi_sua'], 'composition' => ['framing' => 'da_bi_sua']]]);
        foreach ([null, $style->id] as $styleId) {
            $next = $resolver->resolve(new VisualStyleMixRequestDto(
                caseId: 'case-chot',
                styleId: $styleId,
                designType: 'print_label',
                briefText: 'đổi sang tông xanh',
                overrides: ['color_mood' => ['palette_hex' => ['#1E88E5']]],
            ));
            $this->assertTrue($next->lockedByUser);
            $this->assertSame('handwritten_from_a', $next->resolvedDna['typography']['style']);
            $this->assertSame('oval_badge', $next->resolvedDna['composition']['framing']);
            $this->assertSame(['#1E88E5'], $next->resolvedDna['color_mood']['palette_hex']);
        }
    }

    /** CHỨC NĂNG: Bỏ nguồn thu hồi sau khóa. INPUT: Bản chốt có ảnh mất quyền. OUTPUT: Nhóm đó dùng DNA Style nền. */
    public function test_locked_mix_drops_section_of_reference_revoked_after_locking(): void
    {
        $style = VisualStyle::query()->create([
            'name'        => 'Style nền',
            'design_type' => VisualDesignType::PrintLabel->value,
            'status'      => VisualStyleStatus::Active->value,
            'is_enabled'  => true,
            'dna_json'    => ['typography' => ['style' => 'serif_goc'], 'composition' => ['framing' => 'oval']],
        ]);
        $ref = $this->makeRefWithDna('Chữ sẽ bị thu hồi', ['typography' => ['style' => 'chu_anh']], allowImageGen: false, status: VisualReference::STATUS_READY);

        $resolver = app(VisualStyleMixResolverService::class);
        $request = fn (array $extra): VisualStyleMixRequestDto => new VisualStyleMixRequestDto(...['caseId' => 'case-thu-hoi', 'designType' => 'print_label', ...$extra]);
        $locked = $resolver->resolve($request(['styleId' => $style->id, 'dnaSources' => ['typography' => "ref:{$ref->id}"], 'lockByUser' => true]));
        $this->assertSame('chu_anh', $locked->resolvedDna['typography']['style']);

        $ref->update(['status' => VisualReference::STATUS_REVOKED]);
        $next = $resolver->resolve($request(['briefText' => 'đổi sang tông xanh', 'overrides' => ['color_mood' => ['palette_hex' => ['#1E88E5']]]]));

        $this->assertSame('serif_goc', $next->resolvedDna['typography']['style']);
        $this->assertSame('oval', $next->resolvedDna['composition']['framing']);
    }

    /** CHỨC NĂNG: Áp dụng ràng buộc lớp 1. INPUT: Nguồn mất quyền, in một màu và họa tiết xung đột. OUTPUT: DNA và cảnh báo đúng. */
    public function test_layer1_enforces_revoked_reference_block_image_gen_permission_single_color_and_decoration_conflict(): void
    {
        $style = VisualStyle::query()->create([
            'name'           => 'In Lụa Ly Nhựa',
            'schema_version' => '2.0',
            'design_type'    => VisualDesignType::CupScreenPrint->value,
            'status'         => VisualStyleStatus::Active->value,
            'is_enabled'     => true,
            'dna_json'       => [
                'color_mood' => ['temperature' => 'vibrant', 'palette_hex' => ['#111111', '#FF0000', '#00FF00']],
                'typography' => ['style' => 'sans'],
            ],
        ]);

        $revokedRef = $this->makeRefWithDna('Revoked Ref', [
            'typography' => ['style' => 'calligraphy_hacked'],
        ], allowImageGen: true, status: VisualReference::STATUS_REVOKED);

        $dnaOnlyRef = $this->makeRefWithDna('DNA Only Ref', [
            'illustration' => ['medium' => 'line_art'],
        ], allowImageGen: false, status: VisualReference::STATUS_READY);

        /** @var VisualStyleMixResolverService $resolver */
        $resolver = app(VisualStyleMixResolverService::class);
        $result = $resolver->resolve(new VisualStyleMixRequestDto(
            caseId: 'case-layer1-checks',
            styleId: $style->id,
            designType: VisualDesignType::CupScreenPrint->value,
            dnaSources: [
                'typography'   => "ref:{$revokedRef->id}",
                'illustration' => "ref:{$dnaOnlyRef->id}",
            ],
            overrides: [
                'decoration' => [
                    'required_motifs' => ['hoa mai', 'lá trà'],
                    'excluded_motifs' => ['hoa mai'],
                ],
            ],
            printProfile: ['max_colors' => 1, 'width_mm' => 60, 'height_mm' => 60],
            persist: false,
        ));

        // Ảnh bị thu hồi KHÔNG được ghi đè typography
        $this->assertSame('sans', $result->resolvedDna['typography']['style']);
        // Ảnh allow_image_gen_ref=false vẫn nạp được DNA illustration nhưng KHÔNG vào allowed_reference_ids
        $this->assertSame('line_art', $result->resolvedDna['illustration']['medium']);
        $this->assertNotContains($dnaOnlyRef->id, $result->promptPayload['allowed_reference_ids']);
        // Print Profile 1 màu ép monochrome & tắt gradient
        $this->assertSame('monochrome', $result->resolvedDna['color_mood']['temperature']);
        $this->assertFalse($result->resolvedDna['color_mood']['gradient_allowed']);
        $this->assertCount(1, $result->resolvedDna['color_mood']['palette_hex']);

        $warningCodes = array_column($result->warnings, 'code');
        $this->assertContains('reference_revoked_blocked', $warningCodes);
        $this->assertContains('reference_image_gen_disallowed', $warningCodes);
        $this->assertContains('print_profile_single_color_enforced', $warningCodes);
        $this->assertContains('decoration_motif_conflict', $warningCodes);
    }
}
