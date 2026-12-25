# KẾ HOẠCH TRIỂN KHAI MODULE BÌNH FILE IN ẤN TỰ ĐỘNG (`Modules/Imposition`)

- **Phạm vi:** Tích hợp trực tiếp vào `makerting-app` theo kiến trúc Modular Monolith 4 tầng (`Laravel 12` + `Vue 3 / Vuetify 3 Vuexy` + `Python FastAPI Graphics Engine`).
- **Quy ước nghiệp vụ đã chốt:**
  1. **1 file bình = 1 loại tem, 1 kích thước, 1 hình dạng** (hỗ trợ 1 mẫu lặp lại, bộ `N` mẫu cùng kích thước, và tính tổng số tờ cho đơn nhiều nội dung cùng kích thước nhưng khác số lượng như đơn *Cơm Nắm*).
  2. **Chỉ triển khai Tầng 1 tách nền (OpenCV Edge Flood-Fill)** trong đợt này — giữ nguyên 100% pixel & DPI ảnh gốc, siêu nhẹ RAM trên VPS. Tầng 2 (tách nền AI cho ảnh nền rối) để ngỏ qua interface mở rộng, sẽ quyết định sau.
  3. **Dùng chính file `.pdf` chứa bon & `.plt` mẫu của xưởng làm Phôi chuẩn (`Sheet Preset Template`)** để đảm bảo khớp tuyệt đối cơ khí với máy bế.
  4. **1 bộ não Python dùng chung cho 2 luồng:** Báo giá nhanh không cần ảnh cho **Agent Hoa / `AiWorkflow`** (`< 20ms`) và Bình file xuất PDF/PLT sản xuất trên giao diện Web — bảo đảm số con/tờ lúc báo giá và lúc in **trùng khớp 100%**.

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
│             PYTHON GRAPHICS ENGINE (`python-engine/`)                   │
│  FastAPI + Uvicorn (user: malibuprint, ~100–150 MB RAM)                 │
│  ├── POST /health                                                       │
│  ├── POST /presets/inspect   (Đọc kích thước, bon, header từ PDF & PLT) │
│  ├── POST /layout/calculate  (Thuần toán học < 20ms — cho Agent & UI)   │
│  ├── POST /items/analyze     (OpenCV Flood-Fill, Trim, DPI, Bezier)     │
│  └── POST /exports/generate  (PDF đa Layer trên phôi bon + .PLT + .SVG) │
└─────────────────────────────────────────────────────────────────────────┘
```

### Nguyên tắc kiến trúc bắt buộc
- **Phụ thuộc 1 chiều:** `Modules/Imposition` không import trực tiếp Model từ `Modules/Product` hay `Modules/Order`; tra cứu bậc giá `DC-A3` qua Contract đặt tại `Modules/Core`.
- **Không cài Tailwind / Inertia:** Giao diện viết 100% bằng Vuetify 3 (Vuexy) theo [FRONTEND_FOLDER_NAMING_STANDARD.md](architecture/FRONTEND_FOLDER_NAMING_STANDARD.md).
- **Bảo mật nội bộ:** Python chỉ lắng nghe `127.0.0.1:8001`, xác thực `X-Internal-Token`, khóa đường dẫn (`realpath` path-jail) chỉ đọc/ghi bên trong `storage/app/imposition/`.
- **Không dùng `potrace` & không preload `rembg`:** Dùng khớp đường cong **Cubic Bezier thuần Python (`numpy`)** để cài đặt gọn nhẹ trên cả Windows và Linux, tránh OOM trên VPS.

---

## 2. Cấu trúc Thư mục Dự kiến

### 2.1. Python Engine (`d:\web\makerting-app\python-engine\`)
```text
python-engine/
├── .venv/                          # Môi trường ảo (không commit Git)
├── requirements.txt                # fastapi, uvicorn, opencv-python-headless, numpy, Pillow, pyclipper, PyMuPDF, pikepdf, pytest
├── app/
│   ├── main.py                     # FastAPI app, X-Internal-Token middleware, /health
│   ├── config.py                   # ALLOWED_BASE_DIR, INTERNAL_TOKEN, limits
│   ├── security.py                 # Path-jail validator (realpath allowlist)
│   ├── schemas/                    # Pydantic request/response DTOs
│   ├── services/
│   │   ├── background/
│   │   │   ├── base.py             # BackgroundRemoverStrategy (mở sẵn cổng cho Tầng 2 sau này)
│   │   │   └── flood_fill.py       # Tầng 1: OpenCV Edge Flood-Fill + De-fringing + Auto-Trim
│   │   ├── contour/
│   │   │   ├── extractor.py        # cv2.findContours + lọc đốm nhiễu < 0.5mm²
│   │   │   ├── offset_bleed.py     # PyclipperOffset (+/0/-) + Outward Bleed (+1..2mm)
│   │   │   ├── bezier_fit.py       # RDP + Cubic Bezier Fitting thuần Python (Schneider + numpy)
│   │   │   └── classifier.py       # Nhận diện RECTANGLE / CIRCLE_ELLIPSE / FREEFORM
│   │   ├── nesting/
│   │   │   ├── rect_solver.py      # 0°/90° + 2-Block Guillotine
│   │   │   ├── circle_solver.py    # 4 chế độ (Grid, Honeycomb ngang/dọc, Variable-Pitch)
│   │   │   ├── freeform_solver.py  # Min-bbox + 180° Pairwise Complementary (NFP)
│   │   │   ├── set_planner.py      # Bình bộ N mẫu bằng nhau & Mixed-Quantity tính tổng tờ
│   │   │   └── path_sorter.py      # Snake Path Sorting + căn giữa khối bình
│   │   └── export/
│   │       ├── preset_inspector.py # Đọc kích thước trang, vùng Assist/Bon từ PDF & header PLT
│   │       ├── pdf_builder.py      # Overlay lên phôi PDF bon + Form XObject 300 DPI + OCG/Spot Cut Layer
│   │       └── plt_svg_builder.py  # Xuất .PLT đúng header/tọa độ mẫu & .SVG
└── tests/                          # pytest cho từng solver & contour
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

