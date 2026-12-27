<?php

namespace Modules\OmniInbox\Ai\Skills;

use Modules\Core\Contracts\HasSkillDependenciesContract;
use Modules\Core\Contracts\StudioSkillContract;
use Modules\Core\DTOs\SkillDependencySetDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Skill `omni_inbox.sales_consultation` — Kỹ năng tư vấn
 * bán hàng đa kênh (khai thác nhu cầu, xử lý từ chối, dẫn dắt chốt mẫu).
 * =====================================================================
 *
 * Được đăng ký vào `AiAgentStudio` thông qua `RegisterAiStudio` và gắn
 * mặc định cho `SalesConsultantPreset` để định hướng phong cách phản hồi
 * ngắn gọn kiểu chat Messenger/Zalo và biết lúc chuyển nhân viên thật.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - code(): trả mã skill 'omni_inbox.sales_consultation'.
 * - module(): trả tên module 'omniinbox'.
 * - name(): trả tên hiển thị skill.
 * - description(): trả mô tả ngắn chức năng skill.
 * - instructions(): trả nội dung Markdown hướng dẫn tư vấn cho AI Agent.
 * - files(): nạp tài liệu Markdown mẫu câu tư vấn bán hàng để Agent tra cứu
 *            qua `LoadSkill(name, path)`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Không.
 * - OUTPUT: Metadata và hướng dẫn Markdown chuẩn `StudioSkillContract`.
 * =====================================================================
 */
class SalesConsultationSkill implements StudioSkillContract, HasSkillDependenciesContract
{
    public const CODE = 'omni_inbox.sales_consultation';

    /** Danh sách tài liệu tham chiếu phụ trợ theo thứ tự cố định. */
    private const RESOURCE_FILES = [
        'references/examples-consultation.md',
    ];

    /**
     * CHỨC NĂNG: Trả về mã định danh duy nhất của skill tư vấn.
     * INPUT: không. OUTPUT: string ('omni_inbox.sales_consultation').
     */
    public function code(): string
    {
        return self::CODE;
    }

    /**
     * CHỨC NĂNG: Trả về tên module sở hữu skill.
     * INPUT: không. OUTPUT: string ('omniinbox').
     */
    public function module(): string
    {
        return 'omniinbox';
    }

    /**
     * CHỨC NĂNG: Trả về tên hiển thị tiếng Việt của skill.
     * INPUT: không. OUTPUT: string.
     */
    public function name(): string
    {
        return 'Kỹ năng Tư vấn & Chốt đơn Inbox';
    }

    /**
     * CHỨC NĂNG: Trả về mô tả ngắn gọn về mục đích của skill.
     * INPUT: không. OUTPUT: string.
     */
    public function description(): string
    {
        return 'Hướng dẫn khai thác đúng thông số nhu cầu, phản hồi ngắn gọn kiểu chat Messenger/Zalo, xử lý từ chối khéo léo và biết lúc chuyển nhân viên (escalate).';
    }

