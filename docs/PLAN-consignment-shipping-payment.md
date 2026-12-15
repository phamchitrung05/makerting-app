# Kế hoạch Triển khai: Phân loại Đơn hàng & 3 Module `CustomerStock`, `Shipping`, `Payment`

- **Ngày lập:** 15/12/2026
- **Trạng thái:** Đang triển khai (**Giai đoạn 1 đã hoàn thành**, sẵn sàng sang **Giai đoạn 2**)
- **Chuẩn tham chiếu:** [ARCHITECTURE.md](architecture/ARCHITECTURE.md), [BACKEND_FOLDER_NAMING_STANDARD.md](architecture/BACKEND_FOLDER_NAMING_STANDARD.md), [FRONTEND_FOLDER_NAMING_STANDARD.md](architecture/FRONTEND_FOLDER_NAMING_STANDARD.md), [VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md](architecture/VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md)

---

## 1. Mục tiêu & Bài toán nghiệp vụ

Bổ sung cơ chế phân loại đơn hàng ngay khi lên đơn trên `Order` và tách bạch 3 nghiệp vụ chuyên sâu giúp quản lý trọn vẹn cả **Đơn lấy luôn 1 lần** lẫn **Đơn in sẵn ký gửi – xuất giao nhiều đợt – thu tiền nhiều lần**:

1. **Phân loại ngay trên `Order` (`order_type`):**
   - **`one_time` (`Hàng lấy 1 lần`):** Quy trình truyền thống — sản xuất xong giao hết 1 lần, **không** đưa vào kho ký gửi.
   - **`consignment` (`Hàng ký gửi`):** Khách đặt in sẵn và gửi lại xưởng lấy dần. Khi nhân viên đánh dấu `Order` sang **`Hoàn thành` (`completed`)** (= *đã in xong, nghiệm thu đủ thành phẩm*), hệ thống tự động đẩy toàn bộ số lượng sản phẩm của đơn đó vào module **`CustomerStock`**.
2. **Module `CustomerStock` (Kho hàng ký gửi của khách):**
   - Quản lý tồn kho thực tế theo từng khách hàng và từng lô in (`order_item_id`), ghi sổ cái biến động `+ / -` (`customer_stock_movements`) minh bạch.
3. **Module `Shipping` (Đợt xuất kho / Giao hàng từng phần):**
   - Lưu từng phiếu giao hàng (`shipments` + `shipment_items`), hỗ trợ **lấy nhiều đợt** trừ thẳng vào `CustomerStock` (kèm địa chỉ nhận riêng từng chuyến & ảnh biên bản), hoặc giao 1 lần cho đơn `one_time`.
4. **Module `Payment` (Thanh toán nhiều đợt & Công nợ):**
   - Lưu từng đợt thu tiền / đặt cọc / hoàn tiền (`payments`), đính kèm ảnh bill chuyển khoản, và tự động cộng dồn cập nhật `paid_amount` + `payment_status` lên `Order`.

---

## 2. Sơ đồ luồng & Kiến trúc Modular Monolith

### 2.1. Luồng trạng thái theo loại đơn (`OrderType`)

```mermaid
flowchart LR
    Create["Tạo Order (chọn Loại đơn)"] --> OneTime["one_time (Hàng lấy 1 lần)"]
    Create --> Consign["consignment (Hàng ký gửi)"]

    OneTime --> Prod1["Sản xuất & Giao 1 lần"]
    Prod1 --> Done1["Order: Hoàn thành (Không tạo Stock)"]
    Prod1 -. "Tùy chọn" .-> Ship1["Shipping (1 phiếu giao)"]

    Consign --> Prod2["Sản xuất xong -> Order: Hoàn thành"]
    Prod2 -- "Event OrderCompleted" --> Stock["Nhập CustomerStock (in_stock)"]
    Stock --> ShipN["Shipping đợt 1, 2... (Trừ kho từng phần)"]
    ShipN --> Empty["CustomerStock: Đã lấy hết (remaining = 0)"]

    Create --> Pay["Payment (Cọc / Thu theo đợt / Hoàn tiền)"]
    Pay -- "Đồng bộ tự động" --> OrderDebt["Cập nhật orders.paid_amount & payment_status"]
```

### 2.2. Thứ tự phụ thuộc 1 chiều (Không Circular Dependency)

```text
Tầng 1: Core, Identity, Media, Customer, Product
   ▲
Tầng 2: Order (biết Customer, Product; phát Domain Event OrderCompleted; mở ConsignmentStockGuardContract)
   ▲
Tầng 3: CustomerStock (biết Order, Customer, Product; lắng nghe OrderCompleted; bind OrderConsignmentGuardService)
   ▲
Tầng 4: Shipping (biết CustomerStock, Order, Customer, Media)
        Payment  (biết Order, Customer, Media; giữ optional shipment_id dạng số nguyên không import ngược Shipping)
```

