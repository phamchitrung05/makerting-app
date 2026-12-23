<?php

namespace Modules\Order\Ai\Skills;

use Modules\Core\Contracts\HasSkillDependenciesContract;
use Modules\Core\Contracts\StudioSkillContract;
use Modules\Core\DTOs\SkillDependencySetDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Skill `order.chat_draft_and_quote` — Điều phối quy
 * trình tra cứu sản phẩm, báo giá bằng ảnh PNG (`order.render_quote_image`)
 * và tạo/cập nhật Đơn nháp (`order.upsert_draft_from_chat`).
 * =====================================================================
 *
 * Đăng ký vào `AiAgentStudio` qua `Modules\Order\Register\RegisterAiStudio`.
 * Khai báo phụ thuộc rõ ràng qua `HasSkillDependenciesContract` để UI
 * cảnh báo ngay nếu gán skill cho Agent thiếu tool hoặc quyền `product`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Không.
 * - OUTPUT: Metadata, Markdown instructions, reference guide và Dependency DTO.
 * =====================================================================
 */
class OrderChatDraftAndQuoteSkill implements StudioSkillContract, HasSkillDependenciesContract
{
    public const CODE = 'order.chat_draft_and_quote';

    /** Danh sách tài liệu tham chiếu phụ trợ theo thứ tự cố định. */
    private const RESOURCE_FILES = [
        'references/examples-draft-and-quote.md',
    ];

    public function code(): string
    {
        return self::CODE;
    }

    public function module(): string
    {
        return 'order';
    }

    public function name(): string
    {
        return 'Lên Đơn Nháp & Xuất Ảnh Báo Giá';
    }

    public function description(): string
    {
        return 'Phân biệt rõ 3 kịch bản trong khung chat: báo giá nhanh (không tạo đơn), lên/sửa Đơn nháp (status="draft", khóa giá DB) và xuất ảnh phiếu báo giá PNG gửi khách duyệt.';
    }

    public function instructions(): string
    {
        return <<<'MARKDOWN'
# Kỹ năng Lên Đơn Nháp & Xuất Ảnh Báo Giá (Order Chat Draft & Quote)

Dùng để nối mượt **3 công cụ**: `studio.query_data(entity="product")` → `order.upsert_draft_from_chat` → `order.render_quote_image`.

## 1. Phân tách rõ 3 kịch bản (Tránh tạo đơn nháp rác)

### Kịch bản A — Khách mới hỏi giá / xin bảng báo giá (CHƯA chốt)
- **KHÔNG** gọi `order.upsert_draft_from_chat`.
- Gọi `studio.query_data(entity="product", includes=["variants"], ...)` lấy đúng giá/biến thể.
- Nếu chỉ hỏi 1 món đơn giản → báo giá ngắn gọn bằng text.
- Nếu khách xin **bảng báo giá / phiếu tính tiền / báo giá từ 2 món trở lên** → gọi `order.render_quote_image(mode="quote", items_json=...)` để gửi ảnh phiếu báo giá (PHP tự tính tổng tiền).

### Kịch bản B — Chủ shop `@tag` bảo "chốt đơn / lên đơn cho khách duyệt" hoặc khách xác nhận chốt rõ ràng
Thực hiện tuần tự **đủ 3 bước**:
1. Gọi `studio.query_data(entity="product", includes=["variants"], ...)` để lấy đúng `product_id`, `product_variant_id` (và `product_service_id` nếu có dịch vụ đi kèm).
2. Gọi `order.upsert_draft_from_chat` truyền `items_json` (chỉ cần ID thật, `quantity`, `note` ghi nội dung in/thiết kế — **không cần truyền giá** vì server tự khóa giá DB và tạo **Đơn nháp `status = "draft"`**, chưa giữ chỗ tồn kho).
3. Nếu bước 2 trả `ok: true` → gọi ngay `order.render_quote_image(order_id=<order_id vừa trả>, mode="quote")` để tự động đính kèm ảnh phiếu báo giá có mã `#ODR-...` + QR thanh toán gửi khách duyệt.

### Kịch bản C — Khách đổi số lượng / thêm bớt món trên đơn nháp đang mở
- Gọi lại `order.upsert_draft_from_chat` với **toàn bộ danh sách món cập nhật** (hệ thống tự cập nhật đúng đơn nháp cũ, không tạo trùng).
- Gọi lại `order.render_quote_image(order_id=<cùng order_id>, mode="quote")` để tự động xuất lại ảnh phiếu báo giá mới nhất (không dính cache cũ).

## 2. Quy tắc An toàn & Trình bày
- **Không tự tạo đơn nháp** khi đang ở chế độ `analysis_only`, trong Phòng Train AI, hoặc khi khách mới hỏi tham khảo chưa chốt.
- **Không tự bịa** `product_id`, `product_variant_id`, hay đơn giá — chỉ dùng số liệu trả về từ `studio.query_data` và `order.upsert_draft_from_chat`.
- **Không dán URL ảnh thô** trong `reply_text`: sau khi `order.render_quote_image` thành công, hệ thống tự đính kèm ảnh PNG vào tin nhắn gửi khách. Chỉ viết 1–2 câu ngắn nêu mã đơn nháp/tổng tiền và mời khách duyệt.
- **Tôn trọng khóa trạng thái:** nếu `order.upsert_draft_from_chat` trả `ok: false` do đơn đã được nhân viên duyệt sang `pending`/`processing`/đã thu tiền, **không** tạo đơn mới thay thế — báo khách chờ nhân viên cập nhật và gọi `omni_inbox.escalate_to_staff` nếu đang có tool đó.
- Khi cần xem mẫu JSON chi tiết cho 3 kịch bản: gọi `LoadSkill` với `name: "order.chat_draft_and_quote"` và `path: "references/examples-draft-and-quote.md"`.
MARKDOWN;
    }

    public function files(): array
    {
        $baseDir = dirname(__DIR__, 3) . '/resources/ai/skills/order_chat_draft_and_quote';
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

    public function dependencies(): SkillDependencySetDto
    {
        return new SkillDependencySetDto(
            requiredTools: [
                'studio.query_data',
                'order.render_quote_image',
            ],
            optionalTools: [
                'order.upsert_draft_from_chat',
            ],
            resources: [
                ['resource' => 'product', 'operation' => 'query', 'required' => true],
            ],
        );
    }
}
