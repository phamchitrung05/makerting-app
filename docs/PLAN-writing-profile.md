# Kế hoạch Xây dựng Module Writing Profile (`Modules/WritingStyle`)

> **Ngày cập nhật:** 02/12/2026  
> **Phạm vi:** 100% nội bộ `Modules/WritingStyle` (phụ thuộc 1 chiều sang `Core`, `Identity`, `Taxonomy`, `TaskCenter`, `CoreAi`, `AiAgentStudio` — **không sửa đổi mã nguồn các module nền**)  
> **Đặc tả module:** [docs/modules/09-writing-style.md](modules/09-writing-style.md)  
> **Chuẩn kiến trúc liên quan:** [ARCHITECTURE.md](architecture/ARCHITECTURE.md) · [VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md](architecture/VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md)

---

## 1. Mục tiêu & Hiện trạng

Xây dựng hoàn chỉnh module **`Modules/WritingStyle`** (menu **Writing Profile**) theo đúng khung kiến trúc chuẩn của `Modules/VisualStyle` (4 tầng AI Agent + `app/Register/`), đồng thời khắc phục triệt để nhược điểm khó thêm/sửa DNA bằng kiến trúc **Blueprint-Driven DNA** và **3 tầng hướng dẫn Agent**:

1. **Nạp đa nguồn mẫu văn bản (1–5 mẫu):** dán nội dung trực tiếp, lấy bài từ URL (có chặn SSRF), hoặc tải tệp `.txt` / `.md` / `.docx`.
2. **Trích xuất DNA văn phong theo Bộ 7 Tiêu chí Chuẩn hóa (Stylometric + LLM-Executable):** kết hợp đo định lượng chính xác tại PHP và giải mã định tính có bằng chứng bằng AI.
3. **Một nguồn chân lý duy nhất (`config/dna_blueprint.php`):** thêm/bớt/ẩn DNA field, `extra_fields`, sửa `ai_instruction` hay `compile_template` chỉ cần sửa **1 chỗ duy nhất** — tự động ăn vào JSON Schema, Prompt hướng dẫn, Validator/Hydrator, System Prompt Compiler và giao diện Vue (`DnaFieldRenderer.vue`).
4. **Kiến trúc 3 tầng hướng dẫn Agent (0 sửa đổi `AiAgentStudio`):** tách Vai trò bất biến (`AiAgentStudio`), Chỉ dẫn từng field + Schema động lúc chạy (`WritingStyle`) và Kỹ năng hành văn (`AiAgentSkill`).
5. **Biên dịch `compiled_system_prompt` & Phòng thử Văn phong:** kiểm chứng giọng viết chạy nền qua `AiAgentStudio` + `TaskCenter`, và mở Tools (`writing_style.list_profiles`, `writing_style.get_dna`) cho `Blog`, `SocialPublisher`, `VideoStudio`.

### Hiện trạng đã có trong `Modules/WritingStyle`
- `WritingStyleServiceProvider.php`: khung sạch đã đăng ký 4 quyền `writing.profile.view`, `writing.profile.create`, `writing.profile.manage`, `writing.evaluate`.
- `resources/js/navigation.js`: mục menu **Writing Profile** (`tabler-dna`, `order = 62`) trỏ về `admin-writing-style-writing-profiles-list`.
- Giao diện mẫu tĩnh chuẩn Vuexy: `WritingProfileList.vue`, `WritingProfileCreate.vue`, `AgentLogCard.vue`, `WritingProfileResultCard.vue`.
- Hạ tầng liên module đã sẵn sàng: `SlugRegistry` (sẵn alias `writing_profile`), `TaxonomyRegistry`, `TaskRunAdapterRegistry`, `CoreAiGatewayContract`, `AiAgent::SCOPE_WRITING_STYLE = 'writing_style'`.

---

## 2. Bộ 7 Tiêu chí DNA Văn phong Chuẩn hóa (Lõi `dna_json`)

