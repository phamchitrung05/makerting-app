# Cẩm nang Tra cứu, Quy đổi & Khớp Biến thể Sản phẩm (Malibu Print)

Tài liệu tham chiếu cho skill `product.catalog_lookup`. Nạp khi cần đối chiếu quy ước mã SKU, quy đổi đơn vị `oz ↔ ml`, hoặc phân biệt sản phẩm Combo với Decal tính theo tờ.

## 1. Quy ước Tiền tố Mã SKU Chuẩn
Mọi mã SKU chuẩn dùng chữ IN HOA, không dấu, nối bằng dấu `-`:
- `LYG-*` : Ly giấy trắng (vd: `LYG-TR-8OZ-M80`, `LYG-TR-12OZ-M90`, `LYG-TR-16OZ-M90`)
- `LYP-*` : Ly nhựa PET siêu trong, chỉ dùng đồ lạnh, không ép màng (vd: `LYP-12OZ-M93`, `LYP-16OZ-LUN-M98`, `LYP-VUONG-700-NAP`)
- `LYPP-*`: Ly nhựa PP chịu nhiệt, ép màng hoặc đậy nắp (vd: `LYPP-360-TH-UKP-M95`, `LYPP-650-TH-M95-UKP`, `LYPP-700-BAU-DAY-M95`)
- `NAP-*` : Nắp ly theo đường kính miệng `M80`, `M90`, `M93`, `M95` (vd: `NAP-M95-CAU`, `NAP-M95-VUONG`, `NAP-M95-UTT`, `NAP-M90-BAT-DEN`)
- `CB-TEM-500-*` : Combo 500 tem tròn / vuông trợ giá theo kích thước (`3X3`, `4X4`, `5X5`, `6X6`, `7X7`)
- `CB-TEM-1000-*`: Combo 1000 tem tròn / vuông theo kích thước (`3X3`, `4X4`, `5X5`, `6X6`, `7X7`)
- `DC-A3-*` : Decal dán in KTS tính theo **tờ A3** (`DC-A3-NHUA`, `DC-A3-TRONG`, `DC-A3-GIAY`)
- `THE-C300-*` : Voucher / Thẻ liệu trình / Thẻ tích điểm giấy C300 (`5.5X9`, `7X10`, `7X14`, `5.5X20`, `7X20`)

## 2. Bảng Quy đổi & Từ đồng nghĩa Ngôn ngữ Khách hàng ↔ Kho

| Khách thường nhắn | Từ khóa tra cứu gợi ý (`keyword`) | Lưu ý khớp |
|---|---|---|
| `500 tem 6cm tròn`, `500 tem vuông 6cm`, `500 tem in màu 6cm` | `CB-TEM-500` hoặc `combo 500` | Chọn biến thể `6x6cm` (`CB-TEM-500-6X6`), đơn vị 1 combo = 500 tem (mặc định in màu, decal nhựa chống nước) |
| `1000 tem 4cm`, `1k tem tròn 4cm`, `1000 tem in màu 4cm` | `CB-TEM-1000` hoặc `combo 1000` | Chọn biến thể `4x4cm` (`CB-TEM-1000-4X4`) |
| `200 tem`, `300 tem`, `tem chữ nhật 4x6`, `tem elip`, `tem bế viền`, `tem in màu`, `decal chống nước`, `decal trong`, `decal giấy` | `DC-A3` hoặc `decal` | Sản phẩm tính **theo tờ A3**, đọc `price_tiers` theo số tờ; khớp chất liệu theo hậu tố `-NHUA` / `-TRONG` / `-GIAY` |
| `tem giỏ quà 5x20`, `tem giỏ quà 7x35` | `tem giỏ quà` | **Chỉ dùng** khi khách yêu cầu rõ tem giỏ quà hoặc đúng kích thước `5x20` / `7x35`, không khớp cho tem nhãn thông thường |
| `voucher`, `thẻ tích điểm`, `thẻ liệu trình`, `card visit`, `thẻ giấy` | `THE-C300` hoặc `voucher` | Đọc `price_tiers` trên từng biến thể kích thước (`5.5x9cm`...); MOQ thường từ 100 cái |
| `ly giấy 250ml` / `8oz` | `LYG 8OZ` hoặc `ly giấy` | `8oz` ≈ 250–270ml (miệng 80) |
| `ly giấy 360ml` / `12oz` | `LYG 12OZ` hoặc `ly giấy` | `12oz` ≈ 360ml (miệng 90) |
| `ly giấy 500ml` / `16oz` | `LYG 16OZ` hoặc `ly giấy` | `16oz` ≈ 500ml (miệng 90) |
| `ly PET 360ml / 500ml / 650ml / 700ml` | `LYP` hoặc `PET` | `12oz` ≈ 360ml, `16oz` ≈ 500ml, `22oz` ≈ 650ml, `24oz` ≈ 700ml |
| `ly PP 500 / 650 / 700 bầu / dày / thường / mờ` | `LYPP 650` hoặc `PP 700` | Kiểm tra rõ `thường vs dày`, `đáy bầu`, `miệng 90 vs 95`, hãng `UKP vs Đông Phương` |
| `nắp cầu`, `nắp bật`, `nắp vuông`, `nắp uống trực tiếp` | `NAP` hoặc `nắp 95` | Phải khớp đúng đường kính miệng ly khách đang dùng (`M80`/`M90`/`M93`/`M95`) |

