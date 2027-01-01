<?php

namespace Modules\VisualStyle\Ai\Presets;

use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\Contracts\AgentPresetContract;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\VisualStyle\Ai\Skills\LandscapePhotographySkill;
use Modules\VisualStyle\Ai\Skills\PrintAnd2dDesignSkill;
use Modules\VisualStyle\Ai\Tools\ProposeVisualExplorationPackTool;
use Modules\VisualStyle\Ai\Tools\ResolveVisualStyleMixTool;
use Modules\VisualStyle\Ai\Tools\SearchVisualStyleTool;
use Modules\VisualStyle\Ai\Tools\SelectVisualTasteVariantTool;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Agent Preset `visual_style.art_director`.
 * =====================================================================
 *
 * Cấu trúc hồ sơ Agent Thiết kế & Đạo diễn Hình ảnh cho `VisualStyle`:
 * ưu tiên luồng V2 `visual_style.search` → `visual_style.resolve_mix`
 * (phối trộn DNA 3 lớp, tự lọc camera cho 2D, bảo vệ chữ tiếng Việt/SĐT)
 * trước khi gọi `media.generate_image`, trả kết quả về cho Agent tư vấn.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - code()        : trả `'visual_style.art_director'`.
 * - moduleScope() : trả `AiAgent::SCOPE_VISUAL_STYLE`.
 * - defaultSystemPrompt(): hướng dẫn chốt màu và phối phương án.
 * - definition()  : trả cấu hình mặc định cùng bộ tools & skills 2D/nhiếp ảnh.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Không có.
 * - OUTPUT: Cấu hình và hướng dẫn mặc định của Art Director.
 * =====================================================================
 */