#### Task I0 — Khảo sát Phôi Chuẩn Xưởng & Thông số VPS *(Pre-Flight Calibration)*
- [ ] Nhận **1 cặp file mẫu thật** của xưởng Malibu Print: `1 file .pdf` (chứa bon + Assist Layer) và `1 file .plt` (đang cắt chuẩn trên máy bế).
- [ ] Đo & ghi nhận thông số kỹ thuật chuẩn:
  - Kích thước trang PDF (`mm`), tọa độ & đường kính 4 dấu bon, vùng làm việc an toàn (`safe_box_mm`).
  - Quy ước đường bế máy đang nhận: tên OCG Layer (`Cut Layer`), độ dày nét (`0.25pt`), có cần **Spot Color** (vd `CutContour`) hay chỉ màu stroke quy ước?
  - Hệ màu in xưởng chấp nhận: giữ `RGB` hay bắt buộc convert `CMYK` (ICC profile)?
  - Cấu trúc `.plt` mẫu: lệnh header/footer, tỉ lệ `units/mm` (vd `40`), gốc tọa độ `(0,0)` và chiều trục `X/Y`.
- [ ] Kiểm tra nhanh trên VPS: phiên bản Python (`>= 3.11`), RAM trống thực tế và cấu trúc `Supervisor` hiện tại.

#### Task I1 — Khởi tạo Hạ tầng Python Engine (`python-engine/`) & Bảo mật Nội bộ
- [ ] Tạo thư mục `python-engine/`, môi trường ảo `.venv`, file `requirements.txt` (không chứa `rembg` và `potrace`).
- [ ] Xây dựng khung FastAPI (`main.py`), cổng nội bộ `127.0.0.1:8001`, endpoint `GET /health`.
- [ ] Viết middleware xác thực `X-Internal-Token` và hàm kiểm tra `realpath` path-jail (chặn mọi đường dẫn ngoài thư mục lưu trữ được cấp phép).
- [ ] Viết script khởi chạy dev trên Windows & mẫu config `Supervisor` (Linux, `user=malibuprint`).
- [ ] Viết bộ test `pytest` xác minh health check, từ chối token sai và từ chối path traversal (`../../.env`).

