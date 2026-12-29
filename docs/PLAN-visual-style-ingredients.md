# Kế hoạch triển khai: Kho Chất liệu Thiết kế, Tích hợp Pinterest Cá nhân & Web Search (`CoreAi`)

- **Mã tài liệu:** `PLAN-VISUAL-STYLE-INGREDIENTS`
- **Ngày lập:** 29/12/2026
- **Trạng thái:** **ĐÃ HOÀN TẤT MÃ NGUỒN 4 GIAI ĐOẠN (Giai đoạn 1 ✅ · Giai đoạn 2 ✅ · Giai đoạn 3 ✅ · Giai đoạn 4 ✅)**
- **Kiểm thử Toàn diện (Giai đoạn 1 → 4):** `180 passed (1.434 assertions)` (`Modules/CoreAi/tests` + `StudioWebSearchToolsTest` + `Modules/Settings/tests` + `Modules/VisualStyle/tests`) · `vite build` `0` lỗi (`1.335` modules)
- **Tài liệu nền tảng & quy chuẩn tuân thủ:**
  - [ARCHITECTURE.md](architecture/ARCHITECTURE.md) (Phân tầng 4 lớp Modular Monolith, không phụ thuộc ngược)
  - [BACKEND_FOLDER_NAMING_STANDARD.md](architecture/BACKEND_FOLDER_NAMING_STANDARD.md) (`Contracts/`, `Drivers/`, `Services/<SubDomain>/`, `DTOs/`, `< 350–450` dòng/file)
  - [FRONTEND_FOLDER_NAMING_STANDARD.md](architecture/FRONTEND_FOLDER_NAMING_STANDARD.md) (`pages/`, `views/`, `components/dialogs/`, đối xứng 3 phần Pinia Store)
  - [PYTHON_ENGINE_GUIDE.md](architecture/PYTHON_ENGINE_GUIDE.md) (Tái dùng `/api/visual-styles/*` đo màu CIE Lab & lọc trùng `pHash/dHash` 0đ)
  - [PLAN-visual-styles-v2.md](PLAN-visual-styles-v2.md) (Kế thừa trọn vẹn 8 DNA, 6 Preset, Versioning & `dna_sources`)

---

## 1. Mục tiêu & Triết lý Vận hành Cốt lõi

Giải quyết đúng thực tế thiết kế in ấn tại xưởng **Malibu Print** bằng cách phân vai rạch ròi 2 nguồn dữ liệu và kết hợp 2 cơ chế tìm kiếm bổ trợ nhau:

1. **Xương sống Visual Styles hoàn chỉnh = Từ mẫu thực chiến của xưởng:**
   - Tạo & nuôi các hồ sơ `VisualStyle` từ **file thiết kế 2D nhân viên đã làm và khách đã chốt duyệt** (đúng bố cục tem nhãn Việt Nam: thương hiệu, tên món, SĐT/QR, viền bế sạch).
   - Tự động khóa quyền riêng tư (`allow_image_gen_ref = false`), lọc trùng `pHash` và gột sạch 100% tên quán/logo/SĐT khách cũ qua `content_exclusions`.
2. **Kho Chất liệu Thiết kế thành phần = Hội tụ từ Pinterest cá nhân + Tìm kiếm Web (`CoreAi`):**
   - Không dùng Pinterest để tìm "tem hoàn chỉnh", mà dùng để thu thập **4 nhóm chất liệu lẻ**: **Kiểu chữ (`Typography`)** · **Bố cục & Khung (`Layout & Frame`)** · **Chất liệu Nền & Bảng màu (`Background & Palette`)** · **Họa tiết trang trí (`Decoration / Hoa lá / Cute`)**.
   - **Kết hợp 2 chiều tìm kiếm:**
     - **Chiều 1 — Pinterest cá nhân (Pinterest API v5 OAuth2):** Đọc toàn bộ các Board & Pin bạn đã tự tay chọn lọc (gồm cả Board bí mật), tự động ánh xạ từng Board vào đúng ngăn chất liệu.
     - **Chiều 2 — Tìm theo chủ đề & Tìm ảnh tương tự (`CoreAi` Serper Image + Google Lens API):** Tìm nhanh khi gặp chủ đề lạ chưa kịp pin, đồng thời đặt nút **"✨ Tìm thêm ảnh tương tự"** ngay trên từng tấm Pin cá nhân của bạn (dùng Serper Lens `/lens` quét thị giác trên URL `i.pinimg.com/...` để bù cho API Related Pins mà Pinterest đã khóa).