Lõi `dna_json` chuẩn hóa thành **7 trục độc lập, không chồng chéo, áp dụng được cho mọi ngành nghề** (đời sống, bán hàng, B2B, tài chính, kỹ thuật, giáo dục, phê bình...):

| # | Trục DNA (`dna_json`) | Mục tiêu trích xuất | Thành phần dữ liệu chính |
| :--- | :--- | :--- | :--- |
| **1** | **Vai vế & Quan hệ độc giả** (`persona_stance`) | Xác định vị thế tác giả khi trò chuyện với người đọc | • `author_role`: ngang hàng tâm sự / chuyên gia tư vấn / đàn anh chia sẻ / người bán hàng / quan sát viên khách quan.<br>• `pronouns`: hệ xưng hô `self` (*mình, tôi, nhà em, ad*) ↔ `audience` (*bạn, anh chị, cả nhà, các bác*).<br>• `social_distance` & `self_disclosure` (mức độ bộc lộ trải nghiệm cá nhân). |
| **2** | **Phổ Giọng điệu & Cảm xúc** (`tone_emotion`) | Hiệu chỉnh thái độ & nhiệt độ giao tiếp trên thang chuẩn | • **5 thang lưỡng cực (`-2` đến `+2`):**<br>&nbsp;&nbsp;1. Trang trọng ↔ Đời thường (`formality`)<br>&nbsp;&nbsp;2. Lý tính/Khách quan ↔ Cảm xúc/Đồng cảm (`analytic_vs_empathic`)<br>&nbsp;&nbsp;3. Nghiêm túc ↔ Hài hước/Dí dỏm (`serious_vs_humorous`)<br>&nbsp;&nbsp;4. Mềm mỏng/Gợi mở ↔ Sắc bén/Trực diện (`gentle_vs_assertive`)<br>&nbsp;&nbsp;5. Thực dụng/Cô đọng ↔ Giàu hình ảnh/Kể chuyện (`direct_vs_storytelling`)<br>• `dominant_attitude` & `emotional_triggers`. |
| **3** | **Nhịp điệu & Cú pháp** (`syntax_cadence`) | Tái tạo đúng "nhịp thở" khi đọc văn bản thành tiếng | • **Định lượng do PHP đo (`metrics_json`):** tổng từ, độ dài câu TB, phân bố câu ngắn (<8 từ) / trung / dài (>25 từ), số câu/đoạn TB, tỷ lệ `?` & `!`.<br>• **Kỹ thuật cú pháp (AI giải mã):** `rhythm_pattern`, `sentence_complexity`, `vietnamese_syntax_habits` (câu tỉnh lược chủ ngữ, điệp cấu trúc, đảo ngữ), `paragraph_pacing`. |
| **4** | **Hệ Từ vựng, Dấu ấn & Dấu câu** (`lexicon_mechanics`) | Nắm trọn "dấu vân tay ngôn từ" mà không lẫn chủ đề mẫu | • `lexical_register`: khẩu ngữ / bán trang trọng / chuyên ngành / học thuật.<br>• `code_switching`: mức độ & kiểu pha từ tiếng Anh (nếu có).<br>• `particles_and_fillers`: **hư từ, trợ từ, thán từ tiếng Việt** (*nha, nhé, luôn, á, nè, thật sự, kiểu như...*).<br>• `signature_phrases` & `transition_markers`.<br>• `punctuation_and_symbols`: thói quen dùng `—`, `...`, ngoặc đơn `(nói thầm)`, viết hoa nhấn mạnh, emoji. |
| **5** | **Tư duy Lập luận & Dẫn chứng** (`rhetoric_reasoning`) | Giải mã cách tác giả thuyết phục và dẫn dắt logic | • `reasoning_flow`: Quy nạp / Diễn dịch / Đối lập (`Sai–Đúng`, `Trước–Sau`).<br>• `evidence_preference`: trải nghiệm thật, số liệu/case study, ẩn dụ đời thường, hay phản biện định kiến.<br>• `directness` & `objection_handling`. |
| **6** | **Kiến trúc Văn bản & Trình bày** (`discourse_structure`) | Khung xương Mở – Thân – Kết và thói quen thị giác | • `hook_pattern`: kiểu mở bài (tình huống thực tế, câu hỏi mở vòng lặp, nhận định ngược số đông, lời chào).<br>• `body_progression`: cách triển khai thân bài & chuyển đoạn.<br>• `closing_and_cta`: kiểu chốt bài & kêu gọi hành động.<br>• `formatting_habits`: bullet, heading H2/H3, in đậm chốt ý, độ thoáng đoạn. |
| **7** | **Ranh giới, Chống rò rỉ & Neo giọng** (`guardrails_anchors`) | Bảo vệ tính nhất quán, chống đạo văn & chống rò dữ kiện mẫu | • `must_keep`: 3–6 quy tắc sống còn.<br>• `anti_patterns`: điều tránh phá giọng (có bằng chứng hoặc người dùng cấu hình).<br>• `source_specific_items`: tên thương hiệu, sản phẩm, giá, địa chỉ riêng của bài mẫu — **tự động cách ly khỏi prompt dùng chung**.<br>• `uncertainties`: điểm chưa đủ mẫu để kết luận.<br>• `style_anchors`: 2–4 đoạn trích tiêu biểu làm few-shot neo giọng cho AI Writer. |

