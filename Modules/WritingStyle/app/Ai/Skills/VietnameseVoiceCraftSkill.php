<?php

namespace Modules\WritingStyle\Ai\Skills;

use Modules\Core\Contracts\StudioSkillContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Skill `writing_style.vietnamese_voice_craft` — Kỹ thuật
 * Hành văn & Giữ giọng Tiếng Việt Tự nhiên.
 * =====================================================================
 *
 * Thuộc Tầng 3 trong kiến trúc 3 tầng hướng dẫn Agent của `WritingStyle`:
 * chứa tri thức chuyên sâu về kiểm soát nhịp câu, rải trợ từ/hư từ tiếng Việt,
 * chống sáo rỗng "văn dịch AI" và chống rò rỉ dữ kiện bài mẫu cũ.
 *
 * Được dùng chung cho `writing_style.writer` lẫn các Agent của `Blog`,
 * `SocialPublisher`, `VideoStudio` qua cơ chế `LoadSkill` của `AiAgentStudio`
 * mà không phải nhồi cứng vào `system_prompt`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - code()         : trả `'writing_style.vietnamese_voice_craft'`.
 * - module()       : trả `'writingstyle'`.
 * - name()         : tên hiển thị tiếng Việt trên Studio UI.
 * - description()  : điều kiện kích hoạt để `LoadSkill` nhận diện đúng lúc.
 * - instructions() : cẩm nang kỹ thuật hành văn tiếng Việt tự nhiên.
 * - files()        : mảng rỗng (không kèm tài liệu đính kèm phụ).
 * =====================================================================
 */
class VietnameseVoiceCraftSkill implements StudioSkillContract
{
    public const CODE = 'writing_style.vietnamese_voice_craft';

