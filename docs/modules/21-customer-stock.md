# 21. Module CustomerStock (`Modules/CustomerStock`)

- **Tầng kiến trúc:** Tầng 3 (Kho ký gửi cho khách — lắng nghe `OrderCompleted` từ `Order`, không bị `Order` import trực tiếp).
- **Mục đích:** Quản lý lô hàng ký gửi sau khi đơn `consignment` hoàn thành sản xuất, theo dõi số lượng nhập/đã xuất/còn lại (`customer_stocks`), sổ biến động (`customer_stock_movements`), bảo vệ không cho sửa/xóa đơn ký gửi đã xuất kho và cung cấp ngữ cảnh xuất hàng từng đợt cho `CustomerStockDispatchDialog`.

---

## 1. Cấu trúc Thư mục

```text
Modules/CustomerStock/
├── app/
│   ├── Actions/IngestConsignmentOrderAction.php         # Nhập kho ký gửi idempotent khi đơn hoàn thành
│   ├── Ai/
│   │   ├── Entities/CustomerStockQueryEntity.php
│   │   └── Reports/CustomerStockReportMetricProvider.php
│   ├── Enums/{CustomerStockMovementType.php,CustomerStockStatus.php}
│   ├── Http/
│   │   ├── Controllers/CustomerStockController.php
│   │   └── Resources/{CustomerStockResource.php,CustomerStockMovementResource.php}
│   ├── Listeners/IngestConsignmentOrderToStockListener.php
│   ├── Models/{CustomerStock.php,CustomerStockMovement.php}
│   ├── Providers/{CustomerStockServiceProvider.php,EventServiceProvider.php,RouteServiceProvider.php}
│   ├── Register/{RegisterAiStudio.php,RegisterCore.php}
│   ├── Services/
│   │   ├── CustomerStockService.php
│   │   ├── CustomerStockLookupService.php
│   │   ├── CustomerStockOrderGroupService.php
│   │   ├── CustomerStockDispatchContextService.php      # Đọc Shipping/Payment qua Core Read Contracts
│   │   └── OrderConsignmentGuardService.php             # Implement Order\Contracts\ConsignmentStockGuardContract
│   └── Tables/CustomerStockTableSchemaProvider.php
├── database/migrations/
│   ├── 2026_12_15_000101_create_customer_stocks_table.php
│   └── 2026_12_17_000201_drop_stock_code_from_customer_stocks_table.php
├── resources/js/
│   ├── components/
│   │   ├── CustomerConsignmentStockCard.vue
│   │   └── dialogs/CustomerStockDispatchDialog.vue
│   ├── composables/useCustomerStockDispatch.js
│   ├── customerDetailPanels.js                          # Tự đăng ký card lên CustomerEdit
│   ├── data/customerStockStaticData.js
│   ├── navigation.js
│   ├── pages/stocks/list/index.vue
│   ├── services/customerStockApi.js
│   ├── stores/customerStock.js
│   ├── utils/customerStockDispatchHelpers.js
│   └── views/CustomerStockList.vue
└── tests/Feature/CustomerStockApiTest.php
```

---

## 2. Database Schema

- **`customer_stocks`**: `customer_id`, `order_id`, `order_item_id` (unique để đảm bảo nhập idempotent), `product_id`, `product_variant_id`, `product_name`, `variant_name`, `sku`, `unit`, `initial_qty`, `delivered_qty`, `remaining_qty`, `status` (`in_stock` | `partially_delivered` | `completed` | `cancelled`), `note`, `created_by`, `updated_by`, `timestamps`.
- **`customer_stock_movements`**: `customer_stock_id`, `type` (`ingest` | `dispatch` | `restore` | `adjust`), `quantity_delta`, `balance_after`, `reference_type`, `reference_id`, `note`, `created_by`, `created_at`.

---

## 3. Contracts & Giao tiếp Liên Module

- **Implement:** `Modules\Order\Contracts\ConsignmentStockGuardContract` (chặn xóa/sửa đơn ký gửi đã xuất kho và tổng hợp số lượng tồn ký gửi cho đơn).
- **Lắng nghe Event:** `Modules\Order\Events\OrderCompleted` → `IngestConsignmentOrderToStockListener`.
- **Gọi Read Contracts ở `Core`:** `ShipmentReadContract` và `PaymentReadContract` (không truy vấn `DB::table` trực tiếp sang `Shipping`/`Payment`).
- **Frontend Registry:** `customerDetailPanels.js` tự đăng ký `CustomerConsignmentStockCard` vào `CustomerEdit`.

---

## 4. API Endpoints (`/api/v1/admin/customer-stock`)

| Method | Endpoint | Permission | Mô tả |
| :--- | :--- | :--- | :--- |
| `GET` | `/stocks/options` | `customer_stock.view` | Tùy chọn trạng thái & bộ lọc kho ký gửi |
| `GET` | `/stocks` | `customer_stock.view` | Danh sách kho ký gửi (hỗ trợ gom theo đơn hàng) + KPI |
| `GET` | `/stocks/{stock}/dispatch-context` | `customer_stock.view` | Ngữ cảnh đầy đủ để xuất hàng & xác nhận phiếu thu theo đợt |
