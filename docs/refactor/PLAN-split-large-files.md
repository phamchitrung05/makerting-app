# Kế Hoạch Phân Tách Các File Lớn Thành Component & Module Nhỏ Chuẩn Kiến Trúc

- **Mã tài liệu:** `REFACTOR-SPLIT-LARGE-FILES`
- **Ngày lập:** 09/12/2026
- **Phạm vi:** Toàn bộ `Modules/*` (Frontend Vue 3 / Vuexy & Backend Laravel 12)
- **Tài liệu chuẩn tham chiếu:**
  - [ARCHITECTURE.md](../architecture/ARCHITECTURE.md)
  - [VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md](../architecture/VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md)
  - [FRONTEND_FOLDER_NAMING_STANDARD.md](../architecture/FRONTEND_FOLDER_NAMING_STANDARD.md)
  - [BACKEND_FOLDER_NAMING_STANDARD.md](../architecture/BACKEND_FOLDER_NAMING_STANDARD.md)
  - [vite.config.js](../../vite.config.js)

---

## 1. Mục tiêu & Nguyên tắc Cốt lõi

Hệ thống hiện có một số file giao diện (`.vue`) và service/controller (`.php`) đã phình từ **700 đến 2.155 dòng** do gộp nhiều tab, dialog con, form, polling job và logic xử lý vào cùng một file. Kế hoạch này nhằm:

1. **Đưa các file điều phối về ngưỡng an toàn:**
   - **Frontend Vue:** `pages/` `< 150` dòng; `views/` & `components/` `< 400–500` dòng; `composables/` `< 300` dòng.
   - **Backend PHP:** Controller `< 350` dòng; Service/Driver `< 450` dòng.
2. **Bảo toàn 100% hành vi hiện có (Zero Regression):** Tách thuần cấu trúc, giữ nguyên API contract (`BaseResponse`), route name, Pinia store contract và giao diện Light/Dark mode.
3. **Thực hiện cuốn chiếu theo từng đợt (Incremental):** Không đập đi làm lại hàng loạt. Ưu tiên tách các file **lớn nhất / hay sửa nhất** trước (`Media`, `Settings`, `OmniInbox`), hoặc áp dụng nguyên tắc **"đụng tới đâu, tách gọn tới đó"**.
4. **Hợp chuẩn Auto-Import của `vite.config.js`:** Tránh xung đột tên khi tách nhiều component/composable con ở các module khác nhau.

---

## 2. Kiểm kê Hiện trạng (Baseline ngày 09/12/2026)

### 2.1. Frontend Vue / JS (`>= 700` dòng)