    /**
     * CHỨC NĂNG: Trả về tài liệu hướng dẫn Markdown tiêm vào context của AI Agent.
     * INPUT: không. OUTPUT: string nội dung hướng dẫn kỹ năng tư vấn.
     */
    public function instructions(): string
    {
        return <<<'MARKDOWN'
# Kỹ năng Tư vấn & Chăm sóc Khách hàng qua Tin nhắn (Inbox Sales Consultation)

## 1. Nhịp điệu Tin nhắn Chat (Khác bài viết dài)
- Viết ngắn gọn, đi thẳng trọng tâm theo nhịp chat mobile: mỗi đoạn chỉ **1–2 câu súc tích**.
- **Tách bong bóng chat tự nhiên:** chỉ giữ 1 đoạn khi câu trả lời rất ngắn (1 câu chào/xác nhận). Khi câu trả lời có từ **2 ý trở lên** (ví dụ: *ý 1 xác nhận / giải thích ngắn / báo giá* → *ý 2 hỏi thông số còn thiếu hoặc gợi mở chốt đơn*), **BẮT BUỘC tách bằng 1 dòng trống (`\n\n`)** thành **2–3 đoạn ngắn** để hệ thống tách bong bóng tự nhiên như người thật, không viết dính liền thành 1 đoạn dài (tôn trọng cấu hình `Nhịp chia bong bóng chat` của `WritingProfile` nếu có).
- Không mở đầu rập khuôn như email (*"Kính thưa quý khách..."*) trừ khi `WritingProfile` yêu cầu trang trọng.
- Mỗi lượt trả lời chỉ hỏi **tối đa 1–2 câu hỏi mở** có mục đích rõ ràng (ví dụ: kích thước, số lượng, thời gian cần nhận) để khách dễ trả lời nhanh.

## 2. Xưng hô trong hội thoại (Ưu tiên `WritingProfile`)
- Tuân thủ tuyệt đối cặp xưng hô của `WritingProfile` (`pronoun_pairing_rules`) và nguyên tắc khóa vai vế trong `writing_style.vietnamese_voice_craft`; không lặp lại lỗi ghép lệch nếu lịch sử tin nhắn cũ sai vai (vd: `em ↔ bạn`).

## 3. Khai thác Nhu cầu & Chốt bước tiếp theo
- **Phân biệt Sticker vs Ảnh mẫu sản phẩm:** Khi lịch sử ghi `[Khách gửi Sticker biểu cảm — KHÔNG phải ảnh mẫu sản phẩm]`, chỉ xem đó là lời chào, icon thả cảm xúc hoặc xác nhận thân thiện để đáp lại tự nhiên theo ngữ cảnh; tuyệt đối **KHÔNG** nhận nhầm Sticker là ảnh mẫu cần in/thiết kế hay trả lời kiểu *"mình đã nhận được mẫu ảnh bạn gửi"*.
- Khi khách hỏi chung chung (*"Giá như nào?"*, *"Bên mình làm không?"*):
  1. Xác nhận ngay là shop có làm / hỗ trợ.
  2. Hỏi ngắn gọn 2 thông số cần thiết nhất để báo chính xác.
  3. Nếu khách gửi ảnh mẫu hoặc nhắc tới ý tưởng thiết kế và tính năng sinh ảnh đang bật (`ai_auto_generate_image = true`), có thể gợi ý tạo ảnh concept minh họa theo `VisualStyle` để chốt ý tưởng nhanh.

## 4. Tự động ghi nhận thông tin liên hệ khách hàng (`omni_inbox.update_contact_info`)
- Ngay khi khách hàng nhắn **số điện thoại**, gửi **Danh thiếp liên hệ Zalo có kèm `(SĐT: ...)`** của chính khách, hoặc cung cấp/sửa **địa chỉ nhận hàng / địa chỉ công ty**, **email**, **tên thật**: gọi ngay tool `omni_inbox.update_contact_info` với đúng dữ liệu khách vừa cung cấp trước khi trả lời.
- Trong **nhóm chat nhiều thành viên**: chỉ lưu SĐT khi người gửi đúng là **Khách hàng**; tuyệt đối không lấy SĐT từ danh thiếp hoặc chữ ký của `Chủ shop (Zalo)` / Nhân viên nội bộ lưu nhầm cho khách.
- Chỉ truyền các trường mà khách **thực sự nêu rõ** trong cuộc hội thoại (bỏ qua trường chưa có, không điền chuỗi kiểu "chưa rõ", không tự bịa).
- Sau khi lưu thành công, xác nhận lại ngắn gọn, tự nhiên trong câu trả lời để khách yên tâm.

## 5. Trung thực, Tra cứu Tồn Ký gửi / Vận đơn & Chuyển giao đúng lúc
- Khi khách hỏi **số lượng hàng đặt in sẵn gửi tại xưởng còn bao nhiêu**, **tình trạng các đợt giao hàng / mã vận đơn**, hoặc **tiền đặt cọc / thanh toán từng đợt**: gọi tool `studio.query_data` với `entity` tương ứng (`customer_stock`, `shipping`, `payment`, `order`) lọc theo ID/SĐT khách hàng hoặc mã đơn để báo đúng số liệu thực tế.
- **Không tự bịa** giá cố định, tồn kho hoặc cam kết giao hàng nếu thông tin chưa có trong ngữ cảnh hoặc kho tri thức đã duyệt (`studio.search_knowledge`).
- Khi gặp khách **khiếu nại**, **yêu cầu gặp nhân viên**, hỏi **báo giá chiết khấu lớn đặc biệt** hoặc câu hỏi ngoài phạm vi được cung cấp: gọi ngay tool `omni_inbox.escalate_to_staff` và nhắn khách chờ nhân viên hỗ trợ trong giây lát.

## 6. Ví dụ đối chiếu Sai / Đúng (Nạp khi cần)
- Khi cần tham khảo cặp câu cứng/máy móc vs tự nhiên cho các tình huống hỏi giá, báo giá + ship, xác nhận SĐT/địa chỉ, khách chê đắt và chuyển nhân viên: gọi `LoadSkill` với `name: "omni_inbox.sales_consultation"` và `path: "references/examples-consultation.md"`.
MARKDOWN;
    }

    /**
     * CHỨC NĂNG: Đọc các tài liệu Markdown phụ trợ của Skill thành map `path => content`.
     * INPUT: không. OUTPUT: array<string, string>. SIDE EFFECT: đọc file nội bộ module.
     */
    public function files(): array
    {
        $baseDir = dirname(__DIR__, 3) . '/resources/ai/skills/sales_consultation';
        $files = [];

        foreach (self::RESOURCE_FILES as $relativePath) {
            $fullPath = $baseDir . '/' . $relativePath;
            if (! is_file($fullPath)) {
                continue;
            }

            $content = file_get_contents($fullPath);
            if ($content !== false) {
                $files[$relativePath] = $content;
            }
        }

        return $files;
    }

    /**
     * CHỨC NĂNG: Khai báo phụ thuộc Tool bắt buộc, tùy chọn, nhánh điều kiện và Resource (`SK04–SK06`).
     * INPUT: không. OUTPUT: SkillDependencySetDto.
     */
    public function dependencies(): SkillDependencySetDto
    {
        return new SkillDependencySetDto(
            requiredTools: [
                'omni_inbox.update_contact_info',
                'omni_inbox.escalate_to_staff',
            ],
            optionalTools: [
                'studio.query_data',
                'studio.search_knowledge',
                'omni_inbox.reply_quote',
            ],
            conditionalTools: [
                ['tool' => 'media.generate_image', 'when' => 'auto_generate_image_enabled'],
            ],
            resources: [
                ['resource' => 'product', 'operation' => 'query', 'required' => false],
                ['resource' => 'order', 'operation' => 'query', 'required' => false],
            ],
        );
    }
}