#### Task I2 — Engine Thuật toán Bình Bài Thuần Số Học (`/layout/calculate`)
- [ ] Cài đặt tính toán **Vùng bình khả dụng** từ khổ giấy + lề 4 cạnh (hoặc `safe_box_mm` đọc từ phôi PDF bon).
- [ ] **Solver 1 — Vuông / Chữ nhật (`rect_solver.py`):** So sánh `0°`, `90°`, và chế độ **2-Block Guillotine** (nhét bù dải thừa xoay `90°`, có công tắc bật/tắt).
- [ ] **Solver 2 — Tròn / Elip (`circle_solver.py`):** Chạy 4 phương án và tự chọn cao nhất: Lưới vuông, Honeycomb ngang `60°`, Honeycomb dọc `90°`, và **Variable-Pitch Honeycomb** (giãn bước tự động ép thêm hàng/cột, cho phép dòng chẵn/lẻ `k / k-1`).
- [ ] **Bộ tính số tờ (`set_planner.py`):**
  - Chế độ 1 mẫu lặp lại (`qty` → `items_per_sheet`, `sheets_needed`, `actual_items`, `waste_percent`).
  - Chế độ bộ `N` mẫu bằng nhau (*Step & Repeat Set*).
  - Chế độ **nhiều nội dung cùng kích thước khác số lượng** (như *Cơm Nắm*: nhận mảng `quantities[]`, hỗ trợ cả 2 quy tắc *tính tách từng mẫu* `∑ ceil(q_i / N)` và *gộp tờ* `ceil(∑ q_i / N)`).
- [ ] **Snake Path Sorting (`path_sorter.py`):** Sắp xếp tọa độ zíc-zắc liên tục & căn giữa toàn khối bình trên tờ giấy.
- [ ] Mở endpoint `POST /layout/calculate` (`< 20ms`, không cần ảnh) và viết bộ `pytest` kiểm chứng kết quả toán học với các kích thước phổ biến (`3×3`, `4×4`, `5×5`, `6×6`, `4×6`, `5×8 cm`).

#### Task I3 — Khởi tạo `Modules/Imposition` (Database, Phôi Bon & Client Kết nối Python)
- [ ] Khởi tạo module `Modules/Imposition` theo `BACKEND_FOLDER_NAMING_STANDARD.md`, bật trong `modules_statuses.json`.
- [ ] Tạo 3 migrations & Models:
  - `imposition_sheet_presets`: `name`, `code`, `width_mm`, `height_mm`, `margin_top/right/bottom/left_mm`, `safe_box_json`, `default_gap_mm`, `template_pdf_path` (phôi bon), `template_plt_path` (mẫu cắt), `plt_profile_json` (header/footer/scale/origin đã phân tích), `cut_layer_config_json`, `is_default`, `is_active`.
  - `imposition_projects`: `code`, `title`, `order_id` (nullable), `sheet_preset_id`, `shape`, `width_mm`, `height_mm`, `offset_mm`, `bleed_mm`, `gap_x_mm`, `gap_y_mm`, `layout_mode`, `layout_result_json`, `export_pdf_path`, `export_plt_path`, `export_svg_path`, `status`, `created_by`.
  - `imposition_items`: `project_id`, `sort_order`, `label`, `quantity`, `original_path`, `processed_path`, `bg_removal_mode`, `bg_tolerance`, `remove_inner_holes`, `trim_width_px`, `trim_height_px`, `effective_dpi`, `contour_svg_path`, `detected_shape`.
- [ ] Viết `ImpositionEngineClient` (đọc config từ `config/imposition.php`, `connectTimeout(3)`, `timeout(30)` cho preview, `timeout(180)` cho export, kèm unit test `Http::fake()`).
- [ ] Viết `POST /presets/inspect` bên Python + CRUD `ImpositionPresetController` bên Laravel: khi upload `.pdf` bon & `.plt` mẫu, hệ thống tự đọc kích thước/bon/header và lưu vào preset.
- [ ] Đăng ký phân quyền Spatie (`imposition.view`, `imposition.create`, `imposition.export`, `imposition.manage_presets`) qua `RegisterIdentity`.

#### Task I4 — Tích hợp Tool Bình Bài & Báo Giá cho Agent Hoa (`Milestone 1`)
- [ ] Khai báo `SheetPricingDirectoryContract` tại `Modules/Core` và implement tại `Modules/Product` (tra bảng giá theo bậc tờ của `DC-A3` theo chất liệu: `GIAY`, `NHUA`, `TRONG`...).
- [ ] Rà soát & bổ sung bậc giá `> 50 tờ` cho sản phẩm `DC-A3` (hoặc cấu hình công thức giá khi vượt bậc cao nhất) để xử lý mượt các đơn lớn như *Cơm Nắm*.
- [ ] Viết `ImpositionQuoteService` & `ImpositionQuoteTool` (`imposition.calculate_and_quote`), đăng ký vào `AiAgentStudio` qua `RegisterAiStudio`.
  - Input: hình dạng (`tròn`/`vuông`/`chữ nhật`/`oval`), kích thước `mm`, chất liệu decal, số lượng (1 mẫu hoặc danh sách nhiều vị cùng size), tùy chọn ghép tờ hay in tách vị.
  - Output: số con/tờ, phương án bình tối ưu, tổng số tờ cần in, tổng số tem thực nhận, đơn giá/tờ theo bậc `DC-A3`, tổng thành tiền và giá quy đổi/tem.
