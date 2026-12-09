# 17. Module Customer (`Modules/Customer`)

- **Tầng kiến trúc:** Tầng 3 (Nghiệp vụ CRM & Khách hàng — `priority: 35`).
- **Mục đích:** Quản lý tập trung hồ sơ khách hàng cá nhân/doanh nghiệp, phân công nhân sự/nhóm kênh phụ trách, phân loại đa hình (`Taxonomy`), ảnh đại diện (`Media`) và nhật ký chăm sóc khách hàng (`customer_notes`).

---

## 1. Cấu trúc Thư mục

```text
Modules/Customer/
├── app/
│   ├── Enums/
│   │   ├── CustomerNoteType.php      # note | call | meeting | follow_up
│   │   ├── CustomerSource.php        # direct | facebook | zalo | website | referral | other
│   │   ├── CustomerStatus.php        # lead | active | vip | inactive
│   │   └── CustomerType.php          # individual | business
│   ├── Http/
│   │   ├── Controllers/
│   │   │   ├── CustomerController.php
│   │   │   └── CustomerNoteController.php
│   │   ├── Requests/
│   │   │   ├── StoreCustomerNoteRequest.php
│   │   │   ├── StoreCustomerRequest.php
│   │   │   └── UpdateCustomerRequest.php
│   │   └── Resources/
│   │       ├── CustomerNoteResource.php
│   │       └── CustomerResource.php
│   ├── Models/
│   │   ├── Customer.php
│   │   └── CustomerNote.php
│   ├── Providers/
│   │   ├── CustomerServiceProvider.php
│   │   ├── EventServiceProvider.php
│   │   └── RouteServiceProvider.php
│   ├── Register/
│   │   ├── RegisterCore.php          # TaxonomyRegistry ('customer') + PermissionRegistry
│   │   └── RegisterMedia.php         # MediaSlotRegistry ('customer.avatar')
│   └── Services/
│       └── CustomerService.php
├── config/config.php
├── database/
│   ├── factories/CustomerFactory.php
│   ├── migrations/
│   │   ├── 2026_12_12_000001_create_customers_table.php
│   │   └── 2026_12_12_000002_create_customer_notes_table.php
│   └── seeders/CustomerDatabaseSeeder.php
├── resources/js/
│   ├── components/
│   │   ├── dialogs/
│   │   │   └── CustomerConfirmDialog.vue
│   │   ├── CustomerForm.vue
│   │   └── CustomerNotesPanel.vue
│   ├── navigation.js
│   ├── pages/customers/
│   │   ├── list/index.vue
│   │   ├── create/index.vue
│   │   └── edit/[id].vue
│   ├── services/customerApi.js
│   ├── stores/customer.js
│   └── views/
│       ├── CustomerCreate.vue
│       ├── CustomerEdit.vue
│       └── CustomerList.vue
├── routes/
│   ├── api.php
│   └── web.php
└── tests/Feature/CustomerApiTest.php
```

---

## 2. Database Schema

### 2.1. Bảng `customers`
- `code` (`string(32)`, unique): Mã khách hàng (tự sinh `KH-XXXXXX` nếu bỏ trống).
- `customer_type` (`string(24)`): `individual` | `business`.
- `name`, `company_name`, `tax_code`, `phone`, `email`, `address`, `city`, `gender`, `birthday`.
- `source` (`string(32)`), `status` (`string(24)`).
- `assigned_user_id`, `channel_group_id`, `avatar_media_id`.
- `notes`, `metadata_json`, `last_contacted_at`, `created_by`, `updated_by`, `timestamps`, `softDeletes`.

### 2.2. Bảng `customer_notes`
- `customer_id` (FK `customers.id` cascade), `user_id`, `type`, `content`, `is_pinned`, `timestamps`.

---

## 3. API Endpoints (`/api/v1/admin/customer`)

| Method | Endpoint | Permission | Mô tả |
| :--- | :--- | :--- | :--- |
| `GET` | `/customers/options` | `customer.view` | Lấy enums, nhân sự, nhóm kênh |
| `GET` | `/customers` | `customer.view` | Danh sách phân trang + lọc + `status_counts` |
| `POST` | `/customers` | `customer.create` | Tạo khách hàng mới |
| `GET` | `/customers/{customer}` | `customer.view` | Chi tiết khách hàng kèm nhật ký chăm sóc |
| `PUT` | `/customers/{customer}` | `customer.update` | Cập nhật khách hàng |
| `DELETE` | `/customers/{customer}` | `customer.manage` | Xóa mềm khách hàng |
| `POST` | `/customers/{id}/restore` | `customer.manage` | Khôi phục khách hàng đã xóa mềm |
| `GET` | `/customers/{customer}/notes` | `customer.view` | Danh sách nhật ký chăm sóc |
| `POST` | `/customers/{customer}/notes` | `customer.create` | Thêm nhật ký chăm sóc & cập nhật `last_contacted_at` |
| `PATCH` | `/customers/{customer}/notes/{note}/pin` | `customer.update` | Ghim / bỏ ghim ghi chú |
| `DELETE` | `/customers/{customer}/notes/{note}` | `customer.manage` | Xóa ghi chú chăm sóc |
