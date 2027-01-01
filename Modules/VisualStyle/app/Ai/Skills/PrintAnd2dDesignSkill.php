<?php

namespace Modules\VisualStyle\Ai\Skills;

use Modules\Core\Contracts\HasSkillDependenciesContract;
use Modules\Core\Contracts\StudioSkillContract;
use Modules\Core\DTOs\SkillDependencySetDto;
use Modules\VisualStyle\Ai\Tools\ResolveVisualStyleMixTool;
use Modules\VisualStyle\Ai\Tools\SearchVisualStyleTool;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Skill `visual_style.print_2d_design` — Chuyên môn Thiết kế
 * Tem nhãn, Logo, In lụa Ly nhựa & Bao bì 2D cho Agent Thiết kế.
 * =====================================================================
 *
 * Bổ sung cạnh `LandscapePhotographySkill` nhằm chuẩn hóa quy trình 2D:
 * - Bắt buộc đi qua `visual_style.search` → `visual_style.resolve_mix` trước khi sinh ảnh.
 * - Tuyệt đối không chèn thông số ống kính/máy ảnh cho thiết kế phẳng 2D.
 * - Tôn trọng giới hạn kỹ thuật in (`Print Profile`: 1 màu in lụa, khổ mm, bleed).
 * - Bảo vệ tuyệt đối thương hiệu/chữ tiếng Việt có dấu & SĐT của khách mới,
 *   không rò rỉ nội dung mẫu cũ (`do_not_copy_from_samples`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - code() / module() / name() / description() / instructions() / files() / dependencies().
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Không có.
 * - OUTPUT: Hướng dẫn thiết kế, xử lý màu và danh sách công cụ liên quan.
 * =====================================================================
 */
class PrintAnd2dDesignSkill implements StudioSkillContract, HasSkillDependenciesContract
{
    public const CODE = 'visual_style.print_2d_design';

    /** CHỨC NĂNG: Trả mã định danh của Skill. */
    public function code(): string
    {
        return self::CODE;
    }

    /** CHỨC NĂNG: Trả mã module sở hữu. */
    public function module(): string
    {
        return 'visualstyle';
    }

    /** CHỨC NĂNG: Trả tên hiển thị. */
    public function name(): string
    {
        return 'Thiết kế Tem nhãn, Logo, In lụa & Bao bì 2D';
    }

    /** CHỨC NĂNG: Trả mô tả để AI biết khi nào nên dùng. */
    public function description(): string
    {
        return 'Cẩm nang chuyên môn thiết kế in ấn 2D (tem nhãn decal, logo thương hiệu, in lụa 1 màu trên ly nhựa/giấy, minh họa 2D, bao bì & menu): chọn Style qua visual_style.search, chốt bản phối 3 lớp qua visual_style.resolve_mix, loại bỏ từ khóa ống kính/nhiếp ảnh và bảo vệ chữ tiếng Việt có dấu + SĐT.';
    }

    /** CHỨC NĂNG: Trả nội dung hướng dẫn gửi cho AI. */
    public function instructions(): string
    {
        return <<<'MARKDOWN'
# Thiết kế Tem nhãn, Logo, In lụa & Bao bì 2D (Print & 2D Design)

Áp dụng cẩm nang này cho mọi yêu cầu thiết kế đồ họa 2D in ấn: `print_label` (tem nhãn decal), `logo`, `cup_screen_print` (in lụa ly nhựa/ly giấy), `illustration` (minh họa 2D/chibi/màu nước) và `packaging_menu` (bao bì, hộp, túi, thực đơn).

## 1. Quy trình 3 bước bắt buộc (KHÔNG bỏ qua)
1. **Tìm phong cách (`visual_style.search`):**
   - Truyền `query_text` (brief khách), `query_reference_id` (nếu khách gửi ảnh mẫu), `design_type`, `print_profile_json` và `case_id`.
   - Nếu `decision === "needs_clarification"`: **DỪNG NGAY**, không gọi sinh ảnh; chuyển nguyên văn `clarification_questions` về cho Agent tư vấn hỏi khách chốt lại.
   - Nếu `decision === "no_match"`: báo rõ kho chưa có Style đạt ngưỡng để nhân viên/khách chọn hướng mới, không tự bịa Style.
2. **Chốt bản phối 3 lớp (`visual_style.resolve_mix`):**
   - Truyền `case_id`, `style_id` (từ Top 3 hoặc lựa chọn của khách), `design_type`, `brief_text`, `brief_json` (tên thương hiệu, sản phẩm, SĐT), `dna_sources_json`, `overrides_json`, `print_profile_json`.
   - Khi khách nói về màu, điền `overrides_json.color_intent` với `roles` (background, text, primary, secondary, accent), `avoid` cho màu cần tránh và `questions` khi chưa rõ. Hỏi lại nếu chỉ nói “xanh”, không tự đoán. Khách không nói màu thì KHÔNG gửi khóa này. Gửi `{}` nghĩa là đã xác nhận không đổi màu. Khi lập nhiều mẫu, truyền cùng nội dung qua `color_intent_json`.
   - Khi khách nhắn sửa chi tiết nhỏ (*"giữ nguyên, chỉ sửa số điện thoại"*): **chỉ gọi lại `visual_style.resolve_mix` với đúng `case_id`** để khóa nguyên Style & bố cục cũ, tăng `brief_version`.
   - Chỉ đọc `prompt_payload` gọn sạch từ kết quả `resolve_mix` (không nhồi cả danh sách thư viện Style).
3. **Biên soạn Prompt 2D & Sinh ảnh (`media.generate_image`):**
   - Dùng `prompt_payload.dna`, `customer_brief`, `print_profile` và `allowed_reference_ids` để viết prompt tiếng Anh rõ ràng, trung thực với kỹ thuật 2D.

## 2. Quy tắc kỹ thuật theo từng dòng sản phẩm 2D
- **Tuyệt đối không nhồi từ khóa máy ảnh:** Với 2D phẳng, KHÔNG viết `photograph`, `DSLR`, `50mm lens`, `bokeh`, `shallow depth of field`, `studio photography`, `3D mockup` (trừ khi khách yêu cầu rõ `product_photo`).
- **Tem nhãn decal (`print_label`):** Khung phẳng chính diện (`flat 2D print-ready label artwork`), tôn trọng đúng tỷ lệ `width_mm × height_mm` (vd `40×70mm` dọc -> chọn `aspect_ratio` dọc phù hợp), chừa vùng an toàn cho viền cắt/bleed 2mm, chữ chính rõ ràng đọc tốt ở kích thước nhỏ.
- **In lụa ly nhựa/giấy (`cup_screen_print`):** Khi `max_colors = 1` bắt buộc đơn sắc 1 màu mực trên nền trắng/trong suốt sạch, nét line-art rõ, **cấm tuyệt đối gradient, bóng đổ phức tạp và chi tiết quá mảnh dễ mất nét khi chụp bản lụa**.
- **Logo (`logo`):** Đường nét hình khối gọn, độ tương phản cao, nền phẳng sạch để dễ tách nền/vector hóa.
- **Bao bì & Menu (`packaging_menu`):** Phân cấp thông tin rõ (Tiêu đề → Chủ thể → Mô tả → Liên hệ), giữ khoảng thở (`negative_space`) sạch mắt.

## 3. Chống rò rỉ nội dung mẫu & Kiểm soát chữ tiếng Việt / SĐT
- Kiểm tra `prompt_payload.do_not_copy_from_samples`: đưa toàn bộ thương hiệu, sản phẩm, nhân vật/mascot, SĐT mẫu cũ vào `negative_prompt` hoặc ràng buộc cấm sao chép — **tuyệt đối không để sót chữ/quả/nhân vật của mẫu cũ** sang thiết kế mới.
- Mọi cảnh báo trong `warnings` (đặc biệt `vietnamese_diacritics_ocr_check` cho tên có dấu như `CHÚT`, `BẾP NHÀ MỠ`, `TRÀ SỮA HẠT` và `phone_number_verification_required` cho SĐT) PHẢI được chuyển nguyên trạng về cho Agent tư vấn/nhân viên để kiểm tra OCR hoặc dựng lại lớp chữ chỉnh sửa được trước khi xuất file in.
MARKDOWN;
    }

    /** CHỨC NĂNG: Trả danh sách file đính kèm Skill. */
    public function files(): array
    {
        return [];
    }

    /** CHỨC NĂNG: Khai báo công cụ và nguồn dữ liệu Skill cần. */
    public function dependencies(): SkillDependencySetDto
    {
        return new SkillDependencySetDto(
            requiredTools: [
                SearchVisualStyleTool::KEY,
                ResolveVisualStyleMixTool::KEY,
            ],
            optionalTools: [
                'media.generate_image',
            ],
        );
    }
}