- [ ] Cập nhật Skill tư vấn tem nhãn để Agent Hoa chủ động gọi `imposition.calculate_and_quote` khi khách hỏi tem tính theo tờ, sau đó nối thẳng sang `order.chat_draft_and_quote` lên đơn nháp & xuất ảnh báo giá.
- [ ] Viết Feature Test xác nhận Agent / Tool báo giá khớp 100% giữa ca 1 mẫu và ca nhiều vị kiểu *Cơm Nắm*.

---

### Giai đoạn B — Engine Xử lý Ảnh, Đường Bế & Xuất File Sản Xuất (Milestone 2)

#### Task I5 — Python Xử lý Ảnh (Tầng 1 OpenCV Flood-Fill) & Đường Bế Bezier Mượt
- [ ] Xây dựng `BackgroundRemoverStrategy` (interface chuẩn để tương lai có thể cắm Tầng 2 mà không đổi pipeline).
- [ ] **Tầng 1 (`flood_fill.py`):**
  - Edge Flood-Fill từ 4 biên với `tolerance` tùy chỉnh (mặc định nhận diện vùng sáng `240–255`), bảo toàn 100% chi tiết trắng nằm bên trong hình.
  - Công tắc tùy chọn *"Tách cả lỗ trắng khép kín bên trong"*.
  - Edge Anti-aliasing & De-fringing (khử viền sáng trắng/răng cưa).
  - Auto-Trim cắt sát hộp bao thật và xuất PNG trong suốt.
- [ ] **Chuẩn hóa kích thước & DPI:**
  - Hỗ trợ 2 chế độ: *tính theo kích thước Hình in* và *tính theo kích thước Thành phẩm bế*.
  - Cảnh báo DPI: `>= 250` (Tốt), `150–249` (Trung bình), `< 150` (Cảnh báo vỡ nét).
- [ ] **Đường bế Vector (`contour/`):**
  - `cv2.findContours` (`RETR_EXTERNAL` / `RETR_CCOMP`) + lọc nhiễu `< 0.5 mm²`.
  - `PyclipperOffset` (`JT_ROUND`) cho `offset > 0` (viền trắng), `offset = 0`, `offset < 0` (`-0.15 mm`).
  - **Outward Bleed (`+1..2 mm`):** Tự động nhân/phản chiếu viền màu ngoài cùng ra thêm vùng tràn lề cho tem full nền màu (không bị lẹm chữ khi dao bế lệch cơ khí nhẹ).
  - Khớp đường cong **Cubic Bezier thuần Python** (RDP + Schneider fitting trên `numpy`) → xuất đường bế chỉ gồm vài chục điểm neo cong mượt.
  - `Shape Classifier` tự phân loại `RECTANGLE` / `CIRCLE_ELLIPSE` / `FREEFORM`.
- [ ] Mở endpoint `POST /items/analyze` trả về ảnh PNG đã trim, đường bế SVG, DPI và hình dạng nhận diện.

#### Task I6 — Solver Die-cut `180°` & Xuất PDF Đa Layer (Overlay Phôi Bon) + `.PLT` / `.SVG`
- [ ] **Solver 3 (`freeform_solver.py`):** Quét góc xoay tối ưu min-bbox + ghép cặp đối đầu `180°` (`Pairwise Complementary Nesting`) tạo cụm đôi, so sánh với xếp đơn để chọn số lượng cao nhất.
- [ ] **PDF Builder (`pdf_builder.py`):**
  - Quy đổi chính xác `1 mm = 72 / 25.4 pt`.
  - Mở đúng file **phôi PDF chứa bon** (`template_pdf_path`) của preset làm nền (bảo toàn `Mark Layer` & `Assist Layer`).
  - Nhúng ảnh PNG đã xử lý qua **PDF Form XObject** (1 ảnh gốc dùng cho toàn bộ tờ → file nhẹ mà vẫn nét `300 DPI`; chuyển CMYK nếu Task I0 xác nhận máy in yêu cầu).
  - Vẽ `Cut Layer` bằng đường Bezier mượt (`0.25pt`, đúng màu / **Spot Color `CutContour`** theo kết quả Task I0), sắp xếp theo `Snake Path Sorting`.
