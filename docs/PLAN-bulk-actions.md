# Kế hoạch triển khai Bulk Actions dùng chung trong `Modules/Core`

> Trạng thái: **Chưa triển khai** (tài liệu thiết kế & danh sách task để làm sau)  
> Ngày lập: `2026-12-22`

---

## 1. Bối cảnh & Mục tiêu

Hiện tại **10 trang danh sách** trong hệ thống đều đã dùng chung [useCoreTable.js](../Modules/Core/resources/js/composables/useCoreTable.js) và [CoreTableToolbar.vue](../Modules/Core/resources/js/components/CoreTableToolbar.vue) theo pattern `TableSchemaContract` / `TableSchemaRegistryContract`:

- `Customer` (`CustomerList.vue`)
- `CustomerStock` (`CustomerStockList.vue`)
- `Inventory` (`InventoryList.vue`) *(đã có riêng tính năng `Nhập kho hàng loạt` qua dialog `InventoryBulkImportDialog.vue`)*
- `Order` (`OrderList.vue`)
- `Payment` (`PaymentList.vue`)
- `Product` (`ProductList.vue`)
- `ProductService` (`ProductServiceList.vue`)
- `Shipping` (`ShippingList.vue`)
- `Taxonomy` Categories (`pages/categories/index.vue`)
- `Taxonomy` Tags (`pages/tags/index.vue`)

**Mục tiêu:** Xây dựng hệ thống **Bulk Actions** (thao tác hàng loạt) tại `Modules/Core` (Tầng 0) theo đúng kiến trúc một chiều:
- `Core` giữ contract, registry, API thực thi chung và thanh công cụ bulk + dialog xác nhận trên FE.
- Từng module nghiệp vụ tự `register()` các action đặc thù trong `RegisterCore::register()`.
- Thêm/gỡ module hoặc action mới **không cần sửa code ở `Core`**.

---

## 2. Kiến trúc tổng thể

```mermaid
flowchart LR
    subgraph Core["Modules/Core (Tầng 0)"]
        C1["BulkActionContract<br/>(khuôn mẫu bắt buộc)"]
        C2["BulkActionRegistry<br/>(singleton giữ danh sách action)"]
        C3["Core API + CoreTableToolbar<br/>(trả schema, render nút & thực thi)"]
    end

    subgraph Order["Modules/Order"]
        O1["DeleteOrdersBulkAction"]
        O2["PrintOrdersBulkAction (client)"]
    end

    subgraph Product["Modules/Product"]
        P1["UpdateProductStatusBulkAction"]
        P2["DeleteProductsBulkAction"]
    end

    O1 -- "register() khi boot" --> C2
    O2 -- "register() khi boot" --> C2
    P1 -- "register() khi boot" --> C2
    P2 -- "register() khi boot" --> C2
    C2 --> C3
    C1 -. "implement" .- O1
    C1 -. "implement" .- P1
```

### Nguyên tắc thiết kế

1. **Một contract, hai chế độ (`mode`):**
   - `server`: chạy qua `POST /api/v1/admin/core/tables/{scope}/bulk` ở backend.
   - `client`: chỉ hiển thị nút trên thanh bulk của `Core`; khi bấm sẽ emit `(actionKey, selectedIds)` để trang cha tự mở màn hình/dialog tương ứng (VD: **In hàng loạt đơn hàng**, **Mở `InventoryBulkImportDialog`**).
2. **Phân quyền thống nhất:** mọi action khai báo `requiredPermission()` (guard `admin`). Endpoint schema tự lọc ẩn nút không đủ quyền; endpoint thực thi chặn `403` nếu thiếu quyền.
3. **Thành công từng phần (Partial Success):** khi chọn 5 bản ghi nhưng 1 bản ghi không đủ điều kiện (VD: đơn đã hoàn thành không cho xóa), xử lý 4 bản ghi hợp lệ và trả về danh sách lỗi chi tiết cho 1 bản ghi bị bỏ qua.
4. **Giới hạn an toàn:** mỗi đợt tối đa `100` ID, bắt buộc `distinct`, chỉ chấp nhận `int > 0`.
5. **UX bảng:** tự xóa `selectedIds` khi người dùng đổi trang, đổi bộ lọc hoặc sau khi thực thi thành công.

---

## 3. Hợp đồng API (Core)

### 3.1. Mở rộng `GET /api/v1/admin/core/tables/{scope}`
Trả thêm field `bulk_actions` (đã lọc theo quyền user hiện tại):

