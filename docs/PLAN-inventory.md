# Kế hoạch Triển khai: Module Tồn Kho (`Inventory`) & Cơ chế Giữ chỗ Đơn hàng

- **Ngày lập:** 17/12/2026
- **Trạng thái:** Hoàn thành (Đã migrate DB, tích hợp Product/Order/AiAgentStudio & Frontend Vuexy)
- **Chuẩn tham chiếu:** [ARCHITECTURE.md](architecture/ARCHITECTURE.md), [BACKEND_FOLDER_NAMING_STANDARD.md](architecture/BACKEND_FOLDER_NAMING_STANDARD.md), [FRONTEND_FOLDER_NAMING_STANDARD.md](architecture/FRONTEND_FOLDER_NAMING_STANDARD.md), [VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md](architecture/VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md)

---

## 1. Mục tiêu & 3 Nguyên tắc Cốt lõi

Chuyển quản lý tồn kho từ cột số tĩnh `stock_qty` trên `Product` sang module độc lập **`Inventory` (Tồn Kho)** với sổ cái biến động minh bạch, giữ toàn vẹn tuyệt đối theo 3 nguyên tắc:

1. **Khởi tạo tồn ban đầu 1 lần ở `Product` rồi khóa vĩnh viễn:**
   - Khi **tạo mới sản phẩm** (hoặc **thêm biến thể SKU mới** lúc sửa sản phẩm), bắt buộc nhập số lượng tồn ban đầu (mặc định **`0`**, không còn giá trị `null`).
   - Sau khi đã lưu DB, ô tồn kho trên **Product** bị khóa vĩnh viễn (Frontend `disabled`, Backend `ProductService` bỏ qua/chặn ghi đè `stock_qty` của SP và SKU đã tồn tại).
   - Backfill toàn bộ sản phẩm/biến thể cũ đang có `stock_qty IS NULL` về **`0`**.
2. **Tạo SP / SKU mới tự động đồng bộ sang `Inventory`:**
   - Ngay khi tạo mới `Product` hoặc thêm `ProductVariant` mới, module `Inventory` tự động khởi tạo bản ghi tồn kho cho từng SKU và ghi bút toán mở đầu kỳ (`opening_stock`) vào sổ cái nếu số lượng `> 0`.
3. **Chỉ module `Inventory` được phép cập nhật tồn kho (Single Source of Truth):**
   - Mọi biến động tăng/giảm (Nhập kho mới, Xuất hủy/hao hụt, Kiểm kê, Giữ chỗ khi lên Order, Hoàn tồn khi hủy Order) đều thực hiện qua `InventoryService` + ghi sổ cái `inventory_movements`, rồi tự đồng bộ `available_qty` về `products.stock_qty` và `product_variants.stock_qty`.

> **Phân biệt với `CustomerStock`:**
> - `Inventory` (Tồn Kho): hàng tồn của **xưởng/shop** dùng để bán và giữ chỗ cho đơn mới.
> - `CustomerStock` (Kho ký gửi): hàng đã sản xuất xong thuộc sở hữu **khách hàng** (sinh ra sau khi đơn ký gửi `completed`) để khách lấy dần.

---

## 2. Cơ chế Giữ chỗ (`Reserve`) & Sơ đồ Phụ thuộc

### 2.1. Công thức 3 chỉ số trên mỗi SKU (`inventory_items`)
- **`on_hand_qty`**: Số lượng thực tế đang nằm vật lý trong kho.
- **`reserved_qty`**: Số lượng đang bị **giữ chỗ** bởi các đơn hàng chưa hoàn thành (`pending`, `processing`).
- **`available_qty = on_hand_qty - reserved_qty`**: Số lượng **khả dụng** có thể bán thêm (được đồng bộ trực tiếp ra `products.stock_qty` / `product_variants.stock_qty`).

### 2.2. Vòng đời Giữ chỗ khi lên / sửa / hoàn thành / hủy `Order`

```mermaid
flowchart LR
    Init["Tồn ban đầu: Thực tế 1000 | Giữ chỗ 0 | Khả dụng 1000"] --> Create["Tạo Order 300 SP (pending/processing)"]
    Create -- "order_reserve (+300 giữ chỗ)" --> Reserved["Thực tế 1000 | Giữ chỗ 300 | Khả dụng 700"]
    Reserved -- "Hủy / Xóa đơn (order_release)" --> Back["Thực tế 1000 | Giữ chỗ 0 | Khả dụng 1000"]
    Reserved -- "Order Hoàn thành (order_deduct)" --> Done["Thực tế 700 | Giữ chỗ 0 | Khả dụng 700"]
```

- **Tạo Order (`pending` / `processing`):** Kiểm tra đủ `available_qty` (nếu thiếu ném lỗi `422`), cộng vào `reserved_qty`, giảm `available_qty` (và `stock_qty`).
- **Tạo Order trực tiếp ở `completed`:** Trừ thẳng `on_hand_qty` và `available_qty` (không qua giữ chỗ trung gian).
- **Sửa Order (khi chưa `completed`):** Tính chênh lệch từng SKU (nhả phần thừa / giữ thêm phần thiếu so với lượng chính đơn đó đang giữ).
- **Hoàn thành Order (`completed`):** Chuyển lượng đang giữ thành trừ thật (`reserved_qty -= qty`, `on_hand_qty -= qty`), `available_qty` giữ nguyên.
- **Hủy hoặc Xóa Order (chưa `completed`):** Nhả giữ chỗ (`reserved_qty -= qty`, `available_qty += qty` → tồn khả dụng quay về ban đầu).

### 2.3. Kiến trúc Modular Monolith (Không Circular Dependency)

