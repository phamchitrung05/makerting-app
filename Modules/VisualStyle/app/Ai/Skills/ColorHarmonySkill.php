<?php

namespace Modules\VisualStyle\Ai\Skills;

use Modules\Core\Contracts\HasSkillDependenciesContract;
use Modules\Core\Contracts\StudioSkillContract;
use Modules\Core\DTOs\SkillDependencySetDto;
use Modules\VisualStyle\Ai\Tools\ProposeVisualExplorationPackTool;
use Modules\VisualStyle\Ai\Tools\ResolveVisualStyleMixTool;
use Modules\VisualStyle\Ai\Tools\SearchVisualIngredientsTool;
use Modules\VisualStyle\Ai\Tools\SuggestColorHarmonyTool;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hướng dẫn phối màu in ấn, giữ màu thương hiệu và nền vật liệu.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - code(), module(), name(), description(): định danh và điều kiện nạp Skill.
 * - instructions(): cẩm nang OKLCH, khóa màu, tương phản và hỏi lại khi xung đột.
 * - files(): không kèm tài liệu phụ.
 * - dependencies(): khai báo công cụ tính màu và chốt bản phối.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Không có.
 * - OUTPUT: Metadata, hướng dẫn Markdown và phụ thuộc; không ghi dữ liệu.
 * =====================================================================
 */