```json
{
  "bulk_actions": [
    {
      "key": "delete",
      "label": "Xóa đã chọn",
      "icon": "tabler-trash",
      "color": "error",
      "mode": "server",
      "confirm": {
        "title": "Xóa đơn hàng đã chọn",
        "message": "Các đơn chưa hoàn thành sẽ được chuyển vào thùng rác.",
        "confirm_text": "Xóa ngay"
      },
      "fields": []
    },
    {
      "key": "update_status",
      "label": "Đổi trạng thái",
      "icon": "tabler-refresh",
      "color": "primary",
      "mode": "server",
      "confirm": {
        "title": "Cập nhật trạng thái hàng loạt",
        "message": "Chọn trạng thái mới áp dụng cho các sản phẩm đã chọn.",
        "confirm_text": "Áp dụng"
      },
      "fields": [
        {
          "key": "status",
          "label": "Trạng thái mới",
          "type": "select",
          "required": true,
          "options": [
            { "title": "Đang bán", "value": "active" },
            { "title": "Bản nháp", "value": "draft" },
            { "title": "Ngưng bán", "value": "inactive" }
          ]
        }
      ]
    }
  ]
}
```

### 3.2. Endpoint thực thi mới `POST /api/v1/admin/core/tables/{scope}/bulk`

**Request:**
```json
{
  "action": "update_status",
  "ids": [12, 15, 19],
  "payload": {
    "status": "inactive"
  }
}
```

**Response (`200 OK`):**
```json
{
  "success": true,
  "message": "Đã xử lý 2/3 mục (1 mục bị bỏ qua).",
  "data": {
    "action": "update_status",
    "total_count": 3,
    "succeeded_count": 2,
    "failed_count": 1,
    "succeeded_ids": [12, 15],
    "errors": [
      { "id": 19, "reason": "Đơn hàng đã hoàn thành nên không thể xóa." }
    ]
  }
}
```

**Mã lỗi:**
- `403`: không có quyền `requiredPermission()` của action.
- `404`: `scope` hoặc `action` chưa được đăng ký trong `BulkActionRegistry`.
- `422`: `ids` rỗng / > `100` / trùng ID / sai định dạng `payload` hoặc action là `mode: 'client'`.

---

## 4. Danh sách Task chi tiết

### Giai đoạn 1 — Khung Backend tại `Modules/Core`

- [ ] **T1. Tạo Contract & DTO**
  - `Modules/Core/app/Contracts/BulkActionContract.php`:
    - `scope(): string`
    - `key(): string`
    - `label(): string`
    - `icon(): string`
    - `color(): string`
    - `mode(): string` (`'server'` | `'client'`)
    - `requiredPermission(): ?string`
    - `confirm(): ?array` *(title, message, confirm_text)*
    - `fields(): array` *(cấu hình field phụ trong dialog xác nhận)*
    - `execute(array $ids, Authenticatable $user, array $payload = []): BulkActionResultDto`
  - `Modules/Core/app/Contracts/BulkActionRegistryContract.php`:
    - `register(BulkActionContract $action): void`
    - `forScope(string $scope): array`
    - `find(string $scope, string $key): ?BulkActionContract`
    - `describeForUser(string $scope, ?Authenticatable $user): array`
  - `Modules/Core/app/DTOs/BulkActionResultDto.php`: chuẩn hóa `succeeded_ids`, `succeeded_count`, `failed_count`, `errors[]`, `message`.

- [ ] **T2. Tạo Registry & bind vào Container**
  - `Modules/Core/app/Registries/BulkActionRegistry.php`
  - Đăng ký singleton + alias trong `Modules/Core/app/Providers/CoreServiceProvider.php` (giống `TableSchemaRegistry`).

- [ ] **T3. Mở rộng API bảng Core**
  - `Modules/Core/app/Http/Controllers/CoreTableController.php`: bổ sung `bulk_actions` vào response của `GET tables/{scope}`.
  - `Modules/Core/app/Http/Requests/CoreBulkActionRequest.php`: validate `action`, `ids` (`required|array|min:1|max:100`), `ids.*` (`integer|min:1|distinct`), `payload` (`nullable|array`).
  - `Modules/Core/app/Http/Controllers/CoreBulkActionController.php`: tra action theo `scope`/`action`, chặn `mode === 'client'`, kiểm tra quyền Spatie guard `admin`, gọi `execute()`.
  - `Modules/Core/routes/api.php`: thêm `POST v1/admin/core/tables/{scope}/bulk` (`->where('scope', '[a-z0-9_-]+')->name('tables.bulk')`).

- [ ] **T4. *(Tùy chọn)* Action mẫu dùng chung ở Core**
  - `Modules/Core/app/BulkActions/GenericDeleteBulkAction.php`: xóa mềm theo class Model.
  - `Modules/Core/app/BulkActions/GenericStatusBulkAction.php`: cập nhật 1 cột trạng thái theo enum/options hợp lệ.

---

### Giai đoạn 2 — Khung Frontend tại `Modules/Core`