---

## 3. Thiết kế chi tiết từng phần

### 3.1. Nâng cấp `Modules/Order` *(Đã hoàn thành ở Giai đoạn 1)*
- **Migration:** `2026_12_15_000030_add_order_type_to_orders_table` thêm cột `order_type` (`string(30)`, default `'one_time'`, index `orders_order_type_index`).
  - Đồng bộ hiển thị gọn với `delivery_type` hiện có: `order_type` quản lý **Loại đơn (`Hàng lấy 1 lần` | `Hàng ký gửi`)**; hình thức giao (`express`, `local_courier`, `freight`, `pickup`) nằm ở `shipping_method` / từng phiếu `Shipping`.
- **Enum `Modules\Order\Enums\OrderType`:**
  - `OneTime = 'one_time'` → *"Hàng lấy 1 lần"*
  - `Consignment = 'consignment'` → *"Hàng ký gửi"*
- **Domain Event `Modules\Order\Events\OrderCompleted`:**
  - Phát sau khi `DB::transaction` tạo/cập nhật hoàn tất nếu `Order` đạt trạng thái `completed`.
- **Contract & Guard bảo vệ toàn vẹn trên `OrderService` (`ConsignmentStockGuardContract`):**
  - Khi `Order` (`order_type = consignment`) **đã nhập vào `CustomerStock`**:
    - Chặn sửa đổi `items` (chỉ chặn khi danh sách/số lượng/giá thực sự thay đổi so với DB; vẫn cho sửa `note`, `payment_status`, `paid_amount`) và chặn đổi `order_type` (HTTP 422).
    - Chặn hủy đơn (`cancelled`) hoặc xóa mềm (`delete`) nếu đã có đợt xuất kho (`delivered_qty > 0` → HTTP 422); nếu chưa xuất đợt nào thì tự động thu hồi dòng `CustomerStock` về `cancelled`.
- **UI (`OrderForm`, `OrderRightTabsCard`, `OrderItemsCard`, `OrderList`, `OrderEdit`):**
  - Selector **Loại đơn hàng** (*Hàng lấy 1 lần* | *Hàng ký gửi*) trong `OrderRightTabsCard` (Tab 1), badge phân loại & bộ lọc trên `OrderList`, tự động khóa `order_type`/`items` khi đã nhập kho và nhúng `OrderConsignmentStockCard` ở `OrderEdit`.

---

### 3.2. Module `Modules/CustomerStock` *(Đã hoàn thành ở Giai đoạn 1)*
- **Vị trí Sidebar:** Nhóm `SHOP`, `order: 60.45` (ngay dưới `Order` `60.4` và trên `Sản phẩm` `60.5`), nhãn **Kho ký gửi**, icon `tabler-packages`. `priority: 38`.
- **Quyền Spatie:** `customer_stock.view`, `customer_stock.manage`.
- **Bảng `customer_stocks`:**
  - `id`, `stock_code` (`STK-YYYYMMDD-XXXX`, unique)
  - `customer_id` (nullable, index), `order_id` (index), `order_item_id` (**unique** — khóa idempotent tuyệt đối chống nhập kho 2 lần)
  - `product_id` (nullable, index), `product_variant_id` (nullable, index)
  - Snapshot hàng từ đơn lúc nhập kho: `product_name`, `variant_name`, `sku`, `unit`
  - `initial_qty`, `delivered_qty`, `remaining_qty`, `status` (`in_stock` | `partially_delivered` | `depleted` | `cancelled`)
  - `stocked_at`, `last_dispatched_at`, `depleted_at`, `note`, `created_by`, `updated_by`, `timestamps`, `softDeletes`.
- **Bảng `customer_stock_movements` (Sổ cái xuất/nhập/điều chỉnh):**
  - `id`, `customer_stock_id` (FK cascade), `type` (`stock_in` | `stock_out` | `return_in` | `adjustment`), `qty_delta` (`+ / -`), `balance_after`, `reference_type`, `reference_id`, `note`, `created_by`, `created_at`.
- **Nghiệp vụ cốt lõi (`CustomerStockService`):**
  - Listener `IngestConsignmentOrderToStockListener`: lắng nghe `OrderCompleted`, chỉ xử lý khi `orderType === 'consignment'`, tạo lô `customer_stocks` + movement `stock_in` idempotent (và mở lại lô nếu đơn từng hủy trước xuất rồi hoàn thành lại).
  - `deductForShipment(...)` & `restoreFromShipment(...)`: chạy trong `DB::transaction` với `lockForUpdate()`, chặn xuất âm (`qty > remaining_qty` → 422), tự cập nhật `status` (`in_stock` → `partially_delivered` → `depleted`).
  - `adjust(...)` & `updateNote(...)`: kiểm kê điều chỉnh tăng/giảm kèm ghi sổ cái `adjustment` bắt buộc lý do.
