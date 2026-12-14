<?php

namespace Modules\Core\Contracts;

use Carbon\CarbonInterface;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng khai báo nguồn số liệu thống kê tổng hợp (`COUNT` / `SUM`)
 * theo từng module cho Tool `studio.executive_summary`.
 * =====================================================================
 *
 * Đặt tại `Modules/Core` (Tầng 0) giúp từng module nghiệp vụ (`Order`, `OmniInbox`,
 * `TaskCenter`, `Customer`...) tự tổng hợp số liệu SQL của riêng mình và đăng ký
 * một chiều vào `ReportMetricRegistryContract` mà không phụ thuộc chéo nhau.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / label() / description(): metadata định danh domain báo cáo.
 * - requiredPermission(): quyền Spatie (guard `admin`) bắt buộc để đọc domain này.
 * - summarize(?CarbonInterface $from, ?CarbonInterface $to): tính các chỉ số tổng hợp.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Khoảng ngày tùy chọn `?$from`, `?$to` (`CarbonInterface`).
 * - OUTPUT: Metadata domain và mảng chỉ số tổng hợp `array<string, mixed>`.
 * =====================================================================
 */
interface ReportMetricProviderContract
{
    /** CHỨC NĂNG: Trả khóa định danh duy nhất dạng snake_case (vd 'order', 'omni_inbox'). */
    public function key(): string;

    /** CHỨC NĂNG: Trả nhãn tiếng Việt hiển thị trong báo cáo. */
    public function label(): string;

    /** CHỨC NĂNG: Trả mô tả ngắn phạm vi số liệu module cung cấp. */
    public function description(): string;

    /** CHỨC NĂNG: Trả tên quyền Spatie (guard `admin`) bắt buộc để đọc số liệu module này. */
    public function requiredPermission(): ?string;

    /**
     * CHỨC NĂNG: Thực thi truy vấn tổng hợp (`COUNT` / `SUM`) trên module sở hữu.
     * INPUT: ?CarbonInterface $from (bao gồm đầu ngày nếu có), ?CarbonInterface $to (cuối ngày nếu có).
     * OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function summarize(?CarbonInterface $from = null, ?CarbonInterface $to = null): array;
}
