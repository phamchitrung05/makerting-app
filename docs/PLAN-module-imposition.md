# KẾ HOẠCH TRIỂN KHAI MODULE BÌNH FILE IN ẤN TỰ ĐỘNG (`Modules/Imposition`)

- **Phạm vi:** Tích hợp trực tiếp vào `makerting-app` theo kiến trúc Modular Monolith 4 tầng (`Laravel 12` + `Vue 3 / Vuetify 3 Vuexy` + `Python FastAPI Graphics Engine`).
- **Quy ước nghiệp vụ đã chốt:**
  1. **1 file bình = 1 loại tem, 1 kích thước, 1 hình dạng** (hỗ trợ 1 mẫu lặp lại, bộ `N` mẫu cùng kích thước, và **tách riêng từng tờ cho từng nội dung** khi đơn có nhiều mẫu cùng kích thước khác số lượng như đơn *Cơm Nắm*: mỗi mẫu `i` tính `ceil(SL_i / N)` tờ, tổng tờ `T = ∑ tờ_i`, áp bậc giá `DC-A3` theo tổng số tờ `T`).
  2. **Chỉ triển khai Tầng 1 tách nền (OpenCV Edge Flood-Fill)** trong đợt này — giữ nguyên 100% pixel & DPI ảnh gốc, siêu nhẹ RAM trên VPS. Tầng 2 (tách nền AI cho ảnh nền rối) để ngỏ qua interface mở rộng, sẽ quyết định sau.
  3. **Dùng chính file `.pdf` chứa bon & `.plt` mẫu của xưởng làm Phôi chuẩn (`Sheet Preset Template`)**, quản lý tập trung ngay trong **tab `Cài đặt → Bình file & Phôi in`** (mỗi khổ như `33×42`, `33×48` có file `.pdf` bon + `.plt` mẫu riêng) để đảm bảo khớp tuyệt đối cơ khí với máy bế.
  4. **1 bộ não Python dùng chung cho 2 luồng:** Báo giá nhanh không cần ảnh cho **Agent Hoa / `AiWorkflow`** (`< 20ms`) và Bình file xuất PDF/PLT sản xuất trên giao diện **Studio kiểu Illustrator** (3 vùng: Mẫu & Tách nền trái · Artboard thước `mm` ở giữa · Properties & Báo giá phải) — bảo đảm số con/tờ lúc báo giá và lúc in **trùng khớp 100%**.

---

## 1. Kiến trúc Tổng thể & Ranh giới Module

```text
┌─────────────────────────────────────────────────────────────────────────┐
│                    FRONTEND (Vue 3 + Vuetify 3 Vuexy)                   │
│  Modules/Imposition/resources/js/                                       │
│  - ImpositionWorkspace.vue (2 cột: Thông số & Live Canvas/SVG Preview)  │
│  - ImpositionPresetEditorDialog.vue (Upload phôi .PDF bon + .PLT mẫu)   │
└───────────────────────────────┬─────────────────────────────────────────┘
                                │ REST API (/api/v1/admin/imposition/*)
                                ▼
┌─────────────────────────────────────────────────────────────────────────┐
│                    LARAVEL MODULAR MONOLITH (PHP)                       │
│                                                                         │
│  [Tầng 0 - Core]        SheetPricingDirectoryContract                   │
│  [Tầng 0 - TaskCenter]  ImpositionExportTaskCenterAdapter (Job nền)     │
│  [Tầng 2 - AiAgentStudio / AiWorkflow]                                  │
│     └── Agent Hoa gọi tool `imposition.calculate_and_quote`             │
│  [Tầng 3 - Modules/Imposition]                                          │
│     ├── SheetPresetService (Quản lý phôi PDF bon & cấu trúc PLT)        │
│     ├── ImpositionQuoteService (Tính số tờ + tra bậc giá DC-A3)         │
│     ├── ImpositionProjectService (Phiên bình, liên kết Order)           │
│     ├── GenerateImpositionExportJob (Xuất PDF/PLT qua Queue)            │
│     └── ImpositionEngineClient (HTTP nội bộ + X-Internal-Token)         │
└───────────────────────────────┬─────────────────────────────────────────┘
                                │ HTTP 127.0.0.1:8001 (Pass-by-path + Token)
                                ▼
┌─────────────────────────────────────────────────────────────────────────┐
│             PYTHON ENGINE (`services/python-engine/`)                   │
│  FastAPI + Uvicorn (user: malibuprint, ~100–150 MB RAM)                 │
│  ├── GET  /health                          (Core system health)         │
│  ├── POST /internal/verify-path            (Core path-jail verify)      │
│  ├── POST /api/imposition/presets/inspect  (Đọc PDF bon & PLT mẫu)      │
│  ├── POST /api/imposition/layout/calculate (Thuần toán học < 20ms)      │
│  ├── POST /api/imposition/items/analyze    (Flood-Fill, Trim, Bezier)   │
│  └── POST /api/imposition/exports/generate (PDF đa Layer + .PLT + .SVG) │
└─────────────────────────────────────────────────────────────────────────┘
```

