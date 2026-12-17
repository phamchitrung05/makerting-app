# Kế hoạch Triển khai: Danh mục Phương thức Vận chuyển & Tài xế (`Order` thao tác chính → `Shipping` kế thừa)

- **Ngày lập:** 17/12/2026
- **Trạng thái:** Đã hoàn thành (4/4 giai đoạn — 17/12/2026)
- **Chuẩn tham chiếu:** [ARCHITECTURE.md](architecture/ARCHITECTURE.md), [BACKEND_FOLDER_NAMING_STANDARD.md](architecture/BACKEND_FOLDER_NAMING_STANDARD.md), [FRONTEND_FOLDER_NAMING_STANDARD.md](architecture/FRONTEND_FOLDER_NAMING_STANDARD.md), [VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md](architecture/VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md)

---

## 1. Mục tiêu & Nguyên tắc Thiết kế

Thay thế danh sách phương thức vận chuyển tĩnh (`express`, `local_courier`, `freight`, `pickup`) bằng **2 Model quản lý động trong `Modules/Shipping`**, đồng thời đáp ứng đúng quy trình vận hành thực tế của xưởng:

1. **`Order` là nơi thao tác chính:**
   - Khi tạo/sửa **Đơn hàng** (Tab *Thông tin giao hàng* trên `OrderRightTabsCard.vue`), nhân viên chọn sẵn **Phương thức vận chuyển** và **Tài xế / Nhà xe** ngay tại đây, đồng thời có nút **`+`** thêm nhanh phương thức hoặc tài xế mới mà không cần rời trang Order.
2. **`Shipping` tự động kế thừa từ `Order`:**
   - Phiếu giao hàng (`Shipment`) — cả khi xác nhận giao đơn 1 lần (`OrderWorkflowService`) lẫn khi tạo đợt xuất kho ký gửi (`ShippingService`) — tự động lấy sẵn `shipping_method`, `shipping_method_id`, `shipping_driver_id`, `driver_name`, `driver_phone`, `driver_vehicle_plate` từ `Order` tương ứng, không bắt nhân viên phải nhập lại ở bên `Shipping`.
3. **Bảo toàn lịch sử chứng từ bằng Snapshot:**
   - Cả `orders` và `shipments` lưu khóa ngoại nullable kèm các cột snapshot (`driver_name`, `driver_phone`, `driver_vehicle_plate`) để khi tài xế đổi số điện thoại hoặc ngừng hợp tác, lịch sử đơn hàng và phiếu giao cũ vẫn giữ nguyên đúng thông tin tại thời điểm giao.

```mermaid
flowchart LR
    ShipCat["Modules/Shipping\n• ShippingMethodConfig (shipping_methods)\n• ShippingDriver (shipping_drivers)"] -->|"ShippingDirectoryContract\n(Tầng 0 Core)"| OrderUI["Order Form (Thao tác chính)\n• Chọn / Thêm nhanh Phương thức\n• Chọn / Thêm nhanh Tài xế & SĐT"]
    OrderUI -->|"Lưu FK + Snapshot lên orders"| ShipFlow["Shipping (Shipments)\n• Tự kế thừa Phương thức + Tài xế từ Order\n• Vẫn giữ snapshot theo từng chuyến"]
```

---

## 2. Thiết kế Database & Hợp đồng Liên module

### 2.1. Các bảng mới trong `Modules/Shipping`
1. **Bảng `shipping_methods` (Model `ShippingMethodConfig`):**
   - `id`
   - `code` (`string(40)`, unique — tương thích `express`, `local_courier`, `freight`, `pickup` hoặc mã mới)
   - `name` (`string(120)` — VD: *Chuyển phát nhanh (GHN/GHTK)*, *Giao nội thành / Xe máy*, *Chành xe Tô Châu*, *Khách tự lấy*)
   - `group_type` (`string(30)` — `express` | `local_courier` | `freight` | `pickup` để giữ bộ lọc/icon/màu sắc tương thích)
   - `default_fee` (`decimal(15, 2)`, mặc định `0`)
   - `requires_driver` (`boolean`, mặc định `true`)
   - `note` (`text`, nullable)
   - `is_active` (`boolean`, default `true`, index)
   - `sort_order` (`integer`, default `0`)
   - `created_by`, `updated_by`, `timestamps`, `softDeletes`