### Cơ chế Kiểm soát Độ tin cậy xuyên suốt 7 trục
- **`state`:** `observed` (thấy trực tiếp) | `inferred` (suy luận mềm) | `unknown` (chưa đủ dữ liệu → **tự bỏ qua khi biên dịch System Prompt**).
- **`scope`:** `single_sample` | `cross_sample` (lặp lại ổn định qua nhiều mẫu → ưu tiên trọng số cao nhất).
- **`evidence_ids`:** trỏ về bảng `evidence[]` chứa nguyên văn câu/đoạn trích từ bài mẫu nguồn.
- **Đầu ra phái sinh:** `compiled_system_prompt` và gợi ý ứng dụng theo kênh được sinh phái sinh từ 7 trục DNA + `extra_fields`, không trộn vào lõi phong cách gốc.

---

## 3. Kiến trúc Blueprint-Driven DNA (`config/dna_blueprint.php`)

Toàn bộ định nghĩa 7 nhóm DNA (`sections`) và các trường mở rộng (`extra_fields` như `style_summary`, `category_suggestions`, `tag_suggestions`, `channel_adaptations`, `confidence`...) khai báo tập trung tại **1 file duy nhất `Modules/WritingStyle/config/dna_blueprint.php`** với **6 kiểu field chuẩn**:
- `text` / `textarea` (`max_length`)
- `enum` / `multi_enum` (`options`, `option_labels`)
- `tags` (`max_items`)
- `bipolar_scale` (`min`, `max`, `left_label`, `right_label`)
- `object_list` (`item_fields`, `max_items`)
- `number` / `boolean`

### Mẫu khai báo 1 field chuẩn trong `config/dna_blueprint.php`
```php
'particles_and_fillers' => [
    'type'             => 'tags',
    'enabled'          => true,
    'label'            => 'Hư từ & trợ từ đặc trưng',
    'supports_state'   => true,            // Tự bọc {value, state, scope, evidence_ids}
    'max_items'        => 12,
    'ai_instruction'   => 'Liệt kê trợ từ/thán từ tiếng Việt lặp lại trong mẫu (nha, nhé, luôn, á, thôi mà). Không suy đoán nếu mẫu không có.',
    'compile_mode'     => 'include',       // include | exclude_guard | ignore
    'compile_template' => 'Dùng tự nhiên các hư từ/trợ từ: {{value}}.',
    'compile_priority' => 'high',
    'ui'               => [
        'widget'      => 'chip-input',
        'placeholder' => 'Nhập trợ từ rồi bấm Enter...',
        'cols'        => 6,
    ],
],
```