- **Giao diện Vue:**
  - `CustomerStockList.vue`, `CustomerStockDetail.vue`, `CustomerStockAdjustDialog.vue` (3 vùng `AppDialogLayout`), `OrderConsignmentStockCard.vue` (trong `OrderEdit.vue`) và `CustomerConsignmentStockCard.vue` (trong `CustomerEdit.vue`).

---

### 3.3. Module mới: `Modules/Shipping` (Xuất kho & Giao hàng theo đợt) — *Giai đoạn 2*
- **Vị trí Sidebar:** Nhóm `SHOP`, `order: 60.47` (nhãn **Vận chuyển**, icon `tabler-truck-delivery`). `priority: 39`.
- **Quyền Spatie:** `shipping.view`, `shipping.create`, `shipping.update`, `shipping.manage`.
- **Bảng `shipments`:**
  - `id`, `shipment_code` (`SHP-YYYYMMDD-XXXX`, unique)
  - `shipment_type` (`consignment_dispatch` = Xuất từ kho ký gửi | `direct_order` = Giao đơn lấy 1 lần)
  - `customer_id` (index), `order_id` (nullable, index — cho phép 1 phiếu giao gộp nhiều lô ký gửi cùng khách, hoặc gắn 1 đơn cụ thể)
  - `shipping_method` (`express` | `local_courier` | `freight` | `pickup`), `carrier_name` (GHN/GHTK/Chành xe...), `tracking_code`
  - **Thông tin người nhận riêng cho từng đợt giao:** `recipient_name`, `recipient_phone`, `shipping_address` *(gợi ý mặc định từ `Customer`, nhân viên sửa được cho từng chuyến giao tới chi nhánh/đại lý khác mà không làm sai hồ sơ gốc)*
  - `shipping_fee` *(cước phí riêng của chuyến giao này — không tự ghi đè `orders.shipping_fee` để giữ ổn định tổng giá trị đơn đã chốt)*
  - `status` (`pending` | `dispatched` | `shipping` | `delivered` | `returned` | `cancelled`)
  - `is_stock_deducted` (`boolean`, default `false` — cờ bảo toàn chống trừ kho 2 lần hoặc hoàn kho 2 lần khi chuyển đổi trạng thái qua lại)
  - `expected_at`, `dispatched_at`, `delivered_at`, `note`, `created_by`, `updated_by`, `timestamps`, `softDeletes`.
  - Hỗ trợ `HasMediaSlots` (`shipping.proofs`) đính kèm ảnh kiện hàng / biên bản ký nhận.
- **Bảng `shipment_items`:**
  - `id`, `shipment_id` (FK cascade), `customer_stock_id` (nullable, index), `order_id` (nullable, index), `order_item_id` (nullable, index), `product_name`, `variant_name`, `sku`, `unit`, `quantity`, `note`.
- **Quy tắc trừ/hoàn kho an toàn:**
  - Khi tạo mới hoặc chuyển trạng thái từ nhóm chưa trừ kho (`pending`) sang nhóm đã xuất/giữ kho (`dispatched` / `shipping` / `delivered`) với `is_stock_deducted = false`: gọi `CustomerStockService::deductForShipment()`, bật `is_stock_deducted = true` và khóa sửa `shipment_items` để sổ cái luôn khớp.
  - Khi chuyển từ nhóm đã xuất kho sang `returned` / `cancelled` (hoặc xóa mềm phiếu) khi `is_stock_deducted = true`: gọi `CustomerStockService::restoreFromShipment()` ghi movement `return_in` và đặt lại `is_stock_deducted = false`.
- **Giao diện Vue:**
  - `ShippingList.vue`, `ShippingCreate.vue`, `ShippingEdit.vue`, `ShippingForm.vue` (hỗ trợ prefill theo query `?customer_id=...`, `?order_id=...`, `?stock_id=...` → tự nạp các lô `CustomerStock` còn tồn để nhập số lượng lấy ở đợt này).
  - Nút **"Tạo đợt xuất hàng"** và bảng lịch sử các chuyến đã giao trong `OrderEdit.vue`, `CustomerEdit.vue` và `CustomerStockDetail.vue`.

---