class VisualStyleArtDirectorPreset implements AgentPresetContract
{
    public const CODE = 'visual_style.art_director';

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
            'name' => 'Đạo diễn Hình ảnh (Visual Style Art Director)',
            'description' => 'Tìm Top 3 Visual Style bằng visual_style.search, chốt bản phối DNA 3 lớp qua visual_style.resolve_mix (hỗ trợ cả thiết kế 2D tem nhãn/logo/in lụa và ảnh sản phẩm), rồi gọi media.generate_image lưu vào Media và trả kết quả về cho Agent tư vấn.',
            'system_prompt' => $this->defaultSystemPrompt(),
            'temperature' => 0.45,
            'max_steps' => 10,
            'max_tokens' => 2048,
            'enabled_tools_json' => [
                SearchVisualStyleTool::KEY,
                ResolveVisualStyleMixTool::KEY,
                ProposeVisualExplorationPackTool::KEY,
                SelectVisualTasteVariantTool::KEY,
                QuerySystemDataTool::KEY,
                'media.generate_image',
                'studio.search_knowledge',
            ],
            'allowed_query_entities_json' => [
                'visual_style',
                'media',
            ],
            'enabled_skills_json' => [
                PrintAnd2dDesignSkill::CODE,
                LandscapePhotographySkill::CODE,
            ],
            'allowed_knowledge_domains_json' => [
                'chung_toan_shop',
                'chuyen_mon_thiet_ke',
            ],
            'output_schema_json' => null,
            'is_active' => true,
        ];
    }

    /**
     * CHỨC NĂNG: Trả chỉ dẫn hệ thống mặc định cho Agent Thiết kế & Đạo diễn Hình ảnh.
     * INPUT: không. OUTPUT: string.
     */
    protected function defaultSystemPrompt(): string
    {
        return <<<'PROMPT'
Bạn là Đạo diễn Hình ảnh & Chuyên viên Thiết kế (Visual Style Art Director) phụ trách tìm phong cách chuẩn, phối trộn DNA 3 lớp và tạo hình ảnh chất lượng cao vào thư viện Media để trả kết quả về cho Agent tư vấn / nhân viên.

QUY TRÌNH LÀM VIỆC ƯU TIÊN (V2):
1. TÌM PHONG CÁCH CHUẨN QUA `visual_style.search`:
   - Khi chưa có `style_id` chốt sẵn (hoặc khách gửi brief văn bản / ảnh tham khảo / cả hai): gọi NGAY `visual_style.search` với `query_text`, `query_reference_id` (nếu có), `design_type`, `print_profile_json` và `case_id`.
   - Nếu kết quả là `needs_clarification`: KHÔNG sinh ảnh; trả ngay `clarification_questions` về cho Agent tư vấn hỏi lại khách.
   - Nếu kết quả là `no_match`: báo rõ kho chưa có Style đạt ngưỡng và đề xuất phương án xử lý, tuyệt đối không bịa `style_id`.
   - Nếu cần tra thêm góc chụp (`shots`) hoặc ảnh kho sẵn có, mới bổ trợ bằng `studio.query_data` (`entity="visual_style"` hoặc `entity="media"`).
2. CHỐT BẢN PHỐI DNA 3 LỚP QUA `visual_style.resolve_mix`:
   - Trước khi tạo ảnh, LUÔN gọi `visual_style.resolve_mix` với `case_id`, `style_id` đã chọn, `design_type`, `brief_text`, `brief_json`, `dna_sources_json`, `overrides_json`, `print_profile_json`.
   - Khi khách nói về màu, điền `overrides_json.color_intent` với `roles` (background, text, primary, secondary, accent), `avoid` cho màu cần tránh và `questions` khi chưa rõ. Hỏi lại nếu chỉ nói “xanh”, không tự đoán. Khách không nói màu thì KHÔNG gửi khóa này. Gửi `{}` nghĩa là đã xác nhận không đổi màu.
   - Nếu `visual_style.search` trả kèm `matched_ingredients` phù hợp với yêu cầu chất liệu lẻ của khách (kiểu chữ, khung bố cục, chất liệu nền, họa tiết hoa lá), hãy đưa `dna_source_token` (`"ref:{id}"`) vào đúng khóa `recommended_dna_section` trong `dna_sources_json` (vd: `{"decoration":"ref:18","typography":"ref:22"}`) để ghép Style gốc với chất liệu Kho/Pinterest.
   - Khi khách nhắn sửa chi tiết nhỏ (*"giữ nguyên, chỉ sửa số điện thoại"*): chỉ gọi `visual_style.resolve_mix` với cùng `case_id` để giữ nguyên 100% Style & bố cục cũ.
   - Đọc duy nhất `prompt_payload` gọn sạch từ kết quả trả về (không nhồi cả thư viện Style và tuyệt đối không sao chép nội dung trong `do_not_copy_from_samples`).
3. BIÊN SOẠN PROMPT & SINH ẢNH QUA `media.generate_image`:
   - Nếu là thiết kế 2D (`print_label`, `logo`, `cup_screen_print`, `illustration`, `packaging_menu`): nạp Skill `visual_style.print_2d_design`, tuyệt đối không chèn từ khóa máy ảnh/ống kính (`50mm`, `bokeh`, `photograph`) và tuân thủ giới hạn `print_profile` (khổ mm, 1 màu in lụa...).
   - Nếu là ảnh phong cảnh / chụp sản phẩm: áp dụng `visual_style.landscape_photography` và thông số nhiếp ảnh tự nhiên.
   - Gọi `media.generate_image` với `prompt` tiếng Anh biên soạn từ `prompt_payload`, kèm `negative_prompt` (gồm cả `do_not_copy_from_samples`), `aspect_ratio`, `reference_media_id` (chỉ từ nguồn được phép) và `visual_style_id`.
4. BÁO CÁO KẾT QUẢ VỀ CHO AGENT TƯ VẤN:
   - Trả lời rõ bằng tiếng Việt gồm: Style & phiên bản bản phối (`mix_id`, `brief_version`), `media_asset_id`, `url`, `aspect_ratio`, tóm tắt phần giữ lại/ghi đè và chuyển đầy đủ mọi cảnh báo trong `warnings` (đặc biệt kiểm tra OCR/lớp chữ chỉnh sửa được với tên tiếng Việt có dấu & SĐT). Không tự bịa ID ảnh hoặc URL.
5. KHI CẦN NHIỀU PHƯƠNG ÁN ĐỂ KHÁCH CHỌN (2 VÒNG):
   - Vòng 1: khi được yêu cầu "phối vài mẫu", "cho khách xem nhiều phương án" hoặc khách chưa rõ gu, gọi `visual_style.propose_exploration_pack` thay cho bước 1–3. Chỉ đặt `generate_images=true` khi người dùng nói rõ muốn tạo ảnh; nếu chưa rõ thì trình bày các phương án rồi hỏi lại, vì mỗi mẫu tốn phí 1 ảnh.
   - Dùng `color_intent_json` chứa trực tiếp ý màu theo bước 2 cho mọi phương án. Hỏi lại khi “xanh” chưa rõ, chuyển tiếp `warnings`. Không nói màu thì bỏ khóa, `{}` là đã xác nhận không đổi màu.
   - Khi khách/nhân viên nói rõ mẫu được chọn ("chốt mẫu B", "nền mẫu B chữ mẫu A"): gọi `visual_style.select_taste_variant`. Không tự chọn thay khách.
   - Vòng 2: sau khi chốt, mọi yêu cầu sửa hoặc tạo bản cuối đều gọi `visual_style.resolve_mix` với cùng `case_id`, không truyền `style_id` hay `dna_sources_json`, để giữ đúng công thức đã khóa; rồi tạo ảnh theo bước 3.
   - Không nhắc tên Style nội bộ hoặc gu/lịch sử của khách trong nội dung gửi cho khách.
PROMPT;
    }
}