### 5 Bộ máy tự động đọc từ `DnaBlueprintService` (không phải sửa code khi thêm/sửa field)
1. **Sinh JSON Schema strict (`buildSchema()`):** tự duyệt `sections` + `extra_fields` đang `enabled: true`, chuyển đúng kiểu dữ liệu sang JSON Schema strict cho LLM.
2. **Sinh chỉ dẫn trường (`buildFieldGuide()`):** `WritingPromptPack` tự gom `label` + `ai_instruction` thành block `<dna_field_guide>` gửi kèm lúc phân tích.
3. **Validate & Hydrate ngược (`validate()` / `hydrate()` / `emptyDna()`):** tự sinh rules kiểm tra; hồ sơ cũ trong DB thiếu field mới sẽ tự được điền giá trị mặc định an toàn (`unknown`/`[]`), tắt field bằng `enabled: false` không làm mất dữ liệu cũ.
4. **Biên dịch System Prompt (`WritingProfileSnapshotService`):** tự duyệt `compile_mode` + `compile_template` (bỏ qua field `unknown`, tự tạo khối cấm sao chép từ field `exclude_guard` như `source_specific_items`, nhúng `style_anchors`).
5. **Render giao diện tự động (`DnaFieldRenderer.vue`):** API `GET /options` trả kèm `dna_blueprint` → Vue tự render đúng widget (`text`, `textarea`, `select`, `chip-input`, `bipolar-slider`, `object-list`) kèm nhãn/placeholder, vẫn hỗ trợ slot tùy biến nếu tab nào cần vẽ biểu đồ riêng.

> **Sẵn sàng nâng cấp Dynamic Admin UI:** vì toàn bộ blueprint là mảng dữ liệu thuần, về sau chỉ cần thêm `DnaBlueprintRepository` đọc base từ `config/dna_blueprint.php` + merge override lưu trong Settings/DB là chỉnh được field/chỉ dẫn ngay trên web mà không phải refactor.

---

## 4. Kiến trúc 3 Tầng Hướng dẫn cho Agent (0 sửa đổi `AiAgentStudio`)

Giữ tuyệt đối phụ thuộc 1 chiều giữa `WritingStyle` → `AiAgentStudio` (không chỉnh sửa bất kỳ file nào của `Modules/AiAgentStudio`):

```mermaid
flowchart TB
    L1["Tầng 1: Role & Policy bất biến\n(ai_agents.system_prompt trong AiAgentStudio)\nVai trò + kỷ luật chống bịa đặt, KHÔNG viết cứng tên field"]
    L2["Tầng 2: Field Guide & Schema động\n(config/dna_blueprint.php trong WritingStyle)\n<dna_field_guide> truyền qua prompt + auto-sync output_schema_json"]
    L3["Tầng 3: Skill chuyên môn\n(VietnameseVoiceCraftSkill trong AiAgentStudio)\nKỹ năng hành văn tiếng Việt tái sử dụng nhiều module"]
    RT["Thực thi Agent qua AgentStudioRunner\n(System Prompt DB + Skills + User Prompt kèm Field Guide + Schema mới nhất)"]

    L1 --> RT
    L2 --> RT
    L3 --> RT
```

1. **Tầng 1 — Vai trò & Nguyên tắc bất biến (`WritingProfileAnalyzerPreset` & `WritingProfileWriterPreset`):**
   - Chỉ mô tả vai trò, tư duy quan sát có bằng chứng, nguyên tắc tách dữ kiện mẫu khỏi phong cách và quy trình gọi tool (`writing_style.get_dna`).
   - Admin tùy chỉnh Model/Provider, `temperature`, `max_tokens`, `system_prompt` ngay trong `AiAgentStudio`; `WritingProfile` không nhân bản form sửa Agent (chỉ gắn shortcut mở sang Agent tương ứng nếu cần).
