# Plan: `MediaConversionRegistry` — Đăng ký Conversion động cho Module Media

- **Ngày lập:** 28/11/2026
- **Phạm vi:** `Modules/Media` (hạ tầng dùng chung) + tích hợp hiển thị ảnh nét cho `MediaSlotField` và `Modules/VisualStyle`
- **Mục tiêu:**
  1. Thay thế việc hard-code `addMediaConversion()` trong `MediaAsset::registerMediaConversions()` bằng lớp **`MediaConversionRegistry`** (cùng chuẩn Registry với `MediaSlotRegistry`, `TaxonomyRegistry`, `SlugRegistry`).
  2. Cho phép các module nghiệp vụ (`VisualStyle`, `Blog`, `SocialPublisher`, `YoutubeIntelligence`...) tự đăng ký conversion riêng trong `ServiceProvider::boot()` mà không sửa code lõi `Modules/Media`.
  3. Bổ sung preset `preview` (`800×800` WebP) để xử lý dứt điểm lỗi ảnh mờ khi phóng to `thumb` (`320×240`) trong `MediaSlotField` và `VisualDnaCard`.
  4. Chống phình dung lượng & chậm upload nhờ thiết kế 2 tầng (`global` vs `on_slot` + mặc định `queued: true` cho conversion mở rộng).

---

## 1. Vấn đề hiện tại

