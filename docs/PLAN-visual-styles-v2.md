# Kế hoạch nâng cấp Visual Styles V2 (8 DNA · Đa ảnh tham chiếu · Thiết kế cho khách)

- **Mã tài liệu:** `PLAN-VISUAL-STYLES-V2`
- **Ngày cập nhật:** 28/12/2026
- **Trạng thái tổng thể:** **Giai đoạn 1 đã hoàn tất ✅ (commit `75fbc567`)** · Giai đoạn 2–3 sẵn sàng triển khai
- **Kiến trúc tuân thủ:**
  - Laravel 12 Modular Monolith (`docs/architecture/BACKEND_FOLDER_NAMING_STANDARD.md`)
  - Python Engine dùng chung (`docs/architecture/PYTHON_ENGINE_GUIDE.md`)
  - Vue 3 + Vuetify 3 / Vuexy (`docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`)

---

## 1. Mục tiêu & Quyết định kiến trúc đã chốt

Chuyển `Modules/VisualStyle` từ hệ thống **nhiếp ảnh 5 DNA, 1 ảnh mẫu** sang nền tảng **quản trị phong cách & phối trộn thiết kế 8 DNA, đa ảnh tham chiếu** phục vụ thực tế xưởng in (tem nhãn 2D, logo, in lụa ly, bao bì/menu, minh họa, mockup/ảnh sản phẩm).

### Quyết định hạ tầng & nguyên tắc an toàn
1. **Giữ nguyên 100% 5 DNA cũ & dữ liệu v1:** không đổi khóa gốc (`composition`, `camera`, `lighting`, `environment`, `color_mood`) và giữ Tab 6 `subject_rules` độc lập (không tính là DNA thứ 9). Chỉ bổ sung trường 2D tùy chọn và thêm **3 DNA mới**: `typography`, `illustration`, `decoration`.
2. **Tái dùng hạ tầng có sẵn (tối ưu VPS nhỏ):**
   - **Không dựng thêm PostgreSQL thứ 2** ngay từ đầu — tái dùng `CoreAiEmbeddingContract` (API embedding, 0 MB RAM VPS) và `VectorIndexContract` (lưu vector float32 trong DB hiện tại + Python NumPy cosine, tách biệt không gian `entity_type` khỏi Q&A; sẵn sàng chuyển `pgvector` khi vượt ngưỡng).
   - **Không cài image encoder nặng RAM (CLIP/SigLIP)** trên VPS ở giai đoạn đầu; dùng Python Engine chung (`/api/visual-styles/*`) tận dụng `opencv-python-headless`, `Pillow`, `numpy`, `scikit-learn` sẵn có.
3. **Tách rõ 3 lớp khi thiết kế:**
   - **Style** (thẩm mỹ 8 DNA đã phát hành).
   - **Brief** (yêu cầu đơn hiện tại: tên quán, loại quả, màu nền, kích thước mm, mục giữ/đổi/bỏ).
   - **Print Profile** (giới hạn kỹ thuật xưởng: số màu mực, nét tối thiểu, vùng an toàn, đường bế).
4. **Ranh giới Agent:** Agent tư vấn gửi brief → Agent thiết kế (`visual_style.art_director`) tìm/phối Style và tạo concept trả ngược lại, **không tự gửi trực tiếp Zalo**.
5. **Quyền riêng tư ảnh khách:** ảnh `source_type = customer` tự mặc định `usage_scope = case_only` và `allow_image_gen_ref = false`.

---

## 2. Tổng quan tiến độ 3 giai đoạn

| Giai đoạn | Tương đương Plan gốc | Trọng tâm | Trạng thái |
|---|---|---|---|
| **Giai đoạn 1** | V0 – V2 | Nền 8 DNA, 6 Preset, Đa ảnh tham chiếu + Crop, Python đo màu Lab/hash, Tổng hợp Diff & Rollback | **Hoàn tất ✅ (`75fbc567`)** |
| **Giai đoạn 2** | V3 – V4 | Vector index 8 DNA, Tìm kiếm 3 kiểu (chữ/ảnh/kết hợp), Playground, DNA Mixing 3 lớp, 2 Tool & Skill 2D cho Agent | Chờ triển khai |
| **Giai đoạn 3** | V5 – V6 | Bộ 30 brief kiểm thử A/B/C, phản hồi vận hành (`visual_matches`), công tắc tự chọn & gợi ý biến thể | Chờ triển khai |