- [ ] **T5. Cập nhật `tableApi.js` & `useCoreTable.js`**
  - `Modules/Core/resources/js/services/tableApi.js`: thêm `runBulkAction(scope, payload)`.
  - `Modules/Core/resources/js/composables/useCoreTable.js`:
    - State: `selectedIds`, `bulkActions`, `bulkRunning`.
    - Helper: `clearSelection()`, `executeBulkAction(action, payload)`.
    - Đọc `bulk_actions` khi fetch schema từ `GET /v1/admin/core/tables/{scope}`.
    - Tự gọi `clearSelection()` khi đổi bộ lọc hoặc trang.

- [ ] **T6. Tạo `CoreBulkConfirmDialog.vue` & tích hợp vào `CoreTableToolbar.vue`**
  - `Modules/Core/resources/js/components/CoreBulkConfirmDialog.vue` (chuẩn `AppDialogLayout`):
    - Hiển thị tiêu đề, cảnh báo, số lượng bản ghi đang chọn.
    - Render field động theo `action.fields` (bắt đầu từ `select` / `text`).
  - `Modules/Core/resources/js/components/CoreTableToolbar.vue`:
    - Khi `selectedIds.length > 0`, hiện thanh bulk gọn (`Đã chọn N dòng` • các nút action • `Bỏ chọn`).
    - `mode === 'server'` → mở `CoreBulkConfirmDialog` (hoặc thực thi trực tiếp nếu `confirm === null`).
    - `mode === 'client'` → emit `@bulk-client-action(action, selectedIds)`.
    - Hiển thị kết quả partial success rõ ràng (VD: snackbar warning kèm số dòng bỏ qua / lý do).

---

### Giai đoạn 3 — Triển khai mẫu trên 2 module chính

- [ ] **T7. Module `Order`**
  - `Modules/Order/app/BulkActions/DeleteOrdersBulkAction.php` (`mode: 'server'`, quyền `order.manage`, chỉ xóa đơn đủ điều kiện, báo rõ lý do đơn bị bỏ qua).
  - `Modules/Order/app/BulkActions/PrintOrdersBulkAction.php` (`mode: 'client'`, mở trang in hàng loạt cho các đơn đã chọn).
  - Đăng ký trong `Modules/Order/app/Register/RegisterCore.php`.
  - Gắn `show-select` + `v-model="selectedIds"` vào `VDataTableServer` trong `Modules/Order/resources/js/views/OrderList.vue`.

- [ ] **T8. Module `Product`**
  - `Modules/Product/app/BulkActions/UpdateProductStatusBulkAction.php` (`mode: 'server'`, field chọn `active` | `draft` | `inactive`).
  - `Modules/Product/app/BulkActions/DeleteProductsBulkAction.php` (`mode: 'server'`).
  - Đăng ký trong `Modules/Product/app/Register/RegisterCore.php`.
  - Gắn `show-select` + `v-model="selectedIds"` vào `Modules/Product/resources/js/views/ProductList.vue`.

---

### Giai đoạn 4 — Kiểm thử & Mở rộng

- [ ] **T9. Kiểm thử, ESLint & Build**
  - Feature test cho `CoreBulkActionController`:
    - `403` khi thiếu quyền
    - `404` khi sai `scope` hoặc `action`
    - `422` khi danh sách rỗng / trùng ID / vượt `100` ID / gọi action `mode: 'client'`
    - `200` với kết quả *partial success*
  - Feature test cho bulk actions của `Order` & `Product`.
  - Chạy `eslint` trên các file Vue/JS đã chỉnh và `npm run build`.

- [ ] **T10. Mở rộng đợt sau sang các module còn lại**
  - `Customer` (Xóa / Bật-tắt trạng thái).
  - `Taxonomy` Categories & Tags (Xóa hàng loạt).
  - `Payment` / `Shipping` (action đặc thù nếu cần).
  - `Inventory` (gắn nút mở `InventoryBulkImportDialog.vue` hiện có vào action `mode: 'client'`).
  - `ProductService` / `CustomerStock`.

---

## 5. Điểm cần lưu ý khi bắt tay làm

- Luôn đăng ký `BulkActionRegistryContract` trong `RegisterCore::register()` kèm guard `if ($app->bound(BulkActionRegistryContract::class))` giống `TableSchemaRegistryContract`.
- Không bọc toàn bộ batch trong 1 transaction duy nhất khi dùng *partial success* — mỗi bản ghi lỗi phải được catch riêng và ghi vào `errors[]` mà không rollback các bản ghi hợp lệ khác.
- Với các thao tác ảnh hưởng tồn kho / thanh toán / giao vận, luôn đi qua service nghiệp vụ của module đó thay vì `Model::whereIn(...)->delete()` / `->update()` trực tiếp.
- Với `mode: 'client'` ở `Inventory`, có thể tái sử dụng trực tiếp [InventoryBulkImportDialog.vue](../Modules/Inventory/resources/js/components/dialogs/InventoryBulkImportDialog.vue) và API `POST /api/v1/admin/inventory/items/bulk-import` đã có.
