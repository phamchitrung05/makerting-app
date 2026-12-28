# Kế hoạch nâng cấp Visual Styles V2 (8 DNA · Đa ảnh tham chiếu · Thiết kế cho khách)

- **Mã tài liệu:** `PLAN-VISUAL-STYLES-V2`
- **Ngày cập nhật:** 28/12/2026
- **Trạng thái tổng thể:** **HOÀN TẤT TOÀN BỘ 3 GIAI ĐOẠN ✅ (Giai đoạn 1 ✅ · Giai đoạn 2 ✅ · Giai đoạn 3 ✅)**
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
| **Giai đoạn 2** | V3 – V4 | Vector index 8 DNA, Tìm kiếm 3 kiểu (chữ/ảnh/kết hợp), Playground, DNA Mixing 3 lớp, 2 Tool & Skill 2D cho Agent | **Hoàn tất ✅** |
| **Giai đoạn 3** | V5 – V6 | Bộ 30 brief kiểm thử A/B/C, phản hồi vận hành (`visual_matches`), công tắc tự chọn & gợi ý biến thể | **Hoàn tất ✅** |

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
- [x] **Task 2.1 — Chỉ mục Vector 8 DNA & Bảng lưu Bản phối (`visual_style_embeddings` & `visual_style_mixes`) *(ĐÃ HOÀN TẤT ✅)***
  - Tạo migration `2026_12_28_000002_create_visual_style_v2_phase2_tables.php` cô lập tại Tầng 2 (`Modules/VisualStyle`, `0` phụ thuộc ngược lên Tầng 3 `AiAgentStudio`):
    - `visual_style_embeddings` (vector float32 nén `pack('g*')` tách biệt hoàn toàn khỏi Q&A), `VisualStyleEmbeddingTextBuilder` gột sạch 100% `content_exclusions` (`brand_names`, `product_names`, `contact_info`, `characters_or_mascots`, `sample_text`) + SĐT/Email/URL và lưu kèm `palette_lab` / `duplicate_family_keys`.
    - `visual_style_mixes` lưu bản phối 3 lớp theo `(case_id, brief_version)` kèm `VisualStyleMixStatus`.
    - `visual_matches` lưu lịch sử Top 3, lựa chọn cuối & phản hồi nhân viên (`VisualMatchQueryMode`, `VisualMatchDecision`, `VisualMatchFeedbackReason`).
  - `VisualStyleEmbeddingService` gọi Tầng 1 `CoreAiEmbeddingContract` (cache `content_hash`, fail-safe khi lỗi) & Python `/api/learning/similarity` (fallback PHP dot-product), tự đồng bộ khi `publishDraft()`, `rollbackToVersion()`, `detachFromStyle()`, và tự xóa ngay khi thu hồi/hạ quyền ảnh (`PATCH /visual-references/{reference}/permissions`, `POST /visual-references/{reference}/revoke`).
  - Xác minh PHPUnit toàn bộ `Modules/VisualStyle/tests`: **`59 passed (572 assertions)`**.
- [x] **Task 2.2 — Dịch vụ Tìm kiếm & Xếp hạng 3 kiểu (`VisualStyleMatchService`) *(ĐÃ HOÀN TẤT ✅)***
  - Hỗ trợ đủ 3 kiểu truy vấn `text` / `image` / `hybrid` qua `VisualStyleMatchRequestDto` & `VisualStyleMatchResultDto` (`readonly class`), tự động vô hiệu kênh bị khách ghi đè trong chế độ `hybrid` (vd: tự vô hiệu `color_lab` khi khách đổi nền hồng → nền be) và bỏ qua an toàn ảnh đã thu hồi (`revoked`).
  - `VisualBriefSignalParser` phân tích brief tiếng Việt có dấu/không dấu khớp ranh giới từ (`hasPhrase`), bắt ghi đè (`subject_swap`, `color_overridden`, `remove_character`, `brand_emphasis`), khổ mm, quy đổi HEX → CIE Lab (D65) và phát hiện mâu thuẫn (`needs_clarification` kèm câu hỏi xác nhận).
  - `VisualStyleMatchScorer` chấm 3 kênh (`description` vector + từ khóa toàn từ sạch, `dna_traits`, `color_lab` ΔE), gộp RRF có trọng số (`sum w/(k + rank)`, `k = 10`, trọng số `4 / 2 / 1`, giữ chỗ `image_vector = 3`), khử nhân trọng số ảnh cùng họ (`duplicate_family_key`), trả tối đa **Top 3** ứng viên kèm `reasons` + `adjustments_needed` hoặc `no_match` an toàn và lưu audit vào `visual_matches`.
  - Xác minh PHPUnit toàn bộ `Modules/VisualStyle/tests` (gồm `VisualStyleMatchServiceTest` với ca `CHÚT` đầy đủ): **`66 passed (613 assertions)`**.
