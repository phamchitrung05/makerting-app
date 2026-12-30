# Kế hoạch triển khai (Bản Hoàn Chỉnh v1.1): Mô tả Ngữ nghĩa & Vector Kho Chất liệu, Phối Đa Phương Án & Hồ sơ Gu Khách hàng

- **Mã tài liệu:** `PLAN-VISUAL-STYLE-TASTE-LOOP`
- **Phiên bản:** `v1.1` *(Đã hiệu chỉnh khắc phục 6 chốt kỹ thuật & bảo mật thực tế từ codebase)*
- **Ngày cập nhật:** 30/12/2026
- **Trạng thái:** **ĐÃ XONG CẢ 3 GIAI ĐOẠN (chưa thử với AI thật) — xem docs/BAN-GIAO.md**
- **Kế thừa trực tiếp từ:**
  - [PLAN-visual-styles-v2.md](PLAN-visual-styles-v2.md) (8 DNA, 6 Preset, `visual_style_embeddings`, `visual_style_mixes`, khóa bố cục theo `case_id`)
  - [PLAN-visual-style-ingredients.md](PLAN-visual-style-ingredients.md) (Kho Chất liệu 5 ngăn, Pinterest API v5, Serper Search & Google Lens)
- **Quy chuẩn kiến trúc bắt buộc:**
  - [ARCHITECTURE.md](architecture/ARCHITECTURE.md) (Phân tầng 4 lớp Modular Monolith, không FK cứng / không phụ thuộc ngược chéo module)
  - [BACKEND_FOLDER_NAMING_STANDARD.md](architecture/BACKEND_FOLDER_NAMING_STANDARD.md) (`Services/<SubDomain>/`, `DTOs/`, `Enums/`, `Ai/Tools/`, `< 350–450` dòng/file)
  - [FRONTEND_FOLDER_NAMING_STANDARD.md](architecture/FRONTEND_FOLDER_NAMING_STANDARD.md) (`pages/`, `views/`, `components/`, `composables/`, đối xứng 3 phần Pinia Store)
  - [PYTHON_ENGINE_GUIDE.md](architecture/PYTHON_ENGINE_GUIDE.md) (Tái dùng `/api/learning/similarity` qua `VisualStylePythonClient::searchSimilarity()` tính cosine NumPy tốc độ cao, tự fallback PHP thuần)

---

## 1. Bối cảnh & Mục tiêu Nghiệp vụ

Khi **Kho Chất liệu Thiết kế & Pinterest** mở rộng từ vài chục lên **hàng trăm / hàng nghìn mẫu**, hai điểm nghẽn thực tế xuất hiện:

1. **Tìm chất liệu bằng từ khóa rời sẽ nhanh chóng bị sót / lệch ngữ nghĩa:**
   - Hiện tại `VisualIngredientMatcherService` mới chỉ dò từ khóa rời trên tối đa 120 mẫu gần nhất và lấy 1 mẫu/ngăn. Khi khách mô tả bằng cảm xúc/ngành hàng (*"ấm áp, hoài niệm, chữ mềm mại cho hộp quà Tết"*), tìm từ khóa thuần sẽ bỏ sót mẫu chất liệu ghi *"vintage retro brush calligraphy"*.
2. **Khách hàng in tem nhãn chọn bằng mắt nhanh hơn mô tả bằng lời:**
   - Thay vì sinh 1 ảnh duy nhất rồi sửa đi sửa lại nhiều vòng, hệ thống cần chọn ra **Top 1–2 chất liệu khớp nhất cho từng tiêu chí** (Style nền · Kiểu chữ · Bố cục/Khung · Nền/Màu · Họa tiết), phối thành **bộ phương án khác hướng có chủ đích** (mặc định **3–4 mẫu** ở Vòng 1, cho phép mở rộng **5–7 mẫu** khi đơn lớn) để khách chấm chọn.
   - Ngay khi khách chọn mẫu ưng ý, hệ thống **khóa bố cục về `case_id` chính để tinh chỉnh sâu (Vòng 2)** và **lưu Hồ sơ Gu Thẩm Mỹ theo Khách hàng & Loại ấn phẩm** để các đơn đặt in lần sau tự động đồng bộ phong cách thương hiệu.

### Nguyên tắc Thiết kế, Bảo mật & Kiểm soát Chi phí (6 Chốt Kỹ thuật Bắt buộc)

1. **Chốt #1 — Chất liệu rời là tài nguyên đa ngành (`design_type = null` khi lập chỉ mục):**
   - Trong `VisualStyleEmbeddingTextBuilder::buildForReference()`, chất liệu thuộc 4 ngăn thành phần rời (`typography`, `layout_frame`, `background_texture`, `decoration_motif`) chưa gắn cứng vào `VisualStyle` cụ thể **phải giữ nguyên toàn bộ 8 nhóm DNA hợp lệ** (không bị ép về preset `product_photo` làm mất `typography`/`decoration`) và lưu `design_type = null` trong `visual_style_embeddings`. Khi tìm vector chất liệu rời, `searchTopK()` truyền `designType: null` và lọc theo `metadata_json.ingredient_category`.
2. **Chốt #2 — Cô lập nhánh `case_id` ở Vòng 1, gom khóa về `case_id` gốc ở Vòng 2:**
   - Khi `planPack()` dựng 3–7 phương án A..G, bổ sung cờ `ignorePreviousMix: true` trên `VisualStyleMixRequestDto` đồng thời cấp mã nhánh riêng `"{$caseId}:pack-{$packId}:slot-{$slotCode}"` cho từng phương án để không đánh dấu `superseded` đè lên nhau và không kích hoạt nhầm `isMinorDetailEdit()`. Chỉ khi khách **chốt phương án ở Vòng 2**, bản phối được chọn (hoặc ghép chéo) mới được ghi chính thức vào `case_id` gốc với `locked_by_user = true`.