3. **Hạ tầng Search Web dùng chung ở `CoreAi` (Tầng 1):**
   - Xây dựng `CoreAiWebSearchContract` tại `Modules/CoreAi` và bọc thành Tool tại `Modules/AiAgentStudio` để không chỉ `VisualStyle` mà cả `Blog`, `ContentPlanner`, `YoutubeIntelligence` và `Center Agent` đều tái sử dụng được.
4. **Chốt chặn tiết kiệm chi phí Token AI:**
   - Khi đồng bộ hàng trăm Pin cũ từ Pinterest về kho: **chỉ chạy Python đo bảng màu CIE Lab + `SHA-256 / pHash / dHash` (chi phí = 0 đồng)**.
   - Chỉ gọi LLM Vision AI giải mã sâu 8 DNA **theo yêu cầu (on-demand)** cho những chất liệu bạn tick chọn kích hoạt hoặc gắn vào Style / bản phối.

---

## 2. Sơ đồ Luồng Tổng thể

```mermaid
flowchart LR
    subgraph Sources["3 Nguồn Thu thập Đầu vào"]
        S1["1. Mẫu khách đã chốt\n(File 2D sạch của xưởng)"]
        S2["2. Pinterest cá nhân\n(API v5 OAuth · Boards & Pins)"]
        S3["3. Tìm chủ đề & Ảnh tương tự\n(CoreAi Serper Image + Lens)"]
        S4["4. Dán nhanh Ctrl+V\n& Kéo thả lô ảnh"]
    end

    subgraph Engine["Lọc thô & Phân ngăn (0đ AI)"]
        PY["Python Visual Analyzer\n(Crop · CIE Lab · SHA256/pHash)"]
        HUB["Kho Chất liệu Thiết kế\n(5 Ngăn: Mẫu chốt · Chữ · Bố cục · Nền · Họa tiết)"]
    end

    subgraph Apply["Ứng dụng vào Thiết kế & AI Agent"]
        VS["Hồ sơ Visual Style gốc\n(Gắn theo vai trò thành phần -> Diff -> Publish)"]
        MIX["Phối động 3 lớp (dna_sources)\n(Playground 0đ & Agent Art Director)"]
    end

    S1 --> PY
    S2 --> PY
    S3 --> PY
    S4 --> PY
    PY --> HUB
    HUB -->|"Mẫu hoàn chỉnh / Gia vị cố định"| VS
    HUB -->|"Mượn Chữ / Nền / Hoa lá theo đơn"| MIX
    VS --> MIX
```

---

## 3. Phân ranh Kiến trúc 4 Tầng & Thiết kế Dữ liệu

### 3.1. Phân công đúng Tầng (Zero Circular Dependency)
| Tầng | Module | Trách nhiệm trong kế hoạch này |
|---|---|---|
| **Tầng 1** | `Modules/CoreAi` | Sở hữu `CoreAiWebSearchContract`, DTO tìm kiếm (`readonly class`), `SerperSearchDriver` (`/search`, `/images`, `/lens`), lưu API key mã hóa & ghi nhận telemetry `AiRun`. **Không** chứa class Tool của `AiAgentStudio`. |
| **Tầng 2** | `Modules/VisualStyle` | Sở hữu Kho Chất liệu (`visual_references` mở rộng), kết nối OAuth Pinterest v5 (`visual_pinterest_connections`, `visual_pinterest_boards`), nạp mẫu khách chốt, Page UI `/admin/visual-style/ingredients`, và mở rộng `visual_style.search` / `resolve_mix`. |
| **Tầng Studio** | `Modules/AiAgentStudio` | Sở hữu 2 Tool dùng chung `SearchWebTool` (`studio.search_web`) & `SearchWebImagesTool` (`studio.search_web_images`) gọi xuống `CoreAiWebSearchContract` (mặc định **TẮT** trên Agent trực chat bán hàng). |

### 3.2. Thiết kế Migration (`Modules/VisualStyle/database/migrations/`)
1. **Mở rộng bảng `visual_references` (tái dùng bảng hiện có, không nhân bản bảng mới):**
   - `title` (`string(180)`, nullable): tên gợi nhớ nhanh của chất liệu / Pin.
   - `ingredient_category` (`string(32)`, default `'full_design'`, index): `full_design` | `typography` | `layout_frame` | `background_texture` | `decoration_motif`.
   - `tags_json` (`json`, nullable): mảng từ khóa tiếng Việt/tiếng Anh phục vụ tìm nhanh.
   - `external_source_id` (`string(100)`, nullable, index): lưu `pinterest_pin_id` để chống kéo trùng tuyệt đối khi đồng bộ lại.
   - `pinterest_board_id` (`unsignedBigInteger`, nullable, index): liên kết về Board Pinterest đã đồng bộ.
   - `order_id` (`unsignedBigInteger`, nullable, index): liên kết lỏng (không FK cứng chéo module) truy vết mẫu lấy từ đơn hàng nào.