### Nguyên tắc kiến trúc bắt buộc
- **Phụ thuộc 1 chiều:** `Modules/Imposition` không import trực tiếp Model từ `Modules/Product` hay `Modules/Order`; tra cứu bậc giá `DC-A3` qua Contract đặt tại `Modules/Core`.
- **Không cài Tailwind / Inertia:** Giao diện viết 100% bằng Vuetify 3 (Vuexy) theo [FRONTEND_FOLDER_NAMING_STANDARD.md](architecture/FRONTEND_FOLDER_NAMING_STANDARD.md).
- **Bảo mật nội bộ:** Python chỉ lắng nghe `127.0.0.1:8001`, xác thực `X-Internal-Token`, khóa đường dẫn (`realpath` path-jail) chỉ đọc/ghi bên trong `storage/app/imposition/`.
- **Không dùng `potrace` & không preload `rembg`:** Dùng khớp đường cong **Cubic Bezier thuần Python (`numpy`)** để cài đặt gọn nhẹ trên cả Windows và Linux, tránh OOM trên VPS.

---

## 2. Cấu trúc Thư mục Dự kiến

### 2.1. Python Engine (`services/python-engine/`, tuân thủ [PYTHON_ENGINE_GUIDE.md](architecture/PYTHON_ENGINE_GUIDE.md))
```text
services/python-engine/
├── .venv/                              # Môi trường ảo (không commit Git)
├── requirements.txt                    # fastapi, uvicorn, opencv-python-headless, numpy, Pillow, pyclipper, PyMuPDF, pikepdf, pytest
├── requirements-ai.txt                 # Tùy chọn Tầng 2 tách nền AI (rembg + onnxruntime)
├── deploy/supervisor-python-engine.conf
├── app/
│   ├── main.py                         # FastAPI app, InternalTokenMiddleware, gắn core & feature routers
│   ├── core/                           # Dùng chung toàn Python Engine
│   │   ├── config.py                   # PYTHON_ENGINE_* (fallback IMPOSITION_ENGINE_*), ALLOWED_BASE_DIRS
│   │   ├── security.py                 # InternalTokenMiddleware + Path-Jail đa thư mục (realpath)
│   │   └── health.py                   # GET /health & POST /internal/verify-path
│   └── features/
│       └── imposition/                 # Feature Bình bài In ấn (`/api/imposition/*`)
│           ├── router.py               # APIRouter: /layout/calculate, /presets/inspect, /items/analyze, /exports/generate
│           ├── schemas/                # Pydantic request/response DTOs
│           └── services/
│               ├── background/         # base.py, flood_fill.py, ai_rembg.py
│               ├── contour/            # extractor.py, offset_bleed.py, bezier_fit.py, classifier.py, validator.py
│               ├── items/              # analyzer.py
│               ├── nesting/            # calculator.py, rect_solver.py, circle_solver.py, freeform_solver.py, keepout.py, set_planner.py, path_sorter.py
│               └── export/             # preset_inspector.py, pdf_builder.py, plt_svg_builder.py, proof_renderer.py, exporter.py
└── tests/
    ├── test_core_health_and_security.py
    └── test_imposition/                # pytest cho từng solver, contour, analyzer & export
```

### 2.2. Backend Laravel (`Modules/Imposition/`)
```text
Modules/Imposition/
├── config/imposition.php           # URL engine, timeout, storage root, default gap/margin
├── database/migrations/
│   ├── create_imposition_sheet_presets_table.php
│   ├── create_imposition_projects_table.php
│   └── create_imposition_items_table.php
├── routes/api.php                  # /api/v1/admin/imposition/*
└── app/
    ├── Adapters/ImpositionExportTaskCenterAdapter.php
    ├── Ai/Tools/ImpositionQuoteTool.php
    ├── Console/CleanupImpositionTempFilesCommand.php
    ├── DTOs/                       # ImpositionLayoutDto, ImpositionQuoteDto, AnalyzedItemDto
    ├── Enums/                      # ImpositionShape, ImpositionBgMode, ImpositionProjectStatus
    ├── Http/
    │   ├── Controllers/            # ImpositionPresetController, ImpositionProjectController, ImpositionToolController
    │   ├── Requests/               # StoreSheetPresetRequest, AnalyzeItemRequest, PreviewLayoutRequest, ExportImpositionRequest
    │   └── Resources/              # SheetPresetResource, ImpositionProjectResource
    ├── Jobs/GenerateImpositionExportJob.php
    ├── Models/                     # ImpositionSheetPreset, ImpositionProject, ImpositionItem
    ├── Providers/ImpositionServiceProvider.php
    ├── Register/                   # RegisterCore, RegisterIdentity, RegisterTaskCenter, RegisterAiStudio
    └── Services/
        ├── ImpositionEngineClient.php
        ├── ImpositionPresetService.php
        ├── ImpositionQuoteService.php
        └── ImpositionProjectService.php
```

### 2.3. Frontend Vue 3 (`Modules/Imposition/resources/js/`)
```text
Modules/Imposition/resources/js/
├── navigation.js                   # Menu "Bình File In" (nhóm Sản xuất / In ấn)
├── services/impositionApi.js
├── stores/imposition.js            # useImpositionStore('imposition')
├── composables/
│   ├── useImpositionCanvas.js      # Zoom/pan, toggle layers (Print / Cut / Mark)
│   └── useImpositionExportPoll.js  # Theo dõi Job xuất PDF/PLT qua TaskCenter
├── utils/impositionFormat.js       # Format mm, DPI badge, hiệu suất giấy, tiền tệ
├── pages/
│   ├── index.vue                   # Màn hình Bình File chính
│   └── presets/index.vue           # Quản lý Phôi Khổ Giấy & Bon máy bế
├── views/
│   ├── ImpositionWorkspace.vue     # Bố cục 2 cột (Cột thông số + Cột bản vẽ tờ giấy)
│   └── ImpositionPresetList.vue
└── components/
    ├── ImpositionUploadPanel.vue
    ├── ImpositionParamsPanel.vue
    ├── ImpositionItemPreviewCard.vue   # Xem ảnh đã tách nền trên nền caro + viền bế hồng
    ├── ImpositionSheetCanvas.vue       # SVG/Canvas bản vẽ tờ giấy + 4 dấu bon
    ├── ImpositionSummaryBar.vue        # Số con/tờ, số tờ, hiệu suất %, tạm tính giá
    └── dialogs/
        ├── ImpositionPresetEditorDialog.vue   # Tạo/sửa khổ giấy & upload phôi PDF bon + PLT
        └── ImpositionLinkOrderDialog.vue      # Gắn phiên bình vào Đơn hàng hiện có
```

---

## 3. Lộ trình Triển khai Chi tiết (`Task I0` → `Task I9`)

### Giai đoạn A — Chuẩn bị & Ra mắt Nhanh Giá trị cho Agent Hoa (Milestone 1)

#### Task I0 — Khảo sát Phôi Chuẩn Xưởng & Thông số VPS *(Pre-Flight Calibration — ĐÃ HOÀN TẤT ✅)*
- [x] Nhận **1 cặp file mẫu thật** của xưởng Malibu Print (`banh Bo Nhi Do` PDF đã bình 72 con Ø42mm + `file cut.plt`) và tách thành công **phôi `.pdf` bon sạch 100%** (`storage/app/imposition/templates/bon-330x420-malibu.pdf`, chỉ `2.4 KB`).
- [x] Đo & chốt thông số kỹ thuật chuẩn (lưu trong `storage/app/imposition/templates/bon-330x420-malibu.calibration.json`):
  - **Khổ chuẩn `33×42`:** `330.00 × 420.00 mm` (`935.433 × 1190.55 pt`).
  - **4 dấu bon (`Mark Layer`, ON):** hình tròn đường kính `5.00 mm`, tô đen K100 (`0 0 0 1 k`, Overprint ON), tâm cách mép `9.00 mm` tại `(9, 9)`, `(321, 9)`, `(9, 411)`, `(321, 411)` (`span = 312 × 402 mm`).
  - **`Extra Layer` (ON):** 2 gạch định hướng nạp giấy (`1.0 mm`) trên & dưới bon góc trên-trái (`y = 5.75 mm` & `12.25 mm`).
  - **`Assist Layer` (OFF):** khung vùng an toàn cách mép `2.5 mm` kèm 4 hốc khoét né bon (`x <= 12 mm` ở vùng `y ∈ [6, 12] mm` quanh 4 góc).
  - **Thứ tự 6 OCG Layer chuẩn Illustrator:** `Extra Layer` (ON) → `Assist Layer` (OFF) → `Mark Layer` (ON) → `Cut Layer` (OFF) → `Crease Layer` (OFF) → `Layer 1` (ON — hình in).
  - **Đường bế (`Cut Layer`, OFF):** nét đen `0 0 0 1 K`, độ dày `0.283 pt` (`0.100 mm`), **không bắt buộc Spot Color**; ảnh in dùng `DeviceRGB` (tái sử dụng chung 1 XObject cho toàn bộ 72 con).
  - **Cấu trúc `.plt` máy bế (khớp `±0.015 mm` trên cả 72 đường cắt):**
    - Tỉ lệ: **`40 units/mm`**.
    - Header: `PS16800,13200,360,360,4,200;MD0,0,16080,12480,4;IN;PA;SP1;SP2;`
    - Footer: `PU;!PG;`
    - Công thức đổi tọa độ từ PDF (mm tính từ góc trên-trái) sang PLT:
      - `plt_x = round((pdf_y_top_mm - 9.0) * 40)` *(trục X máy bế = chiều dài nạp giấy `420 mm`)*
      - `plt_y = round((pdf_x_left_mm - 9.0) * 40)` *(trục Y máy bế = chiều ngang `330 mm`)*
      - Thứ tự cắt: **Snake Path zigzag theo cặp cột**.
- [x] Kiểm tra hạ tầng: Local có sẵn `uv 0.12.5` (`CPython 3.13.15` & `3.14.7`); VPS `103.75.187.31` chạy Ubuntu 24.04 (Python 3.12 sẵn có, Nginx 1.24, MariaDB 10.11, Node 20.20).

#### Task I1 — Khởi tạo Hạ tầng Python Engine (`python-engine/`) & Bảo mật Nội bộ *(ĐÃ HOÀN TẤT ✅)*
- [x] Tạo thư mục `python-engine/`, môi trường ảo `.venv` (`uv` + `CPython 3.13.15`), file `requirements.txt` (không chứa `rembg` và `potrace`), đã cập nhật `.gitignore`.
- [x] Xây dựng khung FastAPI (`app/main.py`, `app/config.py`, `app/security.py`, `app/schemas/common.py`), cổng nội bộ `127.0.0.1:8001`, endpoint `GET /health` & `POST /internal/verify-path`.
- [x] Viết middleware xác thực `X-Internal-Token` (`hmac.compare_digest`, fail-closed `503` khi chưa cấu hình token, `401` khi sai/thiếu) và hàm kiểm tra `realpath` path-jail (`resolve_safe_path`, chặn `../../.env`, sibling-prefix, null byte, symlink thoát jail).
- [x] Viết script khởi chạy dev trên Windows (`python-engine/run-dev.ps1`), file mẫu `python-engine/.env.example` & mẫu config `Supervisor` (`python-engine/deploy/supervisor-imposition-engine.conf`, Linux, `user=malibuprint`).
- [x] Viết bộ test `pytest` (`python-engine/tests/test_health_and_security.py`) — `14 passed (2.11s)` xác minh health check, từ chối token sai, fail-closed và chặn path traversal / symlink.

#### Task I2 — Engine Thuật toán Bình Bài Thuần Số Học (`/layout/calculate`) *(ĐÃ HOÀN TẤT ✅)*
- [x] Cài đặt tính toán **Vùng bình khả dụng** từ khổ giấy + lề 4 cạnh (hoặc `safe_box_mm` đọc từ phôi PDF bon) + hỗ trợ 2 chế độ kích thước (`cut_size` vs `artwork_size + 2×offset`).
- [x] **Solver 1 — Vuông / Chữ nhật (`rect_solver.py`):** So sánh `0°`, `90°`, và chế độ **2-Block Guillotine** (nhét bù dải thừa xoay `90°` theo cả chiều dọc & ngang, có công tắc bật/tắt).
- [x] **Solver 2 — Tròn / Elip (`circle_solver.py`):** Chạy đầy đủ phương án và tự chọn cao nhất: Lưới vuông, Honeycomb ngang `60°`, Honeycomb dọc `90°`, và **Variable-Pitch Honeycomb** ngang/dọc (giãn bước tự động ép thêm hàng/cột, bảo đảm `>= gap` ở cả hướng chéo & cách 2 hàng).
- [x] **Bộ tính số tờ (`set_planner.py`):**
  - Chế độ 1 mẫu lặp lại (`qty` → `items_per_sheet`, `sheets_needed`, `actual_items`, `waste_percent`).
  - Chế độ bộ `N` mẫu bằng nhau (*Step & Repeat Set*).
  - Chế độ **nhiều nội dung cùng kích thước khác số lượng** (như *Cơm Nắm*: mặc định đã chốt **`separate_sheets`** tách từng tờ `∑ ceil(q_i / N)` kèm bảng chi tiết từng mẫu, và tùy chọn `combined_sheets`).
- [x] **Snake Path Sorting (`path_sorter.py`):** Sắp xếp tọa độ zíc-zắc liên tục theo cột/hàng & căn giữa toàn khối bình trên tờ giấy.
- [x] Mở endpoint `POST /layout/calculate` (`~0.2–1.5ms`, `< 20ms`, không cần ảnh) và bộ `pytest` (`32 passed`) kiểm chứng cả mẫu thật xưởng Malibu Print (`Ø42mm → 72 con/tờ`) lẫn các kích thước phổ biến (`3×3`, `4×4`, `5×5`, `6×6`, `4×6`, `5×8 cm`).

#### Task I3 — Khởi tạo `Modules/Imposition` (Database, Phôi Bon & Client Kết nối Python) *(ĐÃ HOÀN TẤT ✅)*
- [x] Khởi tạo module `Modules/Imposition` theo `BACKEND_FOLDER_NAMING_STANDARD.md` (`module.json`, `composer.json`, `config/config.php`, `ImpositionServiceProvider`, `RouteServiceProvider`, 0 import chéo sang `Product`/`Order`), bật trong `modules_statuses.json` và cập nhật Composer autoload.
- [x] Tạo 3 migrations, Enums (`ImpositionShape`, `ImpositionBgMode`, `ImpositionProjectStatus`), Models & Seeder mặc định (`33×42` trỏ phôi bon `bon-330x420-malibu.pdf` & `33×48`):
  - `imposition_sheet_presets`: đầy đủ kích thước, lề, `safe_box_json`, `marks_json`, `template_pdf_path`, `template_plt_path`, `plt_profile_json`, `cut_layer_config_json`, `is_default`, `is_active`.
  - `imposition_projects`: liên kết lỏng `order_id`, thông số tem/khe/bleed/offset, `multi_item_policy`, `layout_result_json`, đường dẫn xuất `pdf`/`plt`/`svg`, `status`.
  - `imposition_items`: lưu từng mẫu A/B/C kèm số lượng, tách nền Flood-Fill, DPI và đường bế SVG.
- [x] Viết `ImpositionEngineClient` (`connectTimeout(3)`, `timeout(30)` preview, `timeout(180)` export, header `X-Internal-Token`, unit test `Http::fake()`).
- [x] Viết `POST /presets/inspect` bên Python (`preset_inspector.py`, tự đọc kích thước, 4 dấu bon, `safe_box_mm`, OCG layers, header `.plt` và tùy chọn tách sạch phôi bon trắng) + `ImpositionPresetService` & CRUD `ImpositionPresetController` (`/api/v1/admin/imposition/presets/*`, `engine-health`).
- [x] Đăng ký phân quyền Spatie (`imposition.view`, `imposition.create`, `imposition.export`, `imposition.manage_presets`) qua `RegisterIdentity` và xác minh qua `pytest` (`34 passed`) + PHPUnit (`3 passed, 36 assertions`).

#### Task I4 — Tích hợp Tool Bình Bài & Báo Giá cho Agent Hoa (`Milestone 1 — ĐÃ HOÀN TẤT ✅`)
- [x] Khai báo `SheetPricingDirectoryContract` tại `Modules/Core` và triển khai `SheetPricingDirectoryService` tại `Modules/Product` (tra bảng giá theo bậc tờ `DC-A3` theo chất liệu `GIAY`, `NHUA`, `TRONG`, `KRAFT`, `XI_BAC`, `HOLO`).
- [x] Xử lý mượt đơn lớn `> 50 tờ` kiểu *Cơm Nắm*: nếu tổng số tờ vượt bậc niêm yết cao nhất khi DB chưa mở mốc `max_qty = null`, tự động áp đơn giá bậc sỉ cao nhất (thay vì rớt về 0đ hay giá lẻ 1 tờ) kèm cảnh báo minh bạch.
- [x] Viết `ImpositionQuoteService`, `ImpositionQuoteTool` (`imposition.calculate_and_quote`), đăng ký vào `AiAgentStudio` qua `RegisterAiStudio`, mở thêm REST endpoint `POST /api/v1/admin/imposition/quote` và trả sẵn `draft_order_hint` (`product_id`, `product_variant_id`, `quantity = total_sheets`, `note_summary`).
- [x] Gắn `imposition.calculate_and_quote` vào `SalesConsultantPreset` (Agent Hoa) và cập nhật `ProductCatalogLookupSkill` + `OrderChatDraftAndQuoteSkill` để Agent Hoa chủ động gọi khi khách hỏi tem tính theo tờ / nhiều vị tách tờ, rồi nối thẳng sang `order.upsert_draft_from_chat` & `order.render_quote_image`.
- [x] Viết Feature Test (`ImpositionQuoteAndToolTest.php`) xác nhận khớp 100% cả ca 1 mẫu (`Ø42mm × 500 → 72 con/tờ → 7 tờ`) lẫn ca nhiều vị tách tờ kiểu *Cơm Nắm* (`5 vị → 60 tờ > 50 tờ → 900.000đ`).

---

### Giai đoạn B — Engine Xử lý Ảnh, Đường Bế & Xuất File Sản Xuất (Milestone 2)

#### Task I5 — Python Xử lý Ảnh (Tầng 1 OpenCV Flood-Fill) & Đường Bế Bezier Mượt *(ĐÃ HOÀN TẤT ✅)*
- [x] Xây dựng `BackgroundRemoverStrategy` (`app/services/background/base.py` — cổng mở sẵn cho Tầng 2 sau này).
- [x] **Tầng 1 (`app/services/background/flood_fill.py`):**
  - Edge Flood-Fill từ 4 biên với `tolerance` tùy chỉnh (`0..80`), bảo toàn 100% chi tiết trắng nằm bên trong hình.
  - Công tắc tùy chọn `remove_inner_holes` tách thêm lỗ trắng khép kín bên trong.
  - Edge Anti-aliasing & De-fringing (khử viền sáng bằng `distanceTransformWithLabels`).
  - Auto-Trim kèm lọc đốm bụi cô lập siêu nhỏ (`connectedComponentsWithStats`) để tránh sai lệch kích thước cắt.
- [x] **Chuẩn hóa kích thước & DPI (`app/services/items/analyzer.py`):** hỗ trợ cả `cut_size` và `artwork_size` (`+ 2×offset`), phân loại cảnh báo DPI (`>= 250` `good`, `150–249` `medium`, `< 150` `low`).
- [x] **Đường bế Vector (`app/services/contour/`):**
  - `extractor.py`: `cv2.findContours` (`RETR_EXTERNAL` / `RETR_CCOMP`) + lọc nhiễu `< 0.5 mm²` + ánh xạ chính xác `0..w-1 → 0..width_mm`.
  - `offset_bleed.py`: `PyclipperOffset` (`JT_ROUND`, độ phân giải `0.001 mm`) cho `offset > 0 / 0 / < 0` + **Outward Bleed** (`+1..2 mm`) mở rộng biên màu ngoài cùng cho tem full nền.
  - `bezier_fit.py`: khớp đường cong **Cubic Bezier thuần Python** (RDP + góc nhọn + Schneider fitting trên `numpy`), xuất đồng thời segment Bezier cho PDF/PLT và SVG `<path d="M ... C ... Z">`.
  - `classifier.py`: tự phân loại `rectangle` / `circle` / `ellipse` / `freeform`.
- [x] Mở endpoint `POST /items/analyze` bảo vệ bằng token & path-jail và xác minh qua `pytest` (`39 passed in 1.01s`).

#### Task I6 — Solver Die-cut `180°` & Xuất PDF Đa Layer (Overlay Phôi Bon) + `.PLT` / `.SVG` *(ĐÃ HOÀN TẤT ✅)*
- [x] **Solver 3 (`app/services/nesting/freeform_solver.py`):** Quét góc `0°`/`90°` + ghép cặp đối đầu `180°` (`Pairwise Complementary Nesting` dùng `pyclipper` kiểm va chạm chính xác `0.001 mm`), tích hợp trực tiếp vào `calculator.py`.
- [x] **PDF Builder (`app/services/export/pdf_builder.py`):**
  - Quy đổi chính xác `1 mm = 72 / 25.4 pt` (`±0.01 mm`).
  - Mở trực tiếp **phôi PDF chứa bon** (`template_pdf_path`, vd `bon-330x420-malibu.pdf`) làm nền bảo toàn nguyên vẹn `Mark Layer`, `Assist Layer`, `Extra Layer`, `Crease Layer`; hỗ trợ xuất nhiều trang tách theo từng mẫu `A/B/C`.
  - Nhúng mỗi ảnh mẫu duy nhất 1 lần qua **PDF Form XObject (`/Subtype /Form`)** + SMask alpha (nhẹ file mà nét 300 DPI).
  - Vẽ `Cut Layer` (OFF mặc định) bằng Cubic Bezier `m/c/h/S` theo Snake Path, hỗ trợ cả nét đen CMYK `0.283pt` chuẩn Malibu Print lẫn **Spot Color `CutContour`**.
- [x] **PLT / SVG Builder (`app/services/export/plt_svg_builder.py`):**
  - Sinh `.plt` bám sát header/footer `PS...;MD...;IN;PA;SP1;SP2;` → `PU;!PG;`, tỉ lệ `40 units/mm` và công thức trục tọa độ đã hiệu chuẩn ở Task I0.
  - Sinh `.svg` đường cắt chuẩn milimét tách lớp `mark-layer` & `cut-layer`.
- [x] Mở endpoint `POST /exports/generate` (`app/services/export/exporter.py`, `app/main.py`) và xác minh qua `pytest` (`42 passed in 1.21s`).

#### Task I7 — Laravel API Bình File, Queue `TaskCenter`, Dọn File Tạm & Liên kết `Order` *(ĐÃ HOÀN TẤT ✅)*
- [x] Xây dựng bộ REST API chuẩn `/api/v1/admin/imposition/projects/*` (`BaseResponse` + 6 `FormRequest` + `ImpositionProjectResource` / `ImpositionItemResource`, Controller `314` dòng, Services `< 450` dòng, `0` import chéo sang `Product`/`Order`):
  - `GET/POST /projects`, `GET/PUT/PATCH/DELETE /projects/{project}` (CRUD phiên bình file, mã tự tăng `IMP-DDMMYY-XXX`).
  - `POST /projects/{project}/items/analyze` (upload ảnh mới hoặc re-analyze mẫu theo `item_id` → Python `/items/analyze` → lưu `imposition_items` & metadata Bezier/DPI), `PATCH/DELETE /projects/{project}/items/{item}`, `GET /projects/{project}/items/{item}/preview?variant=processed|bleed|original`.
  - `POST /projects/{project}/preview-layout` (gọi Python `/layout/calculate` với `include_placements=true` + tạm tính giá `DC-A3` qua `SheetPricingDirectoryContract`).
  - `POST /projects/{project}/link-order` (gắn/gỡ liên kết lỏng `order_id`).
  - `POST /projects/{project}/export` (`202 Accepted` → tạo `SystemTaskRun` + dispatch `GenerateImpositionExportJob`) & `GET /projects/{project}/download/{pdf|plt|svg}` (path-jail + RBAC `imposition.export`).
- [x] Triển khai `GenerateImpositionExportJob`, `ImpositionExportService`, `ImpositionExportTaskCenterAdapter` đăng ký qua `RegisterTaskCenter` (`imposition.export`).
- [x] Tạo `CleanupImpositionTempFilesCommand` (`imposition:cleanup-temp {--days=} {--dry-run}`) đăng ký lịch chạy hằng đêm lúc `03:30` trong `ImpositionServiceProvider::configureSchedules()`.
- [x] Viết bộ Feature Tests (`ImpositionProjectAndExportTest.php`) và xác minh toàn bộ suite `Modules/Imposition/tests/Feature` (`11 passed, 142 assertions`).

---

### Giai đoạn C — Giao diện Vuetify 3 & Kiểm thử Thực tế Xưởng In (Milestone 3)

#### Task I8 — Giao diện Frontend `Modules/Imposition` (Vuetify 3 Vuexy) *(ĐÃ HOÀN TẤT ✅)*
- [x] Khai báo `navigation.js` (mục **Bình file In ấn** ngay dưới nhóm `SHOP`, route `admin-imposition`), `services/impositionApi.js` (kèm Bearer blob fetch cho preview ảnh & tải `.pdf`/`.plt`/`.svg`), `stores/imposition.js` (`useImpositionStore` có cache Object URL + polling `TaskCenter`), và `composables/useArtboardViewport.js`.
- [x] **Tab Cài đặt `Bình file & Phôi in` (tích hợp trong `Modules/Settings`):**
  - `ImpositionSettingsTab.vue` + `SheetPresetDialog.vue` gắn trực tiếp vào `SettingsShell.vue` & `Modules/Settings/resources/js/pages/general/index.vue` (hỗ trợ mở nhanh qua `?tab=imposition`).
  - Hiển thị trạng thái Python Engine online/offline, quản lý từng khổ giấy (`330×420`, `330×480`...), upload `.pdf` bon & `.plt` mẫu riêng từng khổ, tự tách phôi bon trắng và hiển thị vùng an toàn `safe_box` + số lượng dấu bon.
- [x] **Màn hình Bình File Studio kiểu Adobe Illustrator (`pages/index.vue` — bố cục 3 vùng chuẩn Vuexy):**
  - **Cột trái (`ImpositionItemsSidebar.vue`):** kéo-thả nhiều ảnh cùng kích thước (`A, B, C...`), sửa trực tiếp tên & số lượng kèm huy hiệu số tờ tách riêng (`ceil(SL_i / N)`) & DPI (Xanh/Vàng/Đỏ); bộ chỉnh tách nền Flood-Fill (thanh trượt ngưỡng trắng `0..80`, công tắc tách lỗ trắng trong) kèm preview nền caro phủ đường bế màu hồng.
  - **Artboard ở giữa (`ImpositionArtboardCanvas.vue`):** bàn Pasteboard + **thước đo `mm`** trên/trái đồng bộ theo zoom/pan (`25%–400%`, cuộn chuột / `Space+Drag`), tờ giấy hiển thị 4 dấu bon + 2 vạch định hướng Malibu + khung an toàn, tái sử dụng 1 `<defs>` hình in & đường bế qua `<use>`, thanh công tắc con mắt cho 5 layer (`Hình in`, `Đường bế`, `Bon & Khung`, `Tràn lề`, `Chạy dao`), thanh chuyển tab Artboard từng mẫu `A / B / C` & tọa độ chuột `(X, Y mm)`.
  - **Cột phải (`ImpositionPropertiesPanel.vue`):** chọn Khổ giấy, Hình dạng, `Rộng × Cao (mm)` có khóa tỷ lệ, `Offset`, `Bleed`, `Khe bế X/Y`, Thuật toán bình, Chính sách tách tờ, KPI (Con/tờ, Tổng tờ, Hiệu suất %, Bảng chia tờ từng mẫu), Tạm tính giá `DC-A3` theo chất liệu, gắn đơn hàng (`LinkOrderDialog.vue`), xuất PDF/PLT/SVG qua Queue & tải trực tiếp từng file + Drawer danh sách phiên (`ImpositionProjectsDrawer.vue`).
- [x] Tương thích Dark/Light mode Vuexy (dùng CSS token `--v-theme-*`), xác nhận route `admin-imposition` trong `typed-router.d.ts` và build `npm run build` sạch (`✓ 1282 modules transformed`, `0` lỗi).

#### Task I9 — Kiểm thử Thực tế Xưởng In & Triển khai VPS *(QA, Calibration & Deploy)*
- [ ] **Test bộ ảnh thực tế:** Tối thiểu 10 mẫu (ảnh Nano Banana 3 nền trắng/ngả kem, tem tròn, tem vuông, tem full màu có tràn lề, nhân vật có mắt/áo trắng, bộ nhiều mẫu).
- [ ] **Kiểm tra chéo trên Adobe Illustrator:**
  - Đo kích thước đường bế chuẩn `0.01 mm`.
  - Xác nhận đường Bezier ít điểm neo, cong mượt.
  - Xác nhận `Mark Layer`, `Assist Layer`, `Cut Layer`, `Print Layer` tách bạch sạch sẽ và dung lượng file nhẹ nhờ Form XObject.
- [ ] **Test in & bế thật tại xưởng Malibu Print:** In 1 tờ mẫu, đưa vào máy bế đọc 4 bon và cắt thử bằng file `.pdf` / `.plt` xuất từ hệ thống → tinh chỉnh thông số mặc định lần cuối.
- [ ] **Triển khai lên VPS (khi người dùng xác nhận deploy):**
  - Cài `.venv` cho `python-engine/` trên VPS, cấu hình `Supervisor` chạy `uvicorn` dưới user `malibuprint` tại `127.0.0.1:8001`.
  - Đồng bộ `IMPOSITION_ENGINE_TOKEN` giữa `.env` Laravel và môi trường Python.
  - Chạy migration, build assets, kiểm tra RAM tổng VPS ổn định (~100–150 MB tăng thêm).

---

## 4. Các Điểm Cần Chốt Trước Khi Bắt Đầu `Task I0`

1. **File mẫu thực tế của xưởng:** Bạn có sẵn 1 cặp `.pdf` (chứa bon) + `.plt` đang cắt ổn định trên máy bế để tôi đọc thông số ở **Task I0** chưa?
2. **Thứ tự ưu tiên:** Bạn muốn chạy tuần tự từ **Task I0 → I4** để **Agent Hoa có tool bình bài & báo giá ngay** (Milestone 1) rồi mới sang **I5 → I8** (xử lý ảnh + xuất PDF + UI), hay làm liền mạch toàn bộ?
3. **Quy tắc tính tiền khi đơn có nhiều nội dung cùng kích thước khác số lượng** (như *Cơm Nắm*): xưởng thường tính theo kiểu **tách tờ riêng từng nội dung** (`∑ ceil(SL_i / N)`) hay **bình gộp chung tờ** (`ceil(Tổng_SL / N)`) làm mặc định?
