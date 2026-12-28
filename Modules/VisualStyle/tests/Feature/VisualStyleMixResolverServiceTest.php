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
 * =====================================================================
 */
class VisualStyleMixResolverServiceTest extends TestCase
{
    use RefreshDatabase;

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
            'dna_snapshot_json' => $baseStyle->dna_json,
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