---

## 3. Giai đoạn 1 — Nền 8 DNA, Đa ảnh tham chiếu, Python Analyzer & Versioning (HOÀN TẤT ✅)

- **Commit trên `main`:** `75fbc567` (`56 files changed, +7153 / -47`)
- **Kết quả kiểm thử:**
  - Laravel PHPUnit (`Modules/VisualStyle/tests` — Unit + Feature): **55 / 55 passed (524 assertions, 0 errors)**
  - Python Engine (`pytest` toàn bộ `services/python-engine/tests`): **78 passed, 1 skipped, 0 failed**
  - Backfill idempotency (`php artisan visual-style:backfill-v2`): **Pass (`+0` bản ghi trùng khi chạy lại)**
  - Vite Production Build (`npm run build`): **0 lỗi (`1307 modules`, `24.71s`)**
  - API Routes: **23 routes** (`10` cũ + `13` V2 mới)

### Chi tiết các task đã hoàn thành
- [x] **Task 1.1 — Database Schema, 5 Enum, 4 Model & Backfill Idempotent**
  - Migration `2026_12_28_000001_create_visual_style_v2_tables.php`: thêm `design_type`, `active_version_number`, `draft_dna_json`, `field_locks_json` vào `visual_styles`; tạo 4 bảng mới `visual_references`, `visual_style_references`, `visual_reference_analyses`, `visual_style_versions`.
  - 5 Enum: `VisualDesignType`, `VisualReferenceSource`, `VisualReferenceRole`, `VisualReferenceUsageScope`, `VisualStyleVersionStatus`.
  - 4 Model: `VisualReference`, `VisualStyleReference`, `VisualReferenceAnalysis`, `VisualStyleVersion` + mở rộng quan hệ trên `VisualStyle`.
  - Lệnh `php artisan visual-style:backfill-v2` (idempotent, giữ nguyên ID, `dna_json` 5 nhóm & `subject_rules` của Style v1 cũ).
- [x] **Task 1.2 — Định nghĩa 8 DNA, 6 Preset & `VisualStyleDnaAdapter`**
  - File `config/dna_v2.php` (giữ nguyên `config/dna_field.php`): mở rộng trường 2D tùy chọn trong 5 nhóm cũ, thêm 3 nhóm mới (`typography`, `illustration`, `decoration`), 6 Preset (`print_label`, `logo`, `cup_screen_print`, `illustration`, `packaging_menu`, `product_photo`), `subject_rule_roles`.
  - `VisualStyleDnaAdapter`: đọc mượt v1/v2, giữ khóa lạ (`extra_fields`) & Tab 6 `subject_rules`, đặt 3 nhóm mới `unset` khi nâng từ v1, tự ẩn/bỏ thông số ống kính cho đồ họa 2D khi xuất snapshot (`VisualStyleSnapshotService`), bắt xung đột `required_motifs` ∩ `excluded_motifs`.
  - Mở rộng `VisualStyleDnaDefinition` & `/api/v1/admin/visual-style/styles/options` (giữ nguyên toàn bộ key v1).
- [x] **Task 1.3 — Python Visual Styles Analyzer (`/api/visual-styles/*`)**
  - Feature cô lập `services/python-engine/app/features/visual_styles/`: `POST /analyze-image` & `POST /check-duplicates` (chuẩn hóa EXIF, cắt `crop_rect`, loại pixel nền trong suốt PNG, đo bảng màu K-Means CIE Lab kèm tỷ lệ `%`, độ sáng/bão hòa/mật độ cạnh Canny, `sha256` / `phash` / `dhash`, xác thực `X-Internal-Token` & `resolve_safe_path` path-jail).
  - Client Laravel `VisualStylePythonClient` tiêm `PythonEngineClientContract` (`Modules/Core`), fallback an toàn khi Python tắt (vẫn kiểm tra trùng `sha256` bằng PHP).