2. **Bảng mới `visual_pinterest_connections`:**
   - `id`, `pinterest_user_id`, `username`, `account_name`, `avatar_url`, `access_token_encrypted`, `refresh_token_encrypted`, `token_expires_at`, `scopes_json`, `status` (`active` / `expired` / `revoked`), `connected_by`, `timestamps`.
3. **Bảng mới `visual_pinterest_boards`:**
   - `id`, `connection_id` (FK cascade), `external_board_id` (unique theo connection), `name`, `description`, `privacy` (`PUBLIC` / `PROTECTED` / `SECRET`), `pin_count`, `cover_image_url`, `mapped_category` (`typography` / `layout_frame` / `background_texture` / `decoration_motif` / `full_design`), `default_role` (`typography_only`...), `auto_sync` (`boolean`), `last_sync_cursor`, `last_synced_at`, `timestamps`.

---

## 4. Danh sách Task Triển khai Chi tiết (4 Giai đoạn · 12 Tasks)

### Giai đoạn 1 — Hạ tầng Web & Image Search dùng chung tại `CoreAi` & `AiAgentStudio`

- [x] **Task 1.1 — Xây `CoreAiWebSearchContract`, DTOs & `SerperSearchDriver` tại `Modules/CoreAi` *(ĐÃ HOÀN TẤT ✅)***
  - Tạo `Contracts/CoreAiWebSearchContract.php` với 3 hàm chuẩn:
    - `searchWeb(AiWebSearchRequestDto $request): AiWebSearchResponseDto` (tìm bài viết/thông tin web).
    - `searchImages(AiImageSearchRequestDto $request): AiImageSearchResponseDto` (tìm ảnh theo chủ đề, hỗ trợ lọc `site_filter` như `pinterest.com`, `behance.net`, `dribbble.com`).
    - `searchVisualLens(AiVisualLensRequestDto $request): AiImageSearchResponseDto` (tìm ảnh tương tự bằng thị giác qua Serper Google Lens `/lens` từ URL ảnh công khai `i.pinimg.com/...`).
  - Tạo `Drivers/Search/SerperSearchDriver.php` (`< 350` dòng): quản lý API key mã hóa trong cấu hình AI/Settings (`AiSettings::$serper_api_key`), timeout an toàn, chống SSRF trên URL Lens, ghi log `AiRun` + `AiRunStep` để kiểm soát quota.
- [x] **Task 1.2 — Đăng ký 2 Tool Search Web dùng chung tại `Modules/AiAgentStudio` *(ĐÃ HOÀN TẤT ✅)***
  - Tạo `Ai/Tools/SearchWebTool.php` (`studio.search_web`) và `Ai/Tools/SearchWebImagesTool.php` (`studio.search_web_images`).
  - Cấu hình phân quyền chặt: chỉ bật cho các Agent nội bộ khi được cấp trong `enabled_tools_json`, **mặc định TẮT** trên `omni_inbox.sales_consultant` để bảo vệ luồng chat khách hàng.
  - Viết Unit/Feature Test mock HTTP kiểm chứng cả 3 chế độ `/search`, `/images`, `/lens` (`CoreAiWebSearchTest` & `StudioWebSearchToolsTest`).

---

### Giai đoạn 2 — Nền tảng Kho Chất liệu 5 Ngăn & Luồng Nạp Mẫu Khách Đã Chốt

- [x] **Task 2.1 — Mở rộng Enum Vai trò, Ngăn Chất liệu & Migration `visual_references` *(ĐÃ HOÀN TẤT ✅)***
  - Mở rộng `Enums/VisualReferenceRole.php` thêm 2 vai trò thành phần còn thiếu:
    - `BackgroundOnly = 'background_only'` (*Chỉ học chất liệu nền & khung* → `['environment', 'camera']`).
    - `DecorationOnly = 'decoration_only'` (*Chỉ học họa tiết trang trí / hoa lá* → `['decoration']`).
  - Mở rộng `Enums/VisualReferenceSource.php` thêm `ApprovedOrder = 'approved_order'` & `WebSearch = 'web_search'`.
  - Tạo `Enums/VisualIngredientCategory.php` (5 ngăn kèm `defaultRole()` tự ánh xạ sang `VisualReferenceRole`).
  - Chạy migration mở rộng `visual_references` (`2026_12_29_000003_add_ingredient_columns_to_visual_references_table.php`) và cập nhật `VisualStyleAggregationService` + `VisualStyleMixLayerMerger` để `background_only` chỉ gộp các trường bề mặt (`render_mode`, `surface_texture`, `texture_intensity`, `detail_level`) trong `camera` + trọn nhóm `environment`.
