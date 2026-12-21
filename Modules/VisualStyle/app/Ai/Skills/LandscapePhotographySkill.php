<?php

namespace Modules\VisualStyle\Ai\Skills;

use Modules\Core\Contracts\HasSkillDependenciesContract;
use Modules\Core\Contracts\StudioSkillContract;
use Modules\Core\DTOs\SkillDependencySetDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Skill `visual_style.landscape_photography` — Trường phái
 * Nhiếp ảnh Phong cảnh.
 * =====================================================================
 *
 * Bổ sung tri thức chuyên sâu về bố cục chiều sâu, ánh sáng giờ vàng/xanh,
 * khí quyển và thông số ống kính của trường phái nhiếp ảnh phong cảnh để
 * các Agent (`visual_style.art_director`, Blog/Social Agent...) tra cứu qua
 * `LoadSkill` khi cần xử lý chủ đề phong cảnh thiên nhiên hoặc kiến trúc
 * ngoài trời, thay cho việc nhồi cứng vào `system_prompt` hay base prompt.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - code()         : trả `'visual_style.landscape_photography'`.
 * - module()       : trả `'visualstyle'`.
 * - name()         : tên hiển thị tiếng Việt trên Studio UI.
 * - description()  : điều kiện kích hoạt để `LoadSkill` nhận diện đúng lúc.
 * - instructions() : cẩm nang nhiếp ảnh phong cảnh & ánh xạ sang DNA.
 * - files()        : mảng rỗng (không kèm file phụ).
 * =====================================================================
 */
class LandscapePhotographySkill implements StudioSkillContract, HasSkillDependenciesContract
{
    public const CODE = 'visual_style.landscape_photography';

    /** INPUT: không. OUTPUT: string mã Skill duy nhất. */
    public function code(): string
    {
        return self::CODE;
    }

    /** INPUT: không. OUTPUT: string slug module sở hữu (`visualstyle`). */
    public function module(): string
    {
        return 'visualstyle';
    }

    /** INPUT: không. OUTPUT: string tên hiển thị tiếng Việt. */
    public function name(): string
    {
        return 'Trường phái Nhiếp ảnh Phong cảnh';
    }

    /** INPUT: không. OUTPUT: string mô tả ngắn để Agent biết khi nào nạp Skill. */
    public function description(): string
    {
        return 'Kiến thức chuyên sâu về nhiếp ảnh phong cảnh (bố cục 3 lớp tiền-trung-hậu cảnh, ánh sáng giờ vàng/giờ xanh, khí quyển, ống kính góc rộng/tele) để viết prompt hoặc phân tích DNA cảnh thiên nhiên và kiến trúc ngoài trời.';
    }

