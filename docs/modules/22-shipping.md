# 22. Module Shipping (`Modules/Shipping`)

- **Tầng kiến trúc:** Tầng 3 (Giao nhận, Phiếu giao hàng & Danh mục Phương thức / Tài xế — phụ thuộc `Core`, `Customer`, `Order`, `CustomerStock`, `Media`).
- **Mục đích:** Quản lý phiếu giao hàng (`SHIP-DDMMYY-001`) cho cả đơn giao 1 lần (`direct_order`) và xuất đợt ký gửi (`consignment_dispatch`), trừ/hoàn tồn kho ký gửi an toàn theo trạng thái (`pending` / `delivered`), quản lý danh mục 4 phương thức vận chuyển cố định (`shipping_methods`) và danh bạ tài xế/nhà xe (`shipping_drivers`) kèm snapshot bất biến trên phiếu giao.

---

## 1. Cấu trúc Thư mục

```text
Modules/Shipping/
├── app/
│   ├── Ai/
│   │   ├── Entities/ShipmentQueryEntity.php
│   │   └── Reports/ShippingReportMetricProvider.php
│   ├── Enums/{ShipmentStatus.php,ShipmentType.php,ShippingMethod.php}
│   ├── Http/
│   │   ├── Controllers/
│   │   │   ├── ShippingController.php
│   │   │   ├── ShippingDriverController.php
│   │   │   └── ShippingMethodController.php             # Chỉ index / show / update (4 phương thức cố định)
│   │   ├── Requests/{StoreShipmentRequest.php,UpdateShipmentRequest.php,UpdateShipmentStatusRequest.php,StoreShippingDriverRequest.php,UpdateShippingDriverRequest.php,UpdateShippingMethodRequest.php}
│   │   └── Resources/{ShipmentResource.php,ShipmentItemResource.php,ShippingMethodResource.php,ShippingDriverResource.php}
│   ├── Models/{Shipment.php,ShipmentItem.php,ShippingMethodConfig.php,ShippingDriver.php}
│   ├── Providers/ShippingServiceProvider.php            # Bind ShippingDirectoryContract, ShipmentReadContract, OrderDeliveryWorkflowContract
│   ├── Register/{RegisterAiStudio.php,RegisterCore.php,RegisterMedia.php}
│   ├── Services/
│   │   ├── ShippingService.php
│   │   ├── ShippingGuardService.php
│   │   ├── ShippingLookupService.php
│   │   ├── ShipmentItemResolver.php
│   │   ├── ShipmentSnapshotResolver.php
│   │   ├── ShippingDirectoryService.php                 # Implement Core\Contracts\ShippingDirectoryContract
│   │   ├── ShipmentReadService.php                      # Implement Core\Contracts\ShipmentReadContract
│   │   └── ShippingOrderWorkflowService.php             # Implement Order\Contracts\OrderDeliveryWorkflowContract
│   └── Tables/ShippingTableSchemaProvider.php
├── database/migrations/                                 # 5 migration shipments, shipment_items, shipping_methods, shipping_drivers
├── resources/js/
│   ├── components/
│   │   ├── dialogs/{ShippingDirectoryDialog.vue,ShippingDriverDeleteDialog.vue,ShippingDriverEditorDialog.vue,ShippingMethodEditorDialog.vue,ShippingStatusDialog.vue}
│   │   ├── tabs/{ShippingDriversDirectoryTab.vue,ShippingMethodsDirectoryTab.vue}
│   │   └── ShippingForm.vue / ShippingHistoryCard.vue / ShippingKpiRow.vue / ShippingMetaCard.vue
│   ├── composables/useShippingForm.js
│   ├── customerDetailPanels.js                          # Tự đăng ký ShippingHistoryCard lên CustomerEdit
│   ├── data/shippingStaticData.js
│   ├── navigation.js                                    # Nhóm GIAO HÀNG VÀ THANH TOÁN (Vận chuyển, Tài xế)
│   ├── pages/{shipments,drivers}/
│   ├── services/shippingApi.js
│   ├── stores/shipping.js
│   └── views/{ShippingList.vue,ShippingCreate.vue,ShippingDrivers.vue}
└── tests/Feature/{ShippingApiTest.php,ShippingDirectoryStage1Test.php,ShippingDirectoryStage2Test.php}
```

---

## 2. Database Schema

- **`shipments`**: `shipment_code` (`SHIP-DDMMYY-001`), `shipment_type` (`direct_order` | `consignment_dispatch`), `customer_id`, `order_id`, `shipping_method`, `shipping_method_id`, `shipping_driver_id`, snapshot `driver_name`, `driver_phone`, `driver_vehicle_plate`, `carrier_name`, `tracking_code`, `shipping_fee`, `status` (`pending` | `delivered`), `dispatched_at`, `delivered_at`, `note`, `timestamps`, `softDeletes`.
- **`shipment_items`**: `shipment_id`, `customer_stock_id`, `order_id`, `order_item_id`, `product_name`, `variant_name`, `sku`, `unit`, `quantity`.
- **`shipping_methods`**: 4 phương thức seeded (`express`, `local_courier`, `freight`, `pickup`) kèm `default_fee`, `requires_driver`, `is_active`, `sort_order`.
- **`shipping_drivers`**: `shipping_method_id`, `name`, `phone`, `vehicle_plate`, `vehicle_type`, `note`, `is_active`, `softDeletes`.

---

## 3. Contracts & Giao tiếp Liên Module

- **Implement `Core\Contracts\ShippingDirectoryContract`**: cung cấp danh mục phương thức/tài xế & giải mã snapshot cho `Order`.
- **Implement `Core\Contracts\ShipmentReadContract`**: cung cấp dữ liệu chỉ đọc phiếu giao cho `Payment` và `CustomerStock`.
- **Implement `Order\Contracts\OrderDeliveryWorkflowContract`**: chốt giao đơn lấy 1 lần và lọc trạng thái giao hàng tổng hợp trên `Order`.

---

## 4. API Endpoints (`/api/v1/admin/shipping`)

| Method | Endpoint | Permission | Mô tả |
| :--- | :--- | :--- | :--- |
| `GET` | `/shipments/options` & `/shipments/lookup-*` | `shipping.view\|create\|update` | Options & tra cứu khách, đơn, ngữ cảnh lô ký gửi |
| `GET/POST/PUT/DELETE` | `/shipments` | `shipping.*` | Quản lý phiếu giao hàng & đồng bộ trừ/hoàn kho ký gửi |
| `PATCH` | `/shipments/{shipment}/status` | `shipping.update` | Chuyển trạng thái `pending` ↔ `delivered` |
| `GET/PUT` | `/methods` & `/methods/{shippingMethod}` | `shipping.*` | Xem & chỉnh sửa cấu hình 4 phương thức cố định |
| `GET/POST/PUT/DELETE` | `/drivers` | `shipping.*` | Quản lý danh bạ tài xế / nhà xe |