3. **Chốt #3 — Sinh ảnh trực tiếp từ `prompt_payload` qua `CoreAiGatewayContract::generateImage()`, không vòng lại LLM Agent:**
   - Tách bước **"Lập công thức đa phương án (0đ)"** khỏi bước **"Sinh ảnh (tốn phí AI)"**.
   - Khi bấm sinh ảnh, `GenerateVisualExplorationPackJob` biên dịch thẳng `prompt_payload` đã chốt của từng phương án sang `AiImageRequest` và gọi trực tiếp `CoreAiGatewayContract::generateImage()` + lưu `MediaUsageServiceContract` (bỏ qua 3–7 vòng suy luận thừa của LLM `AgentStudioRunner`, đảm bảo đúng 100% công thức đã duyệt, nhanh gấp đôi và tiết kiệm token). Giới hạn chạy theo lô tối đa `max_concurrency = 2` để tránh lỗi Rate Limit (429) từ nhà cung cấp ảnh.
4. **Chốt #4 — Tái dùng 100% hạ tầng Vector & Python NumPy sẵn có:**
   - Tái dùng bảng `visual_style_embeddings` (`entity_type = 'visual_reference_dna'`) + `VisualStyleEmbeddingService::searchTopK()` gọi tới endpoint có sẵn **`/api/learning/similarity`** qua `VisualStylePythonClient::searchSimilarity()` (tự động fallback sang PHP dot-product khi Python Engine tạm tắt).
5. **Chốt #5 — Dùng chung 1 màng lọc bảo mật `scrubWithExclusions()` trước khi lưu DB & tạo Vector:**
   - Nâng hàm gột sạch `content_exclusions` + SĐT/Email/URL trong `VisualStyleEmbeddingTextBuilder` thành API dùng chung để **cả bước tự sinh `search_description` / `tags_json` lưu vào DB `visual_references` lẫn bước tạo Vector** đều xóa sạch 100% tên thương hiệu/SĐT khách cũ. Mọi chất liệu Pinterest/Serper/Mẫu khách cũ giữ mặc định `allow_image_gen_ref = false`.
6. **Chốt #6 — Hồ sơ Gu Khách hàng phân tách theo `design_type` + Suy giảm theo thời gian (Recency Decay):**
   - Lưu điểm gu tách biệt theo từng `design_type` kèm dấu thời gian `last_selected_at`. Chỉ cộng điểm ưu tiên (trần boost `<= +0.15`, nhân hệ số suy giảm theo thời gian nửa đời 90 ngày) khi đơn mới **cùng `design_type`** (tránh lấy gu *tem trà sữa pastel* áp nhầm sang *danh thiếp giám đốc*), và tự tắt boost khi brief khách yêu cầu *"đổi phong cách mới"*.

---

## 2. Sơ đồ Luồng Tổng thể (2 Vòng Bắt Gu & Học Hồ sơ Khách)

```mermaid
flowchart TD
    subgraph Index["Giai đoạn 1 — Tự động Mô tả Sạch & Vector hóa Kho Chất liệu"]
        REF["VisualReference\n(4 ngăn rời: Chữ · Khung · Nền · Họa tiết)"]
        DNA["Giải mã 8 DNA V2\n(scrubWithExclusions -> search_description + tags sạch)"]
        EMB["visual_style_embeddings\n(entity_type = visual_reference_dna, design_type = null)"]
        REF --> DNA --> EMB
    end

    subgraph Round1["Giai đoạn 2A — Vòng 1: Khám phá & Bắt Gu (3–4 đến 7 phương án)"]
        BRIEF["Brief khách hàng\n(+ Gu cùng design_type của customer_id nếu có)"]
        HYB["Hybrid Matcher (Vector /api/learning/similarity + Keyword + RRF)\n-> Top 2–3 Styles + Top 2 mẫu không trùng họ / từng ngăn"]
        PACK["VisualExplorationPackService::planPack (0đ)\n-> 3–7 phương án trên case_id nhánh riêng (ignorePreviousMix = true)"]
        GEN["GenerateVisualExplorationPackJob (max_concurrency = 2)\n-> CoreAiGatewayContract::generateImage trực tiếp từ prompt_payload"]
        BRIEF --> HYB --> PACK --> GEN
        EMB -.-> HYB
    end

    subgraph Round2["Giai đoạn 2B — Vòng 2: Khách Chốt Gu & Tái sử dụng Theo Ngành Ấn Phẩm"]
        PICK["Khách chọn phương án ưng ý\n(VD: Chọn Mẫu B, hoặc Nền Mẫu B + Chữ Mẫu A)"]
        LOCK["Ghi & Khóa Mix chính thức vào case_id gốc (locked_by_user = true)\n-> Tinh chỉnh chi tiết nhỏ (chữ, SĐT, màu)"]
        TASTE["visual_customer_taste_profiles\n(Lưu điểm theo design_type + recency decay cho customer_id)"]
        GEN --> PICK --> LOCK
        PICK --> TASTE
        TASTE -.->|"Đơn sau cùng design_type tự nhớ gu"| BRIEF
    end
```

---

## 3. Thiết kế Kiến trúc & Cơ sở dữ liệu (Modular Monolith — Không FK chéo Module)

