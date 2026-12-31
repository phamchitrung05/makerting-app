# Ví dụ Điều phối Báo giá & Đơn nháp (Order Chat Draft & Quote)

Tài liệu tham chiếu cho skill `order.chat_draft_and_quote`. Nạp qua `LoadSkill` khi cần đối chiếu JSON mẫu gọi tool.

## Kịch bản 0: Khách xin bảng giá chung / so sánh nhiều size hoặc hỏi số tem trên 1 tờ A3
- **KHÔNG** gọi `order.upsert_draft_from_chat`.
- **Bước 1:** Tra danh sách ảnh báo giá / bảng giá công khai trong thư mục `Ảnh Báo Giá`:
```json
{
  "entity": "media",
  "filters": {
    "folder": "Ảnh Báo Giá",
    "kind": "image"
  },
  "fields": ["id", "title", "description", "tags", "folder", "visibility"],
  "limit": 10
}
```
- **Bước 2:** Đọc `title`, `description`, `tags`:
  - Nếu khách hỏi chung chung về in tem (chưa rõ combo hay theo tờ A3) → gửi **cả 2 ảnh báo giá** cùng lúc qua `media_asset_ids`:
```json
{
  "media_asset_ids": [52, 53],
  "reason": "Khách hỏi chung về in tem, gửi cả bảng giá Combo Tròn/Vuông và bảng giá In theo tờ A3 để khách dễ chọn"
}
```
  - Nếu khách chỉ hỏi riêng 1 dòng (vd chỉ hỏi combo 500/1.000 tem tròn/vuông) → truyền 1 ID: `{"media_asset_ids": [52], "reason": "..."}`.
- Hệ thống **tự đính kèm ảnh báo giá** vào tin nhắn trả lời — chỉ nhắn 1–2 câu dẫn ngắn gọn (không dán URL ảnh thô, không gửi lặp lại cùng ảnh trong cùng hội thoại). Tuyệt đối **chỉ lấy ảnh từ thư mục `Ảnh Báo Giá`**.

## Kịch bản 1: Khách hỏi giá nhiều món / xin phiếu báo giá riêng (CHƯA chốt)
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
- Sau khi tool thành công, hệ thống **tự đính kèm ảnh PNG** (lưu trong folder `Ảnh Đơn Đặt Hàng`). Chỉ nhắn gọn xác nhận đơn / báo giá — **không dán URL ảnh thô**.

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

## Kịch bản 2B: Chủ shop `@tag` chốt đơn giá riêng trong box chat (ƯU TIÊN GIÁ CHỦ SHOP TRƯỚC GIÁ DB)
- Ví dụ Chủ shop nhắn: *"@In Ấn Malibu Print lên đơn nháp decal nhựa mẫu muối mì 11 tờ giá 19.000, mẫu caramel 11 tờ giá 19.000, khách cọc 200k"*.
- **Bước 1:** Gọi `studio.query_data(entity="product", keyword="decal", includes=["variants"])` để lấy đúng `product_id` và `product_variant_id` của Decal nhựa theo tờ A3 (`DC-A3`).
- **Bước 2:** Gọi `order.upsert_draft_from_chat` với **`unit_price`** + **`price_source: "owner_chat"`** + **`price_override_reason`** — server sẽ ghi đúng `19.000đ/tờ` (tổng `418.000đ`) thay vì giá bậc lẻ `11 tờ` trong DB:
```json
{
  "items_json": "[{\"product_id\":37,\"product_variant_id\":25,\"quantity\":11,\"unit_price\":19000,\"price_source\":\"owner_chat\",\"price_override_reason\":\"Chủ shop chốt 19k/tờ trong nhóm\",\"note\":\"Mẫu muối mì - 7x5cm\"},{\"product_id\":37,\"product_variant_id\":25,\"quantity\":11,\"unit_price\":19000,\"price_source\":\"owner_chat\",\"price_override_reason\":\"Chủ shop chốt 19k/tờ trong nhóm\",\"note\":\"Mẫu caramel - 7x5cm\"}]",
  "note": "Khách báo cọc 200.000đ"
}
```
- **Bước 3:** Gọi ngay `order.render_quote_image(order_id=<order_id vừa trả>, mode="quote")` để xuất phiếu báo giá đúng tổng `418.000đ`.

## Kịch bản 3: Khách đổi số lượng hoặc thêm bớt món trên đơn nháp đang mở
- Gọi lại `order.upsert_draft_from_chat` với **TOÀN BỘ danh sách món mới** (tool sẽ **cập nhật đúng đơn nháp cũ**, không tạo trùng).
- Gọi lại `order.render_quote_image(order_id=<cùng order_id>, mode="quote")` — server tự băm lại nội dung đơn nên luôn xuất **ảnh phiếu mới nhất**, không dính cache cũ.

## Kịch bản 4: Khách cũ đặt thêm đơn mới khi đơn trước đã được xác nhận
- Ví dụ: Đơn trước đã chuyển sang `pending`/`processing`/`completed`, khách nhắn *"Cho chị đặt thêm 1 combo 500 tem tròn 4x4cm mẫu mới nhé"*.
- **Bước 1:** Gọi `studio.query_data(entity="product", includes=["variants"], ...)` lấy đúng `product_id`, `product_variant_id` theo quy cách lần đặt này (không chép lại món, giá, ghi chú từ đơn cũ).
- **Bước 2:** Gọi `order.upsert_draft_from_chat` với `"is_new_order": true` (CHỈ bật khi khách nói rõ muốn đặt THÊM đơn khác; nếu khách muốn sửa đơn cũ thì KHÔNG bật):
```json
{
  "is_new_order": true,
  "items_json": "[{\"product_id\":32,\"product_variant_id\":19,\"quantity\":1,\"note\":\"Mẫu mới - tem tròn 4x4cm\"}]",
  "note": "Khách đặt thêm đơn mới"
}
```
- **Bước 3:** Gọi `order.render_quote_image(order_id=<order_id mới>, mode="quote")` để xuất ảnh phiếu báo giá cho đơn nháp vừa tạo (đơn cũ giữ nguyên).

## Xử lý khi tool trả lỗi
- Nếu `order.upsert_draft_from_chat` trả `{"ok": false, "error": "...đã chuyển sang trạng thái 'pending'..."}` hoặc `"...đã phát sinh thanh toán..."`:
  - Nếu khách chỉ muốn **sửa/đổi đơn cũ**: **không** tạo đơn mới thay thế hay bịa xác nhận — báo khách đơn đã được nhân viên tiếp nhận xử lý, shop sẽ cập nhật trực tiếp và gọi `omni_inbox.escalate_to_staff` nếu có.
  - Nếu khách nói rõ muốn **đặt thêm đơn khác**: gọi lại `order.upsert_draft_from_chat` với `"is_new_order": true`.
  - Nếu chưa rõ ý khách: hỏi *"Dạ mình đặt thêm đơn mới hay đổi đơn cũ ạ?"*.
- Nếu sản phẩm/kích thước khách chọn không có trong `product` hoặc thiếu `product_id`/`product_variant_id`:
  - **Không** tự bịa ID hoặc đơn giá — hỏi lại khách làm rõ hoặc chuyển nhân viên kiểm tra.