- [x] **Task 1.4 — Giải mã 8 DNA V2, Chống ghi đè stale & Tổng hợp Diff**
  - `VisualStyleDnaDefinition::schemaV2()` / `normalizeDnaV2()` + Agent Preset `visual_style.dna_analyzer_v2` (tách riêng `content_exclusions`).
  - `VisualReferenceService`: mặc định quyền riêng tư ảnh khách (`case_only`), `updateCrop()` tăng `revision` & đánh dấu `is_stale`, check trùng, gắn/gỡ nhiều ảnh kèm vai trò.
  - `VisualStyleAnalyzerService::analyzeReferenceV2()`: kết hợp Python + Vision AI + stale-revision guard.
  - `VisualStyleAggregationService`: chỉ tính ảnh đủ vai trò theo từng nhóm, loại phản ví dụ, gộp họ ảnh `duplicate_family_key`, giữ nguyên trường khóa (`field_locks_json`), chỉ ghi `draft_dna_json` kèm bảng Diff.
- [x] **Task 1.5 — Phiên bản bất biến, Rollback & 13 REST API V2**
  - `VisualStyleVersionService`: `publishDraft()`, `rollbackToVersion()` (ghi audit mới & giữ nguyên nháp dở), `listVersions()`.
  - `AnalyzeVisualReferenceJob` (queue `ai-agent` + `TaskCenter`).
  - `VisualReferenceController`, `VisualStyleV2Controller`, `VisualReferenceResource` & đăng ký routes trong `Modules/VisualStyle/routes/api.php`.
- [x] **Task 1.6 — Giao diện Vue 3 / Vuexy V2**
  - `visualStyleV2Api.js` + 5 component trong `components/v2/` (`VisualStyleV2WorkspacePanel`, `VisualStyleDna8EditorCard`, `VisualStyleReferencesPanel` có Crop, `VisualStyleDiffPublishPanel`, `VisualStyleVersionsPanel`) nhúng trong `VisualStyleEdit.vue` song song với tab 5 DNA gốc.
- [x] **Task 1.7 — Kiểm thử tổng thể & Sửa stub cũ**
  - Thêm đầy đủ Feature tests (`VisualStyleV2FoundationTest`, `VisualStyleDnaAdapterV2Test`, `VisualStylePythonClientTest`, `VisualStyleReferenceAggregationTest`, `VisualStyleVersionAndApiV2Test`) + `test_visual_styles_endpoints.py`.
  - Cập nhật stub `TaskTrackerContract::requeue()` trong `AnalyzeVisualStyleJobTest.php`.

---

## 4. Giai đoạn 2 — Tìm Style Thông minh, Playground & DNA Mixing cho Agent Thiết kế (V3–V4)

**Mục tiêu:** Khi khách gửi mô tả / ảnh / cả hai (vd: *"kiểu chữ và nét vẽ như ảnh nhãn dâu này, đổi sang xoài, nền be, bỏ nhân vật, tên CHÚT lớn hơn, khổ 4×7cm"*), hệ thống tự tìm đúng **Top 3 Style** (kể cả khi ảnh mẫu trong kho là nhãn cà phê), phối trộn 3 lớp không làm đổi Style gốc và giữ cố định phiên bản khi khách chỉ sửa chi tiết nhỏ (vd: sửa SĐT).

### Danh sách task dự kiến
- [ ] **Task 2.1 — Chỉ mục Vector 8 DNA & Bảng lưu Bản phối (`visual_style_embeddings` & `visual_style_mixes`)**
  - Tạo migration lưu:
    - `visual_style_embeddings` (hoặc tái dùng `VectorIndexContract` với `entity_type = 'visual_style_dna'` tách biệt hoàn toàn khỏi Q&A) đánh chỉ mục từ mô tả phong cách 8 DNA, kỹ thuật vẽ, kiểu chữ, bảng màu, nhãn loại thiết kế — **loại trừ 100% `content_exclusions`**.
    - `visual_style_mixes` lưu bản phối theo `(case_id, brief_version, style_id, style_version, dna_sources_json, overrides_json, print_profile_json, resolved_dna_json, status, locked_by_user)`.
    - `visual_matches` lưu lịch sử đề xuất Top 3, điểm từng kênh, lựa chọn cuối và lý do đổi/từ chối (chuẩn bị sẵn cho Giai đoạn 3).
  - Đồng bộ vector tự động khi `publishDraft()` / `rollbackToVersion()` / thu hồi quyền ảnh.