- [ ] **PLT / SVG Builder (`plt_svg_builder.py`):**
  - Sinh `.plt` bám sát header/footer, tỉ lệ đơn vị và hệ tọa độ gốc đã trích từ file `.plt` mẫu của preset.
  - Sinh `.svg` đường cắt dự phòng.
- [ ] Mở endpoint `POST /exports/generate` và viết `pytest` kiểm tra số layer, kích thước trang `0.01 mm`, sự tồn tại của Form XObject và cú pháp file `.plt`.

#### Task I7 — Laravel API Bình File, Queue `TaskCenter`, Dọn File Tạm & Liên kết `Order`
- [ ] Xây dựng bộ REST API chuẩn `/api/v1/admin/imposition/*` (`BaseResponse` + `FormRequest` + `Resource`):
  - `POST /projects` & `GET /projects`, `GET /projects/{id}` (quản lý phiên bình).
  - `POST /projects/{id}/items/analyze` (upload ảnh validate mime/size → gọi Python `/items/analyze` → lưu `imposition_items`).
  - `POST /projects/{id}/preview-layout` (gọi Python `/layout/calculate` → trả sơ đồ tọa độ & thống kê tức thì `< 0.2s`).
  - `POST /projects/{id}/export` (dispatch `GenerateImpositionExportJob` lên Queue).
  - `GET /projects/{id}/download/{type}` (`pdf` | `plt` | `svg` — stream tải về có kiểm quyền).
  - `PATCH /projects/{id}/link-order` (gắn hoặc gỡ liên kết đơn hàng `Order`).
- [ ] Triển khai `GenerateImpositionExportJob` + `ImpositionExportTaskCenterAdapter` đăng ký qua `RegisterTaskCenter` để theo dõi tiến trình xuất file nặng trực quan.
- [ ] Tạo `CleanupImpositionTempFilesCommand` đăng ký lịch chạy hàng đêm (dọn file nháp/upload chưa gắn đơn sau `N` ngày).
- [ ] Viết bộ Feature Tests cho toàn bộ API & Job (dùng `Http::fake()`).

---

### Giai đoạn C — Giao diện Vuetify 3 & Kiểm thử Thực tế Xưởng In (Milestone 3)

#### Task I8 — Giao diện Frontend `Modules/Imposition` (Vuetify 3 Vuexy)
- [ ] Khai báo `navigation.js`, `impositionApi.js`, `stores/imposition.js` (`useImpositionStore`).
- [ ] **Màn hình Phôi Khổ Giấy (`presets/index.vue` + `ImpositionPresetEditorDialog.vue`):**
  - Danh sách khổ giấy chuẩn (`330×420`, `330×480`...), upload file `.pdf` chứa bon & `.plt` mẫu, hiển thị vùng làm việc an toàn sau khi hệ thống đọc tự động.
- [ ] **Màn hình Bình File Chính (`ImpositionWorkspace.vue` — bố cục 2 cột chuẩn Vuexy):**
  - **Cột trái (Mẫu & Thông số):**
    - Kéo-thả 1 hoặc `N` ảnh cùng kích thước, sắp thứ tự dòng.
    - Chỉnh tách nền Flood-Fill (thanh trượt ngưỡng trắng, công tắc tách lỗ trong) & xem trước ảnh trên nền caro + đường bế hồng trực tiếp.
    - Nhập `Rộng × Cao (mm)` (khóa/mở tỷ lệ, chọn mode *Hình in* vs *Thành phẩm bế*), `Offset (mm)`, `Tràn lề Bleed (mm)`, chọn Khổ giấy, Khe bế (`gap`), Chế độ bình, Số lượng cần in.
    - Huy hiệu cảnh báo DPI (Xanh / Vàng / Đỏ).
  - **Cột phải (Bản vẽ Tờ giấy & Kết quả):**
    - Khung `Canvas + SVG Overlay` hỗ trợ zoom/pan, công tắc bật/tắt layer (`Hình in`, `Đường bế`, `Bon định vị`, `Khung an toàn`).
    - Thẻ thống kê nổi bật: **Phương án tối ưu**, **Số con / tờ**, **Tổng số tờ**, **Hiệu suất giấy (%)**, **Tạm tính giá DC-A3**.
    - Thanh hành động: **Gắn vào Đơn hàng**, **Xuất PDF In & Bế**, **Tải `.PLT` / `.SVG`** (hiển thị trạng thái realtime từ `TaskCenter`).
- [ ] Kiểm tra tương thích Dark/Light mode của Vuexy và build Vite sạch không lỗi.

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