2. **Bảng `shipping_drivers` (Model `ShippingDriver`):**
   - `id`
   - `shipping_method_id` (`unsignedBigInteger`, nullable, index — tùy chọn gắn với phương thức/chành xe thường chạy)
   - `name` (`string(150)` — tên tài xế hoặc tên nhà xe/chành xe)
   - `phone` (`string(50)`, index — số điện thoại liên hệ chính)
   - `vehicle_plate` (`string(40)`, nullable — biển số xe)
   - `vehicle_type` (`string(80)`, nullable — xe máy, xe ba gác, xe tải 1.5T, chành xe...)
   - `note` (`text`, nullable)
   - `is_active` (`boolean`, default `true`, index)
   - `created_by`, `updated_by`, `timestamps`, `softDeletes`

### 2.2. Mở rộng cột trên `orders` và `shipments`
- **Trên `orders` (`Modules/Order`):**
  - `shipping_method_id` (`unsignedBigInteger`, nullable, index) — giữ nguyên cột `shipping_method` (`string(40)`) lưu `code` để không phá vỡ code/AI/API cũ.
  - `shipping_driver_id` (`unsignedBigInteger`, nullable, index)
  - `driver_name` (`string(150)`, nullable)
  - `driver_phone` (`string(50)`, nullable)
  - `driver_vehicle_plate` (`string(40)`, nullable)
- **Trên `shipments` (`Modules/Shipping`):**
  - Bổ sung đúng bộ cột tương tự (`shipping_method_id`, `shipping_driver_id`, `driver_name`, `driver_phone`, `driver_vehicle_plate`) để đồng bộ trọn vẹn từ `Order` sang `Shipment`.

### 2.3. Hợp đồng `ShippingDirectoryContract` (`Modules/Core/app/Contracts`)
Đặt Interface ở Tầng 0 (`Modules/Core`) để `Order` không import trực tiếp `Modules/Shipping`:
- `methodOptions(bool $activeOnly = true): array` — trả danh sách phương thức vận chuyển (`id`, `code`, `name`, `group_type`, `default_fee`, `requires_driver`).
- `driverOptions(bool $activeOnly = true, ?int $shippingMethodId = null): array` — trả danh sách tài xế (`id`, `name`, `phone`, `vehicle_plate`, `vehicle_type`, `shipping_method_id`).
- `resolveMethodSnapshot(?int $methodId, ?string $methodCode): ?array` — chuẩn hóa snapshot phương thức khi lưu `Order`.
- `resolveDriverSnapshot(?int $driverId): ?array` — chuẩn hóa `{ shipping_driver_id, driver_name, driver_phone, driver_vehicle_plate }` khi lưu `Order`.

---

## 3. Lộ trình Triển khai (4 Giai đoạn)

### Giai đoạn 1: Database, Models & Contract (`Core` + `Shipping` + `Order`)
- Tạo migration tạo bảng `shipping_methods` và `shipping_drivers` trong `Modules/Shipping`, tự động seed sẵn 4 phương thức nền (`express`, `local_courier`, `freight`, `pickup`) từ `ShippingMethod` enum.
- Tạo migration bổ sung `shipping_method_id`, `shipping_driver_id`, `driver_name`, `driver_phone`, `driver_vehicle_plate` cho `orders` (`Modules/Order`) và `shipments` (`Modules/Shipping`).
- Tạo Model `ShippingMethodConfig`, `ShippingDriver` (`Modules/Shipping`) và Interface `ShippingDirectoryContract` (`Modules/Core`), implement qua `ShippingDirectoryService` và bind trong `ShippingServiceProvider`.