    /** INPUT: không. OUTPUT: string nội dung kiến thức Markdown chi tiết. */
    public function instructions(): string
    {
        return <<<'MARKDOWN'
# Trường phái Nhiếp ảnh Phong cảnh (Landscape Photography)

Áp dụng cẩm nang này khi chủ thể là thiên nhiên (núi, biển, rừng, hồ, sa mạc, đồng cỏ), cảnh quan đô thị rộng lớn (cityscape), hoặc kiến trúc hòa quyện môi trường ngoài trời.

## 1. Bố cục & Chiều sâu (Composition)
- **3 lớp chiều sâu (Foreground – Midground – Background):** Luôn xác định một neo thị giác ở tiền cảnh (đá cuội, hoa dại, mặt nước phản chiếu, con đường mòn) để kéo mắt vào trung cảnh và hậu cảnh (dãy núi, đường chân trời).
- **Quy tắc 1/3 cho đường chân trời (`rule_of_thirds`):**
  - Bầu trời nhiều mây kịch tính → đặt đường chân trời ở 1/3 dưới.
  - Tiền cảnh ấn tượng / mặt hồ phản chiếu → đặt đường chân trời ở 1/3 trên.
  - Tránh chia đôi khung hình 50/50 trừ khi chụp phản chiếu gương đối xứng (`centered`).
- **Đường dẫn tự nhiên (`diagonal` / Leading Lines):** Dòng sông uốn lượn, cầu gỗ, vệt cát, rặng cây dẫn hướng mắt xuyên khung hình.
- **Độ sâu trường ảnh (`deep`):** Phong cảnh chuẩn ưu tiên sắc nét sâu từ tiền cảnh tới vô cực (khẩu độ giả lập f/8 – f/16), chỉ dùng `shallow_dof` khi nhấn chi tiết thiên nhiên cận cảnh.

## 2. Ánh sáng & Thời khắc (Lighting & Time of Day)
- **Golden Hour (Giờ vàng — bình minh / hoàng hôn, `warm_golden`):** Ánh sáng xiên góc thấp (`natural` hoặc `backlight` / `rim_light`), tạo bóng đổ dài nổi khối địa hình (`long_cast`), sắc ấm vàng cam dịu.
- **Blue Hour (Giờ xanh — trước bình minh / sau hoàng hôn, `moody_cinematic`):** Bầu trời xanh lam trầm dịu, cân bằng hài hòa với ánh đèn phố/nhà gỗ ấm (`warm` + `cool` contrast).
- **Dramatic / Stormy Light (`rim_light` / `hard_dramatic`):** Tia nắng xuyên mây (crepuscular rays / God rays) chiếu rọi có chọn lọc lên sườn núi hoặc mặt biển.
- **Soft Overcast (`soft_diffused`):** Mây phủ nhẹ giúp màu lá xanh và đá ẩm bão hòa tự nhiên, không cháy sáng.

## 3. Khí quyển & Lớp không gian (Atmosphere)
- Tận dụng **Atmospheric Perspective**: các lớp núi/đồi càng xa càng nhạt và ngả lam/xám nhẹ nhờ `haze`, `volumetric_fog` hoặc sương sớm là mặt nước để tách lớp chiều sâu 3D tự nhiên.

## 4. Ống kính & Kỹ thuật màn trập (Camera & Optics)
- **`24mm` (Góc rộng):** Mở rộng không gian hùng vĩ, phóng đại tiền cảnh gần sát mặt đất, phù hợp `low_angle` hoặc `eye_level`.
- **`35mm` / `50mm`:** Góc nhìn chân thực, cân bằng giữa chủ thể kiến trúc và cảnh quan xung quanh.
- **`85mm` / `135mm` (Tele nén nền):** Nén phối cảnh (compression), làm dãy núi phía sau trông đồ sộ ngay sát chủ thể trung cảnh, cô lập chi tiết ánh sáng trên đỉnh đồi.
- **Long exposure (phơi sáng dài):** Khi có thác nước, sóng biển hoặc mây trôi nhanh — mô tả mặt nước mịn như lụa, giữ đá tiền cảnh sắc nét.

## 5. Màu sắc & Kiểm soát chất ảnh (Color Mood & Anti-Artificial Rules)
- Ưu tiên độ chuyển sắc tự nhiên (`vivid` trung thực hoặc `desaturated` Nordic moody), tránh lỗi HDR giả, màu neon quá gắt hoặc bầu trời tím lịm phi thực tế.
- Với ảnh phong cảnh không chèn chữ, chọn `negative_space: balanced` hoặc `generous` vùng trời sạch nếu ảnh dùng làm nền tiêu đề (Thumbnail/Hero).

## 6. Ánh xạ khi tạo prompt (Không dùng base prompt cứng)
- Khi dùng DNA của Visual Style hoặc tự viết prompt:
  - Kết hợp rõ: **[Chất ảnh/ống kính] + [Tiền cảnh neo mắt] + [Trung cảnh & Chủ thể chính] + [Hậu cảnh & Bầu trời] + [Ánh sáng giờ vàng/xanh & Khí quyển] + [Tâm trạng màu sắc từ DNA]**.
  - Ví dụ ngữ điệu tự nhiên: *"Wide-angle landscape photograph from a low vantage point with weathered mossy stones in the foreground, a winding misty river leading toward distant pine ridges under soft golden hour side light, volumetric morning haze between mountain layers, natural high-dynamic-range tonal transition."*
MARKDOWN;
    }

    /**
     * CHỨC NĂNG: Tài liệu đính kèm phụ (không dùng cho Skill này).
     * INPUT: không. OUTPUT: array<string, string>.
     */
    public function files(): array
    {
        return [];
    }

    /**
     * CHỨC NĂNG: Khai báo Skill thuần hướng dẫn (`pure_instruction`, `SK03`).
     * INPUT: không. OUTPUT: SkillDependencySetDto.
     */
    public function dependencies(): SkillDependencySetDto
    {
        return SkillDependencySetDto::empty();
    }
}
