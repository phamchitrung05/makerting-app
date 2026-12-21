<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng tùy chọn khai báo phân loại (`tool_type`) và
 * mức tác động (`impact_level`) cho một `StudioToolContract`.
 * =====================================================================
 *
 * Đặt tại `Modules/Core` (Tầng 0) tách riêng khỏi `StudioToolContract`
 * để giữ tương thích ngược 100%: Tool cũ hoặc module bên ngoài chưa
 * implement interface này vẫn đăng ký và chạy bình thường.
 *
 * CÁC HẰNG SỐ PHÂN LOẠI:
 * - TYPE_GENERIC     : công cụ dùng chung đa module (tham số hóa theo entity/domain/agent).
 * - TYPE_SPECIFIC    : công cụ nghiệp vụ đặc thù gắn chặt 1 module.
 * - TYPE_INTEGRATION : công cụ gọi dịch vụ / API bên ngoài qua adapter.
 *
 * CÁC HẰNG SỐ MỨC TÁC ĐỘNG:
 * - IMPACT_READ      : chỉ đọc dữ liệu, không tạo thay đổi trạng thái.
 * - IMPACT_WRITE     : ghi/cập nhật dữ liệu nội bộ DB hoặc giao việc nội bộ.
 * - IMPACT_EXTERNAL  : gọi dịch vụ/kênh gửi ra bên ngoài (có thể tốn phí hoặc khó hoàn tác).
 * =====================================================================
 */
interface HasToolMetadataContract
{
    public const TYPE_GENERIC = 'generic';

    public const TYPE_SPECIFIC = 'specific';

    public const TYPE_INTEGRATION = 'integration';

    public const IMPACT_READ = 'read';

    public const IMPACT_WRITE = 'write';

    public const IMPACT_EXTERNAL = 'external';

    /** INPUT: không. OUTPUT: string ('generic' | 'specific' | 'integration'). */
    public function toolType(): string;

    /** INPUT: không. OUTPUT: string ('read' | 'write' | 'external'). */
    public function impactLevel(): string;
}