| Mức độ | Dòng | File | Trách nhiệm đang ôm |
| :--- | ---: | :--- | :--- |
| **P0** | 2.155 | `Modules/Settings/resources/js/components/tabs/AiModelsTab.vue` | 8 tab (`overview`, `providers`, `models`, `prompts`, `writing-styles`, `image-styles`, `content-gen`, `advanced`) + lọc model + dialog form |
| **P0** | 1.849 | `Modules/Media/resources/js/components/AiGenerateImageDialog.vue` | Form prompt, upload ảnh tham chiếu, chọn model/tỷ lệ/style, polling job, grid/preview kết quả, lưu asset |
| **P0** | 1.775 | `Modules/WritingStyle/resources/js/components/WritingProfileDetailDialog.vue` | Header metadata, Tab `info` (metrics/DNA/anchors/evidence) + Tab `lab` test thử văn phong |
| **P0** | 1.670 | `Modules/Media/resources/js/views/MediaDetailSidebar.vue` | Preview asset, Tab `info` (form edit/folder/visibility/alt/desc), Tab `prompt` (AI metadata), actions xóa/chia sẻ |
| **P0** | 1.381 | `Modules/Media/resources/js/pages/index.vue` | Page route lại ôm luôn toolbar, lưới grid, bảng list, upload banner, bulk action, panel phải *(đã tách cột trái `MediaNavSidebar.vue`)* |
| **P1** | 1.282 | `Modules/WritingStyle/resources/js/components/WritingProfileEditor.vue` | Form metadata + 3 tab nạp mẫu (`paste`, `url`, `file`) + dialog trích xuất/preview |
| **P1** | 1.208 | `Modules/OmniInbox/resources/js/components/chat/OmniChatContextSidebar.vue` | Tab `info` (khách hàng, status, notes/history/tasks) + Tab `media` (3 nhóm ảnh đa hình) + Dialog tạo mockup nhanh |
| **P1** | 1.185 | `Modules/VisualStyle/resources/js/components/VisualStyleDetailDialog.vue` | Tab `info` (5 vùng DNA + prompt 7 lớp) + Tab `lab` sinh ảnh thử |
| **P1** | 1.130 | `Modules/TaskCenter/resources/js/components/TaskRunDetailDialog.vue` | Header trạng thái + timeline step + payload/log inspector + polling |
| **P1** | 1.055 | `Modules/WritingStyle/resources/js/components/WritingProfileResultCard.vue` | Tab `overview` + render các section DNA động từ blueprint + Tab `evidence` |
| **P1** | 1.045 | `Modules/VisualStyle/resources/js/views/VisualStyleEdit.vue` | Form chỉnh sửa + slug + phân tích/preview trùng lặp nhiều với `VisualStyleCreate.vue` |
| **P2** | 932 | `Modules/Media/resources/js/components/MediaPickerDialog.vue` | Tab chọn thư viện + Tab upload + Tab sinh AI + pane xem chi tiết |
| **P2** | 879 | `Modules/VisualStyle/resources/js/views/VisualStyleList.vue` | Bộ lọc, bảng/card danh sách, dialog xóa/preview |
| **P2** | 875 | `Modules/VisualStyle/resources/js/views/VisualStyleCreate.vue` | Form tạo mới trùng phần lớn cấu trúc với `VisualStyleEdit.vue` |
| **P2** | 866 | `Modules/OmniInbox/resources/js/components/chat/OmniChatConversation.vue` | Header hội thoại, danh sách tin nhắn + đính kèm, khung soạn tin + menu AI |
| **P2** | 855 | `Modules/OmniInbox/resources/js/views/OmniChatWorkspace.vue` | Điều phối 3 cột chat, đồng bộ drawer/responsive, action hội thoại |
| **P2** | 725 | `Modules/WritingStyle/resources/js/views/WritingProfileList.vue` | Bộ lọc, danh sách profile, dialog xác nhận xóa |

### 2.2. Backend PHP (`>= 700` dòng, không tính Test/Config)

| Mức độ | Baseline → Thực tế | File | Trách nhiệm đang ôm |
| :--- | ---: | :--- | :--- |
| **P2** | 866 → **1.008** | `Modules/Media/app/Services/GoogleDriveStorageService.php` | Auth JWT/OAuth2 + resolve folder + upload multipart/resumable + download/stream + sync batch |
| **P2** | 853 → **974** | `Modules/Media/app/Http/Controllers/MediaAssetController.php` | CRUD asset + query/stats/folders/bulk + HTTP Byte-Range stream/share/drive + polymorphic slots/usages |
| **P3** | 753 → **879** | `Modules/WritingStyle/app/Services/DnaBlueprintService.php` | Đọc config/overlay + build JSON schema/guide + hydrate/normalize + validate từng field |
| **P3** | 775 → **870** | `Modules/OmniInbox/app/Drivers/ZaloOaDriver.php` | OAuth PKCE + verify/parse webhook + extract attachments + reply window + gửi tin CS/media |
| **P3** | **702** *(mới chạm ngưỡng)* | `Modules/OmniInbox/app/Drivers/FacebookMessengerDriver.php` | Verify/parse messaging event + Graph API profile/conversations + reply window + gửi tin/sticker |

> **Lưu ý:** Các file Test (`MediaAiImageTest.php` 1.148 dòng, `MediaHttpTest.php` 721 dòng...) và Config tĩnh (`dna_blueprint.php` 723 dòng) **không cần tách** theo tiêu chí dòng code.

---

## 3. Chuẩn Kiến trúc Dự án Khi Tách (Bắt buộc Tuân thủ)

### 3.1. Phân lớp thư mục trong từng `Modules/<Module>/resources/js/`

Dựa theo [VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md](../architecture/VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md) và cấu hình `pick(...)` trong [vite.config.js](../../vite.config.js):