2. **Tầng 2 — Chỉ dẫn từng Field & Schema động ngay trong `WritingStyle`:**
   - Khi chạy Analyzer: `WritingStyleAnalyzerService::ensureAnalyzerAgent()` gọi `syncOne($preset, overwriteCustomized: false)` (giữ nguyên chỉnh sửa của Admin) và chỉ tự đồng bộ `output_schema_json` khi `DnaBlueprintService::buildSchema()` thay đổi (cùng cơ chế đã vận hành ổn định tại `VisualStyleAnalyzerService`). Block `<dna_field_guide>` từ `dna_blueprint.php` được gửi trực tiếp trong User Prompt.
   - Khi chạy Writer (và các module khác gọi `writing_style.get_dna`): Tool trả sẵn `compiled_system_prompt` sinh tự động từ `compile_template` + `style_anchors` + danh sách cách ly `source_specific_items`.
3. **Tầng 3 — Skill chuyên môn (`VietnameseVoiceCraftSkill`):**
   - Chứa kỹ thuật giữ nhịp tiếng Việt tự nhiên, chống sáo rỗng văn dịch AI, cách rải trợ từ tự nhiên — dùng chung cho cả `WritingStyle`, `Blog`, `SocialPublisher`, `VideoStudio`.

---

## 5. Luồng Xử lý Tổng thể (Pipeline)

```mermaid
flowchart LR
    subgraph Input["1. Nguồn bài mẫu (1-5 bài)"]
        A1["Dán nội dung"]
        A2["Lấy từ URL (SSRF-safe)"]
        A3["Tải tệp (.txt / .md / .docx)"]
    end

    subgraph Ingest["2. Chuẩn hóa & Định lượng (PHP)"]
        B1["TextIngestionService\n(HTML/DOCX -> Plaintext giữ đoạn & bullet)"]
        B2["LinguisticMetricsCalculator\n(Từ/câu, phân bố dài-ngắn, ?, !, emoji, n-gram)"]
    end

    subgraph AsyncAI["3. Giải mã nền (Queue + TaskCenter)"]
        C1["AnalyzeWritingProfileJob\n(queue: ai-agent)"]
        C2["WritingStyleAnalyzerService\n(ensureAnalyzerAgent + <dna_field_guide> + AgentStudioRunner)"]
        C3["TaskCenter\n(SystemTaskRun + 4 bước Timeline Tree)"]
    end

    subgraph Storage["4. Duyệt, Lưu & Biên dịch"]
        D1["writing_profiles\n(dna_json, metrics_json, overrides_json, compiled_system_prompt)"]
        D2["writing_profile_samples\n(Mẫu gốc + metrics từng mẫu)"]
        D3["WritingProfileSnapshotService\n(Biên dịch Prompt từ compile_template)"]
    end

    subgraph Consume["5. Kiểm chứng & Tái sử dụng"]
        E1["WritingProfileDetailDialog\n(Xem 7 DNA + Phòng thử Văn phong)"]
        E2["AiAgentStudio Tools\n(writing_style.list_profiles / get_dna)"]
        E3["Blog / SocialPublisher / VideoStudio"]
    end

    A1 & A2 & A3 --> B1 --> B2 --> C1
    C1 --> C2 --> C3
    C3 -->|"Duyệt & chỉnh overrides -> Lưu"| D1 & D2
    D1 --> D3 --> E1 & E2
    E2 --> E3
```

---

## 6. Thiết kế Cơ sở dữ liệu