### 3.4. Module mới: `Modules/Payment` (Thanh toán từng đợt & Đối soát) — *Giai đoạn 3*
- **Vị trí Sidebar:** Nhóm `SHOP`, `order: 60.48` (nhãn **Thanh toán**, icon `tabler-cash-register`). `priority: 40`.
- **Quyền Spatie:** `payment.view`, `payment.create`, `payment.update`, `payment.manage`.
- **Bảng `payments`:**
  - `id`, `payment_code` (`PAY-YYYYMMDD-XXXX`, unique)
  - `order_id` (index), `customer_id` (index), `shipment_id` (nullable, index — tùy chọn gắn với đợt giao thu tiền COD/giao hàng dạng số nguyên)
  - `transaction_type` (`payment` = Thu tiền | `refund` = Hoàn tiền)
  - `method` (`bank_transfer` | `cod` | `cash` | `other`), `amount` (`decimal(15,2)`), `status` (`pending` | `confirmed` | `cancelled`)
  - `reference_code` (mã giao dịch ngân hàng), `paid_at`, `note`, `created_by`, `confirmed_by`, `timestamps`, `softDeletes`.
  - Hỗ trợ `HasMediaSlots` (`payment.receipts`) lưu ảnh bill chuyển khoản / phiếu thu.
- **Cơ chế đồng bộ tự động lên `Order` (`PaymentSyncService`):**
  - Mỗi khi thêm, xác nhận (`confirmed`), hủy (`cancelled`) hoặc xóa mềm 1 giao dịch `Payment` → tính lại trong transaction:
    - `net_paid = SUM(payment where confirmed) - SUM(refund where confirmed)`
    - Cập nhật `orders.paid_amount` và tự nhảy `orders.payment_status` (`unpaid` / `partial` / `paid` / `refunded`).
  - `OrderForm`: khi đã bật module `Payment`, hiển thị khối **Lịch sử các đợt thanh toán** kèm nút **"Ghi nhận thanh toán"** (thay vì sửa tay con số tổng `paid_amount` dễ lệch lịch sử).
- **Giao diện Vue:**
  - `PaymentList.vue` (lọc theo phương thức, trạng thái, KPI tổng thực thu trong kỳ), modal/form ghi nhận thanh toán nhanh ngay trong `OrderEdit.vue` và `CustomerEdit.vue`.

---

## 4. Lộ trình triển khai theo 4 Giai đoạn

| Giai đoạn | Phạm vi thực hiện | Trạng thái | Kiểm thử & Bàn giao |
| :--- | :--- | :--- | :--- |
| **Giai đoạn 1** | Nâng cấp `Order` (`order_type`, `OrderCompleted` event, `ConsignmentStockGuardContract`) + Xây hoàn chỉnh module **`CustomerStock`** (DB, Service, Ledger, API, UI danh sách/chi tiết & card nhúng `OrderEdit`/`CustomerEdit`) | **Đã xong** | 18/18 PHPUnit tests pass (261 assertions), ESLint 0 lỗi, Vite build xanh |
| **Giai đoạn 2** | Xây hoàn chỉnh module **`Shipping`** (DB `shipments`/`shipment_items`, cờ `is_stock_deducted`, xuất kho nhiều đợt `lockForUpdate` trừ `CustomerStock`, hoàn kho khi hủy/trả, đính kèm ảnh `Media`, UI + tích hợp `OrderEdit`/`CustomerEdit`/`CustomerStockDetail`) | Tiếp theo | Test xuất nhiều đợt cạn kho (`depleted`), chặn xuất vượt `remaining_qty`, hoàn kho `return_in`, build UI |
| **Giai đoạn 3** | Xây hoàn chỉnh module **`Payment`** (DB `payments`, thu/hoàn nhiều đợt, đính kèm bill, tự tính lại `orders.paid_amount` & `payment_status`, UI + modal thu tiền trên `OrderEdit`) | Chờ triển khai | Test nhiều đợt cọc/tất toán/hoàn tiền, hủy phiếu thu tính lại công nợ, phân quyền Spatie `payment.*`, build UI |
| **Giai đoạn 4** | Kết nối 3 `QueryableEntity` (`customer_stock`, `shipping`, `payment`) vào `studio.query_data` + `ReportMetricProvider` vào `studio.executive_summary` + cấp quyền cho Preset AI (`SalesConsultantPreset`, `CentralAssistantPreset`) | Chờ triển khai | Test end-to-end AI Agent tra tồn kho ký gửi, các đợt lấy hàng và công nợ; chạy full PHPUnit đa module, PHP lint, ESLint & Vite build |

---

## 5. Phạm vi & Nguyên tắc an toàn

- **Tương thích ngược dữ liệu cũ:** Các đơn `Order` đã tồn tại trước khi migrate mặc định `order_type = 'one_time'` để không tự đổ nhầm đơn cũ vào kho ký gửi. Các test cũ của `Order` tiếp tục chạy thông suốt.
- **Chuẩn hóa project:** Tuân thủ đúng quy chuẩn [BACKEND_FOLDER_NAMING_STANDARD.md](architecture/BACKEND_FOLDER_NAMING_STANDARD.md), [FRONTEND_FOLDER_NAMING_STANDARD.md](architecture/FRONTEND_FOLDER_NAMING_STANDARD.md), cập nhật [modules_statuses.json](../modules_statuses.json) và `composer dump-autoload` cho từng module mới.
