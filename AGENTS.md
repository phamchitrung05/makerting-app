# AGENTS.md — Quy ước cho AI viết code trong `makerting-app`

Đọc hết file này trước khi sửa code. Khi tài liệu và code mâu thuẫn, tin code và báo lại chỗ lệch.

## 1. Dự án

Hệ thống nội bộ cho xưởng in: chat bán hàng đa kênh có AI, đơn hàng, kho, giao hàng, thu tiền, bình file in và tạo thiết kế bằng AI.

- **Backend:** PHP 8.3, Laravel 12, `nwidart/laravel-modules`. Code nghiệp vụ nằm trong `Modules/<Tên>/app/`, không đặt trong `app/` ở gốc.
- **Frontend:** Vue 3 `<script setup>`, JavaScript (không TypeScript), Vuetify 3 / Vuexy, Pinia.
- **Service phụ:** `services/python-engine` (FastAPI) và `services/zca-bridge` (Node, Zalo cá nhân).
- **CSDL:** local và test dùng SQLite, production dùng MySQL. Migration và query phải chạy được trên cả hai.

## 2. Vai trò

| Vai trò | Ai | Việc |
| :--- | :--- | :--- |
| Điều phối, review | Claude | Viết đề bài, chạy test, đọc diff, trả lại nếu chưa đạt |
| Viết code | Gemini | Viết code và test đúng phạm vi đề bài |
| Duyệt | Chủ dự án | Quyết định commit và gộp |

Chọn model Gemini theo độ khó:

| Model | Sức mạnh | Dùng cho |
| :--- | :--- | :--- |
| Carbon | Mạnh nhất, tốn token nhất | Việc khó: kiến trúc, logic nhiều bước, lỗi khó |
| Neon | Thứ hai, ít tốn hơn | Việc vừa: service, API, màn hình thông thường |
| Helium | Thứ ba, tiết kiệm | Việc nhỏ, lặp đi lặp lại |

## 3. Quy tắc khi nhận task

**Phải làm**
- Đọc đề bài, rồi đọc các file đề bài nêu trước khi viết. Người điều phối đã tra sẵn cấu trúc và nơi gọi; chỉ đọc thêm khi đề bài lệch với code hoặc thiếu thông tin, và ghi lại trong báo cáo.
- Chỉ sửa file trong phạm vi đề bài. Cần sửa thêm file khác thì nêu lý do trong báo cáo.
- Tái dùng service, contract, component sẵn có trước khi tạo mới.
- Giữ nguyên chữ ký hàm public và API đang dùng, trừ khi đề bài yêu cầu đổi.
- Viết test cho hành vi mới, gồm cả trường hợp lỗi.

**Không được làm**
- Không commit, push, đổi nhánh, chạy migration hay cài thêm package.
- Không đọc, sửa hoặc in ra `.env`, token, mật khẩu, dữ liệu khách thật.
- Không sửa hoặc xóa test chỉ để test đạt.
- Không sửa migration đã có trong git; hãy tạo migration mới.
- Không sửa tay file tự sinh: `auto-imports.d.ts`, `components.d.ts`, `typed-router.d.ts`, `.eslintrc-auto-import.json`.
- Không tái cấu trúc hay định dạng lại code ngoài phạm vi.
- Không nói "test đã đạt" nếu chưa chạy.

**Báo cáo khi xong:** file đã sửa, cách làm, phần chưa làm hoặc chưa chắc, và test nào cần chạy.

## 4. Kiến trúc

- **Phụ thuộc một chiều:** module tầng trên gọi tầng dưới, không gọi ngược và không tạo vòng.
- **Tầng dưới cần tầng trên:** dùng `Registries/` ở module nhận, `Register/` ở module đăng ký (kích hoạt khi `boot()`), hoặc Event.
- **Giữa các module:** truyền ID hoặc DTO `readonly`, gọi qua `Contracts/`. Code cũ có chỗ import thẳng Model của module khác; không nhân rộng cách đó.
- **AI:** mọi lệnh gọi model đi qua `CoreAi` (`CoreAiGatewayContract`, `CoreAiEmbeddingContract`) hoặc `AiAgentStudio` (`AgentStudioRunner`). Không gọi thẳng API nhà cung cấp.
- **Python:** gọi qua `PythonEngineClientContract` của `Core`.
- **File media:** đọc qua service của `Media`, không tự ghép `storage_path()`.
- **Slug, danh mục, ảnh, SEO:** dùng trait có sẵn (`HasSlug`, `HasTaxonomy`, `HasThumbnail`, `HasSeoMeta`...), không tự thêm cột riêng.

