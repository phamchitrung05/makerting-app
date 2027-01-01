<?php

namespace Modules\VisualStyle\Ai\Skills;

use Modules\Core\Contracts\HasSkillDependenciesContract;
use Modules\Core\Contracts\StudioSkillContract;
use Modules\Core\DTOs\SkillDependencySetDto;
use Modules\VisualStyle\Ai\Tools\ProposeVisualExplorationPackTool;
use Modules\VisualStyle\Ai\Tools\ResolveVisualStyleMixTool;
use Modules\VisualStyle\Ai\Tools\SearchVisualIngredientsTool;
use Modules\VisualStyle\Ai\Tools\SearchVisualStyleTool;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hướng dẫn bố cục theo tải chữ, ghép chất liệu và chọn ảnh tham chiếu.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - code(), module(), name(), description(): định danh và điều kiện nạp Skill.
 * - instructions(): tư duy bố cục 4 bước, tiết chế 5 ngăn và ma trận tham chiếu.
 * - files(): không kèm tài liệu phụ.
 * - dependencies(): khai báo công cụ tìm chất liệu và chốt bản phối.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Không có.
 * - OUTPUT: Metadata, hướng dẫn Markdown và phụ thuộc; không ghi dữ liệu.
 * =====================================================================
 */
class LayoutAndCompositionSkill implements StudioSkillContract, HasSkillDependenciesContract
{
    public const CODE = 'visual_style.layout_and_composition';

    /** CHỨC NĂNG: Định danh Skill. INPUT: Không. OUTPUT: Mã duy nhất. */
    public function code(): string
    {
        return self::CODE;
    }

    /** CHỨC NĂNG: Xác định module. INPUT: Không. OUTPUT: Mã module sở hữu. */
    public function module(): string
    {
        return 'visualstyle';
    }

    /** CHỨC NĂNG: Hiển thị Skill. INPUT: Không. OUTPUT: Tên tiếng Việt. */
    public function name(): string
    {
        return 'Tư duy Bố cục 4 Bước & Ghép 5 Ngăn Chất liệu';
    }

    /** CHỨC NĂNG: Chỉ dẫn lúc nạp Skill. INPUT: Không. OUTPUT: Mô tả cho LoadSkill. */
    public function description(): string
    {
        return 'Nạp khi cần sắp xếp nhiều dòng chữ/thông tin, chọn khung theo tải chữ, ghép lẻ 5 ngăn typography, layout_frame, background_texture, color_palette, decoration_motif hoặc quyết định có gửi ảnh tham chiếu hay không. Hướng dẫn bố cục 4 bước và tiết chế điểm nhấn.';
    }

