# Ví dụ Điều phối Báo giá & Đơn nháp (Order Chat Draft & Quote)

Tài liệu tham chiếu cho skill `order.chat_draft_and_quote`. Nạp qua `LoadSkill` khi cần đối chiếu JSON mẫu gọi tool.

## Kịch bản 1: Khách hỏi giá nhiều món / xin bảng báo giá (CHƯA chốt)
- **KHÔNG** gọi `order.upsert_draft_from_chat` (tránh tạo đơn nháp rác).
- Bước 1: Gọi `studio.query_data(entity="product", ...)` để lấy đúng tên, SKU, đơn giá từ DB.
- Bước 2: Nếu khách chỉ hỏi 1 món đơn giản → nhắn text ngắn gọn. Nếu khách xin **bảng báo giá / phiếu tính tiền / hỏi từ 2 món trở lên** → gọi `order.render_quote_image`:
```json
{
  "mode": "quote",
  "customer_name": "Anh Minh",
  "customer_phone": "0909123456",
  "payment_status": "Báo giá tham khảo",
  "items_json": "[{\"product_name\":\"Ly nhựa PP 650ml thường - M95\",\"sku\":\"LYPP-650-TH-M95-UKP\",\"quantity\":1000,\"unit\":\"cái\",\"unit_price\":515,\"service_name\":\"IN LY\",\"service_unit_price\":180,\"note\":\"In 1 màu đen\"}]"
}
```
- Sau khi tool thành công, hệ thống **tự đính kèm ảnh PNG** (lưu trong folder `Ảnh Báo Giá`). Chỉ nhắn gọn xác nhận báo giá — **không dán URL ảnh thô**.

## Kịch bản 2: Chủ shop `@tag` giao "chốt đơn / lên đơn cho khách duyệt" hoặc khách chốt rõ ràng
- **Bước 1:** Gọi `studio.query_data(entity="product", includes=["variants"], ...)` để lấy đúng `product_id`, `product_variant_id` (vd: `CB-TEM-500-6X6` → `product_id: 32, product_variant_id: 18`).
- **Bước 2:** Gọi `order.upsert_draft_from_chat` (server tự tạo **Đơn nháp `status = "draft"`, `source = "ai_agent"`**, KHÔNG giữ chỗ kho, tự khóa giá từ DB):
```json
{
  "items_json": "[{\"product_id\":32,\"product_variant_id\":18,\"quantity\":1,\"note\":\"Nội dung: Tú cá hải sản sạch Quy Nhơn, tông vàng\"}]",
  "note": "Lên đơn khách duyệt"
}
```
- **Bước 3:** Lấy đúng `order_id` từ kết quả bước 2 và gọi ngay `order.render_quote_image`:
```json
{
  "order_id": 12,
  "mode": "quote"
}
```
- Câu trả lời gửi khách ngắn gọn, đúng xưng hô: báo mã đơn nháp `#ODR-...`, tổng tiền chính xác từ kết quả tool, và mời khách duyệt phiếu/mẫu trước khi shop chuyển in.

## Kịch bản 3: Khách đổi số lượng hoặc thêm bớt món trên đơn nháp đang mở
- Gọi lại `order.upsert_draft_from_chat` với **TOÀN BỘ danh sách món mới** (tool sẽ **cập nhật đúng đơn nháp cũ**, không tạo trùng).
- Gọi lại `order.render_quote_image(order_id=<cùng order_id>, mode="quote")` — server tự băm lại nội dung đơn nên luôn xuất **ảnh phiếu mới nhất**, không dính cache cũ.

## Xử lý khi tool trả lỗi
- Nếu `order.upsert_draft_from_chat` trả `{"ok": false, "error": "...đã chuyển sang trạng thái 'pending'..."}` hoặc `"...đã phát sinh thanh toán..."`:
  - **Không** cố tạo đơn khác hay bịa xác nhận.
  - Báo khách rằng đơn đã được nhân viên tiếp nhận xử lý, shop sẽ cập nhật trực tiếp và gọi `omni_inbox.escalate_to_staff` nếu cần.
- Nếu sản phẩm/kích thước khách chọn không có trong `product` hoặc thiếu `product_id`/`product_variant_id`:
  - **Không** tự bịa ID hoặc đơn giá — hỏi lại khách làm rõ hoặc chuyển nhân viên kiểm tra.