1. [MediaAsset.php](file:///e:/Web/makerting-app/Modules/Media/app/Models/MediaAsset.php#L272-L293) đang viết cứng 3 conversion (`thumb` `320×240`, `featured` `1200×675`, `og` `1200×630`), tất cả đều chạy `nonQueued()`.
2. [MediaSlotField.vue](file:///e:/Web/makerting-app/Modules/Media/resources/js/components/MediaSlotField.vue#L49-L51) và [VisualStyleCreate.vue](file:///e:/Web/makerting-app/Modules/VisualStyle/resources/js/views/VisualStyleCreate.vue#L253) đang ưu tiên lấy `conversions.thumb` (`320×240`) để hiển thị trong khung lớn (`16:9` / `1:1`), gây vỡ/mờ ảnh.
3. Khi nhiều module cần kích thước ảnh đặc thù khác nhau, nếu sửa trực tiếp `MediaAsset.php` sẽ phá vỡ chiều phụ thuộc một chiều; ngược lại nếu tạo đồng bộ tất cả conversion của mọi module cho mọi ảnh tải lên sẽ làm chậm upload và tốn disk.

---

## 2. Thiết kế kiến trúc (`MediaConversionRegistry`)

### 2.1. Vị trí & API của lớp Registry
- File mới: `Modules/Media/app/Registries/MediaConversionRegistry.php` (bind `singleton` trong `MediaServiceProvider::register()`).
- Cấu trúc 1 định nghĩa conversion:
  ```php
  $conversions->register('preview', [
      'width'       => 800,
      'height'      => 800,
      'fit'         => 'contain',     // 'contain' | 'crop' | 'max'
      'format'      => 'webp',        // 'webp' | 'jpg' | 'png' | null (giữ gốc)
      'quality'     => 82,            // 1..100
      'queued'      => false,         // false = nonQueued (hiện ngay), true = chạy queue
      'collections' => ['library'],   // collection Spatie áp dụng
      'on_slot'     => null,          // null = tạo cho mọi ảnh; string = chỉ tạo khi attach vào slot đó
      'module'      => 'media',       // module sở hữu (phục vụ debug/describe)
  ]);
  ```
- Các phương thức chính:
  - `register(string $name, array $options = []): void`: validate tên (`[a-z0-9_.-]`, 1..60 ký tự), kiểm tra width/height dương, chống ghi đè xung đột ngoài ý muốn (hoặc cho phép `override: true` tường minh).
  - `has(string $name): bool` / `get(string $name): ?array` / `all(): array` / `globalConversions(): array` / `forSlot(string $slot): array`.
  - `applyTo(MediaAsset $asset, ?Media $media = null): void`: duyệt các conversion hợp lệ (khi `mime_type` bắt đầu bằng `image/`), áp `width`/`height`/`fit`/`format`/`quality`/`nonQueued()` lên `$asset->addMediaConversion($name)`.

### 2.2. Bộ Conversion chuẩn toàn hệ thống (Tầng 1 — đăng ký trong `MediaServiceProvider::boot()`)
Đọc tham số mặc định từ `Modules/Media/config/config.php` (`media.conversions`) để dễ chỉnh mà không sửa code:

| Tên | Kích thước | Fit | Định dạng | Chế độ chạy | Mục đích |
| :--- | :--- | :--- | :--- | :--- | :--- |
| `thumb` | `320×240` | `contain` | `webp` | `nonQueued` | Bảng danh sách, ô grid nhỏ trong Media Library & Picker |
| `preview` | `800×800` | `contain` | `webp` | `nonQueued` | Khung `MediaSlotField`, thẻ vuông `VisualDnaCard`, xem nhanh |
| `featured` | `1200×675` | `contain` | `webp` | `nonQueued` *(hoặc `queued` qua config)* | Ảnh đại diện bài viết / banner `16:9` |
| `og` | `1200×630` | `contain` | `webp` | `queued` *(tùy config)* | Ảnh chia sẻ mạng xã hội (Open Graph) |

### 2.3. Conversion đặc thù theo Module (Tầng 2)
- Các module khác đăng ký trong `ServiceProvider::boot()`, ví dụ:
  ```php
  app(MediaConversionRegistry::class)->register('visual_style_card', [
      'width'   => 640,
      'height'  => 640,
      'fit'     => 'crop',
      'format'  => 'webp',
      'quality' => 84,
      'queued'  => true,
      'on_slot' => 'visual_style.reference',
      'module'  => 'visualstyle',
  ]);
  ```
- **Xử lý `on_slot` (tùy chọn chống tạo thừa file):**
  - Khi `on_slot === null`: sinh ngay lúc upload theo cấu hình `queued`/`nonQueued`.
  - Khi `on_slot !== null`: không chạy lúc upload chung; trong `MediaUsageService::attach()` / `sync()`, nếu slot có conversion đăng ký qua `forSlot($slot)` và bản ghi `Media` chưa có conversion đó (`! $media->hasGeneratedConversion($name)`), kích hoạt tạo riêng conversion đó (qua Spatie `FileManipulator::createDerivedFiles($media, $names, onlyMissing: true)` hoặc đẩy job nền).

### 2.4. Tương thích API (`MediaItemDto`)
- [MediaItemDto.php](file:///e:/Web/makerting-app/Modules/Media/app/DTOs/MediaItemDto.php#L67-L71) đã đọc động `$media->getGeneratedConversions()` → **không cần sửa DTO**, mọi conversion mới tự động xuất hiện trong `asset.conversions.<name>`.
- Tùy chọn: bổ sung endpoint nhẹ `GET /api/v1/admin/media/conversions` (hoặc gộp thông tin vào `GET /slots`) nếu UI cần biết danh sách conversion đang hoạt động.

---

## 3. Danh sách Task triển khai

### Task 1 — Tạo `MediaConversionRegistry` & cấu hình mặc định
- [ ] Tạo `Modules/Media/app/Registries/MediaConversionRegistry.php` với đầy đủ comment chuẩn dự án, validate tham số, `register/all/globalConversions/forSlot/applyTo`.
- [ ] Thêm khóa `'conversions'` vào [Modules/Media/config/config.php](file:///e:/Web/makerting-app/Modules/Media/config/config.php) chứa 4 preset chuẩn (`thumb`, `preview`, `featured`, `og`).
- [ ] Bind singleton `MediaConversionRegistry` trong [MediaServiceProvider.php](file:///e:/Web/makerting-app/Modules/Media/app/Providers/MediaServiceProvider.php) (`register()`) và nạp 4 preset chuẩn trong `boot()`.

**DoD:** Unit test kiểm chứng `register()`, validate lỗi tên/kích thước, `globalConversions()`, `forSlot()`.

---

### Task 2 — Nối `MediaAsset` & `MediaUsageService` vào `MediaConversionRegistry`
- [ ] Cập nhật `MediaAsset::registerMediaConversions()` trong [MediaAsset.php](file:///e:/Web/makerting-app/Modules/Media/app/Models/MediaAsset.php#L272-L293) gọi `app(MediaConversionRegistry::class)->applyTo($this, $media)` thay cho code cứng.
- [ ] (Nếu bật cơ chế `on_slot`) Cập nhật `MediaUsageService::attach()` & `sync()` trong [MediaUsageService.php](file:///e:/Web/makerting-app/Modules/Media/app/Services/MediaUsageService.php) để sinh conversion đặc thù còn thiếu khi gắn ảnh vào slot tương ứng.
- [ ] Kiểm tra tương thích ngược: upload ảnh public vẫn tạo đầy đủ `thumb`, `preview`, `featured`, `og` và trả URL trong `MediaAssetResource` (`conversions`).

**DoD:** Feature test upload ảnh sinh đúng các conversion đã đăng ký từ module ngoài (`MediaConversionRegistry::register(...)`), ảnh không phải `image/*` bỏ qua an toàn.

---

### Task 3 — Cập nhật UI hết mờ ảnh (`MediaSlotField` & `VisualStyle`)
- [ ] [MediaSlotField.vue](file:///e:/Web/makerting-app/Modules/Media/resources/js/components/MediaSlotField.vue#L47-L54): đổi `previewUrl` từ `conversions?.thumb || url` sang `conversions?.preview || conversions?.featured || url`.
- [ ] [VisualStyleCreate.vue](file:///e:/Web/makerting-app/Modules/VisualStyle/resources/js/views/VisualStyleCreate.vue) & [VisualStyleResource.php](file:///e:/Web/makerting-app/Modules/VisualStyle/app/Http/Resources/VisualStyleResource.php): ưu tiên `conversions.preview` → `featured` → `url` (giữ `thumb` cho lưới nhỏ nếu cần).

**DoD:** Ảnh chọn từ Media Library hiển thị sắc nét trong cả `MediaSlotField` và `VisualDnaCard`; `eslint` và `npm run build` sạch lỗi.

---

### Task 4 — Tái sinh conversion cho ảnh cũ & kiểm thử toàn diện
- [ ] Viết Unit/Feature test trong `Modules/Media/tests/` kiểm chứng:
  - Đăng ký conversion từ module ngoài qua `MediaConversionRegistry`.
  - Conversion `on_slot` chỉ sinh khi gắn đúng slot.
  - Validate tên trùng / thông số sai.
- [ ] Chạy kiểm thử hồi quy:
  - `php artisan test Modules/Media`
  - `php artisan test Modules/VisualStyle`
  - `npx eslint` + `npm run build`
- [ ] Chạy lệnh tái sinh cho các ảnh đã tải lên trước đó trên môi trường dev/prod:
  ```bash
  php artisan media-library:regenerate --only=preview
  ```

---

## 4. Lưu ý vận hành
- Nếu đặt `queued => true` cho các conversion phụ/lớn, đảm bảo worker đang chạy đúng hàng đợi mặc định (`php artisan queue:work` hoặc `queue:listen`).
- Với `preview` (`800×800` WebP) nên giữ `queued => false` (`nonQueued`) để ngay sau khi người dùng tải ảnh lên từ `MediaPickerDialog`, ảnh xem trước hiển thị sắc nét tức thì mà không phải chờ worker.