- [x] **Task 2.3 — Dịch vụ Phối trộn DNA 3 lớp (`VisualStyleMixResolverService`) *(ĐÃ HOÀN TẤT ✅)***
  - DTO bất biến `VisualStyleMixRequestDto` & `VisualStyleMixResultDto` (`readonly class`) kết hợp 3 service gọn `< 350` dòng (`VisualStyleMixGuard`, `VisualStyleMixLayerMerger`, `VisualStyleMixResolverService`).
  - Hợp nhất đúng thứ tự ưu tiên 4 cấp: (1) Quyền ảnh (`revoked`, `allow_image_gen_ref`), giới hạn kỹ thuật `Print Profile` (1 màu đơn sắc, kích thước mm, tự cắt camera/lens cho thiết kế 2D) & nội dung khóa → (2) Yêu cầu mới nhất của khách (`overrides` + `briefText`) → (3) Nguồn ảnh chỉ định cho từng nhóm (`dna_sources`: `composition`, `typography`, `illustration`, `color_mood`) → (4) Style đã phát hành (`VisualStyleVersion` — tuyệt đối không sửa Style gốc).
  - Tự giữ nguyên 100% Style, phiên bản & bố cục khi khách nhắn sửa chi tiết nhỏ (*"giữ nguyên, chỉ sửa số điện thoại"*), chuyển bản phối cũ sang `superseded` và tăng `brief_version`.
  - Bắt xung đột họa tiết (`decoration_motif_conflict`) và phát cảnh báo OCR/lớp chữ chỉnh sửa được với tên riêng tiếng Việt có dấu (`CHÚT`, `BẾP NHÀ MỠ`, `TRÀ SỮA HẠT`) & SĐT; xuất `prompt_payload` gọn sạch tách biệt `do_not_copy_from_samples`.
  - Xác minh PHPUnit toàn bộ `Modules/VisualStyle/tests` (gồm `VisualStyleMixResolverServiceTest`): **`69 passed (655 assertions)`**.
- [x] **Task 2.4 — Đăng ký 2 Tool & Skill 2D cho Agent Thiết kế (`visual_style.art_director`) *(ĐÃ HOÀN TẤT ✅)***
  - Đăng ký qua `AgentToolRegistryContract` trong `RegisterAiStudio`:
    - `visual_style.search` (`SearchVisualStyleTool`, `164` dòng): gọi `VisualStyleMatchService`, nhận brief/ảnh/ràng buộc → trả Top 3 Style + lý do / `no_match` / `needs_clarification`.
    - `visual_style.resolve_mix` (`ResolveVisualStyleMixTool`, `194` dòng): gọi `VisualStyleMixResolverService`, chốt bản phối theo `case_id` & `brief_version`, xuất `prompt_payload` gọn sạch (không truyền thư viện hay nội dung mẫu cũ).
  - Tạo Skill 2D mới `visual_style.print_2d_design` (`PrintAnd2dDesignSkill`, `101` dòng) chuyên cho Tem nhãn / Logo / In lụa / Bao bì 2D (khai báo `SkillDependencySetDto` phụ thuộc 2 Tool mới, bổ sung cạnh `LandscapePhotographySkill`).
  - Cập nhật `VisualStyleArtDirectorPreset` bật sẵn 2 Tool + Skill 2D và chỉ dẫn ưu tiên luồng `visual_style.search` → `visual_style.resolve_mix` → `media.generate_image`, chuyển đầy đủ cảnh báo OCR/SĐT về cho Agent tư vấn.
  - Xác minh PHPUnit toàn bộ `Modules/VisualStyle/tests` (gồm `VisualStyleAgentStructureTest` kiểm chứng quyền, schema & luồng end-to-end): **`70 passed (679 assertions)`**.
- [x] **Task 2.5 — REST API & Giao diện Playground (0 tốn tiền tạo ảnh) *(ĐÃ HOÀN TẤT ✅)***
  - API trong `VisualStylePlaygroundController` (`114` dòng) kèm `MatchVisualStyleRequest` & `ResolveVisualStyleMixRequest`:
    - `POST /styles/match`, `POST /styles/mix/resolve`, `GET /styles/mixes/{caseId}`, và `POST /styles/mixes/{mix}/lock`.
  - Giao diện Tab **Playground Tìm & Phối Style (0đ)** nhúng trực tiếp trong `VisualStyleList.vue` (`useVisualStylePlayground.js`, `VisualStylePlaygroundPanel.vue`, `VisualStylePlaygroundFormCard.vue`, `VisualStylePlaygroundResultsPanel.vue` + nút nạp nhanh ca mẫu `CHÚT`): nhập brief + chọn ảnh tham khảo (`case_only`) + loại thiết kế/khổ mm/giới hạn màu → xem ngay **Top 3 Style đề xuất**, 4 khối *Giữ lại* / *Ghi đè* / *Loại trừ* / *Cảnh báo xung đột & OCR tiếng Việt*, payload JSON sạch cho Agent và lịch sử phiên bản theo `case_id` mà **0 tốn chi phí gọi model tạo ảnh**.
