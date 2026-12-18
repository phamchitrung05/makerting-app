# 20. Module Order (`Modules/Order`)

- **Tầng kiến trúc:** Tầng 2 (Trung tâm Đơn hàng Thương mại điện tử — chỉ phụ thuộc Tầng 0/1: `Core`, `Customer`, `Product`, `Media`).
- **Mục đích:** Quản lý vòng đời đơn hàng (`one_time` và `consignment`), snapshot dòng sản phẩm/SKU/dịch vụ kèm theo, sinh mã tuần tự theo ngày (`ORD-DDMMYY-001`), điều phối workflow sản xuất — thu tiền — giao hàng độc lập qua Contracts 1 chiều và xuất bản in A4 có Signed URL.

---

## 1. Cấu trúc Thư mục

```text
Modules/Order/
├── app/
│   ├── Ai/
│   │   ├── Entities/{OrderQueryEntity.php,OrderManagementQueryEntity.php}
│   │   └── Reports/OrderReportMetricProvider.php
│   ├── Contracts/
│   │   ├── ConsignmentStockGuardContract.php
│   │   ├── InventoryOrderReservationContract.php
│   │   ├── OrderDeliveryWorkflowContract.php
│   │   ├── OrderPaymentWorkflowContract.php
│   │   └── PaymentLedgerGuardContract.php
│   ├── Enums/{OrderDeliveryStatus.php,OrderPaymentStatus.php,OrderSource.php,OrderStatus.php,OrderType.php}
│   ├── Events/OrderCompleted.php
│   ├── Http/
│   │   ├── Controllers/
│   │   │   ├── OrderController.php              # CRUD & updateStatus (< 250 dòng)
│   │   │   ├── OrderLookupController.php        # options & lookup customers/products/shipping
│   │   │   ├── OrderPrintController.php         # Signed URL & render trang in A4
│   │   │   └── OrderWorkflowController.php      # collectPayment & confirmDelivery
│   │   ├── Requests/{StoreOrderRequest.php,UpdateOrderRequest.php,UpdateOrderStatusRequest.php,CollectOrderPaymentRequest.php}
│   │   └── Resources/{OrderResource.php,OrderItemResource.php}
│   ├── Models/{Order.php,OrderItem.php}
│   ├── Providers/OrderServiceProvider.php       # Bind CustomerOrderSummaryContract & Customer::resolveRelationUsing('orders')
│   ├── Register/{RegisterAiStudio.php,RegisterCore.php,RegisterMedia.php}
│   ├── Services/
│   │   ├── OrderCustomerSummaryService.php      # Implement Customer\Contracts\CustomerOrderSummaryContract
│   │   ├── OrderItemSnapshotResolver.php
│   │   ├── OrderLookupService.php
│   │   ├── OrderPricingService.php
│   │   ├── OrderPrintDocumentService.php
│   │   ├── OrderService.php
│   │   ├── OrderSyncService.php
│   │   └── OrderWorkflowService.php
│   └── Tables/OrderTableSchemaProvider.php
├── database/migrations/                         # 7 migration bảng orders & order_items
├── resources/
│   ├── js/
│   │   ├── components/
│   │   │   ├── dialogs/{OrderQuickViewDialog.vue,OrderWorkflowStatusDialog.vue}
│   │   │   ├── tabs/OrderQuickView*Tab.vue      # 7 tab xem nhanh đơn hàng
│   │   │   └── OrderForm.vue / OrderCustomerCard.vue / OrderItemsCard.vue / OrderRightTabsCard.vue / OrderSummaryCard.vue / OrderQuickViewProgressStrip.vue / OrderWorkflowStepper.vue
│   │   ├── composables/{useOrderCustomerLookup.js,useOrderItemsCatalog.js}
│   │   ├── data/orderStaticData.js
│   │   ├── services/orderApi.js
│   │   ├── stores/order.js
│   │   ├── utils/{orderItemHelpers.js,orderQuickViewHelpers.js}
│   │   └── views/{OrderList.vue,OrderCreate.vue,OrderEdit.vue}
│   └── views/print.blade.php
└── tests/Feature/OrderApiTest.php
```

---

## 2. Database Schema

- **`orders`**: `order_code` (unique, `ORD-DDMMYY-001`), `customer_id`, `order_type` (`one_time` | `consignment`), `source`, `status` (`pending` | `processing` | `completed` | `cancelled`), `payment_status`, `payment_method`, `subtotal`, `service_fee`, `discount_amount`, `shipping_fee`, `total_amount`, `paid_amount`, `shipping_method`, `shipping_method_id`, `shipping_driver_id`, `driver_name`, `driver_phone`, `driver_vehicle_plate`, `shipping_tracking_code`, `expected_delivery_at`, `note`, `internal_note`, `cancel_reason`, `timestamps`, `softDeletes`.
- **`order_items`**: `order_id`, `product_id`, `product_variant_id`, snapshot `product_name`, `variant_name`, `sku`, `unit`, `quantity`, `unit_price`, `service_id`, `service_name`, `service_unit_price`, `service_total`, `line_total`, `specifications_note`.

---

## 3. Contracts & Event (100% 1 chiều, không import Tầng 3)

- **Implement cho Tầng 1:** `CustomerOrderSummaryContract` (để `Customer` đọc thống kê & lịch sử đơn mà không tạo vòng lặp).
- **Mở Contract cho Tầng 3 implement (truyền ID nguyên thủy, không rò rỉ Model):** `InventoryOrderReservationContract`, `ConsignmentStockGuardContract`, `OrderDeliveryWorkflowContract`, `OrderPaymentWorkflowContract`, `PaymentLedgerGuardContract`.
- **Event:** Phát `OrderCompleted` khi đơn chuyển sang `completed` (để `CustomerStock` tự động nhập kho ký gửi với đơn `consignment`).

---

## 4. API & Web Endpoints (`/api/v1/admin/order`)

| Method | Endpoint | Permission | Mô tả |
| :--- | :--- | :--- | :--- |
| `GET` | `/orders/options` | `order.view\|create\|update` | Options trạng thái, thanh toán, loại đơn, dịch vụ |
| `GET` | `/orders/lookup-{customers,products,shipping}` | `order.view\|create\|update` | Tra cứu khách, SKU sản phẩm, phương thức & tài xế |
| `GET/POST/PUT/DELETE` | `/orders` | `order.*` | CRUD đơn hàng, lọc động qua `CoreTable` |
| `PATCH` | `/orders/{order}/status` | `order.update` | Chuyển bước sản xuất / hủy đơn |
| `POST` | `/orders/{order}/workflow/collect-payment` | `order.update` | Xác nhận thu đủ công nợ còn lại |
| `POST` | `/orders/{order}/workflow/confirm-delivery` | `order.update` | Xác nhận đã giao đơn lấy 1 lần |
| `GET` | `/orders/{order}/print` | `order.view` | Cấp Temporary Signed URL cho trang in A4 |
| `GET` (Web) | `/orders/{order}/print` | `signed:relative` | Render Blade HTML trang in đơn hàng A4 |