### 6.1. Bảng `writing_profiles`
| Cột | Kiểu | Mô tả |
| :--- | :--- | :--- |
| `id` | `bigIncrements` | Khóa chính |
| `name` | `string(160)` | Tên hồ sơ văn phong |
| `slug` | `string(180)` unique | Slug chuẩn tích hợp `SlugRegistry` (`writing_profile`) |
| `description` | `text` nullable | Mô tả ngắn chân dung / mục đích sử dụng |
| `content_type` | `string(40)` | `article` \| `social_post` \| `video_script` \| `email` \| `general` |
| `objective` | `string(120)` nullable | Mục tiêu sử dụng chính |
| `language` | `string(12)` default `'vi'` | Ngôn ngữ chính (`vi`, `en`...) |
| `status` | `string(24)` indexed | `draft`, `analyzing`, `analyzed`, `active`, `failed`, `archived` |
| `is_active` | `boolean` default `true` | Bật/tắt khả năng sử dụng bởi Agent/module khác |
| `is_default` | `boolean` default `false` | Hồ sơ mặc định |
| `dna_schema_version` | `unsignedSmallInteger` default `1` | Phiên bản blueprint lúc trích xuất |
| `dna_json` | `json` nullable | Dữ liệu chuẩn 7 trục DNA + `extra_fields` + `evidence[]` |
| `metrics_json` | `json` nullable | Chỉ số định lượng tổng hợp do PHP tính |
| `overrides_json` | `json` nullable | Tinh chỉnh thủ công của quản trị viên (tách khỏi bản AI gốc) |
| `compiled_system_prompt` | `longText` nullable | System Prompt DNA biên dịch tự động từ `dna_blueprint` |
| `analysis_meta_json` | `json` nullable | `ai_run_id`, `execution_id`, `task_run_id`, `provider`, `model`, `blueprint_hash`, `analyzed_at`, `sample_count`, `total_words` |
| `last_error_code` / `last_error_message` | `string(80)` / `text` nullable | Lỗi gần nhất khi phân tích lại |
| `created_by` / `updated_by` | `unsignedBigInteger` nullable | Audit người thao tác |
| `timestamps` + `softDeletes` | — | — |

### 6.2. Bảng `writing_profile_samples`
| Cột | Kiểu | Mô tả |
| :--- | :--- | :--- |
| `id` | `bigIncrements` | Khóa chính |
| `writing_profile_id` | `foreignId` cascade | Tham chiếu `writing_profiles.id` |
| `source_type` | `string(20)` | `paste` \| `url` \| `file` |
| `source_label` | `string(255)` nullable | Nhãn bài mẫu / tên tệp / tiêu đề trang |
| `source_url` | `string(500)` nullable | URL gốc (nếu nạp từ URL) |
| `raw_content` | `longText` | Văn bản thuần đã làm sạch, giữ ranh giới đoạn & bullet |
| `word_count` | `unsignedInteger` | Số từ đo bởi PHP |
| `metrics_json` | `json` nullable | Chỉ số định lượng riêng từng mẫu |
| `sort_order` | `unsignedTinyInteger` default `0` | Thứ tự mẫu |
| `timestamps` | — | — |

---

## 7. Cấu trúc Thư mục (Đồng nhất 100% với `Modules/VisualStyle`)

