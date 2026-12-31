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
        return 'Lên Đơn Nháp & Xuất Ảnh Đơn Đặt Hàng';
    }

    public function description(): string
    {
        return 'Điều phối linh hoạt 3 hình thức báo giá trong khung chat: báo giá bằng chữ (1 quy cách rõ), gửi ảnh bảng giá có sẵn từ thư mục "Ảnh Báo Giá", và lên Đơn nháp (status="draft", ưu tiên giá Chủ shop chốt trong chat trước rồi mới tới giá DB) kèm xuất Ảnh Đơn Đặt Hàng PNG gửi khách duyệt.';
    }

    public function instructions(): string
    {
        return <<<'MARKDOWN'
# Kỹ năng Báo Giá Linh Hoạt, Lên Đơn Nháp & Xuất Ảnh Đơn Đặt Hàng

Dùng để nối mượt **4 công cụ**: `studio.query_data(entity="product" | "media")` → `media.attach_library_image` → `order.upsert_draft_from_chat` → `order.render_quote_image`.

## 1. Chọn linh hoạt 3 hình thức báo giá (Đúng lúc, không spam ảnh, không tạo đơn nháp rác)

### Kịch bản A1 — Khách hỏi rõ 1 quy cách cụ thể (CHƯA chốt) → Báo giá bằng chữ (Text)
- **KHÔNG** gọi `order.upsert_draft_from_chat`.
- Gọi `studio.query_data(entity="product", includes=["variants"], ...)` lấy đúng giá/biến thể từ DB.
- Trả lời ngắn gọn 1–2 câu nêu rõ đơn giá, quy cách và câu hỏi gợi mở chốt đơn.

### Kịch bản A2 — Khách xin bảng giá chung, hỏi nhiều kích thước/mốc số lượng hoặc hỏi chung về in tem → Gửi 1 hoặc nhiều Ảnh Báo Giá có sẵn
- **KHÔNG** gọi `order.upsert_draft_from_chat`.
- **BẮT BUỘC chỉ tìm ảnh báo giá / bảng giá trong thư mục `Ảnh Báo Giá`** (`studio.query_data(entity="media", filters={"folder": "Ảnh Báo Giá", "kind": "image"}, fields=["id", "title", "description", "tags", "folder", "visibility"])`). Tuyệt đối không lấy ảnh từ `Ảnh Đơn Đặt Hàng` (phiếu đơn của khách khác) hay `Ảnh Bill`.
- Đối chiếu `title`, `description`, `tags` để chọn số lượng ảnh phù hợp:
  - Nếu khách hỏi **chung chung về tem** (chưa rõ muốn đặt theo combo 500–1.000 tem hay in lẻ theo tờ A3) → gửi **cả 2 ảnh báo giá** cùng lúc bằng `media.attach_library_image(media_asset_ids=[<id1>, <id2>], reason="...")` để khách dễ đối chiếu cả 2 phương án.
  - Nếu khách đã hỏi **đúng 1 nhóm rõ ràng** (chỉ hỏi combo 500–1.000 tem tròn/vuông, hoặc chỉ hỏi in lẻ vài tờ A3 / 1 tờ A3 bao nhiêu tem) → gửi **đúng 1 ảnh khớp nhất**.
- Viết thêm 1–2 câu ngắn giải thích điểm khác biệt (combo tròn/vuông vs in lẻ theo tờ A3, đối chiếu giá mới nhất từ `studio.query_data(entity="product")` nếu có) và hỏi khách kích thước + số lượng mong muốn.
- **Khóa chống gửi lặp (BẮT BUỘC):** Ảnh báo giá từ thư viện chỉ được gửi **DUY NHẤT 1 LẦN** trong cả hội thoại (tính cả trường hợp AI hoặc Chủ shop/Nhân viên đã gửi trước đó trong lịch sử). Tuyệt đối **KHÔNG** gọi lại `media.attach_library_image` khi khách đã gửi ảnh mẫu/kích thước hoặc hỏi tiếp — **chỉ được gửi lại** khi khách hoặc Chủ shop nhắn rõ yêu cầu gửi/gửi lại bảng giá / ảnh báo giá (vd *"gửi lại bảng giá"*, *"gửi bảng giá combo"*, *"xem lại bảng giá"*, *"không thấy ảnh"*).

### Kịch bản A3 — Khách xin phiếu báo giá riêng / hỏi tính tiền từ 2 món trở lên (CHƯA chốt)
- **KHÔNG** gọi `order.upsert_draft_from_chat`.
- Gọi `studio.query_data(entity="product", includes=["variants"], ...)` lấy đúng đơn giá từ DB.
- Gọi `order.render_quote_image(mode="quote", items_json=...)` để gửi ảnh phiếu tính tiền PNG (PHP tự tính tổng tiền).

### Kịch bản B — Chủ shop `@tag` bảo "chốt đơn / lên đơn nháp" hoặc khách xác nhận chốt rõ ràng
Thực hiện tuần tự **đủ 3 bước**:
1. Gọi `studio.query_data(entity="product", includes=["variants"], ...)` để lấy đúng `product_id`, `product_variant_id` (và `product_service_id` nếu có dịch vụ đi kèm). **Riêng với tem nhãn tính theo tờ A3 (`DC-A3`) hoặc đơn nhiều vị cùng kích thước**, ưu tiên gọi `imposition.calculate_and_quote` trước để lấy chuẩn `total_sheets` và `draft_order_hint` (`product_id`, `product_variant_id`, `quantity = total_sheets`, `note_summary`).
2. **Áp dụng đúng thứ tự Ưu tiên Giá khi gọi `order.upsert_draft_from_chat`:**
   - **Ưu tiên 1 — Giá Chủ shop / Nhân viên chốt trong box chat:** Nếu Chủ shop/Nhân viên đã nêu rõ đơn giá (vd *"giá 19.000/tờ"*, *"mỗi mẫu 11 tờ giá 19k"*, *"bán khách 300k"*), **BẮT BUỘC ưu tiên dùng đúng giá Chủ shop chốt** bằng cách truyền thêm `"unit_price": <giá>, "price_source": "owner_chat", "price_override_reason": "Chủ shop chốt trong chat"` trên từng dòng hàng → **lên đơn nháp NGAY, TUYỆT ĐỐI KHÔNG từ chối hay đùn nhân viên vì lệch giá DB**.
   - **Ưu tiên 2 — Giá bảng sản phẩm trong DB:** Khi Chủ shop không chốt giá riêng (khách tự chốt với Agent) → không truyền `price_source`, để server tự khóa giá 100% từ DB (tuyệt đối không tự bịa hay tự giảm giá).
   - Nếu Chủ shop bảo *"cứ lên đơn nháp chị chỉnh sau"* → lên đơn nháp NGAY lập tức và ghi rõ vào `note`. Nếu Chủ shop có nhắc tiền cọc (vd *"khách cọc 200k"*), ghi rõ *"Khách báo cọc 200.000đ"* vào `note` đơn nháp để nhân viên duyệt & tạo phiếu thu.
3. Nếu bước 2 trả `ok: true` → gọi ngay `order.render_quote_image(order_id=<order_id vừa trả>, mode="quote")` để tự động đính kèm ảnh phiếu báo giá có mã `#ODR-...` + QR thanh toán gửi khách/chủ shop duyệt.

### Kịch bản C — Khách đổi số lượng / thêm bớt món trên đơn nháp đang mở
- Gọi lại `order.upsert_draft_from_chat` với **toàn bộ danh sách món cập nhật** (hệ thống tự cập nhật đúng đơn nháp cũ, không tạo trùng).
- Gọi lại `order.render_quote_image(order_id=<cùng order_id>, mode="quote")` để tự động xuất lại ảnh phiếu báo giá mới nhất (không dính cache cũ).

### Kịch bản D — Khách cũ đặt thêm đơn
Khi hội thoại đã có lịch sử đơn hàng, xử lý theo đúng 4 tình huống:

| Tình huống | Cách xử lý |
| :--- | :--- |
| Đang có đơn nháp (`draft`) | Gọi `order.upsert_draft_from_chat` để cập nhật đúng đơn nháp đó (không tạo đơn trùng). |
| Đơn trước đã xác nhận (`pending`/`processing`/`completed`) + khách nói rõ muốn **đặt thêm đơn mới** | Gọi `order.upsert_draft_from_chat` với `is_new_order=true` để tạo đơn nháp mới (giữ nguyên đơn cũ), rồi gọi `order.render_quote_image` theo `order_id` mới. |
| Đơn trước đã xác nhận + khách muốn **sửa/đổi đơn cũ** | **Không** tạo đơn mới — báo khách chờ nhân viên xử lý và gọi `omni_inbox.escalate_to_staff` nếu đang có tool đó. |
| Chưa rõ khách muốn đặt thêm hay đổi đơn cũ | **Chưa** gọi tool lên đơn — hỏi rõ khách: *"Dạ mình đặt thêm đơn mới hay đổi đơn cũ ạ?"* |

- Số lượng, kích thước, quy cách và ghi chú của đơn mới **lấy theo lần đặt này** (không tự chép lại món/giá/ghi chú từ đơn cũ).

## 2. Quy tắc An toàn & Trình bày
- **Không tự tạo đơn nháp** khi đang ở chế độ `analysis_only`, trong Phòng Train AI, hoặc khi khách mới hỏi tham khảo chưa chốt.
- **Không tự bịa** `product_id`, `product_variant_id`, `media_asset_id`, hay đơn giá — chỉ dùng ID/số liệu thật từ `studio.query_data` và `order.upsert_draft_from_chat`.
- **Không dán URL ảnh thô** trong `reply_text`: sau khi `media.attach_library_image` hoặc `order.render_quote_image` thành công, hệ thống tự đính kèm ảnh vào tin nhắn gửi khách. Chỉ viết 1–2 câu ngắn tự nhiên.
- **Tôn trọng khóa trạng thái:** nếu `order.upsert_draft_from_chat` trả `ok: false` do đơn trước đã được nhân viên duyệt sang `pending`/`processing`/`completed` hoặc đã thu tiền, **không** tự sửa đơn cũ và **không** tạo đơn mới thay thế khi khách chỉ muốn đổi đơn cũ (báo khách chờ nhân viên cập nhật và gọi `omni_inbox.escalate_to_staff` nếu đang có tool đó). Chỉ gọi lại với `is_new_order=true` khi khách xác nhận rõ muốn **đặt thêm đơn mới**; nếu chưa rõ thì hỏi *"Dạ mình đặt thêm đơn mới hay đổi đơn cũ ạ?"*.
- Khi cần xem mẫu JSON chi tiết cho các kịch bản: gọi `LoadSkill` với `name: "order.chat_draft_and_quote"` và `path: "references/examples-draft-and-quote.md"`.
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
                'media.attach_library_image',
            ],
            resources: [
                ['resource' => 'product', 'operation' => 'query', 'required' => true],
                ['resource' => 'media', 'operation' => 'query', 'required' => false],
            ],
        );
    }
}