- [x] **Task 2.6 — Kiểm thử nghiệm thu Giai đoạn 2 (bao gồm ca xuyên suốt `CHÚT`) *(ĐÃ HOÀN TẤT ✅)***
  - Đầy đủ Feature test cho 3 kiểu truy vấn (`text` / `image` / `hybrid`), khử trùng họ ảnh (`duplicate_family_key`), `no_match`, `needs_clarification`, khóa bản phối khi chỉ sửa SĐT, quyền Spatie & ca xuyên suốt `CHÚT` (*nhãn dâu nền hồng có nhân vật → xoài, nền be, bỏ nhân vật, tên CHÚT lớn hơn, 40×70mm*) tại `VisualStylePhase2FoundationTest`, `VisualStyleMatchServiceTest`, `VisualStyleMixResolverServiceTest`, `VisualStyleAgentStructureTest`, `VisualStylePlaygroundApiTest`.
  - Xác minh toàn bộ `Modules/VisualStyle/tests`: **`72 passed (704 assertions)`** và `npm run build` thành công **`0` lỗi** (`1313 modules transformed`).

---

## 5. Giai đoạn 3 — Bộ 30 Brief Kiểm thử, Phản hồi Vận hành & Gợi ý Biến thể (V5–V6)

**Mục tiêu:** Đo lường thực tế độ chính xác trước khi bật chế độ **Agent tự chọn Style**, đồng thời thu thập phản hồi để kho Style ngày càng chuẩn hơn mà không bao giờ tự phát hành sai.

### Danh sách task dự kiến
- [x] **Task 3.1 — Xây kho mẫu chuẩn 30 ảnh (6 nhóm × 5 ảnh) & Bộ 30 Brief độc lập *(ĐÃ HOÀN TẤT ✅)***
  - Dataset JSON chuẩn tách biệt: `Modules/VisualStyle/resources/benchmarks/pilot_styles_corpus.json` (`6` nhóm × `5` mẫu = `30` mẫu chuẩn có đủ 4 nhãn phân loại mùa/kỹ thuật vẽ/ngành hàng/kỹ thuật in & `content_exclusions`) và `pilot_briefs_30.json` (`30` brief độc lập: `10 text`, `10 image`, `10 hybrid`, gồm cặp *cùng chủ thể khác phong cách*, *khác chủ thể cùng phong cách*, `no_match`, `needs_clarification` và ca xuyên suốt `CHÚT`, `BẾP NHÀ MỠ`, `TRÀ SỮA HẠT`).
  - `VisualStylePilotDatasetValidator` (`149` dòng) + `VisualStylePilotDatasetService` (`387` dòng) + `VisualStylePilotCorpusSeeder` (nạp idempotent `6` Style V2 đã phát hành, `30` tham chiếu, CIE Lab, taxonomy, embedding fail-safe; dựng ảnh khách `case_only` tách hoàn toàn khỏi kho).
  - Xác minh PHPUnit `VisualStylePilotDatasetTest`: **`3 passed (43 assertions)`**.
- [x] **Task 3.2 — Chạy Đánh giá so sánh A / B / C & Theo dõi KPI *(ĐÃ HOÀN TẤT ✅)***
  - `VisualStyleConstraintAuditor` (`140` dòng) + `VisualStyleBenchmarkService` (`432` dòng) + lệnh Artisan `php artisan visual-style:benchmark [--modes=A,B,C] [--json]`.
  - Nhờ chạy đối chứng thật đã phát hiện & vá ngay 3 lỗi thực tế trong bộ tìm kiếm: bão hòa mẫu số từ khóa `description` trên ảnh 8 DNA, đánh chỉ mục nhầm `decoration.excluded_motifs` vào văn bản dương (`VisualStyleEmbeddingTextBuilder`), và khớp nhầm `3d_render` ↔ `flat_2d` / kênh màu đơn lẻ (`VisualStyleMatchService` & `VisualStyleMatchScorer`).
  - **Kết quả đo thực tế trên 30 brief độc lập:**
    - **A (5 DNA cũ):** Top-1 `24/26 (92.3%)` · Top-3 `25/26 (96.2%)` · `no_match 100%` · `Clarify 100%`.
    - **B (8 DNA mới):** Top-1 `25/26 (96.2%)` · Top-3 `25/26 (96.2%)` · `no_match 100%` · `Clarify 100%`.
    - **C (V2 đầy đủ + Mix 4 lớp):** Top-1 **`25/26 (96.2%)`** · Top-3 **`25/26 (96.2%)` (≥ 80% ĐẠT)** · `no_match 2/2 (100%)` · `Clarify 2/2 (100%)` · **Vi phạm ràng buộc cứng: `0`** · TB `25.1 ms`/brief · Chi phí sinh ảnh `0 đ`.
  - Xác minh PHPUnit `VisualStyleBenchmarkTest` + `VisualStyleMatchServiceTest` + `VisualStylePilotDatasetTest` + `VisualStylePhase2FoundationTest`: **`16 passed (157 assertions)`**.