1. **`pages/`** *(Composition Surface — 50–150 dòng)*: Chỉ khai báo `definePage(...)`, đọc `route.params/query`, gọi Store/View chính, không chứa template phức tạp hay form/table dài.
2. **`views/`** *(Screen / Workspace Shell — 200–450 dòng)*: Bố cục màn hình lớn (3-cột workspace, trang list/create/edit), gắn kết các `components/` con và composable/store.
3. **`components/<nhóm>/`** *(UI Presentation — 100–400 dòng)*:
   - Tách theo **vùng giao diện** (Sidebar, Toolbar, Grid, Table, Preview) hoặc **theo từng Tab / Dialog con**.
   - Dialog mới phải ưu tiên dùng `AppDialogLayout` (3 vùng header / scroll body / footer).
   - Giao tiếp qua `props` + `emits` (hoặc `defineModel`) tường minh; không gọi `$api` trực tiếp trong `<template>`.
4. **`composables/`** *(Stateful Logic — 100–300 dòng)*: Chứa reactive state, `computed`, `watch`, polling interval, form submit/validation dùng lại được giữa các component/view cùng module.
5. **`utils/`** *(Pure Helpers)*: Các hàm format ngày/dung lượng, ánh xạ badge/label, chuẩn hóa dữ liệu không có side-effect UI.
6. **`stores/` & `services/`**: Pinia store giữ shared state của module; `services/*Api.js` bọc toàn bộ endpoint HTTP và unwrap response envelope.

### 3.2. Quy tắc đặt tên để KHÔNG xung đột Auto-Import (`vite.config.js`)

Trong [vite.config.js](../../vite.config.js), `unplugin-vue-components` quét phẳng toàn bộ `Modules/*/resources/js/components` và `views`, còn `unplugin-auto-import` quét toàn bộ `composables/`, `utils/`, `stores/`:

- **Component (`.vue`):** Bắt buộc dùng **PascalCase có tiền tố tên module/ngữ cảnh**.
  - ✅ Đúng: `AiModelsOverviewTab.vue`, `MediaLibraryGrid.vue`, `OmniChatMediaTab.vue`, `WritingProfileLabTab.vue`
  - ❌ Sai: `OverviewTab.vue`, `Grid.vue`, `MediaTab.vue`, `LabTab.vue` *(sẽ đụng nhau trong `components.d.ts`)*
- **Composable / Helper (`.js`):** Bắt buộc export tên hàm có **tiền tố domain**.
  - ✅ Đúng: `useMediaLibraryBrowser.js`, `useAiImageGenerationJob.js`, `useOmniChatContextMedia.js`
  - ❌ Sai: `useList.js`, `useForm.js`, `useUpload.js`

### 3.3. Quy tắc Comment & Backend

- **Vue SFC & JS mới/đã sửa:** Bắt buộc có header block comment tiếng Việt (`CHỨC NĂNG FILE`, `CÁC HÀM/COMPUTED/WATCHER`, `INPUT/OUTPUT`) và JSDoc ngắn cho hàm nghiệp vụ theo mục 7.4 của `VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md`.
- **Backend PHP:** Controller chỉ nhận `FormRequest`, ủy quyền sang `Actions/` hoặc `Services/` và trả `BaseResponse`. Khi tách Service/Driver thành các class phụ trợ (Auth, Uploader, WebhookParser, SchemaBuilder), giữ nguyên chữ ký public của class gốc (hoặc inject các class phụ qua constructor) để mọi nơi gọi hiện tại và bộ Test không bị ảnh hưởng.

---

## 4. Lộ trình Phân tách Chi tiết (5 Phases)

### Phase 1 — Hoàn thiện `Modules/Media` *(Ưu tiên cao — tiếp nối `MediaNavSidebar.vue`)*

> **Tham chiếu pilot đã hoàn tất:** [MediaNavSidebar.vue](../../Modules/Media/resources/js/views/MediaNavSidebar.vue)