```text
Modules/WritingStyle/
├── app/
│   ├── Adapters/
│   │   ├── WritingProfileAnalyzeTaskCenterAdapter.php
│   │   └── WritingProfileLabTaskCenterAdapter.php
│   ├── Ai/
│   │   ├── Presets/
│   │   │   ├── WritingProfileAnalyzerPreset.php
│   │   │   └── WritingProfileWriterPreset.php
│   │   ├── Skills/
│   │   │   └── VietnameseVoiceCraftSkill.php
│   │   └── Tools/
│   │       ├── GetWritingProfileDnaTool.php
│   │       └── ListWritingProfilesTool.php
│   ├── DTOs/
│   │   ├── WritingDnaDto.php
│   │   ├── WritingProfileSnapshotDto.php
│   │   └── WritingSampleInputDto.php
│   ├── Enums/
│   │   ├── SampleSourceType.php
│   │   ├── WritingContentType.php
│   │   └── WritingProfileStatus.php
│   ├── Http/
│   │   ├── Controllers/
│   │   │   ├── WritingProfileAnalyzeController.php
│   │   │   ├── WritingProfileController.php
│   │   │   ├── WritingProfileLabController.php
│   │   │   └── WritingSampleExtractController.php
│   │   ├── Requests/
│   │   │   ├── AnalyzeWritingSamplesRequest.php
│   │   │   ├── ExtractSampleRequest.php
│   │   │   ├── RunWritingLabRequest.php
│   │   │   ├── StoreWritingProfileRequest.php
│   │   │   └── UpdateWritingProfileRequest.php
│   │   └── Resources/
│   │       ├── WritingProfileResource.php
│   │       └── WritingProfileSampleResource.php
│   ├── Jobs/
│   │   └── AnalyzeWritingProfileJob.php
│   ├── Models/
│   │   ├── WritingProfile.php
│   │   └── WritingProfileSample.php
│   ├── Providers/
│   │   ├── EventServiceProvider.php
│   │   ├── RouteServiceProvider.php
│   │   └── WritingStyleServiceProvider.php
│   ├── Register/
│   │   ├── RegisterAiStudio.php
│   │   ├── RegisterCore.php
│   │   └── RegisterTaskCenter.php
│   └── Services/
│       ├── DnaBlueprintService.php            # Build JSON Schema, Field Guide, Validate, Hydrate, emptyDna
│       ├── LinguisticMetricsCalculator.php
│       ├── TextIngestionService.php
│       ├── WritingProfileSnapshotService.php
│       ├── WritingPromptPack.php
│       ├── WritingStyleAnalyzerService.php
│       └── WritingStyleLabService.php
├── config/
│   ├── config.php
│   └── dna_blueprint.php                      # Single Source of Truth cho 7 DNA + extra_fields
├── database/
│   ├── factories/
│   ├── migrations/
│   │   ├── 2026_12_02_100001_create_writing_profiles_table.php
│   │   └── 2026_12_02_100002_create_writing_profile_samples_table.php
│   └── seeders/
├── resources/js/
│   ├── components/
│   │   ├── AgentLogCard.vue
│   │   ├── DnaFieldRenderer.vue               # Tự render widget từ dna_blueprint
│   │   ├── WritingProfileDetailDialog.vue     # Chuẩn AppDialogLayout 3 vùng (Tab Hồ sơ 7 DNA + Tab Phòng thử)
│   │   └── WritingProfileResultCard.vue
│   ├── pages/writing-profiles/
│   │   ├── create/index.vue                   # Hỗ trợ cả tạo mới & chỉnh sửa (?id=) giống VisualStyle
│   │   └── list/index.vue
│   ├── services/writingStyleApi.js
│   ├── stores/writingStyle.js
│   ├── utils/writingDna.js
│   ├── views/
│   │   ├── WritingProfileCreate.vue
│   │   └── WritingProfileList.vue
│   └── navigation.js
├── routes/
│   ├── api.php
│   └── web.php
└── tests/
    ├── Feature/
    └── Unit/
```

---

## 8. API Endpoints (`/api/v1/admin/writing-style`)

| Method | Endpoint | Quyền | Mô tả |
| :--- | :--- | :--- | :--- |
| `GET` | `/options` | `writing.profile.view` | Trả `dna_blueprint`, enum `content_types`, `statuses`, danh sách model văn bản khả dụng |
| `GET` | `/profiles` | `writing.profile.view` | Danh sách phân trang + lọc `status`, `content_type`, `category_id`, `tag_id`, `search` + KPI |
| `POST` | `/profiles` | `writing.profile.create` | Lưu hồ sơ mới (kèm `samples`, `dna_json`, `overrides_json`, `category_ids`, `tag_ids`) |
| `GET` | `/profiles/{profile}` | `writing.profile.view` | Chi tiết hồ sơ (đã hydrate theo blueprint mới nhất) + bài mẫu + `compiled_system_prompt` |
| `PUT` | `/profiles/{profile}` | `writing.profile.create` | Cập nhật thông tin, `overrides_json`, tự biên dịch lại `compiled_system_prompt` |
| `DELETE` | `/profiles/{profile}` | `writing.profile.manage` | Xóa mềm hồ sơ |
| `POST` | `/samples/extract` | `writing.profile.create` | Trích xuất văn bản thuần từ URL (chặn SSRF) hoặc tệp `.txt`/`.md`/`.docx` |
| `POST` | `/profiles/analyze` | `writing.evaluate` | Đẩy `AnalyzeWritingProfileJob` lên queue `ai-agent` (202 — stateless hoặc phân tích lại `profile_id`) |
| `GET` | `/profiles/analyses/{taskRun}` | `writing.profile.view` | Poll tiến độ, log bước thực thi (đổ vào `AgentLogCard`) và kết quả 7 DNA |
| `POST` | `/profiles/{profile}/dna-lab` | `writing.evaluate` | Chạy Phòng thử Văn phong viết bài theo Brief (`topic`, `platform`, `provided_facts`, `cta`, `length`) (202) |
| `GET` | `/profiles/dna-lab/{taskRun}` | `writing.profile.view` | Poll kết quả bài viết thử + trace bước của Agent |