- [x] **Task 2.2 — Dịch vụ Nạp Mẫu Thiết Kế Khách Đã Chốt (`ApprovedDesignIngestionService`) *(ĐÃ HOÀN TẤT ✅)***
  - Tạo `Services/Ingredients/ApprovedDesignIngestionService.php`:
    1. Nhận `media_asset_id` (từ kho Media hoặc file thiết kế gắn với đơn hàng đã duyệt `order_id`).
    2. Gọi Python `/api/visual-styles/analyze-image` & `/check-duplicates` lọc trùng `SHA-256` + `pHash/dHash` (chặn nạp lặp 1 mẫu tem bán cho nhiều khách chỉ đổi SĐT).
    3. Khóa cứng an toàn thương hiệu khách cũ: `source_type = approved_order`, `allow_image_gen_ref = false`, chạy giải mã 8 DNA V2 bóc tách `content_exclusions` (gột sạch tên quán, logo riêng, SĐT).
    4. Đối chiếu tự động với các `VisualStyle` hiện có:
       - Nếu tương đồng `≥ 0.82`: gợi ý gắn làm ảnh tham chiếu `overall` bổ sung cho Style đó.
       - Nếu là phong cách mới: hỗ trợ nút **1 chạm tạo `VisualStyle` Nháp (`draft`)** điền sẵn 8 DNA sạch.
- [x] **Task 2.3 — Dịch vụ Truy vấn Chất liệu Phẳng & Tải Lưu Chọn lọc (`VisualIngredientDiscoveryService`) *(ĐÃ HOÀN TẤT ✅)***
  - Tạo `Services/Ingredients/DesignIngredientQueryBuilder.php`: tự chuyển tiêu chí tiếng Việt theo từng ngăn sang cụm truy vấn đồ họa phẳng chuẩn (vd ngăn *Họa tiết* + *"hoa lá dễ thương"* → gắn hậu tố `flat vector doodle illustration motif isolated -mockup -bottle -3d -"hand holding"`).
  - Tạo `Services/Ingredients/VisualIngredientDiscoveryService.php`:
    - Hỗ trợ tìm theo chủ đề (`searchByTopic`) và **tìm ảnh tương tự từ 1 Pin/chất liệu có sẵn** (`findSimilarFromReference` qua Serper Lens `/lens`, tự fallback sang tìm chủ đề nếu ảnh chỉ nằm nội bộ).
    - Hỗ trợ tải lưu hàng loạt các ảnh nhân viên tick chọn vào `MediaAsset` + tạo `VisualReference` ở chế độ **0đ LLM** (chống SSRF, chỉ đo màu CIE Lab & `pHash` bằng Python trước; khi nhân viên bấm *"Giải mã DNA"* hoặc gắn vào Style mới gọi Vision AI).

---

### Giai đoạn 3 — Kết nối Tài khoản Pinterest Cá nhân (Pinterest API v5 OAuth2 & Đồng bộ Board)

