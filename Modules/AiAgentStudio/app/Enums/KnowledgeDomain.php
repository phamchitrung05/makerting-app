<?php

namespace Modules\AiAgentStudio\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum định nghĩa các Nhóm tri thức chuẩn (`knowledge_domain`)
 * dùng để khoanh vùng quyền đọc dữ liệu giữa các AI Agent trong Studio.
 * =====================================================================
 *
 * Bảo đảm mọi Agent chỉ truy vấn đúng nhóm tri thức được cấp trong cột
 * `ai_agents.allowed_knowledge_domains_json`, tránh lẫn chuyên môn hoặc
 * rò rỉ dữ liệu quản trị nội bộ ra kênh tư vấn khách hàng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label()       : trả về tên tiếng Việt hiển thị trên Studio UI.
 * - description() : trả về mô tả phạm vi nội dung của nhóm tri thức.
 * - values()      : danh sách mã string hợp lệ của các domain mặc định.
 * - options()     : mảng `{value, label, description}` cho Admin UI / API.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Enum case `KnowledgeDomain`.
 * - OUTPUT: Mã domain chuẩn, nhãn tiếng Việt và danh sách options cho UI.
 * =====================================================================
 */
enum KnowledgeDomain: string
{
    case ChungToanShop = 'chung_toan_shop';
    case ChuyenMonTuVan = 'chuyen_mon_tu_van';
    case ChuyenMonThietKe = 'chuyen_mon_thiet_ke';
    case NoiBoQuanLy = 'noi_bo_quan_ly';

    /**
     * CHỨC NĂNG: Trả về tên hiển thị tiếng Việt cho từng nhóm tri thức.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::ChungToanShop    => 'Chung toàn shop',
            self::ChuyenMonTuVan   => 'Chuyên môn Tư vấn & Bán hàng',
            self::ChuyenMonThietKe => 'Chuyên môn Thiết kế & In ấn',
            self::NoiBoQuanLy      => 'Nội bộ Quản lý (Mật)',
        };
    }

    /**
     * CHỨC NĂNG: Mô tả ngắn loại nội dung thuộc nhóm tri thức này.
     * INPUT: không. OUTPUT: string.
     */
    public function description(): string
    {
        return match ($this) {
            self::ChungToanShop    => 'Bảng giá cơ bản, chất liệu, kích thước, quy trình đặt hàng và văn hóa xưng hô chung của doanh nghiệp.',
            self::ChuyenMonTuVan   => 'Kinh nghiệm chốt đơn, xử lý khách chê đắt, kịch bản xin cọc/SĐT và chăm sóc khách hàng.',
            self::ChuyenMonThietKe => 'Quy chuẩn file in, hệ màu CMYK, chừa lề xén, tách nền logo và kỹ thuật xử lý hình ảnh.',
            self::NoiBoQuanLy      => 'KPI, biên lợi nhuận, báo cáo doanh thu, vận hành nội bộ — tuyệt đối không cấp cho Agent chat với khách.',
        };
    }

    /**
     * CHỨC NĂNG: Trả về danh sách mã domain mặc định.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }

    /**
     * CHỨC NĂNG: Xuất danh sách option đầy đủ cho Studio UI / API.
     * INPUT: không. OUTPUT: list<array{value: string, label: string, description: string}>.
     *
     * @return list<array{value: string, label: string, description: string}>
     */
    public static function options(): array
    {
        return array_map(static fn (self $c): array => [
            'value'       => $c->value,
            'label'       => $c->label(),
            'description' => $c->description(),
        ], self::cases());
    }
}