- [x] **Task 3.3 — Vòng Phản hồi Nhân viên (`POST /visual-matches/{id}/feedback`) *(ĐÃ HOÀN TẤT ✅)***
  - `SubmitVisualMatchFeedbackRequest` + `VisualMatchFeedbackService` (`269` dòng) + `VisualMatchFeedbackController` (`65` dòng) đăng ký 3 endpoint: `GET /visual-matches`, `GET /visual-matches/metrics`, `POST /visual-matches/{visualMatch}/feedback`.
  - Tách rạch ròi 5 lý do (`wrong_style`, `wrong_content`, `text_error`, `layout_error`, `customer_changed_mind`): chỉ `wrong_style` tính vào `style_rejection_count` / `style_rejection_rate` & `top_rejected_styles`; sửa SĐT không bị tính sai Style và tuyệt đối không chỉnh sửa Style gốc trong kho.
  - Gắn UI phản hồi trực tiếp trong Playground (`VisualStyleMatchFeedbackCard.vue`, `useVisualStylePlayground.js`, `visualStyleV2Api.js`).
  - Xác minh PHPUnit `VisualMatchFeedbackApiTest` + `VisualStylePlaygroundApiTest`: **`4 passed (50 assertions)`** và `npm run build` **`0` lỗi**.
- [x] **Task 3.4 — Công tắc Tự chọn theo Agent & Đề xuất Biến thể mới *(ĐÃ HOÀN TẤT ✅)***
  - Migration `2026_12_28_000003_create_visual_style_phase3_tables.php` tạo `visual_style_agent_policies` (cô lập Tầng 2 theo `agent_code`, mặc định `auto_select_enabled = false`) và `visual_style_variant_proposals` (`VisualStyleVariantProposalStatus`: `pending` / `approved` / `rejected`).
  - `VisualStyleAutoSelectPolicyService` (tích hợp thẳng vào `SearchVisualStyleTool` trả khối `auto_select` kèm `requires_human_review`, tự chặn ca sát điểm / dưới ngưỡng / `no_match` / mâu thuẫn) & `VisualStyleVariantProposalService` (yêu cầu ≥ 3 `case_id` độc lập báo `wrong_style`, khi duyệt tạo Style mới ở trạng thái `draft` + `is_enabled = false`, không tự publish và bất biến Style gốc).
  - `VisualStyleGovernanceController` mở 6 REST API (`/agent-policies`, `/variant-proposals`, `/scan`, `/approve`, `/reject`) + Tab UI **Vận hành & Tự chọn** (`useVisualStyleGovernance.js`, `VisualStyleGovernancePanel.vue`) trong `VisualStyleList.vue`.
  - Xác minh toàn bộ `Modules/VisualStyle/tests`: **`83 passed (859 assertions)`** và `npm run build` **`0` lỗi**.

---

## 6. Tiêu chí nghiệm thu cuối cùng trước khi bật tự chọn rộng rãi
1. Mọi Style cũ (1 ảnh, thiếu ảnh, có Tab 6 `subject_rules`) đều mở, xem & chạy bình thường.
2. Top-3 đạt **≥ 80%** trên bộ 30 brief độc lập và **0 vi phạm** ràng buộc bắt buộc/quyền riêng tư ảnh khách.
3. Không rò rỉ thương hiệu, SĐT, watermark hay chủ thể mẫu sang brief khách mới.
4. Thu hồi quyền ảnh, đổi crop, sửa brief, Python lỗi hoặc rollback không bao giờ làm phát hành sai phiên bản hay gián đoạn luồng chat Zalo.
5. Tên tiếng Việt có dấu (`CHÚT`, `BẾP NHÀ MỠ`, `TRÀ SỮA HẠT`) và số điện thoại luôn qua bước kiểm tra xác nhận trước khi xuất file in.
