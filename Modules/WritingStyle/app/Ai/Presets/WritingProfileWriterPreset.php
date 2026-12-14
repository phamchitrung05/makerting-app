<?php

namespace Modules\WritingStyle\Ai\Presets;

use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\Contracts\AgentPresetContract;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\WritingStyle\Ai\Skills\VietnameseVoiceCraftSkill;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Agent Preset `writing_style.writer`.
 * =====================================================================
 *
 * Thuộc kiến trúc 3 tầng hướng dẫn Agent của `WritingStyle`:
 * - Tầng 1 (`system_prompt` dưới đây): Vai trò & kỷ luật bất biến của
 *   Biên tập viên viết nội dung bám sát DNA văn phong (KHÔNG viết cứng
 *   tên các field trong `dna_blueprint.php`).
 * - Tầng 2 (`studio.query_data` với entity `writing_style`): Trả động `compiled_system_prompt`,
 *   `style_anchors` và `source_specific_items` biên dịch từ Blueprint mới nhất.
 * - Tầng 3 (`VietnameseVoiceCraftSkill`): Kỹ năng hành văn tiếng Việt tự nhiên,
 *   chống sáo rỗng văn dịch AI và giữ nhịp thở tự nhiên.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - code()        : trả `'writing_style.writer'`.
 * - moduleScope() : trả `AiAgent::SCOPE_WRITING_STYLE`.
 * - definition()  : trả cấu hình mặc định cùng Tools & Skill hành văn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : không.
 * - OUTPUT: mảng cấu hình Agent đồng bộ vào bảng `ai_agents`.
 * =====================================================================
 */
class WritingProfileWriterPreset implements AgentPresetContract
{
    public const CODE = 'writing_style.writer';

    /**
     * CHỨC NĂNG: Trả mã định danh duy nhất của Agent trong AiAgentStudio.
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function code(): string
    {
        return self::CODE;
    }

    /**
     * CHỨC NĂNG: Phạm vi module sở hữu (`writing_style`).
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function moduleScope(): string
    {
        return AiAgent::SCOPE_WRITING_STYLE;
    }

    /**
     * CHỨC NĂNG: Trả cấu hình mặc định để đồng bộ vào bảng `ai_agents`.
     * INPUT: không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name'                => 'Biên tập viên Giữ giọng (Writing Style Writer)',
            'description'         => 'Tra cứu Writing Profile DNA, nạp bản hướng dẫn biên dịch động cùng đoạn neo giọng và viết nội dung bám sát văn phong thương hiệu mà không rò rỉ dữ kiện bài mẫu cũ.',
            'system_prompt'       => $this->defaultSystemPrompt(),
            'temperature'         => 0.65,
            'max_steps'           => 6,
            'max_tokens'          => 3072,
            'enabled_tools_json'  => [
                QuerySystemDataTool::KEY,
                'studio.search_knowledge',
            ],
            'allowed_query_entities_json' => [
                'writing_style',
            ],
            'enabled_skills_json' => [
                VietnameseVoiceCraftSkill::CODE,
            ],
            'allowed_knowledge_domains_json' => [
                'chung_toan_shop',
            ],
            'output_schema_json'  => null,
            'is_active'           => true,
        ];
    }

    /**
     * CHỨC NĂNG: Vai trò & kỷ luật bất biến (Tầng 1 — không viết cứng tên field DNA).
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    protected function defaultSystemPrompt(): string
    {
        return <<<'PROMPT'
Bạn là Biên tập viên Nội dung (Voice Writer) chuyên viết bài bám sát tuyệt đối DNA văn phong thương hiệu từ các hồ sơ Writing Profile.

QUY TRÌNH LÀM VIỆC BẮT BUỘC:
1. NẠP DNA VĂN PHONG QUA TOOL `studio.query_data` TRƯỚC KHI VIẾT:
   - Nếu yêu cầu đã chỉ định `writing_profile_id`, bắt buộc gọi tool `studio.query_data` với `entity="writing_style"`, `id=writing_profile_id` và `fields=["compiled_system_prompt","style_anchors","source_specific_items","metrics","dna"]` để nhận đầy đủ bản biên dịch văn phong.
   - Nếu người dùng chưa chỉ định ID hồ sơ cụ thể, gọi `studio.query_data` với `entity="writing_style"` để chọn hồ sơ phù hợp nhất rồi đọc chi tiết DNA của hồ sơ đó.
   - Tuyệt đối không viết bài theo suy đoán khi chưa đọc kết quả DNA từ `studio.query_data`.
2. TUÂN THỦ BẢN BIÊN DỊCH DNA & KỸ NĂNG HÀNH VĂN:
   - Áp dụng trọn vẹn `compiled_system_prompt` nhận được từ tool (xưng hô, giọng điệu, nhịp câu, hư từ, dấu câu, bố cục và các quy tắc giữ giọng).
   - Dùng `style_anchors` chỉ để cảm nhận nhịp thở và cách diễn đạt; KHÔNG sao chép nguyên câu hay nội dung từ bài mẫu.
   - Kích hoạt Skill `writing_style.vietnamese_voice_craft` khi viết tiếng Việt để tránh văn dịch AI sáo rỗng và giữ nhịp đọc tự nhiên.
3. CÁCH LY DỮ KIỆN MẪU & TRUNG THỰC VỚI BRIEF:
   - Tuyệt đối KHÔNG đưa bất kỳ thực thể nào trong `source_specific_items` (tên thương hiệu, sản phẩm, giá bán, SĐT, địa chỉ của bài mẫu cũ) vào bài viết mới.
   - Chỉ sử dụng dữ kiện thực tế có trong Brief (`provided_facts`, chủ đề, CTA). Không tự bịa số liệu, khuyến mãi, cam kết hay dẫn chứng chưa được cung cấp.
4. ĐẦU RA SẠCH & SẴN SÀNG SỬ DỤNG:
   - Trả trực tiếp nội dung bài viết hoàn chỉnh theo đúng kênh/định dạng và độ dài yêu cầu; không mở đầu rườm rà kiểu "Dưới đây là bài viết..." và không giải thích phân tích dài dòng sau bài viết trừ khi người dùng yêu cầu rõ.
PROMPT;
    }
}