```text
Tầng 1: Core, Identity, Product (chỉ biết Interface Contract ở Order/Core, không import Inventory)
   ▲
Tầng 2: Inventory (import Product, ProductVariant; lắng nghe/implement Contract; đồng bộ stock_qty ngược về Product)
   ▲
Tầng 3: Order (gọi tùy chọn InventoryOrderContract qua Service Container; nếu thiếu hàng trả 422)
        AiAgentStudio (nhận InventoryQueryEntity & InventoryReportMetricProvider)
```

---

## 3. Lộ trình Triển khai (4 Giai đoạn)

### Giai đoạn 1: Database, Contracts & Khóa `stock_qty` ở `Product`
- Migration backfill `products.stock_qty = 0`, `product_variants.stock_qty = 0` cho bản ghi đang `NULL`, đổi default DB về `0`.
- Migration tạo 2 bảng cho `Modules/Inventory`:
  - `inventory_items`: `id`, `product_id`, `product_variant_id` (unique pair), `sku`, `unit`, `on_hand_qty`, `reserved_qty`, `available_qty`, `low_stock_threshold`, `created_by`, `updated_by`, `timestamps`.
  - `inventory_movements`: `id`, `inventory_item_id`, `type` (`opening_stock`, `stock_in`, `stock_out`, `adjustment`, `order_reserve`, `order_release`, `order_deduct`), `qty_delta`, `on_hand_after`, `reserved_after`, `available_after`, `reference_type`, `reference_id`, `note`, `created_by`, `created_at`.
- Tạo 2 Contracts (tại `Modules/Order/app/Contracts/` hoặc `Modules/Core/app/Contracts/`):
  - `InventoryCatalogSyncContract`: `ProductService` gọi sau khi tạo SP hoặc thêm mới Variant để tạo `inventory_items` + ghi `opening_stock`.
  - `InventoryOrderReservationContract`: `OrderService` gọi khi tạo/sửa/hoàn thành/hủy/xóa Order.
- Khóa chỉnh sửa `stock_qty` trên `ProductService`, `UpdateProductRequest`, `ProductForm.vue` (SP cũ & Variant đã có `id` hiển thị `disabled`; chỉ mở nhập tồn ban đầu khi tạo SP mới hoặc dòng Variant mới chưa lưu DB).
- Tạo Artisan command / Migration seed khởi tạo `inventory_items` từ toàn bộ SP & Variant đang có.

### Giai đoạn 2: Module `Inventory` Backend + Tích hợp `Order` & `Product`
- Dựng đầy đủ cấu trúc chuẩn `BACKEND_FOLDER_NAMING_STANDARD`:
  - `InventoryController` (`< 350` dòng): `options`, `index` (lọc theo SKU/tên/trạng thái hết hàng-sắp hết), `movements` (lịch sử sổ cái), `importStock` (nhập thêm hàng), `exportStock` (xuất nội bộ/hư hỏng), `adjustStock` (kiểm kê cân bằng).
  - `InventoryLookupService`, `InventoryLedgerService`, `InventoryOrderSyncService`, `InventoryService` (mỗi service `< 450` dòng).
  - `RegisterCore` (quyền `inventory.view`, `inventory.manage`).
- Tích hợp `OrderService` với `InventoryOrderReservationContract` trong `DB::transaction` + `lockForUpdate()`.
- Cập nhật `ProductDatabaseSeeder` để gán tồn mặc định `0` (hoặc số lượng dương cho dữ liệu mẫu sẵn hàng test).

### Giai đoạn 3: Giao diện Frontend (`Modules/Inventory/resources/js`) + Cập nhật `ProductForm`
- Khai báo `navigation.js` đặt mục **Tồn kho** (`tabler-building-warehouse`) trong nhóm `SHOP` ngay cạnh `Sản phẩm`.
- Trang chính `InventoryList.vue` (tuân thủ `FRONTEND_FOLDER_NAMING_STANDARD` & `VUEXY_LARAVEL_ARCHITECTURE_GUIDE`):
  - KPI Row: Tổng SKU, Tổng thực tế (`on_hand`), Đang giữ chỗ (`reserved`), Khả dụng (`available`), Cảnh báo sắp hết / Hết hàng.
  - Bảng danh sách SKU hiển thị rõ 3 cột: **Thực tế kho**, **Đang giữ cho đơn**, **Khả dụng bán**.
  - Các dialog chuẩn `AppDialogLayout` 3 vùng (`#footer`, `useId()`): **Nhập kho / Xuất kho / Kiểm kê** và **Lịch sử biến động SKU**.
- Cập nhật `ProductForm.vue` khóa ô `stock_qty` khi edit (kèm badge/chú thích `"Quản lý tại module Tồn kho"`), chỉ cho nhập khi thêm mới SP hoặc thêm SKU mới.

### Giai đoạn 4: Tích hợp `AiAgentStudio` & Kiểm thử Toàn diện
- Đăng ký `InventoryQueryEntity` (`inventory`) & `InventoryReportMetricProvider` vào `AiAgentStudio` để AI Agent tra cứu tồn thực tế, lượng đang giữ chỗ và cảnh báo hết hàng.
- Viết `InventoryApiTest.php` kiểm chứng toàn bộ:
  - Tạo SP/SKU mới → tự sinh `inventory_items` + khóa sửa `stock_qty` ở `Product`.
  - Nhập/Xuất/Kiểm kê ở `Inventory` → đồng bộ ngược về `products.stock_qty` & `product_variants.stock_qty`.
  - Tạo Order 300/1000 → `reserved = 300`, `available = 700`; chặn đơn sau vượt 700 (`422`); sửa số lượng đơn; hoàn thành đơn (`on_hand = 700`, `reserved = 0`); hủy đơn đang giữ chỗ (`available` về lại `1000`).
- Chạy `php artisan test`, `eslint` và `npm run build` xác nhận toàn hệ thống xanh.