1. **`Modules/Media/resources/js/pages/index.vue` (1.381 → ~80–120 dòng)**
   - Chuyển phần khung 3 cột sang `views/MediaLibraryWorkspace.vue`.
   - Tách cột giữa & trạng thái upload/bulk thành các component trong `components/library/`:
     - `MediaLibraryToolbar.vue` (search, bộ lọc loại/nguồn, nút upload, tạo thư mục, AI image, chuyển Grid/List)
     - `MediaUploadProgressBar.vue` (danh sách file đang upload / thanh tiến trình)
     - `MediaBulkActionBar.vue` (chọn tất cả, di chuyển thư mục, xóa/khôi phục hàng loạt)
     - `MediaLibraryGrid.vue` & `MediaLibraryListTable.vue` (hiển thị item dạng lưới và dạng bảng + pagination)
   - Tách state lọc, chọn nhiều, phân trang, upload queue sang `composables/useMediaLibraryBrowser.js`.
2. **`Modules/Media/resources/js/views/MediaDetailSidebar.vue` (1.670 → ~250–350 dòng)**
   - Tách thành `components/detail/`:
     - `MediaDetailPreviewCard.vue` (hiển thị ảnh/video/audio/document + badge kích thước/dung lượng + nút tải/copy URL)
     - `MediaDetailInfoTab.vue` (form sửa `title`, `folder`, `visibility`, `alt_text`, `description` + validate)
     - `MediaDetailPromptTab.vue` (hiển thị & sao chép prompt, negative prompt, model, aspect ratio, style preset)
   - Tách logic form & đồng bộ asset sang `composables/useMediaDetailEditor.js`.
3. **`Modules/Media/resources/js/components/AiGenerateImageDialog.vue` (1.849 → ~250–300 dòng)**
   - Tách thành `components/ai-generate/`:
     - `AiImagePromptForm.vue` (prompt, nút gợi ý AI, drag-drop ảnh tham chiếu, tỷ lệ khung, phong cách, số lượng batch, chọn model)
     - `AiImageResultGallery.vue` (khung chờ/progress job, chế độ xem grid/single, chọn ảnh để lưu)
   - Tách toàn bộ logic polling (`POLL_INTERVAL_MS`, `MAX_POLL_ATTEMPTS`), gợi ý prompt, upload ảnh tham chiếu và save asset sang `composables/useAiImageGenerator.js`.
4. **`Modules/Media/resources/js/components/MediaPickerDialog.vue` (932 → ~250–300 dòng)**
   - Tách phần bên trong 3 tab sang `components/picker/`:
     - `MediaPickerLibraryTab.vue`
     - `MediaPickerUploadTab.vue`
     - `MediaPickerDetailPane.vue` (tái sử dụng `utils/mediaFormat.js`).

---

### Phase 2 — `Modules/Settings` (`AiModelsTab.vue` — 2.155 dòng)

Mục tiêu đưa `AiModelsTab.vue` từ 2.155 dòng về **~200–250 dòng** đóng vai trò khung tab ngang (`VTabs` + `VWindow`) + chuyển dữ liệu/lọc model sang composable:

- **Composable:** `Modules/Settings/resources/js/composables/useAiModelsConfig.js`
  - Quản lý `activeProviders`, `selectedProvider`, `buildOptionsByCaps`, `textModelOptions`, `imageModelOptions`, `videoModelOptions`, `defaults`, `applyAiSettings`, `staleDefaultLabels`, `syncingAll`.
- **Sub-components tại `Modules/Settings/resources/js/components/tabs/ai-models/`:**
  1. `AiModelsOverviewSection.vue` (KPIs, quick test ping/tools, cấu hình model mặc định Text/Image/Video)
  2. `AiModelsProvidersSection.vue` (danh sách provider, status dot, test kết nối, key rotation summary)
  3. `AiModelsCatalogSection.vue` (bảng/danh sách models theo provider, capabilities, bật/tắt, ping từng model)
  4. `AiModelsPromptsSection.vue` (cấu hình prompt mặc định)
  5. `AiModelsStyleDefaultsSection.vue` (gom 2 tab `writing-styles` và `image-styles` hoặc tách thành 2 file `AiModelsWritingDefaultsSection.vue` & `AiModelsImageDefaultsSection.vue`)
  6. `AiModelsContentAndAdvancedSection.vue` (tab `content-gen` & `advanced`)
- **Dialog riêng tại `components/dialogs/`:**
  - `AiProviderEditorDialog.vue` (tách `<VDialog>` ở cuối `AiModelsTab.vue` ra ngoài).

---

### Phase 3 — `Modules/WritingStyle` & `Modules/VisualStyle`