### 3.1. Phân ranh Module
| Tầng | Module | Thay đổi |
|---|---|---|
| **Tầng 0** | `Modules/Core` | Không sửa — tái dùng `PythonEngineClientContract` gọi `/api/learning/similarity`. |
| **Tầng 1** | `Modules/CoreAi` | Không sửa — tái dùng nguyên `CoreAiEmbeddingContract` (nhúng vector) & `CoreAiGatewayContract::generateImage()` (sinh ảnh trực tiếp ghi `AiRun` / `AiUsageLog`). |
| **Tầng 1** | `Modules/Media` | Không sửa — tái dùng `MediaUsageServiceContract` lưu ảnh phương án vào thư mục cấu hình. |
| **Tầng 1** | `Modules/TaskCenter` | Không sửa lõi — đăng ký thêm `VisualStyleExplorationTaskCenterAdapter` từ `VisualStyle`. |
| **Tầng 2** | `Modules/VisualStyle` | Toàn bộ bảng, dịch vụ, controller, AI tool & giao diện nằm gọn trong `Modules/VisualStyle`. Liên kết tới `customer_id`, `conversation_id`, `media_asset_id`, `ai_run_id` bằng ID lỏng (không FK cứng sang `Customer` / `OmniInbox` / `CoreAi`). |

### 3.2. Thiết kế Migration (`Modules/VisualStyle/database/migrations/`)

1. **Migration 1 — Mở rộng `visual_references` (`2026_12_30_000001_add_search_description_to_visual_references_table.php`):**
   - `search_description` (`text`, nullable): đoạn mô tả tiếng Việt chuẩn hóa ngắn (1–3 câu) tóm tắt phong cách, cảm xúc, ngành hàng phù hợp, dịp lễ — tự sinh từ 8 DNA (đã qua `scrubWithExclusions()`) và cho phép nhân viên sửa tay.
   - `indexed_at` (`timestamp`, nullable, index): dấu thời gian đồng bộ vector ngữ nghĩa gần nhất để UI hiển thị badge `Vector ✓` / `Chưa đồng bộ`.

2. **Migration 2 — Bộ phương án phối trộn & Hồ sơ Gu Khách hàng (`2026_12_30_000002_create_visual_exploration_and_taste_tables.php`):**
   - **Bảng `visual_exploration_packs`:**
     - `id`, `case_id` (`string(120)`, index — mã hồ sơ/hội thoại gốc), `customer_id` (`unsignedBigInteger`, nullable, index), `conversation_id` (`unsignedBigInteger`, nullable, index), `design_type` (`string(32)`).
     - `brief_text` (`text`), `brief_json` (`json`, nullable), `print_profile_json` (`json`, nullable).
     - `strategy` (`string(32)`, default `'balanced_4'` — `quick_3` | `balanced_4` | `wide_6` | `custom`).
     - `variant_count` (`unsignedTinyInteger`, default `4`).
     - `aspect_ratio` (`string(16)`, default `'1:1'`), `image_model_id` (`unsignedBigInteger`, nullable).
     - `status` (`string(32)`, default `'planned'` — `planned` | `generating` | `ready` | `partial` | `selected` | `failed`).
     - `selected_variant_id` (`unsignedBigInteger`, nullable, index), `locked_case_mix_id` (`unsignedBigInteger`, nullable — ID bản phối chính thức đã khóa về `case_id` gốc khi chốt Vòng 2), `selected_feedback` (`text`, nullable), `selected_at` (`timestamp`, nullable).
     - `generation_attempts` (`unsignedSmallInteger`, default `0`), `estimated_cost_usd` (`decimal(10, 6)`, default `0`), `task_run_id` (`string(64)`, nullable, index), `created_by` (`unsignedBigInteger`, nullable), `timestamps`.
   - **Bảng `visual_exploration_variants`:**
     - `id`, `pack_id` (FK cascade `visual_exploration_packs.id`), `slot_code` (`string(16)` — `'A'`, `'B'`, `'C'`, `'D'`, `'E'`, `'F'`, `'G'`).
     - `branch_case_id` (`string(120)` cho khớp `visual_style_mixes.case_id`, tự cắt phần mã gốc nếu quá dài, index — VD `CASE-101:pack-12:slot-A`, tách biệt khỏi `case_id` gốc).
     - `label` (`string(120)` — VD: *"Phương án A — Đúng sát brief nhất"*, *"Phương án B — Đổi kiểu chữ & khung"*).
     - `angle_key` (`string(40)` — `best_fit` | `alt_typography` | `alt_style_palette` | `alt_motif_creative` | `customer_history` | `custom_hybrid`).
     - `visual_style_mix_id` (FK nullable `visual_style_mixes.id` nullOnDelete), `style_id` (`unsignedBigInteger`, nullable), `dna_sources_json` (`json`, nullable — VD `{"typography":"ref:22","decoration":"ref:18"}`).
     - `rationale_text` (`text`, nullable — giải thích ngắn vì sao chọn tổ hợp này).
     - `compiled_prompt_text` (`text`, nullable — prompt sạch biên dịch từ `prompt_payload` để đối soát/sinh lại).
     - `media_asset_id` (`unsignedBigInteger`, nullable, index), `ai_run_id` (`string(64)`, nullable, index).
     - `status` (`string(32)` — `planned` | `queued` | `generating` | `ready` | `failed`).
     - `error_message` (`text`, nullable), `is_selected` (`boolean`, default `false`), `sort_order` (`unsignedTinyInteger`), `timestamps`.
   - **Bảng `visual_customer_taste_profiles`:**
     - `id`, `customer_id` (`unsignedBigInteger`, unique).
     - `preferred_design_types_json` (`json`, nullable — thống kê số lần chốt theo từng `design_type`).
     - `preferred_style_ids_json` (`json`, nullable — mảng `{style_id, design_type, score, selected_count, last_selected_at}`).
     - `preferred_ingredient_ids_json` (`json`, nullable — gom theo 4 ngăn `typography`, `layout_frame`, `background_texture`, `decoration_motif`, mỗi phần tử lưu `{reference_id, design_type, score, selected_count, last_selected_at}`).
     - `preferred_palette_hex_json` (`json`, nullable — gom bảng màu ưa thích theo từng `design_type`: `{"print_label":["#C81E1E","#F59E0B"]}`).
     - `disliked_traits_json` (`json`, nullable).
     - `taste_summary` (`text`, nullable — tóm tắt 1–2 câu tiếng Việt phân theo loại ấn phẩm, ví dụ: *"Tem nhãn: chuộng phong cách tối giản ấm, chữ serif; Bao bì/Menu: chuộng cổ điển sang trọng"*).
     - `selection_count` (`unsignedInteger`, default `0`), `last_selected_pack_id` (`unsignedBigInteger`, nullable), `last_selected_at` (`timestamp`, nullable), `timestamps`.

