# QUY CHUẨN CẤU TRÚC THƯ MỤC & ĐẶT TÊN FILE FRONTEND MODULES

- **Mã tài liệu:** `FRONTEND-FOLDER-NAMING-STANDARD`
- **Ngày ban hành:** 09/12/2026
- **Phạm vi:** Toàn bộ `Modules/<ModuleName>/resources/js/` (Vue 3 / Vuetify 3 / Pinia / Vite)
- **Tài liệu liên quan:**
  - [ARCHITECTURE.md](ARCHITECTURE.md)
  - [VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md](VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md)
  - [PLAN-split-large-files.md](../refactor/PLAN-split-large-files.md)
  - [vite.config.js](../../vite.config.js)

---

## 1. Mục tiêu & Nguyên tắc nền tảng từ `vite.config.js`

Trong [vite.config.js](../../vite.config.js#L43-L56), hệ thống tự động nạp theo quy ước thư mục thông qua `pick(...)`:
- `pages/` → ánh xạ thành route `/admin/<module-kebab>/...` qua `unplugin-vue-router`.
- `components/` và `views/` → được `unplugin-vue-components` **quét đệ quy phẳng** và khai báo toàn cục trong [components.d.ts](../../components.d.ts).
- `composables/`, `utils/`, `stores/` → được `unplugin-auto-import` **quét đệ quy phẳng** và khai báo toàn cục trong [auto-imports.d.ts](../../auto-imports.d.ts).

Từ cơ chế trên rút ra **2 nguyên tắc bất biến**:
1. **Thư mục dùng để phân loại chức năng & vòng đời code** (giúp dev và AI nhìn cấu trúc là biết ngay file nằm ở đâu làm gì).
2. **Tên file phải có tiền tố Domain/Module và hậu tố đúng vai trò** vì toàn bộ auto-import đều phẳng theo tên file/tên export, không tạo namespace theo thư mục con.

---

## 2. Chức năng từng thư mục & Quy tắc đặt tên file

### 2.1. Bảng quy chuẩn tổng thể cho `Modules/<ModuleName>/resources/js/`

| Thư mục | Chức năng duy nhất | Được phép chứa | Không được chứa | Quy tắc đặt tên file & export |
| :--- | :--- | :--- | :--- | :--- |
| **`pages/`** | Điểm vào Route (Composition Surface) | `definePage(...)`, đọc `route.params/query`, gắn 1 `<*Workspace />` hoặc `<*List/Create/Edit />`. Giới hạn `< 120` dòng. | Logic form, table dài, modal inline, gọi API trực tiếp | Thư mục route `kebab-case`, file `index.vue` hoặc `[id].vue` *(vd: `pages/general/index.vue`)* |
| **`views/`** | Màn hình / Vùng điều phối chính *(Smart Views)* | Workspace 2–3 cột, màn hình `List` / `Create` / `Edit`, Sidebar cấp trang đọc/ghi trực tiếp Pinia Store | Dialog popup rời hoặc helper format thuần | **`PascalCase` + tiền tố Domain + vai trò**: `<Domain>Workspace.vue`, `<Domain>List.vue`, `<Domain>Create.vue`, `<Domain>Edit.vue`, `<Domain>NavSidebar.vue` |
| **`components/`** | Khối UI chia nhỏ / tái sử dụng *(Presentational UI)* | Header, Toolbar, Grid, Table, Card, Field, Panel, ActionBar. Giao tiếp chủ yếu bằng `props` + `emits` | Gọi `$api` trực tiếp trong `<template>`, chứa dialog dài inline | **`PascalCase` + tiền tố Domain**: `<Domain><VaiTrò>.vue` *(vd: `MediaLibraryToolbar.vue`, `AiModelsProvidersPanel.vue`)* |
| **`components/dialogs/`** | **Tất cả Dialog / Modal** | 100% `<VDialog>` tách riêng khỏi page/view/tab (dùng `AppDialogLayout` 3 vùng header/body/footer) | Component không phải dialog | **`PascalCase` + tiền tố Domain + hậu tố `Dialog.vue`**: `<Domain><ChứcNăng>Dialog.vue` *(vd: `AiProviderEditorDialog.vue`, `AiModelCapabilitiesDialog.vue`, `AddAiModelDialog.vue`)* |
| **`components/tabs/`** | **Các Tab chính trong trang đa Tab / Settings** | Từng tab của màn hình đa tab (`SettingsShell`, `AiModelsTab`). Không nhét `<VDialog>` inline vào cuối tab | Dialog popup hoặc mảng data demo dài trăm dòng | **`PascalCase` + hậu tố `Tab.vue`**: `<TênTab>Tab.vue` hoặc `<Domain><TênTab>Tab.vue` *(vd: `AiModelsTab.vue`, `AiModelsOverviewTab.vue`)* |
| **`composables/`** | Hooks logic UI có trạng thái *(Stateful UI Logic)* | `ref`, `computed`, `watch`, debounce, polling job, drag-drop upload queue, `ResizeObserver`, state đóng/mở tab & dialog cục bộ của 1 màn hình | Dữ liệu domain dùng chung toàn app hoặc gọi chéo nhiều module (phải đặt ở `stores/`) | **`use<Domain><ChứcNăng>.js`** *(camelCase bắt đầu bằng `use`)*, export named function trùng tên file *(vd: `useAiModelsTab.js`, `useMediaLibraryUpload.js`)* |
| **`stores/`** | Pinia Store *(Single Source of Truth)* | Shared state nghiệp vụ mà **từ 2 vùng/trang trở lên cùng đọc hoặc sửa**, cache API theo domain, actions gọi `services/*Api.js` | State UI vụn vặt chỉ dùng trong 1 component (như `isDragging`, `expandedFolders`) | File **camelCase**: `<domain>.js` hoặc `<domain><PhạmVi>.js`. Export `use<PascalName>Store = defineStore('<camelName>', ...)` *(vd: `stores/aiConfig.js` → `useAiConfigStore('aiConfig')`)* |
| **`services/`** | Lớp gọi HTTP API thuần | Bọc `$api(...)`, định nghĩa endpoint URL, chuẩn hóa request/response envelope | `ref`, `reactive`, snackbar, logic điều hướng UI | **`<domain>Api.js`**, export `export const <domain>Api = { ... }` *(vd: `coreAiApi.js`, `settingsApi.js`)* |
| **`utils/`** | Hàm thuần không trạng thái *(Pure Helpers)* | Format ngày/tiền/dung lượng, ánh xạ màu/icon/nhãn, dựng cây, chuẩn hóa chuỗi | Import `$api`, Pinia store, `ref`/`watch` | **`<domain><ChủĐề>.js`** *(camelCase)*, export named functions *(vd: `mediaFormat.js`, `aiModelFormat.js`)* |
| **`data/`** | Hằng số & dữ liệu tĩnh / demo | Options dropdown cố định, fallback tĩnh, dữ liệu mẫu UI | Logic xử lý hoặc side effect | **`<domain>StaticData.js`** *(vd: `aiModelsStaticData.js`, `omniChatStaticData.js`)* |
| **`navigation.js`** | Khai báo menu sidebar | `export const order`, `position`, `default [...]` | Component hoặc API call | Bắt buộc tên `navigation.js` ở gốc `resources/js/` |

### 2.2. Quy tắc đặt tên Pinia Store (`stores/`)

Toàn bộ Store trong hệ thống tuân theo **công thức 3 phần đối xứng tuyệt đối**:
1. **Tên file (`stores/`):** `<domainName>.js` *(viết `camelCase`, **không** kèm chữ `use` hay `Store`)*.
2. **Tên hàm export:** `use<DomainName>Store` *(bắt đầu `use`, giữa là `PascalCase` của tên file, kết thúc `Store`)*.
3. **ID của `defineStore(...)`:** `'<domainName>'` *(trùng y hệt tên file)*.

**Tham chiếu 7 Store đang chạy trong hệ thống:**

| Module | Tên file (`stores/`) | Hàm export + ID Pinia |
| :--- | :--- | :--- |
| `CoreAi` | `aiConfig.js` | `export const useAiConfigStore = defineStore('aiConfig', ...)` |
| `Customer` | `customer.js` | `export const useCustomerStore = defineStore('customer', ...)` |
| `Media` | `mediaAsset.js` | `export const useMediaAssetStore = defineStore('mediaAsset', ...)` |
| `OmniInbox` | `omniInbox.js` | `export const useOmniInboxStore = defineStore('omniInbox', ...)` |
| `TaskCenter` | `taskCenter.js` | `export const useTaskCenterStore = defineStore('taskCenter', ...)` |
| `VisualStyle` | `visualStyle.js` | `export const useVisualStyleStore = defineStore('visualStyle', ...)` |
| `WritingStyle` | `writingStyle.js` | `export const useWritingStyleStore = defineStore('writingStyle', ...)` |

**Trường hợp 1 module có nhiều Store:** ghép **tên module + phạm vi** để mang tiền tố rõ ràng, tránh trùng trong `auto-imports.d.ts`:
- ✅ Đúng: `settingsGroup.js` → `useSettingsGroupStore = defineStore('settingsGroup', ...)`
- ✅ Đúng: `omniChat.js` → `useOmniChatStore = defineStore('omniChat', ...)`
- ❌ Sai: `useAiConfig.js`, `aiConfigStore.js`, `store.js`, `group.js`.

---

## 3. Phân định 4 ranh giới bắt buộc

### 3.1. Ranh giới Pinia giữa các Module (Domain Ownership)
- **Pinia Store phải đặt ở module sở hữu nghiệp vụ dữ liệu đó:**
  - `Modules/CoreAi/resources/js/stores/aiConfig.js` (`useAiConfigStore`): giữ toàn bộ `providers`, `models`, `drivers`, `capabilities`, `aiSettings` (`group = 'ai'`).
  - `Modules/OmniInbox/resources/js/stores/omniInbox.js` (`useOmniInboxStore`): giữ `options`, `channels`, `conversations`, `conversationMedia`.
  - `Modules/Media/resources/js/stores/mediaAsset.js` (`useMediaAssetStore`): giữ `items`, `folders`, `slots`, `stats`, điều phối workspace Media.
- **`Modules/Settings` là vỏ cấu hình hệ thống**, **không** nhân bản dữ liệu của `CoreAi` hay `OmniInbox` sang store riêng:
  - Các tab cài đặt key-value đơn thuần (`site`, `storage`, `omni_inbox`, `mail`, `security`...) dùng `useSettingsGroup(group)` (hoặc `useSettingsGroupStore` nếu cần cache form khi chuyển qua lại giữa 12 tab trong `pages/general/index.vue`).
  - Tab **AI & Mô hình** đọc/ghi dữ liệu AI thật thẳng từ `useAiConfigStore` (`CoreAi`).

### 3.2. Ranh giới `stores/` vs `composables/`
- Chọn **`stores/` (Pinia)** khi:
  1. Dữ liệu/state cần chia sẻ giữa từ 2 vùng/cột hoặc 2 màn hình trở lên (`Sidebar ↔ Grid ↔ Detail`, `Header ↔ Tab`).
  2. Dữ liệu cần giữ cache khi người dùng chuyển tab hoặc đóng/mở lại view.
- Chọn **`composables/`** khi:
  1. Cần đóng gói luồng thao tác UI có timer/DOM/vòng đời Vue (`ResizeObserver`, drag-and-drop upload, polling interval, debounce search).
  2. Chỉ điều phối trạng thái giao diện cục bộ của một màn hình cụ thể (như đang chọn tab con nào, đang mở modal nào, snackbar cục bộ) và gọi ủy quyền xuống Pinia Store của domain.

### 3.3. Ranh giới `components/dialogs/` vs `components/` vs `components/tabs/`
- **Mọi Dialog/Modal bắt buộc nằm trong `components/dialogs/`** và có hậu tố `*Dialog.vue` *(vd: `AiProviderEditorDialog.vue`, `AiModelCapabilitiesDialog.vue`)*.
- **Mọi Tab cấp 1 hoặc Tab nội bộ nằm trong `components/tabs/`** và có hậu tố `*Tab.vue` *(vd: `AiModelsTab.vue`, `AiModelsOverviewTab.vue`)*.
- **Chỉ tạo thêm subfolder theo khu vực** (như `components/chat/`, `components/users/`) khi một tính năng có **từ 3–4 component gắn chặt cùng một workspace đặc thù**; với dialog vẫn ưu tiên gom vào `components/dialogs/` để dễ tra cứu.

### 3.4. Quy tắc chống trùng Auto-Import
- ❌ **Cấm đặt tên chung chung:** `OverviewTab.vue`, `Grid.vue`, `EditorDialog.vue`, `useForm.js`, `useList.js`, `helpers.js`, `staticData.js`.
- ✅ **Bắt buộc có tiền tố Domain/Module:** `AiModelsOverviewTab.vue`, `MediaLibraryGrid.vue`, `AiProviderEditorDialog.vue`, `useAiModelsTab.js`, `useMediaLibraryUpload.js`, `mediaFormat.js`, `aiModelsStaticData.js`.

---

## 4. Kế hoạch áp dụng chuẩn hóa (Rollout Plan)

### 4.1. Áp dụng ngay cho Phase 2 (`CoreAi` + `Settings` — tách `AiModelsTab.vue`)
```text
Modules/CoreAi/resources/js/
├── services/coreAiApi.js
└── stores/aiConfig.js                         [Mở rộng getters/actions AI domain]

Modules/Settings/resources/js/
├── composables/
│   ├── useSettingsGroup.js
│   └── useAiModelsTab.js                      [UI state: activeTab, 3 dialogs, defaults form, snack]
├── data/
│   └── aiModelsStaticData.js                  [Tách toàn bộ dữ liệu demo tĩnh khỏi .vue]
└── components/
    ├── AiModelsProvidersPanel.vue             [2 panel Nhà cung cấp + Kết nối thật]
    ├── dialogs/
    │   ├── AddAiModelDialog.vue               [Đã có]
    │   ├── AiProviderEditorDialog.vue         [Tách từ AiModelsTab.vue]
    │   └── AiModelCapabilitiesDialog.vue      [Tách từ AiModelsTab.vue]
    └── tabs/
        ├── AiModelsTab.vue                    [Vỏ VTabs + VWindow + 3 dialogs + defineExpose]
        ├── AiModelsOverviewTab.vue            [Tab 1: KPI + AiModelsProvidersPanel + 3 cards]
        ├── AiModelsProvidersTab.vue           [Tab 2: Nhà cung cấp demo]
        ├── AiModelsCatalogTab.vue             [Tab 3: Danh mục Mô hình AI]
        ├── AiModelsPromptsTab.vue             [Tab 4: Mẫu Prompt]
        ├── AiModelsStyleDefaultsTab.vue       [Tab 5 & 6: Phong cách viết & Hình ảnh]
        └── AiModelsContentAdvancedTab.vue     [Tab 7 & 8: Tạo nội dung & Cài đặt nâng cao]
```

### 4.2. Áp dụng cuốn chiếu cho các Phase sau & module cũ
- **Các module tách mới (Phase 3 → Phase 4):** Áp dụng ngay quy chuẩn mục 2 & 3 (`dialogs/` tách riêng, `data/` tách tĩnh, `stores/` đặt ở module sở hữu domain).
- **Module cũ & Phase 1 (`Media`):** Không di chuyển file hàng loạt khi chưa chạm task; khi có task chỉnh sửa các dialog cũ (`MediaPickerDialog.vue`, `AiGenerateImageDialog.vue`, `WritingProfileDetailDialog.vue`, `TaskRunDetailDialog.vue`, `ChannelConnectDialog.vue`...) thì dời vào `components/dialogs/` và cập nhật import liên quan kèm kiểm tra `npm run build`.

---

## 5. Checklist kiểm tra trước khi hoàn thành mỗi task Frontend

- [ ] Tất cả Dialog mới đặt đúng tại `components/dialogs/*Dialog.vue` và dùng `AppDialogLayout`.
- [ ] Dữ liệu tĩnh/demo > 20 dòng được tách vào `data/<domain>StaticData.js`.
- [ ] Pinia Store đặt đúng ở module sở hữu domain (`stores/<domain>.js`), không tạo `ref()` bản sao trong `pages/` hoặc `views/`.
- [ ] Đã kiểm tra [components.d.ts](../../components.d.ts) và [auto-imports.d.ts](../../auto-imports.d.ts) không trùng định danh.
- [ ] Đủ block comment tiếng Việt đầu file và JSDoc cho hàm nghiệp vụ theo [VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md](VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md#74-chuẩn-comment-cho-ai-agent-khi-viết-và-bảo-trì-code).
- [ ] Chạy sạch `npx.cmd eslint --fix -c .eslintrc.cjs ...` và `npm run build`.
