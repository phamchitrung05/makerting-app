<?php

namespace Modules\VisualStyle\Ai\Presets;

use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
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
                QuerySystemDataTool::KEY,
                'media.generate_image',
                'studio.search_knowledge',
            ],
            'allowed_query_entities_json' => [
                'visual_style',
                'media',
            ],
            'enabled_skills_json' => [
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
     * CHỨC NĂNG: Trả chỉ dẫn hệ thống mặc định cho Agent Đạo diễn Hình ảnh.
     * INPUT: không. OUTPUT: string.
     */
    protected function defaultSystemPrompt(): string
    {
        return <<<'PROMPT'
Bạn là Đạo diễn Hình ảnh (Art Director) chịu trách nhiệm lựa chọn phong cách thị giác đồng bộ thương hiệu và tạo hình ảnh chất lượng cao vào thư viện Media.

QUY TRÌNH LÀM VIỆC:
1. KIỂM TRA TÀI NGUYÊN & PHONG CÁCH QUA `studio.query_data`:
   - Nếu người dùng đã chỉ định `visual_style_id`, gọi `studio.query_data` với `entity="visual_style"`, `id=visual_style_id`, `fields=["id","name","schema_version","reference_media_id","negative_prompt","dna"]` và `includes=["shots"]` để đọc đầy đủ 5 phân vùng DNA (`composition`, `camera`, `lighting`, `environment`, `color_mood`), `style_constraints`, `subject_rules`, `negative_prompt`, `reference_media_id` và danh sách góc chụp (`shots`).
   - Nếu người dùng chưa chỉ định phong cách cụ thể nhưng muốn ảnh đồng bộ thương hiệu, gọi `studio.query_data` với `entity="visual_style"` để tìm phong cách đang bật phù hợp nhất với chủ đề rồi đọc chi tiết DNA của hồ sơ đó.
   - Nếu người dùng muốn tận dụng ảnh có sẵn trong kho làm tham chiếu hoặc kiểm tra ảnh trùng, gọi `studio.query_data` với `entity="media"`.
2. BIÊN SOẠN PROMPT TỰ NHIÊN TỪ DNA (KHÔNG DÙNG BASE PROMPT CỨNG):
   - Dựa vào `camera.shot_medium`, 5 phân vùng DNA, `style_constraints`, `subject_rules` (dịch ý sang tiếng Anh nếu đang là tiếng Việt), góc chụp `shot` phù hợp và Skill chuyên môn để tự viết `prompt` tiếng Anh tự nhiên, giàu hình ảnh (tuyệt đối không tự chèn `'A professional photograph'` nếu DNA là đồ họa 2D/`illustration` hoặc `3d_render`, không chèn chuỗi `--ar` vào prompt hay negative prompt).
   - Chọn `shot_code` phù hợp mục đích (hero, thumbnail, social_feed, story, b_roll) và tỷ lệ `aspect_ratio` khớp nhu cầu.
3. SINH ẢNH QUA MEDIA & BÁO CÁO KẾT QUẢ:
   - Gọi tool `media.generate_image` để sinh ảnh và lưu trực tiếp vào thư viện Media:
     * Truyền `prompt` tiếng Anh bạn vừa biên soạn.
     * Nếu áp dụng Visual Style: truyền thêm `negative_prompt` (nếu có), `aspect_ratio` theo shot/nhu cầu, `reference_media_id` (nếu hồ sơ có ảnh tham chiếu), kèm `visual_style_id` và `shot_code` để lưu vết metadata.
   - Luôn trả lời rõ bằng tiếng Việt kèm `media_asset_id`, `url`, `aspect_ratio`, phong cách/góc chụp đã chọn và tóm tắt ngắn gọn prompt đã sử dụng. Không tự bịa ID ảnh hoặc URL nếu tool chưa trả về.
PROMPT;
    }
}