## 3. Phân biệt Combo Tem vs Decal Theo Tờ A3, Màu in & Chất liệu
1. Nếu khách đặt **tem tròn hoặc vuông**, kích thước thuộc **3×3, 4×4, 5×5, 6×6, 7×7cm** và số lượng đúng **500** hoặc **1000** cái:
   - Ưu tiên tra `CB-TEM-500` hoặc `CB-TEM-1000` (trọn gói combo theo biến thể kích thước).
2. Nếu khách đặt **số lượng lẻ/khác** (100, 200, 300, 700...) hoặc **hình dáng khác** (chữ nhật, elip, bế viền theo hình) hoặc **kích thước ngoài bảng combo**:
   - Tra `DC-A3` (`Decal dán (tính theo tờ A3)`), chọn chất liệu phù hợp (`Nhựa chống nước` / `Trong` / `Giấy`), đối chiếu số tem/tờ trong `description` và đơn giá theo số tờ trong `price_tiers`.
3. **Màu in tem (`In màu` vs `Trắng đen`):**
   - **In màu (mặc định):** mọi yêu cầu `"tem"`, `"tem màu"`, `"tem in màu"`, `"tem logo"` hoặc khách gửi ảnh thiết kế có màu đều khớp dòng tem in màu chuẩn (`CB-TEM-*` hoặc `DC-A3-*`), **không hỏi lại màu in**.
   - **Trắng đen (`trắng đen`, `in đen`, tem phụ/mã vạch):** chỉ hỏi làm rõ khi ngữ cảnh mơ hồ và khách chưa gửi mẫu; nếu bảng giá trắng đen khác in màu và không có mục riêng trong DB thì báo nhân viên xác nhận, không tự bịa giá.
4. **Chất liệu decal theo hậu tố SKU:**
   - `-NHUA`: Decal nhựa sữa chống nước (mặc định cho tem in màu, dán ly/chai đồ lạnh, đồ ăn, mỹ phẩm).
   - `-TRONG`: Decal nhựa trong suốt (chỉ chọn khi khách yêu cầu decal trong).
   - `-GIAY`: Decal giấy (chỉ chọn khi khách yêu cầu decal giấy hoặc dán hộp khô không tiếp xúc nước).
5. **Sản phẩm đặc thù `TEM GIỎ QUÀ` (`5×20cm`, `7×35cm`):** chỉ chọn khi khách nhắc rõ tem giỏ quà hoặc kích thước `5x20` / `7x35`.

## 4. Ví dụ Gọi `studio.query_data` Đúng vs Sai

### Sai (tránh)
- Truyền nguyên câu dài vào `keyword`: `"anh này đã chốt đơn 500 tem 6cm tròn"` → dễ trả về 0 dòng vì từ thừa `"anh này"`, `"6cm"`.
- Bỏ qua `includes: ["variants"]` → không thấy bảng biến thể và `price_tiers` của từng SKU.
- Không đọc `consultation_notes` → bỏ sót điều kiện bán tối thiểu (MOQ) hoặc quy định báo quản trị viên làm giá.

### Đúng (áp dụng)
- Lượt 1:
  ```json
  {
    "entity": "product",
    "keyword": "combo 500",
    "includes": ["variants"],
    "fields": ["id", "name", "sku", "price", "price_tiers", "unit", "min_order_qty", "short_description", "consultation_notes", "has_variants"],
    "limit": 10
  }
  ```
- Từ danh sách `variants` trả về, đối chiếu `"6cm tròn"` ↔ biến thể `6x6cm` (`CB-TEM-500-6X6`), kiểm tra `price`, `unit`, `min_order_qty`, `consultation_notes` trước khi báo giá hoặc xác nhận quy cách.
- Nếu lượt 1 rỗng → Lượt 2 nới lỏng `keyword: "tem"` (hoặc `"decal"`), `limit: 15`, `includes: ["variants"]` để rà soát đầy đủ toàn bộ ứng viên.