---

## 9. Lộ trình Triển khai (6 Phases) & Kiểm thử

1. **Phase 1 — Nền tảng DB, Models, Blueprint Config & `app/Register/`:**
   - Migrations `writing_profiles` + `writing_profile_samples`, Models (`HasTaxonomy`, `SoftDeletes`), Enums, `config/config.php`, `config/dna_blueprint.php`, `DnaBlueprintService`.
   - `RegisterCore`, `RegisterTaskCenter`, `RegisterAiStudio`, `WritingProfileAnalyzeTaskCenterAdapter`, `WritingProfileLabTaskCenterAdapter`, nối vào `WritingStyleServiceProvider`.
2. **Phase 2 — Ingestion, Định lượng PHP & Engine Giải mã 7 DNA:**
   - `TextIngestionService` (Paste, URL chống SSRF, `.txt`/`.md`/`.docx`), `LinguisticMetricsCalculator`, `WritingPromptPack`, `WritingStyleAnalyzerService` (tự sync `output_schema_json` từ Blueprint), `WritingProfileSnapshotService`, `AnalyzeWritingProfileJob`.
3. **Phase 3 — Tích hợp `AiAgentStudio` & Phòng thử Văn phong:**
   - `WritingProfileAnalyzerPreset`, `WritingProfileWriterPreset` (Role/Policy bất biến), `ListWritingProfilesTool`, `GetWritingProfileDnaTool`, `VietnameseVoiceCraftSkill`, `WritingStyleLabService`.
4. **Phase 4 — REST API Controllers, Form Requests & Resources:**
   - Hoàn thiện toàn bộ endpoints trong `Modules/WritingStyle/routes/api.php` kèm phân quyền Spatie và chuẩn `BaseResponse`.
5. **Phase 5 — Kết nối Frontend Vuexy (Schema-Driven UI):**
   - `writingStyleApi.js`, `writingStyle.js`, `utils/writingDna.js`, `DnaFieldRenderer.vue`.
   - Nối dữ liệu thật cho `WritingProfileList.vue`, `WritingProfileCreate.vue` (hỗ trợ cả tạo mới & chỉnh sửa `?id=`), `AgentLogCard.vue`, `WritingProfileResultCard.vue` và tạo `WritingProfileDetailDialog.vue` (chuẩn `AppDialogLayout` 3 vùng).
6. **Phase 6 — Kiểm thử & Nghiệm thu:**
   - **Unit Tests:** `DnaBlueprintServiceTest` (schema build + validate + hydrate ngược hồ sơ cũ), `LinguisticMetricsCalculatorTest`, `TextIngestionServiceTest` (SSRF + `.docx`/`.md`/`.txt`), `WritingProfileSnapshotServiceTest` (bỏ `unknown` & lọc `source_specific_items`), `WritingStyleAnalyzerServiceTest`.
   - **Feature Tests:** `WritingProfileApiTest`, `WritingProfileAnalyzeTest`, `WritingProfileLabTest`, `WritingStyleAgentStructureTest`.
   - **Frontend:** `npx eslint Modules/WritingStyle/resources/js` và `npm.cmd run build`.