## 5. Backend

Luồng chuẩn: `Route → Middleware → FormRequest → Controller → Action/Service → Model → Resource + BaseResponse`

- Controller dưới 350 dòng, chỉ điều phối. Service và Driver dưới 450 dòng; dài hơn thì tách class vào `Services/<SubDomain>/`.
- Đường dẫn API: `/api/v1/admin/<module-kebab>/...`, có `auth:sanctum` và `permission:...`.
- Mọi response dùng `BaseResponse`; bảng dữ liệu dùng `BaseResponse::dataTable()`.
- Việc nặng (AI, xuất file, gọi dịch vụ ngoài lâu) chạy trong Job, trả `202` và theo dõi qua `TaskCenter`.
- Ghi nhiều bảng thì dùng `DB::transaction`; Job phụ thuộc dữ liệu đó phải dispatch sau commit.
- Migration có `down()` và index cần thiết. Không tạo khóa ngoại chéo module cho liên kết lỏng.
- Tên file: `<Domain>Controller`, `<HànhĐộng><Domain>Request`, `<Domain>Service`, `<Động từ><ĐốiTượng>Job`, `<Tên>Dto`, `<Tên>Contract`.

## 6. Frontend

- `pages/` chỉ khai báo route và ghép màn hình (dưới 120 dòng); `views/` là màn hình chính; `components/` nhận props và emit.
- Dialog đặt trong `components/dialogs/*Dialog.vue` và dùng `AppDialogLayout`. Tab đặt trong `components/tabs/*Tab.vue`.
- Gọi API trong `services/<domain>Api.js` qua `$api`, không gọi trong template.
- State dùng chung từ 2 vùng trở lên đặt trong Pinia. Không tạo `ref()` sao chép state của store.
- Store: file `visualStyle.js` → `useVisualStyleStore` → `defineStore('visualStyle')`.
- Tên component, composable, store phải có tiền tố module vì auto-import quét phẳng toàn dự án.
- Dùng `AppTextField`, `AppSelect`, `AppTextarea`...; icon chỉ dùng `tabler-*`.
- Không viết `font-size` inline, không dùng màu hex cứng. Dùng `me-*`/`ms-*`, không dùng `mr-*`/`ml-*`.
- Chữ hiển thị trên giao diện viết bằng tiếng Việt.

## 7. Comment tiếng Việt (bắt buộc)

- Mỗi class PHP và mỗi method có block comment ngay phía trên.
- Mỗi file `.vue` tạo mới hoặc chỉnh sửa có block comment đầu file; hàm nghiệp vụ trong JS cũng cần.
- Đổi hành vi thì cập nhật comment trong cùng lần sửa.

```php
/**
 * =====================================================================
 * CHỨC NĂNG: <một câu nói rõ method làm gì>
 * =====================================================================
 * INPUT : <tham số>
 * OUTPUT: <giá trị trả về>
 * SIDE EFFECT: <ghi DB, dispatch job, gọi API...>
 * EXCEPTION/TRANSACTION: <nếu có>
 * =====================================================================
 */
```

Block đầu class dùng `CHỨC NĂNG FILE:` và thêm mục `CÁC HÀM/METHOD TRONG FILE`. Method đơn giản có thể viết ngắn hơn.

## 8. Kiểm tra (người điều phối chạy)

```powershell
php artisan test Modules/<Tên>/tests
npx eslint -c .eslintrc.cjs <các file đã sửa>
npm run build
```

- Python: chạy `.venv\Scripts\pytest` trong `services/python-engine`.
- Test PHP chạy trên SQLite `:memory:`. Giả lập AI và HTTP ngoài, không gọi thật.

## 9. Tài liệu chi tiết

Đọc khi task đụng tới phần tương ứng:

| Chủ đề | File |
| :--- | :--- |
| Phân tầng, queue | `docs/architecture/ARCHITECTURE.md` |
| Thư mục và tên file backend | `docs/architecture/BACKEND_FOLDER_NAMING_STANDARD.md` |
| Thư mục và tên file frontend | `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md` |
| Giao diện, dialog, mẫu comment đầy đủ | `docs/architecture/VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md` |
| Python engine | `docs/architecture/PYTHON_ENGINE_GUIDE.md` |
| Từng module | `docs/modules/` (một số file đã cũ hơn code, như `10-visual-style.md` và `16-omni-inbox.md`) |
