<?php

namespace Modules\Media\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng 1 chiều để module tầng trên (VisualStyle) phân
 * giải danh sách ID ảnh mẫu tham chiếu đã kiểm quyền, cắt crop_rect và
 * gắn vai trò cho Tool `media.generate_image` mà không vi phạm ranh giới
 * kiến trúc (`Modules/Media` tầng 1 không gọi ngược `Modules/VisualStyle`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - resolveForGeneration(): trả danh sách ảnh tham chiếu base64 hợp lệ kèm
 *   vai trò học mẫu (`typography_style`, `layout_structure`, `style_texture`).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Danh sách ID mẫu tham chiếu, ID nhóm kênh và giới hạn số ảnh.
 * - OUTPUT: Mảng ảnh base64 kèm metadata vai trò và chỉ dẫn tiếng Anh.
 * =====================================================================
 */
interface VisualReferenceImageResolverContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Phân giải danh sách ID ảnh mẫu thiết kế thành ảnh tham chiếu
     *            đã kiểm quyền, cắt `crop_rect` sang JPEG và gắn vai trò.
     * =====================================================================
     * INPUT : list<int> $referenceIds, ?int $channelGroupId, int $maxImages.
     * OUTPUT: list<array{
     *     reference_id: int,
     *     media_asset_id: int,
     *     has_effective_crop: bool,
     *     mime: string,
     *     data: string,
     *     role: string,
     *     instruction: string
     * }>.
     * SIDE EFFECT: Đọc DB và stream Media Library; bỏ qua an toàn ảnh lỗi/không đủ quyền.
     * =====================================================================
     *
     * @param  list<int>  $referenceIds
     * @return list<array{
     *     reference_id: int,
     *     media_asset_id: int,
     *     has_effective_crop: bool,
     *     mime: string,
     *     data: string,
     *     role: string,
     *     instruction: string
     * }>
     */
    public function resolveForGeneration(
        array $referenceIds,
        ?int $channelGroupId = null,
        int $maxImages = 3,
    ): array;
}
