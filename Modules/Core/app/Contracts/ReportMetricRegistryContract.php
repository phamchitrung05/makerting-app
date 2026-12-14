<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng Registry tập hợp các `ReportMetricProviderContract`
 * để Tool `studio.executive_summary` tổng hợp báo cáo đa module theo yêu cầu.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(ReportMetricProviderContract): đăng ký hoặc ghi đè 1 provider số liệu.
 * - get(string): lấy provider theo khóa domain.
 * - all() / keys(): liệt kê toàn bộ provider hoặc danh sách khóa đã đăng ký.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các instance `ReportMetricProviderContract` từ `RegisterAiStudio`.
 * - OUTPUT: Kho tra cứu provider phục vụ `ExecutiveSummaryExecutor`.
 * =====================================================================
 */
interface ReportMetricRegistryContract
{
    /** CHỨC NĂNG: Đăng ký (hoặc cập nhật nếu trùng `key()`) 1 provider số liệu. */
    public function register(ReportMetricProviderContract $provider): void;

    /** CHỨC NĂNG: Lấy provider theo khóa domain (null nếu chưa đăng ký). */
    public function get(string $key): ?ReportMetricProviderContract;

    /**
     * CHỨC NĂNG: Trả về toàn bộ map `key => ReportMetricProviderContract`.
     *
     * @return array<string, ReportMetricProviderContract>
     */
    public function all(): array;

    /**
     * CHỨC NĂNG: Trả về danh sách khóa domain đã đăng ký.
     *
     * @return list<string>
     */
    public function keys(): array;
}