    /** CHỨC NĂNG: Hướng dẫn tổ chức bố cục. INPUT: Không. OUTPUT: Cẩm nang Markdown. */
    public function instructions(): string
    {
        return <<<'MARKDOWN'
# Tư duy Bố cục 4 Bước & Ghép 5 Ngăn Chất liệu

## 1. Tư duy bố cục khác tỷ lệ khung
Khổ in `40×70mm` hoặc tỷ lệ `1:1` chỉ xác định kích thước giấy. Bố cục là cách sắp đặt đối tượng, gom nhóm thông tin và dẫn mắt người đọc bên trong khung đó; đổi tỷ lệ không tự giải quyết tải chữ.

## 2. Quy trình tư duy bố cục 4 bước bắt buộc
### Bước 1 — Đếm tải chữ (`text_density`)
- Đọc đủ nội dung khách muốn in: `minimal` = 1–2 dòng ngắn; `moderate` = 3–4 khối thông tin; `dense` = nhiều dòng thành phần/địa chỉ/SĐT.
- Phân loại theo lượng chữ thật, không chỉ số khối: bốn dòng dài dày đặc vẫn có thể là `dense`.
- Tìm bằng `visual_style.search_ingredients` với `query_text`, `categories_json=["layout_frame"]` và đúng `text_density`; dùng `limit` để giới hạn ứng viên, `avoid_colors_json` khi có màu cấm.

### Bước 2 — Chọn duy nhất 1 vai chính (`focal_role`)
- Chọn một trong `product_name`, `brand`, `hero_artwork`, `slogan` chiếm trọng tâm lớn nhất theo mục tiêu khách.
- Cấm để mọi khối chữ/hình đều to ngang nhau; các vai còn lại phải hỗ trợ vai chính.

### Bước 3 — Gom cụm Proximity, thứ bậc 1–2–3 và quan hệ hình–chữ
- Gom nội dung liên quan thành 2–3 cụm rõ ràng: nhận diện/sản phẩm, mô tả, liên hệ; gần trong cụm và xa giữa các cụm.
- Ghi `hierarchy` từ lớn → trung → nhỏ, ví dụ `product_name > hero_artwork > brand > hotline`; chỉ một điểm nhìn đầu tiên.
- Chọn đúng một `image_text_relation`: `separate_zones` (vùng riêng), `framed_badge` (huy hiệu), `curved_around` (chữ ôm hình), `overlapping_frame` (chồng khung), `text_over_clean_area` (chữ trên vùng sạch).
- Với chữ dày, ưu tiên vùng riêng hoặc vùng nền sạch; không đặt thông tin nhỏ trên vân/hình rối.

### Bước 4 — Khóa khoảng thở (`negative_space`) và safe-zone bế/cắt
- Chừa khoảng trống quanh chữ chính để đọc nhanh từ xa; giảm họa tiết trước khi thu nhỏ chữ quan trọng.
- Giữ lề an toàn 2–3mm cho tem bế/nhãn cắt, theo `print_profile`; không đặt chữ/logo vào vùng bế/cắt hoặc bleed.
- Ghi đủ `focal_role`, `hierarchy`, `text_density`, `image_text_relation`, `negative_space` vào `LAYOUT MAP` để điều khiển thiết kế mới.

## 3. Luật tiết chế khi ghép 5 ngăn qua `visual_style.search_ingredients`
- Năm ngăn: `typography`, `layout_frame`, `background_texture`, `color_palette`, `decoration_motif`; chỉ tìm ngăn cần dùng.
- Chỉ lấy `dna_source_token` (`"ref:{id}"`) tool trả về, đưa vào đúng `recommended_dna_section` trong `dna_sources_json` của `visual_style.resolve_mix`; không tự bịa ID hoặc dùng tên ngăn thay khóa DNA.
- Đối chiếu ánh xạ: typography → typography; layout_frame → composition; background_texture → environment; color_palette → color_mood; decoration_motif → decoration.
- Trong một thiết kế chỉ chọn **1–2 ngăn làm điểm nhấn**. Chữ vẽ cầu kỳ thì nền phải tĩnh; nền kraft/vân mạnh thì họa tiết phải thưa hoặc bỏ.
- Bảng màu trong kho tối đa 5 màu; không thêm màu chỉ để dùng đủ ngăn. Khi cần giữ/phối màu thương hiệu, nạp `visual_style.color_harmony`.
- Kiểm tra cờ `allow_image_gen` trước khi cân nhắc dùng ảnh tham chiếu; quyền mượn DNA không tự cho phép gửi ảnh vào model sinh ảnh.

## 4. Ma trận ảnh tham chiếu thông minh
| Nhu cầu | Quyết định |
| --- | --- |
| Học chất nét vẽ/vân nền (`style_texture`) | Gửi 1–2 ảnh cắt sạch, chỉ khi `allow_image_gen = true`; nói rõ chỉ học nét/vân, không sao chép đối tượng hay chữ cũ. |
| Học dáng chữ nghệ thuật (`typography_style`) | Gửi 1–2 ảnh cắt sạch, chỉ khi `allow_image_gen = true`; chỉ học phong cách chữ, thay toàn bộ nội dung bằng chữ khách đã chốt. |
| Chỉ cần tổ chức thông tin mới | Dùng `LAYOUT MAP` bằng chữ, không cần ảnh bố cục. |
| Tải chữ thay đổi mạnh, ví dụ mẫu `minimal` nhưng brief mới có 4 dòng dài `dense` | **KHÔNG dùng ảnh mẫu bố cục gốc**; để `LAYOUT MAP` bằng chữ kiểm soát hoàn toàn bố cục mới. |
| `allow_image_gen = false` hoặc chưa xác minh quyền | Không gửi ảnh; chỉ dùng DNA được phép và mô tả bằng chữ. |
- Tổng cộng tối đa 1–2 ảnh tham chiếu, chỉ từ `allowed_reference_ids` của bản phối; nếu cần học nét/chữ khi tải chữ lệch mạnh, chỉ dùng phần cắt sạch không mang bố cục cũ.
MARKDOWN;
    }

    /** CHỨC NĂNG: Liệt kê tài liệu phụ. INPUT: Không. OUTPUT: Mảng rỗng. */
    public function files(): array
    {
        return [];
    }

    /** CHỨC NĂNG: Khai báo phụ thuộc. INPUT: Không. OUTPUT: Bộ công cụ cần và tùy chọn. */
    public function dependencies(): SkillDependencySetDto
    {
        return new SkillDependencySetDto(
            requiredTools: [
                SearchVisualIngredientsTool::KEY,
                ResolveVisualStyleMixTool::KEY,
            ],
            optionalTools: [
                SearchVisualStyleTool::KEY,
                ProposeVisualExplorationPackTool::KEY,
            ],
        );
    }
}