class ColorHarmonySkill implements StudioSkillContract, HasSkillDependenciesContract
{
    public const CODE = 'visual_style.color_harmony';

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
        return 'Phối màu Thương hiệu & 9 Kiểu Hòa sắc OKLCH';
    }

    /** CHỨC NĂNG: Chỉ dẫn lúc nạp Skill. INPUT: Không. OUTPUT: Mô tả cho LoadSkill. */
    public function description(): string
    {
        return 'Nạp khi cần giữ mã HEX logo/thương hiệu, phối màu bảng hiệu/tem nhãn, chọn màu theo ngành hàng, tránh màu cấm hoặc xử lý nền gỗ/kraft/kim loại recolorable = false. Hướng dẫn 9 kiểu hòa sắc OKLCH, khóa màu, WCAG và hỏi lại khi màu mơ hồ hoặc xung đột.';
    }

    /** CHỨC NĂNG: Hướng dẫn phối màu an toàn. INPUT: Không. OUTPUT: Cẩm nang Markdown. */
    public function instructions(): string
    {
        return <<<'MARKDOWN'
# Phối màu Thương hiệu & 9 Kiểu Hòa sắc OKLCH

## 1. Nguyên tắc vàng: 0 bịa mã HEX
- Khi có HEX logo/thương hiệu hoặc khách yêu cầu phối màu bài bản, gọi `visual_style.suggest_color_harmony` (PHP 0-token) để tính 9 kiểu hòa sắc OKLCH và đo tương phản **WCAG AA ≥ 4.5**; không tự tính hay bịa HEX.
- Truyền màu gốc đã xác nhận qua `anchor_hexes_json`, màu cấm qua `avoid_colors_json`; chọn `harmony_type` theo bảng dưới hoặc bỏ trống để lấy cả 9 phương án. Nếu chưa có màu gốc, hỏi khách xác nhận trước khi tính.
- Đưa nguyên `recommended_color_intent` được trả về vào `overrides_json.color_intent` của `visual_style.resolve_mix`, hoặc `color_intent_json` của `visual_style.propose_exploration_pack`. Đây là kết quả tool, không phải tham số đầu vào của tool tính màu.
- Chỉ mượn ngăn `color_palette` qua `visual_style.search_ingredients` khi khách chưa có màu gốc và muốn lấy cảm hứng bảng màu có sẵn trong kho; không dùng bảng màu kho thay màu thương hiệu đã khóa.

## 2. Bản đồ chọn 9 kiểu hòa sắc OKLCH
| `harmony_type` | Cảm xúc và ứng dụng tại xưởng in |
| --- | --- |
| `analogous` | Liền kề, dịu và hài hòa: nhãn mỹ phẩm, trà thảo mộc, spa. |
| `monochromatic` | Đơn sắc, thống nhất nhận diện: logo, nhãn thương hiệu, in lụa ít màu. |
| `triad` | Bộ ba, vui tươi: bao bì đồ chơi, tem bánh kẹo trẻ em. |
| `complementary` | Đối lập, nổi bật: bảng hiệu và áp phích khuyến mãi có giá/CTA rõ. |
| `split_complementary` | Đối lập lệch, tương phản vừa: menu và nhãn thực phẩm. |
| `double_split` | Đối lập lệch kép: phân biệt nhiều hương vị trên bộ nhãn sản phẩm. |
| `square` | Bốn hướng cân bằng: bản đồ sự kiện, bảng phân khu hoặc nhóm mục. |
| `compound` | Phức hợp, nhấn trên nền màu gần nhau: bìa catalogue, bao bì sáng tạo. |
| `shades` | Sắc độ, tối giản có chiều sâu: thiệp, nhãn cao cấp dùng độ sáng phân cấp. |

## 3. Ba chế độ khóa màu (`lock_mode`)
- `strict_palette`: giữ chặt màu gốc, **0 màu nhấn lạ**; dùng khi bộ nhận diện hoặc khách cấm thêm màu.
- `brand_preservation` (mặc định): giữ màu gốc + tối đa **1 màu nhấn**; dùng cho bảng hiệu/tem nhãn cần nhận ra thương hiệu ngay.
- `expand_neutral`: giữ màu gốc, mở rộng tối đa **3 màu nhấn** cho nhiều nhóm vị/mục; không có nghĩa được thay màu logo hay dùng mọi màu nhấn cùng lúc.
- Giới hạn màu mực của `print_profile` luôn ưu tiên hơn số màu mà chế độ cho phép; không tự nới khóa để đạt tương phản.

## 4. Tỷ lệ 70/20/10 và tương phản in ấn
- Nền chủ đạo khoảng 60–70%, màu chính/chữ khoảng 20–25%, nhấn khoảng 5–10%; phân vai rõ background, text, primary, secondary, accent, tránh chia đều mọi màu.
- Chữ trên nền luôn phải đạt **WCAG ≥ 4.5** theo kết quả tool; nếu chưa đạt, dừng chốt để xác nhận cách xử lý, không tự tuyên bố đã đạt.
- Nhãn nền tối chữ sáng: đặt `prefer_light_background = false`, vẫn kiểm tra tương phản từng cặp chữ–nền.
- In lụa 1–2 màu (`max_colors <= 2`): ưu tiên đơn sắc sạch, không gradient, không thêm sắc độ thành màu mực mới ngoài giới hạn.

## 5. Nền vật liệu thật và kỷ luật hỏi lại
- Khi `recolorable = false`, giữ nguyên nền gỗ/kraft/kim loại; chỉ đổi màu chữ/mực in. Không lấy màu nền đề xuất để sơn lại vật liệu; kiểm tra tương phản trên nền thật trước khi chốt.
- Khách nói “màu xanh”, “màu nổi” hoặc thông tin màu chưa đủ: **dừng lại hỏi xác nhận 1 câu ngắn**, ví dụ: “Anh/chị muốn xanh lá hay xanh dương, có mã HEX cụ thể không?”
- Khi tool báo `anchor_conflicts_with_avoid`, **dừng lại hỏi xác nhận 1 câu ngắn**: “Màu thương hiệu đang trùng màu cần tránh, anh/chị muốn ưu tiên giữ màu thương hiệu hay đổi màu đó?”
- Chờ câu trả lời rồi mới tính/chốt tiếp; không đoán màu, bỏ màu cấm hay tự thay neo thương hiệu.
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
                SuggestColorHarmonyTool::KEY,
                ResolveVisualStyleMixTool::KEY,
            ],
            optionalTools: [
                SearchVisualIngredientsTool::KEY,
                ProposeVisualExplorationPackTool::KEY,
            ],
        );
    }
}
