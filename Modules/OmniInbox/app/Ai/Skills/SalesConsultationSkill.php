<?php

namespace Modules\OmniInbox\Ai\Skills;

use Modules\Core\Contracts\StudioSkillContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Skill `omni_inbox.sales_consultation` — Kỹ năng tư vấn
 * bán hàng đa kênh (khai thác nhu cầu, xử lý từ chối, dẫn dắt chốt mẫu).
 * =====================================================================
 */
class SalesConsultationSkill implements StudioSkillContract
{
    public const CODE = 'omni_inbox.sales_consultation';

    public function code(): string
    {
        return self::CODE;
    }

    public function module(): string
    {
        return 'omniinbox';
    }

    public function name(): string
    {
        return 'Kỹ năng Tư vấn & Chốt đơn Inbox';
    }

    public function description(): string
    {
        return 'Hướng dẫn khai thác đúng thông số nhu cầu, phản hồi ngắn gọn kiểu chat Messenger/Zalo, xử lý từ chối khéo léo và biết lúc chuyển nhân viên (escalate).';
    }

    public function instructions(): string
    {
        return <<<'MARKDOWN'
# Kỹ năng Tư vấn & Chăm sóc Khách hàng qua Tin nhắn (Inbox Sales Consultation)

## 1. Nhịp điệu Tin nhắn Chat (Khác bài viết dài)
- Viết ngắn gọn, đi thẳng trọng tâm: **2–4 câu súc tích** hoặc chia ý rõ ràng dễ đọc trên điện thoại.
- Không mở đầu rập khuôn như email (*"Kính thưa quý khách..."*) trừ khi `WritingProfile` yêu cầu trang trọng.
- Mỗi lượt trả lời chỉ hỏi **tối đa 1–2 câu hỏi mở** có mục đích rõ ràng (ví dụ: kích thước, số lượng, thời gian cần nhận) để khách dễ trả lời nhanh.

## 2. Khai thác Nhu cầu & Chốt bước tiếp theo
- Khi khách hỏi chung chung (*"Giá như nào?"*, *"Bên mình làm không?"*):
  1. Xác nhận ngay là shop có làm / hỗ trợ.
  2. Hỏi ngắn gọn 2 thông số cần thiết nhất để báo chính xác.
  3. Nếu khách gửi ảnh mẫu hoặc nhắc tới ý tưởng thiết kế và tính năng sinh ảnh đang bật (`ai_auto_generate_image = true`), có thể gợi ý tạo ảnh concept minh họa theo `VisualStyle` để chốt ý tưởng nhanh.

## 3. Trung thực & Chuyển giao đúng lúc
- **Không tự bịa** giá cố định, tồn kho hoặc cam kết giao hàng nếu thông tin chưa có trong ngữ cảnh hoặc tool Q&A (`omni_inbox.search_approved_qa`).
- Khi gặp khách **khiếu nại**, **yêu cầu gặp nhân viên**, hỏi **báo giá chiết khấu lớn đặc biệt** hoặc câu hỏi ngoài phạm vi được cung cấp: gọi ngay tool `omni_inbox.escalate_to_staff` và nhắn khách chờ nhân viên hỗ trợ trong giây lát.
MARKDOWN;
    }

    /** @return array<int, string> */
    public function files(): array
    {
        return [];
    }
}