#### 3.1. `Modules/WritingStyle`
1. **`WritingProfileDetailDialog.vue` (1.775 → ~250–300 dòng):**
   - Tách thành `components/detail/`:
     - `WritingProfileDetailHeader.vue` (title, subtitle, status/action buttons)
     - `WritingProfileInfoTab.vue` (metrics cards, body progression, style anchors, blueprint sections summary)
     - `WritingProfileLabTab.vue` (chạy thử nghiệm sinh bài theo profile, hiển thị kết quả & chi phí)
   - Dùng `composables/useWritingProfileLab.js` cho state/API chạy lab.
2. **`WritingProfileEditor.vue` (1.282 → ~300 dòng):**
   - Tách phần metadata form (`WritingProfileMetaFields.vue`) và cụm 3 tab nguồn mẫu `paste`/`url`/`file` (`WritingProfileSampleTabs.vue`).
   - Tách `<VDialog>` cuối file thành `WritingSamplePreviewDialog.vue`.
3. **`WritingProfileResultCard.vue` (1.055 → ~220–280 dòng):**
   - Tách `WritingResultOverviewTab.vue`, `WritingResultSectionsTab.vue`, `WritingResultEvidenceTab.vue`.
4. **`WritingProfileList.vue` (725 → ~350–450 dòng):**
   - Tách `<VDialog>` xóa/xác nhận và thanh filter sang component con khi tiếp tục mở rộng danh sách.

#### 3.2. `Modules/VisualStyle`
1. **Giảm trùng lặp giữa `VisualStyleCreate.vue` (875) và `VisualStyleEdit.vue` (1.045):**
   - Tách phần form DNA + thông số chung sang `components/VisualStyleFormContent.vue` và `composables/useVisualStyleEditor.js`.
   - `VisualStyleCreate.vue` & `VisualStyleEdit.vue` chỉ giữ luồng khác biệt (khởi tạo trống + phân tích ảnh ban đầu vs load record theo `id` + cập nhật).
2. **`VisualStyleDetailDialog.vue` (1.185 → ~250–300 dòng):**
   - Tách `VisualStyleDetailInfoTab.vue` và `VisualStyleDetailLabTab.vue`.
3. **`VisualStyleList.vue` (879 → ~400 dòng):**
   - Tách `<VDialog>` ở cuối file sang `VisualStyleDeleteDialog.vue` (hoặc dùng dialog xác nhận chung) và `VisualStyleFilterToolbar.vue`.

---

### Phase 4 — `Modules/OmniInbox` & `Modules/TaskCenter`

#### 4.1. `Modules/OmniInbox`
1. **`OmniChatContextSidebar.vue` (1.208 → ~180–220 dòng):**
   - Tách Tab 1: `components/chat/OmniChatContextInfoTab.vue` (thông tin khách hàng, trạng thái, sub-tabs `notes` / `history` / `tasks`).
   - Tách Tab 2: `components/chat/OmniChatContextMediaTab.vue` (3 nhóm Ảnh AI thiết kế / Ảnh đã gửi / Ảnh khách gửi, action gắn ảnh, lưu về Media).
   - Tách `<VDialog>` ở cuối file thành `components/chat/OmniChatMockupDialog.vue`.
   - Tách state upload/attach/save-inbound của Tab Media sang `composables/useOmniChatContextMedia.js`.
2. **`OmniChatConversation.vue` (866 → ~250–300 dòng):**
   - Tách `components/chat/OmniChatConversationHeader.vue` (avatar, trạng thái window 24h, menu thao tác), `OmniChatMessageFeed.vue` (danh sách tin nhắn, đính kèm, nút Lưu Media), và `OmniChatComposerBox.vue` (khung nhập, AI assist menu, chọn Media, gửi tin).
3. **`OmniChatWorkspace.vue` (855 → ~350–450 dòng):**
   - Chuyển phần đồng bộ drawer, điều hướng conversation theo query và lắng nghe sự kiện realtime phụ sang `composables/useOmniChatWorkspace.js`.

#### 4.2. `Modules/TaskCenter`
- **`TaskRunDetailDialog.vue` (1.130 → ~250–300 dòng):**
  - Tách `components/detail/TaskRunOverviewHeader.vue` (tiến độ, chi phí, nút retry/cancel)
  - Tách `components/detail/TaskRunStepsCard.vue` (danh sách step / logs)
  - Tách `components/detail/TaskRunPayloadCard.vue` (input/output JSON viewer)
  - Tách polling sang `composables/useTaskRunDetailPolling.js`.

