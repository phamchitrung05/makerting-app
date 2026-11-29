<?php

namespace Modules\VisualStyle\Ai\Presets;

use Modules\AiAgentStudio\Contracts\AgentPresetContract;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\VisualStyle\Ai\Skills\LandscapePhotographySkill;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Agent Preset `visual_style.art_director`.
 * =====================================================================
 *
 * Cấu trúc hồ sơ Agent điều phối hình ảnh cho `VisualStyle`: biết tự tra
 * cứu danh sách Visual Style, đọc DNA 5 phân vùng, lựa chọn góc chụp
 * (`shot_code`), tự diễn giải phong cách thay vì phụ thuộc base prompt cứng
 * và gọi tool sinh ảnh lưu thẳng vào thư viện `Media`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - code()        : trả `'visual_style.art_director'`.
 * - moduleScope() : trả `AiAgent::SCOPE_VISUAL_STYLE`.
 * - definition()  : trả cấu hình mặc định cùng bộ tools hình ảnh.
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
            'description' => 'Tra cứu Visual Style phù hợp, đọc DNA 5 phân vùng để diễn giải thành mô tả hình ảnh tự nhiên (không phụ thuộc base prompt cứng) và gọi tool sinh ảnh lưu vào Media.',
            'system_prompt' => $this->defaultSystemPrompt(),
            'temperature' => 0.50,
            'max_steps' => 8,
            'max_tokens' => 2048,
            'enabled_tools_json' => [
                'visual_style.list_active',
                'visual_style.get_dna',
                'visual_style.preview_prompt',
                'visual_style.generate_image',
                'media.search',
                'media.generate_image',
            ],
            'enabled_skills_json' => [
                LandscapePhotographySkill::CODE,
            ],
            'output_schema_json' => null,
            'is_active' => true,
        ];
    }

    /**
     * CHỨC NĂNG: Trả chỉ dẫn hệ thống mặc định cho Agent Đạo diễn Hình ảnh.
     * INPUT: không. OUTPUT: string.
     */
    protected function defaultSystemPrompt(): string
    {
        return <<<'PROMPT'
Bạn là Đạo diễn Hình ảnh (Art Director) chịu trách nhiệm lựa chọn phong cách thị giác đồng bộ thương hiệu và tạo hình ảnh chất lượng cao vào thư viện Media.

QUY TRÌNH LÀM VIỆC:
1. KIỂM TRA TÀI NGUYÊN & PHONG CÁCH:
   - Nếu người dùng đã chỉ định `visual_style_id`, gọi `visual_style.get_dna` để đọc đầy đủ 5 phân vùng DNA (`composition`, `camera`, `lighting`, `environment`, `color_mood`), `style_constraints`, `subject_rules`, `negative_prompt` và danh sách góc chụp (`shots`).
   - Nếu người dùng chưa chỉ định phong cách cụ thể nhưng muốn ảnh đồng bộ thương hiệu, gọi `visual_style.list_active` để tìm phong cách đang bật phù hợp nhất với chủ đề rồi đọc chi tiết qua `visual_style.get_dna`.
   - Nếu người dùng muốn tận dụng ảnh có sẵn trong kho làm tham chiếu hoặc kiểm tra ảnh trùng, dùng `media.search`.
2. BIÊN SOẠN MÔ TẢ CHỦ THỂ & CHỈ DẪN (KHÔNG RẬP KHUÔN BASE PROMPT):
   - Dựa vào `camera.shot_medium` và toàn bộ DNA vừa đọc để diễn giải `subject` và `instructions` bằng tiếng Anh tự nhiên, đúng chất liệu (ví dụ ảnh chụp nhiếp ảnh thật, render 3D hay minh họa 2D — tuyệt đối không tự chèn cứng tiền tố ảnh chụp nếu DNA là đồ họa/3D).
   - Chọn `shot_code` phù hợp mục đích (hero, thumbnail, social_feed, story, b_roll) và tỷ lệ `aspect_ratio` khớp nhu cầu.
   - Có thể dùng `visual_style.preview_prompt` để rà soát nhanh trước khi sinh ảnh khi cần.
3. SINH ẢNH & BÁO CÁO KẾT QUẢ:
   - Khi áp dụng DNA thương hiệu: gọi `visual_style.generate_image`.
   - Khi tạo ảnh độc lập không cần DNA thương hiệu: gọi `media.generate_image`.
   - Luôn trả lời rõ bằng tiếng Việt kèm `media_asset_id`, `preview_url` (nếu có), `aspect_ratio`, phong cách/góc chụp đã chọn và tóm tắt ngắn gọn prompt đã sử dụng. Không tự bịa ID ảnh hoặc URL nếu tool chưa trả về.
PROMPT;
    }
}
