# Module: Settings (`Modules/Settings`)

- **Tầng kiến trúc:** Tầng 0 (Hạt nhân nền tảng)
- **Trách nhiệm chính:** Quản lý toàn bộ cấu hình hệ thống trên nền gói `spatie/laravel-settings` kết hợp `SettingsRegistry` động; cung cấp giao diện Admin nhiều tab, khóa phiên bản `version` (HTTP 409), che secret key và hỗ trợ giá trị mặc định theo `ChannelGroup`.
- **Phụ thuộc vào các module:** `Modules/Core`, `Modules/Identity`.
- **Cung cấp cho các module:** Tất cả các module cần lưu trữ cấu hình có kiểu (`typed settings`).

---

## 1. Cấu Trúc File & Thư Mục

```text
Modules/Settings/
├── app/
│   ├── Contracts/
│   │   └── ModularSettingsContract.php
│   ├── Http/
│   │   ├── Controllers/
│   │   │   └── SettingsController.php
│   │   └── Requests/
│   │       └── UpdateSettingsRequest.php
│   ├── Providers/
│   │   └── SettingsServiceProvider.php
│   ├── Registries/
│   │   └── SettingsRegistry.php
│   ├── Services/
│   │   └── ModularSettingsService.php
│   └── Settings/
│       ├── GeneralSettings.php
│       ├── MailSettings.php
│       └── SecuritySettings.php
└── routes/
    └── api.php
```

---

## 2. Hợp Đồng `ModularSettingsContract`

Mọi class cấu hình của các module khác đều implement contract này:

```php
namespace Modules\Settings\Contracts;

interface ModularSettingsContract
{
    public static function group(): string;
    public static function defaults(): array;
    public static function validationRules(): array;
    public static function secretProperties(): array; // Các trường sẽ bị che thành *_configured = true
    public static function permission(): string;
}
```

---

## 3. Các Luồng Xử Lý Chính

### 3.1. Luồng Đăng Ký Cấu Hình Từ Các Module
Trong `ModuleServiceProvider::boot()` của từng module:
```php
$settingsRegistry->register(AiSettings::class);
$settingsRegistry->register(MediaSettings::class);
$settingsRegistry->register(SeoSettings::class);
$settingsRegistry->register(YoutubeSettings::class);
```
Trang Admin Settings tự động sinh các tab tương ứng dựa trên danh sách class đã đăng ký.

### 3.2. Luồng Kiểm Tra Khóa Phiên Bản (Optimistic Concurrency Lock)
```mermaid
sequenceDiagram
    actor Admin as Quản trị viên
    participant API as SettingsController
    participant Service as ModularSettingsService
    participant DB as Bảng settings (Spatie)

    Admin->>API: PUT /api/v1/admin/settings/{group} (payload kèm expected_version = 3)
    API->>Service: update($group, $payload, $expectedVersion)
    Service->>DB: Mở Transaction + lockForUpdate()
    alt Version hiện tại != expected_version
        Service-->>Admin: Trả về HTTP 409 Conflict ("Cấu hình đã bị người khác sửa trước")
    else Khớp version
        Service->>DB: Lưu payload mới, tăng version lên 4
        Service->>Service: Xóa cache request
        Service-->>Admin: BaseResponse::success(version: 4)
    end
```

### 3.3. Đường dẫn trang quản trị (`site.admin_path`)
- Đổi ở **Cài đặt → Thông tin chung → Đường dẫn quản trị**. Mặc định `admin`, có hiệu lực ngay sau khi lưu. Địa chỉ cũ trả 404.
- **Trong code luôn viết `/admin/...`.** Chỉ hai nơi đổi địa chỉ: middleware toàn cục `ResolveAdminPath` (trước khi tìm route, nên không phụ thuộc `route:cache`) và `resources/js/plugins/1.router/adminPath.js` (thanh địa chỉ trình duyệt).
- PHP trả link quản trị cho người dùng, ví dụ sau khi kết nối OAuth, phải đi qua `AdminPathResolver::external('/admin/...')`.
- API giữ nguyên `/api/v1/admin/...`. Giá trị này không có trong API công khai và AI không đọc được.
- Thêm trang public mới thì thêm tên vào `AdminPathResolver::RESERVED` nếu route chưa có sẵn.
- Quên đường dẫn: `php artisan settings:admin-path` để xem, thêm `--reset` để về `/admin`.