### Giai đoạn 2: API Backend & Luồng kế thừa `Order` → `Shipping`
- Thêm API quản lý & thêm nhanh trong `Modules/Shipping`:
  - `GET/POST/PUT/DELETE /api/v1/admin/shipping/methods` (quyền `shipping.view` / `shipping.manage`, hỗ trợ thêm nhanh).
  - `GET/POST/PUT/DELETE /api/v1/admin/shipping/drivers` (tìm theo tên/SĐT/biển số, thêm nhanh).
- Mở rộng `OrderController::options()` / endpoint lookup trong `Order` để trả `shipping_methods` và `shipping_drivers` từ `ShippingDirectoryContract`.
- Cập nhật `StoreOrderRequest`, `UpdateOrderRequest`, `OrderService`, `OrderSyncService` và `OrderResource` để nhận + lưu `shipping_method_id`, `shipping_driver_id` và tự snapshot `driver_name`, `driver_phone`, `driver_vehicle_plate`.
- Cập nhật `OrderWorkflowService` (khi tạo `direct_order` shipment) và `ShippingService` (khi tạo chuyến giao có `order_id`): tự động kế thừa `shipping_method`, `shipping_method_id`, `shipping_driver_id`, `driver_name`, `driver_phone`, `driver_vehicle_plate` từ `Order` sang `Shipment` nếu chưa truyền đè.

### Giai đoạn 3: Giao diện Frontend (`Order` thao tác chính + hiển thị đồng bộ ở `Shipping`)
- **Trên `Modules/Order/resources/js`:**
  - Cập nhật `OrderRightTabsCard.vue` (Tab *Thông tin giao hàng*):
    - Dropdown **Phương thức vận chuyển** đọc động từ danh mục `shipping_methods` + nút **`+`** mở dialog thêm nhanh phương thức (`OrderQuickShippingMethodDialog.vue` hoặc tái sử dụng dialog chuẩn `AppDialogLayout`).
    - Dropdown **Tài xế / Nhà xe** đọc từ `shipping_drivers` (tìm kiếm theo tên, SĐT, biển số; hiển thị `Tên • SĐT • Biển số`) + nút **`+`** mở dialog thêm nhanh tài xế ngay tại màn hình Tạo/Sửa Order.
  - Hiển thị thông tin tài xế & SĐT liên hệ trong `OrderQuickDetailDialog.vue`.
- **Trên `Modules/Shipping/resources/js`:**
  - Hiển thị tên phương thức, tài xế & SĐT kế thừa từ Order trong bảng danh sách `ShippingList.vue`, `ShippingForm.vue` và dialog trạng thái giao hàng.
  - *(Tùy chọn mở rộng theo nhu cầu vận hành)* Bổ sung tab/drawer quản lý danh mục **Phương thức & Tài xế** gọn trong `Shipping` để sửa/ẩn bản ghi đã tạo.

### Giai đoạn 4: Tích hợp AI Studio & Kiểm thử Toàn diện
- Bổ sung các trường `driver_name`, `driver_phone`, `driver_vehicle_plate` vào `OrderManagementQueryEntity` và `ShipmentQueryEntity` của `AiAgentStudio` để trợ lý AI tra cứu được tài xế đang chạy đơn/chuyến nào.
- Bổ sung test case vào `OrderApiTest.php` và `ShippingApiTest.php`:
  - Tạo nhanh Phương thức & Tài xế -> gán vào `Order` -> lưu snapshot lên `orders`.
  - Đổi SĐT tài xế ở danh mục -> đơn hàng & phiếu giao cũ vẫn giữ nguyên snapshot SĐT cũ.
  - Xác nhận giao đơn 1 lần & xuất kho ký gửi tự động kế thừa Phương thức + Tài xế + SĐT từ `Order` sang `shipments`.
- Chạy `php artisan test`, `eslint` và `npm run build` xác nhận toàn bộ đạt chuẩn.