---

### Phase 5 — Backend PHP Services & Controllers *(theo [BACKEND_FOLDER_NAMING_STANDARD.md](../architecture/BACKEND_FOLDER_NAMING_STANDARD.md))*

> **Mục tiêu định lượng:** Controller `< 350` dòng; Service / Driver `< 450` dòng. Bảo toàn 100% URL route, `BaseResponse` envelope, public method signature, container binding (DI constructor kèm fallback optional để tương thích ngược) và toàn bộ PHPUnit tests.

#### Đợt 5A — `Modules/Media` (`MediaAssetController.php`: 974 → ~220 dòng)
1. **`Modules/Media/app/Http/Requests/MediaAssetBulkMoveRequest.php` *(mới)*:** Tách validation inline khỏi `bulkMoveFolder(Request)` sang FormRequest đúng chuẩn cổng HTTP.
2. **`Modules/Media/app/Services/MediaAssetQueryService.php` *(mới)*:** Tách logic query lọc `index()`, `options()`, tổng hợp cây `folders()`, thống kê dung lượng `stats()`, `applyFolderFilter()`, `loadAssetDetails()`.
3. **`Modules/Media/app/Services/MediaStreamResponder.php` *(mới)*:** Tách toàn bộ `streamMediaFile()`, `parseByteRange()` (`206 Partial Content`), cache headers và luồng `stream` / `shareStream` / `publicDrive` (kể cả fallback Google Drive).
4. **`Modules/Media/app/Http/Controllers/MediaUsageController.php` *(mới)*:** Tách 4 endpoint đa hình (`slots`, `usages`, `attach`, `detach`, `resolveModel`), giữ nguyên URL route trong `Modules/Media/routes/api.php`.
5. **`MediaAssetController.php`:** Chỉ giữ điều phối CRUD mỏng (`index`, `options`, `folders`, `stats`, `bulkMoveFolder`, `show`, `store`, `update`, `destroy`, `restore`, `forceDestroy`, `stream`, `shareLink`, `shareStream`, `publicDrive`) ủy quyền xuống `MediaAssetQueryService`, `MediaStreamResponder`, `UploadMediaAssetAction`.

#### Đợt 5B — `Modules/Media` (`GoogleDriveStorageService.php`: 1.008 → ~360 dòng)
1. **`Modules/Media/app/Services/GoogleDrive/GoogleDriveAuthService.php` *(mới)*:** Tách `getAccessToken()`, `fetchServiceAccountAccessToken()`, `fetchOAuth2AccessToken()`, `base64UrlEncode()`.
2. **`Modules/Media/app/Services/GoogleDrive/GoogleDriveTransferService.php` *(mới)*:** Tách `resolveTargetFolderId()`, `findOrCreateFolder()`, `findExistingAssetFileId()`, `uploadOrUpdateFile()`, `uploadMultipart()`, `uploadResumable()`, `ensurePublicReaderPermission()`, `downloadFile()`, `openDriveReadStream()`, `deleteFile()`, `escapeDriveQueryValue()`.
3. **`GoogleDriveStorageService.php`:** Đóng vai Facade (~360 dòng), giữ nguyên toàn bộ public methods (`testConnection`, `syncMediaAsset`, `syncAllMedia`, `downloadFile`, `openDriveReadStream`, `deleteFile`, `hasLocalMediaFiles`, `deleteLocalMediaFiles`, `resolveConfig`, `shouldAutoSyncMedia`) và delegate xuống 2 service con qua DI constructor tùy chọn.

