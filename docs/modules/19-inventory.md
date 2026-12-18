# 19. Module Inventory (`Modules/Inventory`)

- **Tầng kiến trúc:** Tầng 2/3 (Quản lý tồn kho vật lý theo SKU — phụ thuộc `Product` và `Order` theo 1 chiều).
- **Mục đích:** Quản lý tồn kho thực tế (`on_hand_qty`), giữ chỗ theo đơn (`reserved_qty`), khả dụng (`available_qty`), ngưỡng cảnh báo sắp hết hàng, sổ cái biến động nhập/xuất/kiểm kê (`inventory_movements`) và giữ chỗ tự động cho đơn hàng (`order_inventory_reservations`).

---

## 1. Cấu trúc Thư mục

```text
Modules/Inventory/
├── app/
│   ├── Ai/
│   │   ├── Entities/InventoryQueryEntity.php
│   │   └── Reports/InventoryReportMetricProvider.php
│   ├── Enums/
│   │   ├── InventoryMovementType.php
│   │   └── InventoryStockStatus.php
│   ├── Http/
│   │   ├── Controllers/InventoryController.php
│   │   ├── Requests/InventoryActionRequest.php
│   │   └── Resources/{InventoryItemResource.php,InventoryMovementResource.php}
│   ├── Models/
│   │   ├── InventoryItem.php
│   │   ├── InventoryMovement.php
│   │   └── OrderInventoryReservation.php
│   ├── Providers/InventoryServiceProvider.php   # Bind InventoryCatalogSyncContract & InventoryOrderReservationContract
│   ├── Register/{RegisterAiStudio.php,RegisterCore.php}
│   ├── Services/
│   │   ├── InventoryCatalogSyncService.php      # Implement Core\Contracts\InventoryCatalogSyncContract
│   │   ├── InventoryOrderReservationService.php # Implement Order\Contracts\InventoryOrderReservationContract
│   │   ├── InventoryLookupService.php
│   │   └── InventoryService.php
│   └── Tables/InventoryTableSchemaProvider.php
├── database/migrations/2026_12_17_000101_create_inventory_tables.php
├── resources/js/
│   ├── components/
│   │   ├── InventoryProductSummaryHeader.vue
│   │   └── dialogs/{InventoryActionDialog.vue,InventoryMovementsDialog.vue,InventoryProductSkusDialog.vue,InventoryReservationsDialog.vue}
│   ├── data/inventoryStaticData.js
│   ├── navigation.js
│   ├── pages/items/list/index.vue
│   ├── services/inventoryApi.js
│   ├── stores/inventory.js
│   └── views/InventoryList.vue
└── tests/Feature/InventoryApiTest.php
```

---

## 2. Database Schema

- **`inventory_items`**: `product_id`, `product_variant_id` (nullable), `sku`, `on_hand_qty`, `reserved_qty`, `low_stock_threshold`, `updated_by`, `timestamps`.
- **`inventory_movements`**: `inventory_item_id`, `type` (nhập/xuất/kiểm kê/giữ chỗ/trừ đơn), `quantity_delta`, `balance_after`, `reference_type`, `reference_id`, `note`, `created_by`, `created_at`.
- **`order_inventory_reservations`**: `order_id`, `order_item_id`, `inventory_item_id`, `quantity`, `status` (`reserved` | `released` | `deducted`), `timestamps`.

---

## 3. Contracts & Giao tiếp Liên Module

- **Implement:** `Modules\Core\Contracts\InventoryCatalogSyncContract` (nhận tín hiệu đồng bộ SKU từ `Product`).
- **Implement:** `Modules\Order\Contracts\InventoryOrderReservationContract` (giữ chỗ khi tạo/cập nhật đơn, giải phóng khi hủy đơn, trừ kho thực khi hoàn thành đơn, chặn bán âm kho).

---

## 4. API Endpoints (`/api/v1/admin/inventory`)

| Method | Endpoint | Permission | Mô tả |
| :--- | :--- | :--- | :--- |
| `GET` | `/products` | `inventory.view` | Danh sách tồn kho gom theo sản phẩm + KPI |
| `GET` | `/products/{product}` | `inventory.view` | Chi tiết tồn kho tất cả SKU của 1 sản phẩm |
| `GET` | `/items/options` | `inventory.view` | Tùy chọn trạng thái tồn & loại biến động |
| `GET` | `/items` | `inventory.view` | Danh sách chi tiết từng dòng SKU tồn kho |
| `GET` | `/items/{item}/movements` | `inventory.view` | Sổ cái lịch sử biến động của SKU |
| `GET` | `/items/{item}/reservations` | `inventory.view` | Danh sách đơn hàng đang giữ chỗ SKU |
| `POST` | `/items/{item}/{import,export,adjust}` | `inventory.manage` | Nhập kho, xuất kho hoặc kiểm kê điều chỉnh |
| `PATCH` | `/items/{item}/threshold` | `inventory.manage` | Cập nhật ngưỡng cảnh báo tồn thấp |