    /**
     * CHỨC NĂNG: Trả mã Skill duy nhất trong hệ thống.
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function code(): string
    {
        return self::CODE;
    }

    /**
     * CHỨC NĂNG: Trả slug module sở hữu (`writingstyle`).
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function module(): string
    {
        return 'writingstyle';
    }

    /**
     * CHỨC NĂNG: Trả tên hiển thị tiếng Việt của Skill.
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function name(): string
    {
        return 'Kỹ thuật Hành văn & Giữ giọng Tiếng Việt';
    }

    /**
     * CHỨC NĂNG: Mô tả điều kiện kích hoạt để Agent nạp Skill đúng lúc.
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function description(): string
    {
        return 'Cẩm nang giữ nhịp tiếng Việt tự nhiên, rải trợ từ/hư từ chuẩn mực, chống sáo rỗng văn dịch AI và cách ly dữ kiện mẫu khi viết bài bám sát Writing Profile DNA.';
    }

    /**
     * CHỨC NĂNG: Trả nội dung Markdown cẩm nang kỹ thuật hành văn tiếng Việt.
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function instructions(): string
    {
        return <<<'MARKDOWN'
# Kỹ thuật Hành văn & Giữ giọng Tiếng Việt Tự nhiên (Vietnamese Voice Craft)

Áp dụng cẩm nang này mỗi khi viết hoặc biên tập nội dung tiếng Việt theo một hồ sơ DNA văn phong (`WritingProfile`).

## 1. Khóa chặt Vai vế & Hệ xưng hô (Persona Lock)
- Giữ **một hệ xưng hô thống nhất và tương xứng** từ câu đầu tới câu cuối đúng theo DNA (`pronoun_pairing_rules`, `self_pronouns` ↔ `audience_pronouns`).
- Không vô tình trượt ngôi hoặc ghép lệch vai vế trong tiếng Việt (ví dụ: đã gọi khách là *bạn* thì phải tự xưng *mình / bên mình*, tuyệt đối **không** tự xưng *em* rồi gọi *bạn*; đã tự xưng *em* thì gọi khách là *anh / chị / anh/chị*; không mở bài *mình / bạn* rồi giữa bài trượt thành *chúng tôi / quý khách*).
- Nếu DNA liệt kê nhiều đại từ hoặc không chỉ định xưng hô cụ thể (`unknown`), chọn một cặp xưng hô tương xứng tự nhiên hợp với `content_type` (`mình ↔ bạn` hoặc `em ↔ anh/chị`) và giữ ổn định xuyên suốt.

## 2. Nhịp thở, Độ dài câu & Cấu trúc đoạn (Cadence & Pacing)
- Đọc thành tiếng trong đầu để kiểm tra "nhịp thở": xen kẽ **câu ngắn tạo điểm nhấn** với **câu trung bình/dài giải thích mạch ý**, bám sát số liệu định lượng trong `metrics` (`avg_words_per_sentence`, tỷ lệ câu ngắn/dài, số câu mỗi đoạn).
- Tránh lỗi AI viết 5–6 câu liền đều tăm tắp cùng một cấu trúc ngữ pháp (`[Chủ ngữ] không chỉ [A] mà còn [B]`).
- Giữ khoảng thoáng đoạn văn phù hợp kênh xuất bản (Social ưu tiên đoạn 1–3 câu dễ lướt; Bài viết dài có nhịp chuyển đoạn rõ).

## 3. Rải Trợ từ, Hư từ & Dấu câu đúng liều lượng
- Chỉ dùng các hư từ/trợ từ (*nha, nhé, luôn, á, nè, thật sự, kiểu như...*) khi chúng xuất hiện trong DNA của hồ sơ.
- **Quy tắc tiết chế:** Rải điểm xuyết ở vị trí tự nhiên (cuối câu thân mật, chỗ chuyển ý, câu nhấn cảm xúc) — tuyệt đối không gắn trợ từ hoặc emoji ở cuối mọi câu khiến giọng bị "gồng" và giả tạo.
- Tuân thủ thói quen dấu câu của DNA (`—`, `...`, ngoặc đơn nói thầm, dấu `?` / `!`, viết hoa nhấn mạnh) ở mật độ tương đương bài mẫu.

## 4. Triệt tiêu "Văn dịch AI" & Sáo rỗng (Anti-AI-Slop)
- **Cấm mở bài khuôn mẫu AI:** tránh *"Trong thế giới hiện đại ngày nay..."*, *"Trong bối cảnh công nghệ phát triển không ngừng..."*, *"Không thể phủ nhận rằng..."*, *"Hãy cùng khám phá..."* (trừ khi DNA mẫu thật sự dùng).
- **Tránh cấu trúc dịch từng chữ từ tiếng Anh:** hạn chế *"mang lại một trải nghiệm tuyệt vời"*, *"đóng một vai trò quan trọng"*, *"tối ưu hóa hành trình của bạn"*, *"mở ra cánh cửa tới..."*; hãy diễn đạt bằng động từ tiếng Việt trực diện, cụ thể.
- **Cấm kết bài giáo điều:** không tự thêm đoạn *"Tóm lại, hãy nhớ rằng..."* nếu DNA của tác giả thích chốt ngắn, chốt bằng câu hỏi mở hoặc CTA trực tiếp.

## 5. Tách tuyệt đối Giọng văn khỏi Dữ kiện Bài mẫu
- `style_anchors` chỉ dùng để bắt **nhịp điệu, cách ngắt câu, thái độ và cách chuyển ý** — **tuyệt đối không sao chép câu chữ hay ý tưởng nội dung** từ đoạn neo.
- Kiểm tra chéo toàn bộ bài viết với danh sách `source_specific_items`: không để lọt tên thương hiệu, sản phẩm, mức giá, số điện thoại hay địa chỉ của bài mẫu gốc sang chủ đề mới.
- Chỉ sử dụng sự kiện, thông số, ưu đãi có trong `provided_facts` của Brief. Nếu Brief không nêu số liệu cụ thể, diễn đạt ở mức nguyên lý/trải nghiệm chung, không tự bịa con số hay cam kết.

## 6. Thích ứng Kênh xuất bản giữ nguyên lõi DNA
- **Status mạng xã hội (`social_post`):** Vào thẳng hook trong 1–2 dòng đầu, đoạn ngắn, CTA mượt đúng độ mềm/sắc của DNA.
- **Bài viết (`article`):** Giữ nguyên giọng ở Sapo mở bài, chuyển đoạn và nhận định; dùng tiêu đề phụ H2/H3 rõ ý nếu phù hợp.
- **Kịch bản video (`video_script`):** Viết cho tai nghe — câu gọn, có nhịp dừng, ít mệnh đề lồng nhau, hạn chế chữ viết tắt khó đọc thành tiếng.
- **Tư vấn bán hàng (`sales_consultation`):** Khóa chặt cặp xưng hô tương xứng theo ngữ cảnh (`mình ↔ bạn`, `em ↔ anh/chị`; cấm ghép lệch `em ↔ bạn`), giữ kính ngữ đồng nhất, trả lời súc tích 2–4 câu dễ đọc trên điện thoại, xử lý băn khoăn mềm mỏng rồi điều hướng bước tiếp theo rõ ràng.
- **AI Agent / Trợ lý (`agent`):** Đi thẳng vào ý chính ngay dòng đầu, dùng ngôn ngữ vận hành đời thường không lộ thuật ngữ kỹ thuật, tách bạch nhóm ý bằng icon & highlight `【...】` hoặc chữ IN HOA gọn (cấm Markdown thô `**...**` trên Zalo/Messenger) và giữ đúng cặp xưng hô theo vai trò Agent.
MARKDOWN;
    }

    /**
     * CHỨC NĂNG: Tài liệu đính kèm phụ (không dùng cho Skill này).
     * INPUT: không. OUTPUT: array<string, string>. SIDE EFFECT: không.
     */
    public function files(): array
    {
        return [];
    }
}