- [x] **Task 3.1 — Client OAuth2 & REST Pinterest API v5 (`Modules/VisualStyle/app/Drivers/Pinterest/`) + Tab Cài đặt `PinterestSettings` *(ĐÃ HOÀN TẤT ✅)***
  - Chuẩn hóa đồng bộ với Google Drive (`Modules/Media`): tạo `Settings/PinterestSettings.php` (`group = 'pinterest'`), `config/setting.php`, settings migration `2026_12_29_000001_seed_pinterest_settings.php` và Tab UI **Cài đặt › Pinterest & Chất liệu** (`PinterestSettingsTab.vue`) quản lý cả `Pinterest API v5` (OAuth 2.0 / Personal Access Token mã hóa DB, nút Kiểm tra kết nối) lẫn `Serper API Key`.
  - Tạo migration `visual_pinterest_connections` & `visual_pinterest_boards` (`2026_12_29_000004_create_visual_pinterest_tables.php`) + 2 Model sử dụng cast `encrypted` và `$hidden` bảo vệ token.
  - Tạo `Drivers/Pinterest/PinterestV5OAuthClient.php` (`resolveRuntimeConfig` ưu tiên đọc từ `PinterestSettings` DB rồi fallback `.env`, `issueAuthorizeUrl`, `consumeState` ký HMAC chống CSRF/Replay, `exchangeCode`, `ensureValidAccessToken` tự gia hạn `refresh_token`).
  - Tạo `Drivers/Pinterest/PinterestV5ApiClient.php`:
    - `getAccount()` (`GET /v5/user_account`)
    - `listBoards()` (`GET /v5/boards` — đọc cả Board công khai & Secret Board)
    - `listBoardPins()` (`GET /v5/boards/{board_id}/pins` — ưu tiên lấy ảnh gốc `media.images.originals.url` hoặc `1200x` + link Pin gốc `https://www.pinterest.com/pin/{id}/`).
- [x] **Task 3.2 — Đồng bộ Pin theo Ánh xạ Board → Ngăn Chất liệu (`PinterestBoardSyncService` & Queue Job) *(ĐÃ HOÀN TẤT ✅)***
  - Tạo `Services/Ingredients/PinterestBoardSyncService.php` + `Jobs/SyncPinterestBoardPinsJob.php` + `Adapters/VisualStylePinterestSyncTaskCenterAdapter.php`:
    - Tự đoán ngăn chất liệu theo tên Board khi đồng bộ lần đầu và cho phép cấu hình từng Board trên Pinterest ánh xạ cố định vào 1 ngăn (vd Board *"Typo đẹp"* → ngăn `typography` + vai trò `typography_only`).
    - Khi bấm **"Đồng bộ"**: chỉ tải các Pin mới chưa có `external_source_id`, lưu giữ tiêu đề/mô tả Pin + link Pin gốc (`https://www.pinterest.com/pin/{id}/`), chạy Python đo bảng màu CIE Lab & `pHash` (**0 tốn token LLM**), báo tiến trình realtime trên `TaskCenter`.
- [x] **Task 3.3 — Bộ REST API Quản lý Kho Chất liệu & Pinterest (`< 350` dòng/controller) *(ĐÃ HOÀN TẤT ✅)***
  - `Http/Controllers/VisualIngredientController.php` (`318` dòng): CRUD/lọc 5 ngăn kèm `category_counts`, upload/dán lô ảnh `Ctrl+V`, nạp mẫu khách chốt, tạo Style nháp 8 DNA, tìm chủ đề Serper, tìm ảnh tương tự Lens (`/discover/similar` trên cả chất liệu đã lưu lẫn URL ảnh Pin chưa lưu), lưu ảnh chọn lọc vào kho (0đ LLM), giải mã DNA theo lô chọn.
  - `Http/Controllers/VisualPinterestController.php` (`251` dòng): lấy URL kết nối OAuth, callback một lần chống replay, trạng thái kết nối, danh sách Board, cập nhật ánh xạ Board → Ngăn, duyệt Pin trực tiếp trong Board, kích hoạt đồng bộ Board/Pin qua Queue.

---

### Giai đoạn 4 — Page Frontend `Kho Chất liệu & Pinterest`, Crop Kéo Chuột & Tích hợp Agent