- [ ] **Task 2.2 — Dịch vụ Tìm kiếm & Xếp hạng 3 kiểu (`VisualStyleMatchService`)**
  - Hỗ trợ đủ 3 truy vấn: **chỉ văn bản**, **chỉ ảnh** (qua Vision mô tả phong cách + bảng màu Python), và **ảnh + tin nhắn kết hợp** (tự vô hiệu tiêu chí khách đã ghi đè, vd bỏ tiêu chí màu hồng/quả dâu khi khách đòi nền be/xoài).
  - Kết hợp xếp hạng RRF có trọng số (`sum w/(k + rank)`, `k = 10`, trọng số khởi điểm: mô tả 4, đặc trưng DNA 2, bảng màu Lab Python 1; sẵn sàng cộng kênh vector ảnh 3 khi bật image encoder).
  - Khử nhân trọng số ảnh cùng họ (`duplicate_family_key`), trả tối đa **3 phương án** kèm lý do cụ thể & phần cần chỉnh; trả `no_match` khi không có ứng viên đạt ngưỡng hoặc `needs_clarification` khi yêu cầu khách mâu thuẫn.
- [ ] **Task 2.3 — Dịch vụ Phối trộn DNA 3 lớp (`VisualStyleMixResolverService`)**
  - Hợp nhất theo thứ tự ưu tiên: (1) Quyền & giới hạn kỹ thuật `Print Profile` & nội dung khóa bắt buộc → (2) Yêu cầu mới nhất của khách theo từng trường → (3) Nguồn ảnh chỉ định cho từng nhóm (`composition: ref_01`, `typography: ref_02`, `illustration: ref_03`, `color_mood: brief_v3`) → (4) Style đã phát hành.
  - Tự loại bỏ trường ống kính/camera cho thiết kế 2D, kiểm tra xung đột họa tiết & giữ nguyên Style/bố cục đã chốt khi khách nhắn *"giữ nguyên, chỉ sửa số điện thoại"*.
  - Cảnh báo rõ yêu cầu kiểm tra OCR/dựng lớp chữ chỉnh sửa được với tên riêng, dấu tiếng Việt (`CHÚT`, `BẾP NHÀ MỠ`, `TRÀ SỮA HẠT`) và SĐT.
- [ ] **Task 2.4 — Đăng ký 2 Tool & Skill 2D cho Agent Thiết kế (`visual_style.art_director`)**
  - Đăng ký qua `AgentToolRegistryContract`:
    - `visual_style.search`: nhận brief/ảnh/ràng buộc → trả Top 3 Style + lý do / `no_match` / `needs_clarification`.
    - `visual_style.resolve_mix`: chốt bản phối theo `case_id` & `brief_version`, xuất JSON gọn sạch để dựng prompt tạo ảnh (không truyền cả thư viện hay nội dung mẫu cũ).
  - Tạo Skill mới chuyên cho **Thiết kế Tem nhãn / Logo / In lụa / Bao bì 2D** (bổ sung cạnh `LandscapePhotographySkill`).
  - Cập nhật `VisualStyleArtDirectorPreset` ưu tiên gọi `visual_style.search` → `visual_style.resolve_mix` trước khi gọi `media.generate_image`, trả kết quả về cho Agent tư vấn.
- [ ] **Task 2.5 — REST API & Giao diện Playground (0 tốn tiền tạo ảnh)**
  - API: `POST /styles/match`, `POST /styles/mix/resolve`, `GET /styles/mixes/{caseId}`.
  - UI Tab **Playground** (`VisualStylePlaygroundPanel.vue`): nhập tin nhắn brief + thả ảnh tham khảo + chọn loại thiết kế/khổ mm → xem ngay **Top 3 Style đề xuất**, phần *Giữ lại*, *Ghi đè*, *Loại trừ*, *Cảnh báo xung đột/kỹ thuật* mà **chưa gọi model tạo ảnh**.