---

## 4. Danh sách Task Triển khai Chi tiết (3 Giai đoạn · 10 Tasks)

### Giai đoạn 1 — Tự động Mô tả Sạch & Chỉ mục Vector Ngữ nghĩa cho Kho Chất liệu (4 Tasks)

- [x] **Task 1.1 — Mở bộ lọc bảo mật `scrubWithExclusions()`, Migration `search_description` & Tự động sinh mô tả + lập chỉ mục Vector sau khi giải mã 8 DNA**
  - Mở `public` phương thức `scrubWithExclusions(string $text, mixed ...$exclusionSources): string` trên `VisualStyleEmbeddingTextBuilder` (gom `collectExcludedTerms` + `dedupeTerms` + `scrubText` xóa SĐT/Email/URL & tên thương hiệu khách cũ) để dùng chung toàn module (**khắc phục Chốt #5**).
  - Tạo migration bổ sung `search_description` + `indexed_at` vào `visual_references`; cập nhật `Models/VisualReference.php` (`$fillable`, `$casts` cho `indexed_at => 'datetime'`) và `Http/Resources/VisualReferenceResource.php` (`search_description`, `indexed_at`, `has_vector`).
  - Cập nhật `Services/Dna/VisualStyleV2AnalyzerService.php`:
    - Khi `analyzeReferenceV2()` hoàn tất (và `!$isStale`):
      1. Nếu `search_description` đang trống, tự tổng hợp mô tả tiếng Việt ngắn gọn từ `style_summary` + đặc trưng nhóm DNA chủ đạo tương ứng với `ingredient_category`, bắt buộc đi qua `scrubWithExclusions()`.
      2. Tự gộp `tag_suggestions` (đã đi qua `scrubWithExclusions()`) vào `tags_json` nếu nhân viên chưa gán tag thủ công.
      3. Tự động gọi `VisualStyleEmbeddingService::syncReference($freshRef)` (bọc `try/catch` fail-safe để lỗi API Embedding không làm fail tiến trình giải mã 8 DNA).
  - Cập nhật `VisualStyleEmbeddingService::syncReference()` & `deleteForReference()` tự động cập nhật cột `visual_references.indexed_at` (`now()` khi ghi vector thành công, `null` khi xóa vector/thu hồi quyền).
  - Cập nhật `VisualIngredientController::update()` (`PATCH /ingredients/{reference}`): nhận thêm `search_description` (tự gột qua `scrubWithExclusions()` với `latestAnalysis->content_exclusions_json` nếu có), và tự gọi `syncReference()` khi `title`, `search_description`, `tags` hoặc `ingredient_category` thay đổi. Hỗ trợ tìm kiếm từ khóa trên cả cột `search_description` trong `VisualIngredientController::index()`.

- [x] **Task 1.2 — Nâng cấp `VisualStyleEmbeddingTextBuilder::buildForReference()` (Chốt #1) & Công cụ Đồng bộ hàng loạt Vector Chất liệu**
  - Nâng cấp `Services/Embedding/VisualStyleEmbeddingTextBuilder.php::buildForReference()` (**khắc phục Chốt #1**):
    - Phân biệt rõ 2 trường hợp:
      - Ảnh tham chiếu gắn vào `VisualStyle` cụ thể (`$resolvedStyleId !== null` hoặc truyền tường minh `$designType`): lọc DNA theo `$designType` như hiện tại.
      - Chất liệu rời trong Kho Chất liệu (`typography`, `layout_frame`, `background_texture`, `decoration_motif` chưa gắn `VisualStyle`): giữ `StyleEmbeddingDocumentDto::$designType = null` (không ép về `product_photo`), dùng chuẩn canonical 8 DNA đầy đủ để không bị cắt mất `typography` / `decoration` / `illustration`.
    - Đưa thêm `ingredient_category` (cả mã chuẩn + nhãn tiếng Việt), `title`, `search_description` và `tags_json` (tất cả đi qua `scrubWithExclusions()`) vào `indexedText`.
    - Lưu `ingredient_category` và `title` vào `metadata_json` của `visual_style_embeddings` để bộ tìm kiếm lọc nhanh theo ngăn.
  - Bổ sung `VisualStyleEmbeddingService::syncAllAnalyzedIngredients(?string $category = null, bool $force = false): array` + Artisan command `php artisan visual-style:sync-ingredient-vectors {--category=} {--force}` để đồng bộ hàng loạt toàn bộ chất liệu đã giải mã 8 DNA trong kho.

- [x] **Task 1.3 — Nâng cấp `VisualIngredientMatcherService` lên Hybrid Search (Vector + Keyword + Lab Color + RRF), Top-2 / Ngăn & Khử trùng Họ ảnh**
  - Nâng cấp `Services/Matching/VisualIngredientMatcherService.php` (`< 360` dòng):
    - Chạy 2 kênh song song rồi hợp nhất bằng **RRF (Reciprocal Rank Fusion, `k = 60`)**:
      1. **Kênh Vector Ngữ nghĩa:** nhúng câu brief qua `VisualStyleEmbeddingService::embedQueryText()`, gọi `searchTopK(queryVector, entityTypes: [TYPE_REFERENCE_DNA], designType: null, topK: 60, profileKey: ...)` (chạy qua `/api/learning/similarity` NumPy, tự fallback PHP — **Chốt #1 & #4**).
      2. **Kênh Từ khóa + Tín hiệu DNA (`parsedBrief`) + Khoảng cách Màu CIE Lab (`target_palette_lab`):** chấm trên tập ứng viên hợp lệ (`status != revoked`, `usage_scope = library_shared`, thuộc 4 ngăn thành phần, `latestAnalysis` không stale).
    - **Khử trùng theo `duplicate_family_key`:** không bao giờ trả 2 mẫu cùng họ ảnh gần trùng trong cùng 1 ngăn.
    - **Hỗ trợ Boost Gu Khách hàng có kiểm soát:** nhận tham số tùy chọn `array $tasteBoostByRefId = []` (cộng tối đa `+0.15` sau RRF cho chất liệu đúng `design_type` khách từng chốt ở Giai đoạn 2).
    - Bổ sung method `matchCandidatesBySection(?string $queryText, array $parsedBrief = [], int $perCategoryLimit = 2, array $tasteBoostByRefId = []): array` trả về `['typography' => [...], 'composition' => [...], 'environment' => [...], 'decoration' => [...]]` (Top 1–2 mẫu mỗi nhóm DNA), đồng thời giữ tương thích ngược 100% hàm `matchForBrief()` (lấy Top 1 mỗi nhóm).
  - Cập nhật `SearchVisualStyleTool`: trả cả `matched_ingredients` (Top 1 mỗi nhóm cho phối đơn) lẫn `ingredient_candidates_by_section` (Top 2 mỗi nhóm cho phối đa phương án).

- [x] **Task 1.4 — UI Chỉnh nhanh Mô tả Tìm kiếm & Badge `Vector ✓` trong Kho Chất liệu**
  - Trong `Modules/VisualStyle/resources/js/components/ingredients/` (`VisualIngredientLibrarySection.vue` + tách gọn `VisualIngredientMetaDialog.vue`):
    - Hiển thị badge `Vector ✓` (màu `success`) bên cạnh badge `8 DNA` khi `has_vector / indexed_at` có giá trị, cùng dòng preview 1–2 dòng `search_description` ngay trên thẻ.
    - Nút bút chì trên thẻ mở dialog sửa nhanh **Tên gợi nhớ (`title`)**, **Ngăn chất liệu (`ingredient_category`)**, **Mô tả ngữ nghĩa tìm kiếm (`search_description`)** và **Thẻ tags (`tags`)** → lưu qua `PATCH /api/v1/admin/visual-style/ingredients/{id}` (tự đồng bộ lại vector ngầm và trả về `indexed_at` mới).

---

### Giai đoạn 2 — Bộ Phối Đa Phương Án (3–4 đến 7 mẫu) & Hồ sơ Gu Khách hàng Theo Loại Ấn phẩm (4 Tasks)

- [x] **Task 2.1 — Migration, Models, Enums & Mở rộng `ignorePreviousMix` cho `VisualStyleMixResolverService` (Chốt #2)**
  - Tạo migration `2026_12_30_000002_create_visual_exploration_and_taste_tables.php`.
  - Tạo Models: `VisualExplorationPack`, `VisualExplorationVariant`, `VisualCustomerTasteProfile`.
  - Tạo Enums: `VisualExplorationStrategy` (`quick_3`, `balanced_4`, `wide_6`, `custom`), `VisualExplorationAngle` (`best_fit`, `alt_typography`, `alt_style_palette`, `alt_motif_creative`, `customer_history`, `custom_hybrid`).
  - Mở rộng nhẹ `VisualStyleMixRequestDto` thêm tham số `public bool $ignorePreviousMix = false` (mặc định `false` để không ảnh hưởng luồng cũ); khi `ignorePreviousMix === true`, `VisualStyleMixResolverService::resolve()` bỏ qua tra cứu `previousMix`, tạo bản phối độc lập trên `branch_case_id` mà không đánh dấu `superseded` bản khác (**khắc phục Chốt #2**).

- [x] **Task 2.2 — Dịch vụ Lập Ma trận Phương Án 0đ (`VisualExplorationPackService`) & Sinh ảnh Trực tiếp qua `CoreAiGatewayContract` (Chốt #3)**
  - Tạo `Services/Exploration/VisualExplorationPackService.php` (`< 360` dòng):
    - `planPack(VisualExplorationPackRequestDto $dto): VisualExplorationPack` (**chi phí 0đ AI sinh ảnh**):
      1. Nếu có `customer_id` và brief không chứa tín hiệu yêu cầu *"đổi mới hoàn toàn / khác mẫu cũ"*, đọc `CustomerVisualTasteService::buildBoostMapForDesignType($customerId, $designType)` để lấy điểm boost nhẹ (`<= +0.15`) theo đúng `design_type`.
      2. Gọi `VisualStyleMatchService` (lấy Top 3 Styles) + `VisualIngredientMatcherService::matchCandidatesBySection(..., perCategoryLimit: 2, tasteBoostByRefId: ...)`.
      3. Dựng ma trận `3–7` phương án **khác hướng có chủ đích**, kiểm tra chữ ký `signature = style_id + sorted(dna_sources)` để **không bao giờ sinh 2 slot trùng công thức**:
         - **Slot A (`best_fit`):** Style Top 1 + Typo Top 1 + Khung Top 1 + Nền Top 1 + Họa tiết Top 1.
         - **Slot B (`alt_typography`):** Style Top 1 + Typo Top 2 + Khung Top 2 (đổi cảm giác chữ & khung viền).
         - **Slot C (`alt_style_palette`):** Style Top 2 + Typo Top 1 + Nền Top 2 (đổi xương sống phong cách/tông màu).
         - **Slot D (`alt_motif_creative`):** Style Top 1 (hoặc Top 3) + Khung Top 1 + Họa tiết Top 2 (đổi điểm nhấn trang trí).
         - **Slot E–G (khi chọn `wide_6` / `custom` 5–7 mẫu):** ưu tiên 1 slot `customer_history` (nếu khách cũ đã có gu cùng `design_type`) + tổ hợp chéo Style Top 2/3 với Typo Top 2 & Nền Top 1/2.
      4. Chạy từng slot qua `VisualStyleMixResolverService::resolve()` với `caseId = "{$dto->caseId}:pack-{$pack->id}:slot-{$slot}"` và `ignorePreviousMix = true` → lưu `VisualExplorationVariant` kèm `compiled_prompt_text` sạch từ `VisualExplorationPromptCompiler`.
  - Tạo `Services/Exploration/VisualExplorationPromptCompiler.php` (`< 200` dòng) + `Jobs/GenerateVisualExplorationPackJob.php` + `Adapters/VisualStyleExplorationTaskCenterAdapter.php` (**khắc phục Chốt #3**):
    - Biên dịch trực tiếp `VisualStyleMix::prompt_payload` (8 DNA đã cắt camera 2D + brief nội dung + `do_not_copy` làm `negativePrompt`) sang `AiImageRequest` (`module: 'visual_style'`, `operation: 'visual_exploration_variant'`).
    - Chỉ đính `referenceImages` đối với những `VisualReference` nằm trong `allowed_image_gen_ref_ids` (`allow_image_gen_ref = true`); ảnh Pinterest/Serper/khách cũ tuyệt đối chỉ truyền mô tả DNA chữ.
    - Xử lý tuần tự theo chùm tối đa `config('visualstyle.exploration.max_concurrency', 2)` ảnh để tránh lỗi Rate Limit 429; cập nhật tiến độ `1/N → N/N` lên TaskCenter.
    - Lỗi cục bộ 1 slot chỉ đánh dấu slot đó `failed` (pack chuyển `partial`, các ảnh khác vẫn `ready`), cho phép bấm **Sinh lại riêng slot lỗi** (`variant_ids = [id]`). Tự động cộng dồn `generation_attempts` & `estimated_cost_usd` từ `AiUsageLog`.

  - **Điều chỉnh khi triển khai (2026-12-30):** mỗi job tạo đúng 1 ảnh (`GenerateVisualExplorationVariantJob`), chạy song song tối đa `max_concurrency` thay cho 1 job cả bộ; không tự thử lại; tên khách cũ bị gột khỏi prompt chứ không đưa vào `negativePrompt`; không truyền tỷ lệ ảnh thì tự chọn theo khổ in. Phần đọc gu khách (bước 1) và slot `customer_history` làm cùng Task 2.3.

- [x] **Task 2.3 — Dịch vụ Chốt Gu, Khóa về `case_id` Gốc & Học Hồ sơ Khách theo `design_type` (`CustomerVisualTasteService` — Chốt #2 & #6)**
  - Tạo `Services/Exploration/CustomerVisualTasteService.php` (`< 320` dòng):
    - `selectVariant(VisualExplorationPack $pack, VisualExplorationVariant $variant, ?string $feedback = null, ?array $hybridDnaSources = null, ?int $userId = null): array`:
      1. Đánh dấu `variant.is_selected = true`, `pack.status = 'selected'`, `pack.selected_variant_id = variant.id`.
      2. **Gom & Khóa về `case_id` gốc của hội thoại/đơn hàng (Chốt #2):** gọi `VisualStyleMixResolverService::resolve()` trên chính `$pack->case_id` (với `styleId` của variant đã chọn, `dnaSources` của variant hoặc bản ghép chéo `$hybridDnaSources` kiểu *"Nền Mẫu B + Chữ Mẫu A"*, `lockByUser: true`) → lưu `pack.locked_case_mix_id`. Từ đây Vòng 2 sửa SĐT/chữ nhỏ trên `$pack->case_id` tự động giữ cứng 100% bố cục đã chốt!
      3. **Cập nhật Hồ sơ Gu phân ngành + Suy giảm thời gian (Chốt #6):** nếu `$pack->customer_id` có giá trị:
         - Cập nhật điểm trong `preferred_style_ids_json`, `preferred_ingredient_ids_json` và `preferred_palette_hex_json` **gắn kèm `design_type = $pack->design_type` và `last_selected_at = now()`**.
         - Khi tính `buildBoostMapForDesignType(int $customerId, string $designType)`: chỉ lấy các mục khớp đúng `$designType`, nhân hệ số suy giảm thời gian `decay = pow(0.5, $daysSinceSelected / 90)` và kẹp trần `min(0.15, normalizedScore * 0.15)`.
         - Tự sinh `taste_summary` tiếng Việt 1–2 câu tách rõ theo từng loại ấn phẩm (0 tốn LLM).

  - **Điều chỉnh khi triển khai (2026-12-30):** `selectVariant()` nằm ở `VisualExplorationSelectionService` riêng; `CustomerVisualTasteService` chỉ lo hồ sơ gu. Khóa bằng `adoptLockedMix()` (chép đúng công thức khách đã xem) thay vì phối lại bằng `resolve()`. Ghép chéo truyền theo slot (`['typography' => 'A']`). Hồ sơ gu tính lại từ các pack đã chốt, không cộng dồn, nên khách đổi ý vẫn đúng. Không cho chốt phương án dùng ảnh đã bị thu hồi quyền.

- [x] **Task 2.4 — REST API (Phân quyền chặt), AI Agent Tools & Giao diện "Phối Đa Phương Án & Chốt Gu"**
  - **REST API** (`Http/Controllers/VisualExplorationController.php`, `< 300` dòng, đăng ký trong `routes/api.php` với permission chuẩn):
    - `POST /api/v1/admin/visual-style/explorations/plan` (`permission:visual.style.view`) — Lập ma trận 3–7 phương án (0đ sinh ảnh).
    - `GET /api/v1/admin/visual-style/explorations/{pack}` (`permission:visual.style.view`) — Xem chi tiết bộ phương án, công thức, ảnh đã sinh, chi phí & cảnh báo.
    - `POST /api/v1/admin/visual-style/explorations/{pack}/generate` (`permission:visual.style.create`) — Sinh ảnh cho cả bộ hoặc danh sách `variant_ids` được chọn / sinh lại mẫu lỗi (202 + `task_run_id`).
    - `POST /api/v1/admin/visual-style/explorations/{pack}/select` (`permission:visual.style.create`) — Khách/nhân viên chốt mẫu (hỗ trợ `hybrid_dna_sources` ghép chéo 2 mẫu) → Khóa Mix về `case_id` gốc + Lưu hồ sơ gu khách hàng.
    - `GET /api/v1/admin/visual-style/customers/{customerId}/taste-profile` (`permission:visual.style.view`) — Xem hồ sơ gu thẩm mỹ theo từng loại ấn phẩm của khách.
  - **AI Agent Tools** (`Modules/VisualStyle/app/Ai/Tools/`, đăng ký qua `RegisterAiStudio.php`):
    - `ProposeVisualExplorationPackTool` (`visual_style.propose_exploration_pack`, quyền `visual.style.create`): cho `visual_style.art_director` lập bộ 3–4 phương án (có tham số `generate_images = false/true`, mặc định lập công thức hoặc sinh theo yêu cầu).
    - `SelectVisualTasteVariantTool` (`visual_style.select_taste_variant`, quyền `visual.style.create`): khi khách nhắn *"chốt mẫu B"* hoặc *"lấy nền mẫu B chữ mẫu A"*, Agent gọi tool để khóa gu về `case_id` chính & lưu hồ sơ khách hàng.
    - Cập nhật `VisualStyleArtDirectorPreset.php` bổ sung hướng dẫn quy trình 2 vòng bắt gu.
  - **Frontend UI** (`Modules/VisualStyle/resources/js/`):
    - Thêm tab **"Phối Đa Phương Án & Bắt Gu"** trong trang Playground (`/admin/visual-style/playground`, tách component `< 350` dòng: `VisualExplorationPackTab.vue` + `VisualExplorationVariantCard.vue`):
      - Nhập Brief + Loại ấn phẩm (`design_type`) + Mã khách hàng `customer_id` (tùy chọn — nếu có sẽ hiện hộp **"Hồ sơ Gu đã nhớ theo từng loại ấn phẩm"**) + Chiến lược (**3 mẫu nhanh** · **4 mẫu chuẩn (Khuyên dùng)** · **6 mẫu mở rộng**) + Khung tỷ lệ & Model ảnh.
      - Nút **"1. Lập công thức đa phương án (0đ)"** → hiện lưới thẻ `A, B, C, D...` hiển thị rõ `Style nền + Chữ #id + Khung #id + Nền #id + Họa tiết #id`, lý do phối và checkbox chọn mẫu muốn vẽ.
      - Nút **"2. Sinh ảnh các phương án đã tick"** → theo dõi tiến độ qua TaskCenter, ảnh hiện ngay trên từng thẻ, có nút **"Sinh lại"** riêng nếu 1 thẻ bị lỗi.
      - Trên mỗi thẻ có nút **"✓ Chốt mẫu này (Khóa gu Vòng 2)"** (kèm tùy chọn mượn chéo nhóm DNA từ thẻ khác & nhập yêu cầu sửa chi tiết nhỏ).
  - **Điều chỉnh khi triển khai (2026-12-30):** tab nằm cạnh Playground trong màn hình Visual Styles (`/admin/visual-style/list`), dùng store `visualExploration`; thêm `GET /explorations` để mở lại bộ cũ sau khi tải lại trang; ghép chéo gửi qua `hybrid_sections`; mã ca (`case_id`) tự sinh, chỉ hiện sau khi chốt. Agent `visual_style.art_director` đã có sẵn trong CSDL không tự nhận công cụ mới, Admin phải khôi phục mặc định hoặc tick thêm trong AI Agent Studio.

---

### Giai đoạn 3 — Kiểm thử Tự động 6 Chốt Kỹ thuật, Kiểm soát Chi phí & Tài liệu Vận hành (2 Tasks)

- [x] **Task 3.1 — Bộ Feature Test toàn diện (Bao phủ đủ 6 Chốt Kỹ thuật)**
  - `VisualStyleSemanticIngredientsTest.php`:
    - **Kiểm chứng Chốt #5:** `AnalyzeVisualReferenceJob` tự sinh `search_description` & `tags_json` đã gột sạch 100% tên thương hiệu, SĐT, email nằm trong `content_exclusions`, đồng thời tự đánh dấu `indexed_at != null`. Sửa tay qua `PATCH /ingredients/{id}` cũng tự gột sạch & re-index vector.
    - **Kiểm chứng Chốt #1 & #4:** Chất liệu rời chưa gắn `VisualStyle` được lập chỉ mục với `design_type = null`, giữ đủ DNA `typography`/`decoration`, và tìm thấy chính xác khi truy vấn cho `print_label`, `packaging_menu`, `logo`... kể cả bằng ngữ nghĩa tiếng Việt không trùng từ khóa tiếng Anh.
    - Trả đủ **Top 2 mẫu không trùng `duplicate_family_key` cho từng ngăn** qua `matchCandidatesBySection()`.
  - `VisualStyleExplorationAndTasteLoopTest.php`:
    - **Kiểm chứng Chốt #2:** `planPack()` tạo 4 phương án `A..D` trên `branch_case_id` riêng (`ignorePreviousMix = true`), không làm `superseded` lẫn nhau và không dính `isMinorDetailEdit()`; khi gọi `selectVariant()`, bản chốt (kể cả ghép chéo *"Nền B + Chữ A"*) được khóa chính thức về `case_id` gốc (`locked_by_user = true`), và lượt sửa SĐT ngay sau đó giữ nguyên 100% bố cục đã chốt.
    - **Kiểm chứng Chốt #3:** `GenerateVisualExplorationPackJob` gọi trực tiếp `CoreAiGatewayContract::generateImage()` (0 gọi `AgentStudioRunner`), giữ chặt `referenceImages = []` cho ảnh Pinterest/khách cũ (`allow_image_gen_ref = false`), và chịu lỗi cục bộ (1 slot lỗi → `partial`, các slot khác `ready`, retry riêng được slot lỗi).
    - **Kiểm chứng Chốt #6:** Khách chốt gu ở `print_label` sẽ được boost đúng Style/Chất liệu ở đơn `print_label` kế tiếp, nhưng **không bị boost chéo** khi khách đó đặt đơn `logo` hoặc `packaging_menu`, và điểm gu cũ giảm dần theo thời gian (recency decay).

  - **Điều chỉnh khi triển khai (2026-12-30):** phần lớn hành vi đã có test ở các file `VisualExploration*Test`, `CustomerVisualTaste*Test`, `VisualStyleIngredient*Test` nên không viết lại. `VisualStyleExplorationAndTasteLoopTest.php` chỉ chạy nối tiếp các service thật (lập → tạo ảnh → chốt ghép → sửa SĐT → đơn sau) và tìm chất liệu theo nghĩa cho 3 loại ấn phẩm.

- [x] **Task 3.2 — Cấu hình Chốt chặn Chi phí & Cập nhật Hướng dẫn sử dụng**
  - Khai báo khối `visualstyle.exploration` trong `Modules/VisualStyle/config/config.php`:
    - `default_variants = 4`, `min_variants = 2`, `max_variants = 7`, `max_concurrency = 2`, `taste_max_boost = 0.15`, `taste_half_life_days = 90`, `folder = 'visual-explorations'`.
  - Cập nhật thêm chương **"Phối Đa Phương Án & Hồ sơ Gu Khách hàng (2 Vòng Bắt Gu)"** vào [docs/guides/visual-styles-guide.html](guides/visual-styles-guide.html).
  - **Điều chỉnh khi triển khai (2026-12-30):** `min_variants = 3` (không phải 2) cho khớp giao diện và API đang chạy. `max_variants` chặn mọi chiến lược, đổi được qua `VISUAL_STYLE_MAX_VARIANTS`. Trần điểm gu giữ ở `matching.ingredients.max_taste_boost`, không khai báo lặp.

---

## 5. Tiêu chí Nghiệm thu (Definition of Done)

1. **Tự động hóa 100% mô tả sạch & Vector đa ngành:** Giải mã 8 DNA cho 1 chất liệu rời → tự có `search_description` tiếng Việt sạch (0 rò rỉ thương hiệu/SĐT khách cũ), lưu `design_type = null` giữ trọn 8 DNA, tự lập chỉ mục trong `visual_style_embeddings` (`indexed_at != null`) và sửa tay trên UI là re-index ngay.
2. **Tìm chuẩn theo ngữ nghĩa ở quy mô lớn:** Với kho hàng trăm/nghìn chất liệu, brief tiếng Việt tự nhiên rút ra đúng **Top 1–2 chất liệu không trùng họ cho mỗi ngăn** (Chữ · Khung · Nền · Họa tiết) qua Hybrid RRF (`/api/learning/similarity` + Keyword + Lab Color).
3. **Phối đa phương án cô lập nhánh & sinh ảnh trực tiếp tiết kiệm phí:** Lập 3–7 phương án khác hướng ở mức `0đ` (mỗi slot 1 `branch_case_id` riêng); khi bấm sinh ảnh gọi thẳng `CoreAiGatewayContract::generateImage()` (`max_concurrency = 2`), theo dõi realtime trên TaskCenter và cho sinh lại riêng mẫu lỗi.
4. **Vòng lặp chốt gu khép kín, không lẫn ngành:** Khách chọn 1 phương án (hoặc ghép chéo) → khóa bản phối chính thức về `case_id` gốc cho Vòng 2 sửa chi tiết nhỏ + lưu `visual_customer_taste_profiles` tách theo `design_type` kèm recency decay.
5. **Kiểm thử & build sạch:** Toàn bộ Feature Test `Modules/VisualStyle/tests` pass `100%` trên SQLite `:memory:`, `npm run build` `0` lỗi, giữ tương thích ngược 100% các API Visual Style V2 & Kho Chất liệu hiện có.