- [x] **Task 4.1 — Xây dựng Page mới `/admin/visual-style/ingredients` & Nâng cấp Crop kéo chuột *(ĐÃ HOÀN TẤT ✅)***
  - Khai báo menu sidebar trong `Modules/VisualStyle/resources/js/navigation.js` gồm 2 mục dưới nhóm **Visual Styles**:
    1. **Hồ sơ Visual Styles** (`/admin/visual-style/list`)
    2. **Kho Chất liệu & Pinterest** (`/admin/visual-style/ingredients`)
  - Tạo đúng chuẩn đặt tên Frontend:
    - `pages/ingredients/index.vue` → `views/VisualIngredientWorkspace.vue`
    - `stores/visualIngredient.js` (`useVisualIngredientStore = defineStore('visualIngredient', ...)`)
    - `services/visualIngredientApi.js`
    - `composables/useVisualIngredientPaste.js` (bấm `Ctrl + V` dán ảnh trực tiếp từ Clipboard vào ngăn đang mở) & `composables/useVisualCropDrag.js`.
  - Thiết kế `VisualIngredientWorkspace.vue` dạng lưới ảnh thoáng rộng (Masonry 5 cột) với **3 khu vực chuyển mượt**:
    1. **Kho Chất liệu đã lưu (5 ngăn):** lọc theo ngăn, nguồn, trạng thái DNA; dán `Ctrl + V`; nạp mẫu khách chốt (`VisualApprovedOrderIngestDialog.vue`); bấm **Crop**; bấm **✨ Tìm ảnh tương tự**; bấm **Giải mã DNA**; bấm **Tạo Style nháp**.
    2. **Pinterest của tôi:** cột trái liệt kê các Board cá nhân (cả Secret Board) + nhãn ngăn đã ánh xạ + nút **Đồng bộ (0đ LLM)**; cột phải duyệt toàn bộ Pin trong Board, có nút **✨ Tương tự** (Serper Lens), **Lưu vào kho** và **Pin gốc ↗**.
    3. **Tìm & Khám phá mới:** chọn ngăn + nhập chủ đề tiếng Việt → xem lưới kết quả → tick chọn nhiều ảnh lưu 1 chạm về ngăn chất liệu (0đ LLM).
  - Nâng cấp `components/dialogs/VisualReferenceCropDialog.vue`: hỗ trợ **kéo chuột vẽ/dịch chuyển khung Crop trực tiếp trên ảnh**, phím mũi tên bàn phím và 4 nút chọn vùng nhanh (vẫn giữ tương thích tọa độ chuẩn `0..1`).
- [x] **Task 4.2 — Nối Kho Chất liệu vào Editor Style, Playground (0đ) & AI Agent Thiết kế *(ĐÃ HOÀN TẤT ✅)***
  - Tạo `components/dialogs/VisualIngredientPickerDialog.vue`:
    - Nhúng vào tab **Ảnh tham chiếu & Crop** (`VisualStyleReferencesPanel.vue`): chọn nhanh chất liệu từ Kho, tự điền đúng vai trò (`typography_only`, `decoration_only`, `background_only`, `layout_only`, `overall`).
    - Nhúng vào **Playground Tìm & Phối Style (0đ)** (`VisualStylePlaygroundFormCard.vue`): thêm 4 ô chọn tùy chọn **"Phối thêm chất liệu lẻ (`dna_sources`)"** (*Chữ · Bố cục · Nền · Họa tiết*) để test ghép **1 Style nội bộ + nhiều chất liệu Pinterest** với chi phí **0đ**.
  - Mở rộng `SearchVisualStyleTool` (`visual_style.search`) + `VisualIngredientMatcherService` + `VisualStyleArtDirectorPreset`: trả kèm gợi ý `matched_ingredients` (`dna_source_token = "ref:{id}"`) từ Kho Chất liệu đã giải mã khi brief khách yêu cầu thêm họa tiết/kiểu chữ/chất liệu nền đặc thù, giúp `visual_style.art_director` tự truyền vào `dna_sources_json` của `visual_style.resolve_mix`.
- [x] **Task 4.3 — Kiểm thử toàn diện & Cập nhật Cẩm nang HTML *(ĐÃ HOÀN TẤT ✅)***
  - Chạy đầy đủ PHPUnit (`Modules/CoreAi/tests` + `StudioWebSearchToolsTest` + `Modules/Settings/tests` + `Modules/VisualStyle/tests`), `pytest` và `npm run build` (`0` lỗi).
  - Cập nhật trang hướng dẫn [visual-styles-guide.html](guides/visual-styles-guide.html) bổ sung đầy đủ mục **Kho Chất liệu 5 Ngăn & Kết nối Pinterest cá nhân** + bảng REST API.

---

## 5. Chuẩn bị Chìa khóa Kết nối (Chỉ cần khi chạy thật Giai đoạn 1 & 3)

1. **Serper API Key (`serper.dev`):** Đăng ký miễn phí có sẵn **2.500 lượt tìm** (dùng chung cho cả Web Search, Image Search và Google Lens Visual Search).
2. **Pinterest Developer App (`developers.pinterest.com`):** Tạo 1 App nội bộ cho tài khoản Pinterest của bạn (lấy `App ID` + `App Secret`, khai báo Redirect URI về `/api/v1/admin/visual-style/pinterest/callback`, quyền `user_accounts:read`, `boards:read`, `pins:read`). *Trong lúc chưa điền key Pinterest, toàn bộ Kho Chất liệu 5 ngăn, Nạp mẫu khách chốt, Dán nhanh `Ctrl + V` và Tìm kiếm Serper vẫn hoạt động độc lập 100%.*
