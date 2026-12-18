# 23. Module Payment (`Modules/Payment`)

- **Tầng kiến trúc:** Tầng 3 (Sổ thu chi, công nợ & đối soát thanh toán — phụ thuộc `Core`, `Customer`, `Order`, `Media`).
- **Mục đích:** Quản lý phiếu thu/hoàn tiền tuần tự theo ngày (`PAY-DDMMYY-001`), hỗ trợ đặt cọc, thu nhiều đợt, thu hộ COD theo đợt giao hàng (`shipment_id`), hoàn tiền kèm chặn vượt số tiền thực thu, đính kèm chứng từ chuyển khoản (`payment.receipts`) và tự động đồng bộ `paid_amount` + `payment_status` lên `Order`.

---

## 1. Cấu trúc Thư mục

```text
Modules/Payment/
├── app/
│   ├── Ai/
│   │   ├── Entities/PaymentQueryEntity.php
│   │   └── Reports/PaymentReportMetricProvider.php
│   ├── Enums/{PaymentMethod.php,PaymentStatus.php,PaymentTransactionType.php}
│   ├── Http/
│   │   ├── Controllers/PaymentController.php
│   │   ├── Requests/{StorePaymentRequest.php,UpdatePaymentRequest.php,UpdatePaymentStatusRequest.php}
│   │   └── Resources/PaymentResource.php
│   ├── Models/Payment.php                               # HasMediaSlots ('payment.receipts')
│   ├── Providers/PaymentServiceProvider.php             # Bind PaymentLedgerGuardContract, OrderPaymentWorkflowContract, PaymentReadContract
│   ├── Register/{RegisterAiStudio.php,RegisterCore.php,RegisterMedia.php}
│   ├── Services/
│   │   ├── PaymentService.php
│   │   ├── PaymentGuardService.php                      # Kiểm tra shipment qua ShipmentReadContract, chặn hoàn quá số thu
│   │   ├── PaymentLookupService.php
│   │   ├── PaymentSyncService.php                       # Implement Order\Contracts\PaymentLedgerGuardContract
│   │   ├── PaymentOrderWorkflowService.php              # Implement Order\Contracts\OrderPaymentWorkflowContract
│   │   └── PaymentReadService.php                       # Implement Core\Contracts\PaymentReadContract
│   └── Tables/PaymentTableSchemaProvider.php
├── database/migrations/2026_12_16_000020_create_payments_table.php
├── resources/js/
│   ├── components/{PaymentHistoryCard.vue,PaymentKpiRow.vue}
│   ├── components/dialogs/PaymentStatusDialog.vue
│   ├── customerDetailPanels.js                          # Tự đăng ký PaymentHistoryCard lên CustomerEdit
│   ├── data/paymentStaticData.js
│   ├── navigation.js                                    # Thuộc nhóm GIAO HÀNG VÀ THANH TOÁN
│   ├── pages/payments/list/index.vue
│   ├── services/paymentApi.js
│   ├── stores/payment.js
│   └── views/PaymentList.vue
└── tests/Feature/PaymentApiTest.php
```

---

## 2. Database Schema

- **`payments`**: `payment_code` (unique, `PAY-DDMMYY-001`), `order_id`, `customer_id`, `shipment_id` (nullable), `transaction_type` (`payment` | `refund`), `method` (`bank_transfer` | `cash` | `cod` | `other`), `amount`, `status` (`pending` | `confirmed`), `reference_code`, `paid_at`, `note`, `created_by`, `confirmed_by`, `updated_by`, `timestamps`, `softDeletes`.

---

## 3. Contracts & Giao tiếp Liên Module

- **Implement `Order\Contracts\PaymentLedgerGuardContract`**: kiểm tra phát sinh thanh toán, tái đồng bộ công nợ theo `$orderId`, tổng hợp batch và lọc `payment_status` cho `Order`.
- **Implement `Order\Contracts\OrderPaymentWorkflowContract`**: thu đủ phần công nợ còn lại trực tiếp từ phiếu trạng thái đơn hàng.
- **Implement `Core\Contracts\PaymentReadContract`**: cấp trạng thái thu tiền theo `shipment_id` cho `CustomerStock`.
- **Gọi `Core\Contracts\ShipmentReadContract`**: xác thực `shipment_id` và tra cứu mã phiếu giao mà không phụ thuộc `Modules\Shipping\*`.

---

## 4. API Endpoints (`/api/v1/admin/payment`)

| Method | Endpoint | Permission | Mô tả |
| :--- | :--- | :--- | :--- |
| `GET` | `/payments/options` | `payment.view\|create\|update` | Options loại giao dịch, phương thức, trạng thái |
| `GET` | `/payments/lookup-{orders,shipments}` | `payment.view\|create\|update` | Tra cứu đơn hàng còn nợ và đợt giao hàng liên quan |
| `GET/POST/PUT/DELETE` | `/payments` | `payment.*` | Quản lý sổ giao dịch thu/hoàn tiền & đồng bộ `Order` |
| `PATCH` | `/payments/{payment}/status` | `payment.update` | Xác nhận đã thu (`pending` → `confirmed`) |