#### Đợt 5C — `Modules/WritingStyle` (`DnaBlueprintService.php`: 879 → ~330 dòng)
1. **`Modules/WritingStyle/app/Services/Dna/DnaSchemaBuilder.php` *(mới)*:** Tách `buildSchema()`, `buildFieldGuide()`, `buildFieldSchema()`, `buildValueSchema()`, `buildEnumValueSchema()`, `buildObjectListSchema()`, `buildObjectSchema()`, `formatFieldGuideLine()`.
2. **`Modules/WritingStyle/app/Services/Dna/DnaValidatorHydrator.php` *(mới)*:** Tách `emptyDna()`, `hydrate()`, `validate()`, `unwrapValue()`, `fieldState()`, `defaultFieldValue()`, `normalizeFieldValue()`, `normalizeRawInnerValue()`, `normalizeObjectList()`, `validateField()`.
3. **`DnaBlueprintService.php`:** Giữ nguyên các hằng số (`STATE_OBSERVED`, `STATE_INFERRED`, `STATE_UNKNOWN`, `SCOPE_SINGLE`, `SCOPE_CROSS`), cache đọc blueprint + overlay theo `content_type`, `forUi()`, `forAllContentTypes()`, và toàn bộ public API delegate xuống 2 class con (giữ nguyên singleton trong `WritingStyleServiceProvider`).

#### Đợt 5D — `Modules/OmniInbox` (`ZaloOaDriver.php`: 870 → ~400 dòng & `FacebookMessengerDriver.php`: 702 → ~280 dòng)
1. **`ZaloOaDriver.php` (chính):**
   - `Modules/OmniInbox/app/Drivers/Zalo/ZaloOaOAuthClient.php` *(mới)*: Tách `buildOAuthRedirectUrl()`, `exchangeOAuthCode()`, `refreshToken()`, `requestOAuthToken()`, `mapTokenDto()`, PKCE `generateCodeVerifier()` / `encodeCodeChallenge()`, `resolveRedirectUri()`.
   - `Modules/OmniInbox/app/Drivers/Zalo/ZaloOaWebhookParser.php` *(mới)*: Tách `verifyWebhook()`, `parseWebhook()`, `extractZaloAttachments()`, `hasWebhookSecret()`, `resolveWebhookSecret()`.
   - `ZaloOaDriver.php`: Giữ nguyên `implements InboxChannelDriverContract, OAuthCapableDriverContract`, `platform()`, `checkReplyWindow()`, `send()`, `testConnection()`, `fetchSenderProfile()`, và delegate OAuth/Webhook xuống 2 class con.
2. **`FacebookMessengerDriver.php` (bổ sung cho file `>= 700` dòng):**
   - `Modules/OmniInbox/app/Drivers/Facebook/FacebookWebhookParser.php` *(mới)*: Tách `verifyWebhook()`, `parseWebhook()`, `parseMessagingEvent()`, `resolveAppSecret()`.
   - `Modules/OmniInbox/app/Drivers/Facebook/FacebookGraphClient.php` *(mới)*: Tách `testConnection()`, `fetchSenderProfile()`, `fetchNameFromPageConversations()`, `postGraphMessages()`, `graphUrl()`, `resolvePageAccessToken()`.
   - `FacebookMessengerDriver.php`: Giữ nguyên `implements InboxChannelDriverContract`, `platform()`, `checkReplyWindow()`, `send()`, `baseBody()`, `mapButtons()` và delegate Graph/Webhook xuống 2 class con.

---

## 5. Checklist Nghiệm thu Sau Mỗi Đợt Refactor

Mỗi đợt chỉ nên tách **1 file gốc hoặc 1 cặp file liên quan** rồi verify ngay trước khi sang file tiếp theo:

- [ ] **Comment chuẩn:** Mỗi file `.vue`/`.js`/`.php` tạo mới hoặc chỉnh sửa đều có đủ header & method comments theo [VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md](../architecture/VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md#L715-L785).
- [ ] **Không trùng Auto-Import:** Kiểm tra `components.d.ts` và `auto-imports.d.ts` sau build để đảm bảo tên component và composable mới là duy nhất.
- [ ] **ESLint sạch:** Chạy `npx.cmd eslint --fix -c .eslintrc.cjs <danh-sach-file>` đạt exit code `0`.
- [ ] **Vite Build xanh:** Chạy `npm run build` thành công, không báo lỗi missing import hoặc duplicate export.
- [ ] **PHPUnit xanh (nếu chạm Backend):** Chạy `php artisan test Modules/<Module>/tests` toàn bộ test liên quan đều pass.
- [ ] **Kiểm tra giao diện thực tế:** Mở trang tương ứng ở cả **Light** và **Dark** mode, kiểm tra scroll, tab transition, dialog open/close, và console không có lỗi/cảnh báo mới.