- [ ] **Task 2.6 — Kiểm thử nghiệm thu Giai đoạn 2 (bao gồm ca xuyên suốt `CHÚT`)**
  - Feature test cho cả 3 kiểu truy vấn, khử trùng họ ảnh, `no_match`, `needs_clarification`, khóa bản phối khi chỉ sửa SĐT, và ca đầy đủ *nhãn dâu nền hồng có nhân vật → xoài, nền be, bỏ nhân vật, tên CHÚT lớn hơn, 40×70mm*.
  - Đảm bảo `npm run build` 0 lỗi.

---

## 5. Giai đoạn 3 — Bộ 30 Brief Kiểm thử, Phản hồi Vận hành & Gợi ý Biến thể (V5–V6)

**Mục tiêu:** Đo lường thực tế độ chính xác trước khi bật chế độ **Agent tự chọn Style**, đồng thời thu thập phản hồi để kho Style ngày càng chuẩn hơn mà không bao giờ tự phát hành sai.

### Danh sách task dự kiến
- [ ] **Task 3.1 — Xây kho mẫu chuẩn 30 ảnh (6 nhóm × 5 ảnh) & Bộ 30 Brief độc lập**
  - 6 nhóm khởi đầu: *Minimal Typography*, *Line Art một màu*, *Chibi dễ thương*, *Watercolor thực phẩm*, *Vintage thủ công*, *Tết truyền thống* (gắn nhãn riêng theo mùa, kỹ thuật vẽ, ngành hàng, kỹ thuật in).
  - 30 brief kiểm thử tách ngoài kho tham chiếu (10 chỉ chữ, 10 chỉ ảnh, 10 kết hợp) gồm cả cặp *cùng chủ thể khác phong cách* và *khác chủ thể cùng phong cách*.
- [ ] **Task 3.2 — Chạy Đánh giá so sánh A / B / C & Theo dõi KPI**
  - So sánh cùng kho, cùng brief: **A** (5 DNA cũ) vs **B** (8 DNA mới) vs **C** (8 DNA + vector & đặc trưng màu Python).
  - Đo: **Top-1**, **Top-3** (mục tiêu pilot **≥ 80%**), tỷ lệ từ chối đúng `no_match`, **0 vi phạm** ràng buộc bắt buộc (không lọt logo/SĐT mẫu, đúng khổ `40×70mm`, giữ đúng dấu tiếng Việt).
  - Đánh giá mù & đo chi phí/thời gian mỗi ảnh.
- [ ] **Task 3.3 — Vòng Phản hồi Nhân viên (`POST /visual-matches/{id}/feedback`)**
  - Phân loại lý do rõ ràng: `wrong_style`, `wrong_content`, `text_error`, `layout_error`, `customer_changed_mind` (sửa SĐT *không* tính là từ chối phong cách).
  - Tuyệt đối không dùng sở thích riêng của 1 khách để sửa Style chung.
- [ ] **Task 3.4 — Công tắc Tự chọn theo Agent & Đề xuất Biến thể mới**
  - Cờ bật/tắt tự chọn Style độc lập theo từng Agent (mặc định tắt; ca mơ hồ/sát điểm luôn chuyển nhân viên duyệt).
  - Khi kho lớn và có đủ phản hồi cùng chiều, đề xuất tách biến thể Style mới kèm bằng chứng, chờ người duyệt phát hành.

---

## 6. Tiêu chí nghiệm thu cuối cùng trước khi bật tự chọn rộng rãi
1. Mọi Style cũ (1 ảnh, thiếu ảnh, có Tab 6 `subject_rules`) đều mở, xem & chạy bình thường.
2. Top-3 đạt **≥ 80%** trên bộ 30 brief độc lập và **0 vi phạm** ràng buộc bắt buộc/quyền riêng tư ảnh khách.
3. Không rò rỉ thương hiệu, SĐT, watermark hay chủ thể mẫu sang brief khách mới.
4. Thu hồi quyền ảnh, đổi crop, sửa brief, Python lỗi hoặc rollback không bao giờ làm phát hành sai phiên bản hay gián đoạn luồng chat Zalo.
5. Tên tiếng Việt có dấu (`CHÚT`, `BẾP NHÀ MỠ`, `TRÀ SỮA HẠT`) và số điện thoại luôn qua bước kiểm tra xác nhận trước khi xuất file in.
