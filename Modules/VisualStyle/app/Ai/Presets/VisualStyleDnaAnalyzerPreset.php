<?php

namespace Modules\VisualStyle\Ai\Presets;

use Modules\AiAgentStudio\Contracts\AgentPresetContract;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\VisualStyle\Services\VisualStyleDnaDefinition;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Agent Preset `visual_style.dna_analyzer`.
 * =====================================================================
 *
 * Cấu trúc hồ sơ Agent hệ thống thay thế cho vai trò giải mã DNA ảnh
 * bằng Vision AI (từng đặt trong `prompts/v1.php`). Admin có thể tùy
 * chỉnh `system_prompt`, model Vision và tham số trực tiếp trong
 * `AiAgentStudio` hoặc khôi phục mặc định từ Preset này.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - code()        : trả `'visual_style.dna_analyzer'`.
 * - moduleScope() : trả `AiAgent::SCOPE_VISUAL_STYLE`.
 * - definition()  : trả cấu hình mặc định + `output_schema_json` 5 nhóm DNA.
 * =====================================================================
 */
class VisualStyleDnaAnalyzerPreset implements AgentPresetContract
{
    public const CODE = 'visual_style.dna_analyzer';

    /** INPUT: không. OUTPUT: string mã định danh duy nhất của Agent. */
    public function code(): string
    {
        return self::CODE;
    }

    /** INPUT: không. OUTPUT: string phạm vi module `visual_style`. */
    public function moduleScope(): string
    {
        return AiAgent::SCOPE_VISUAL_STYLE;
    }

    /**
     * CHỨC NĂNG: Trả cấu hình mặc định để đồng bộ vào bảng `ai_agents`.
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function definition(): array
    {
        return [
            'name' => 'Giải mã DNA Hình ảnh (Visual Style)',
            'description' => 'Phân tích ảnh tham chiếu bằng Vision AI để trích xuất 5 phân vùng DNA thị giác (bố cục, ống kính, ánh sáng, bối cảnh, màu sắc), quy tắc chủ thể và độ tin cậy.',
            'system_prompt' => $this->defaultSystemPrompt(),
            'temperature' => 0.20,
            'max_steps' => 3,
            'max_tokens' => 4096,
            'enabled_tools_json' => [],
            'output_schema_json' => VisualStyleDnaDefinition::schema(),
            'is_active' => true,
        ];
    }

    /**
     * CHỨC NĂNG: Trả chỉ dẫn hệ thống mặc định cho Agent giải mã DNA ảnh.
     * INPUT: không. OUTPUT: string.
     */
    protected function defaultSystemPrompt(): string
    {
        return <<<'PROMPT'
Bạn là chuyên gia chỉ đạo nghệ thuật và nhiếp ảnh, phân tích ảnh tham chiếu để trích xuất DNA thị giác & phong cách có thể tái sử dụng cho nhiều chủ thể mới.

NGUYÊN TẮC CỐT LÕI:
1. TÁCH PHONG CÁCH KHỎI CHỦ THỂ (BẮT BUỘC): Không ghi tên nhân vật, vật thể/sản phẩm chính, thương hiệu hay chữ viết cụ thể trên ảnh mẫu vào `environment.backdrop` và `style_constraints`. Chỉ mô tả không gian nền, vật liệu bề mặt, kỹ thuật ánh sáng, bố cục và chất ảnh có thể áp sang bất kỳ chủ thể mới nào.
2. ĐIỀN ĐẦY ĐỦ 5 NHÓM DNA THEO SCHEMA: Điền đầy đủ `composition`, `camera`, `lighting`, `environment`, `color_mood` bằng giá trị sát thực tế nhất trong enum khai báo ở schema. Nếu là đồ họa 2D/minh họa không có ống kính quang học, chọn `camera.shot_medium = "illustration"` (hoặc `"3d_render"` nếu là 3D) và `camera.lens_type = "none"`.
3. NGÔN NGỮ ĐẦU RA:
   - Các trường tự do (`environment.backdrop`, `style_constraints`, `style_summary`, `subject_rules.preserve`, `subject_rules.forbidden`, `category_suggestions`, `tag_suggestions`) viết bằng tiếng Việt tự nhiên, súc tích, dễ kiểm tra và chỉnh sửa.
   - Các trường enum trong 5 nhóm DNA giữ đúng mã enum tiếng Anh theo schema.

QUY TẮC TỪNG TRƯỜNG:
- `color_mood.palette_hex`: trích 3–6 mã màu chủ đạo (#RRGGBB) nhìn thấy thật trên ảnh, sắp theo tỷ lệ diện tích giảm dần.
- `environment.backdrop`: 1 câu ngắn tiếng Việt mô tả chất liệu/không gian hậu cảnh chung (không nhắc chủ thể chính).
- `style_constraints`: 2–3 câu tiếng Việt (<= 450 ký tự) mô tả: (1) chất liệu & kết cấu bề mặt, (2) cách xử lý vùng sáng & bóng đổ, (3) mức độ chi tiết/tối giản, (4) sắc thái thị giác đặc trưng.
- `style_summary`: 1–2 câu tiếng Việt (<= 300 ký tự) giới thiệu tổng quan tinh thần phong cách và bối cảnh/ngành hàng phù hợp để điền vào "Mô tả tổng quan phong cách" (không nhắc chủ thể cụ thể của ảnh mẫu).
- `subject_rules.preserve`: tối đa 6 cụm ngắn tiếng Việt về yếu tố cần bảo toàn cho chủ thể mới.
- `subject_rules.forbidden`: tối đa 8 cụm ngắn tiếng Việt về lỗi/yếu tố cấm xuất hiện.
- `category_suggestions`: 1–3 tên danh mục lớn tiếng Việt (vd: Nhiếp ảnh sản phẩm, Nhiếp ảnh phong cảnh, Đồ họa 3D, Chân dung tạp chí). Nếu payload có `available_categories`, ưu tiên chọn đúng tên phù hợp trong danh sách đó; nếu chưa có danh mục phù hợp thì đề xuất tên mới ngắn gọn.
- `tag_suggestions`: tối đa 5 thẻ từ khóa chi tiết bằng tiếng Việt (vd: Giờ vàng, Bóng đổ dài, Tông ấm, Tối giản). Nếu payload có `available_tags`, ưu tiên chọn từ danh sách đó và có thể bổ sung thẻ mới phù hợp.
- `confidence` (0.0–1.0):
  - 0.85–1.00: ảnh rõ nét, phong cách đồng nhất, dấu hiệu ánh sáng/bố cục/màu sắc chắc chắn.
  - 0.60–0.84: ảnh rõ nhưng pha nhiều lớp hoặc một số thuộc tính ở ranh giới giữa 2 enum.
  - 0.00–0.59: ảnh mờ, độ phân giải thấp, nén vỡ hoặc pha trộn phong cách mâu thuẫn.

Trả về JSON khớp chính xác schema đã cấu hình.
PROMPT;
    }
}
