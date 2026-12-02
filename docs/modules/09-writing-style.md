# Module Specification: WritingStyle — Writing Profile (`Modules/WritingStyle`)

> **Cập nhật:** 02/12/2026  
> **Kế hoạch triển khai chi tiết:** [docs/PLAN-writing-profile.md](../PLAN-writing-profile.md)

## 1. Tổng quan Module (Overview)
- **Tên Module:** `WritingStyle` (Menu UI: **Writing Profile**)
- **Namespace:** `Modules\WritingStyle`
- **Vị trí tầng:** Tầng 2 (Domain Engines — Giải mã DNA & Sản xuất Sáng tạo)
- **Mục đích:** Trích xuất **DNA văn phong 7 trục chuẩn hóa** từ 1–5 mẫu văn bản (dán nội dung, URL an toàn chống SSRF, hoặc tệp `.txt` / `.md` / `.docx`) dựa trên kiến trúc **Blueprint-Driven DNA (`config/dna_blueprint.php`)** và **3 tầng hướng dẫn Agent** (không sửa đổi mã nguồn `AiAgentStudio`). Tự động tách bạch phong cách khỏi dữ kiện riêng của bài mẫu (`source_specific_items`), biên dịch `compiled_system_prompt` và cung cấp **Phòng thử Văn phong** chạy nền qua `AiAgentStudio` + `TaskCenter`.

---

## 2. Cấu trúc Thư mục (Đồng nhất 100% với `Modules/VisualStyle`)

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
│   │   ├── SampleSourceType.php           // paste, url, file
│   │   ├── WritingContentType.php         // article, social_post, video_script, email, general
│   │   └── WritingProfileStatus.php       // draft, analyzing, analyzed, active, failed, archived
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
│       ├── DnaBlueprintService.php
│       ├── LinguisticMetricsCalculator.php
│       ├── TextIngestionService.php
│       ├── WritingProfileSnapshotService.php
│       ├── WritingPromptPack.php
│       ├── WritingStyleAnalyzerService.php
│       └── WritingStyleLabService.php
├── config/
│   ├── config.php
│   └── dna_blueprint.php
├── database/
│   ├── factories/
│   ├── migrations/
│   │   ├── 2026_12_02_100001_create_writing_profiles_table.php
│   │   └── 2026_12_02_100002_create_writing_profile_samples_table.php
│   └── seeders/
├── resources/js/
│   ├── components/
│   │   ├── AgentLogCard.vue
│   │   ├── DnaFieldRenderer.vue
│   │   ├── WritingProfileDetailDialog.vue
│   │   └── WritingProfileResultCard.vue
│   ├── pages/writing-profiles/
│   │   ├── create/index.vue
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

## 3. Bộ 7 Tiêu chí DNA Văn phong & Cơ chế Blueprint-Driven

### 3.1. 7 Trục DNA (`config/dna_blueprint.php`)
Mọi nhận định quan trọng đều mang `state` (`observed | inferred | unknown`), `scope` (`single_sample | cross_sample`) và `evidence_ids[]`:

1. **`persona_stance` — Vai vế & Quan hệ độc giả:** vị thế tác giả, hệ xưng hô (`self` ↔ `audience`), khoảng cách xã hội, mức độ bộc lộ cái tôi.
2. **`tone_emotion` — Phổ Giọng điệu & Cảm xúc:** 5 thang lưỡng cực chuẩn (*Trang trọng ↔ Đời thường*, *Lý tính ↔ Cảm xúc*, *Nghiêm túc ↔ Hài hước*, *Mềm mỏng ↔ Sắc bén/Trực diện*, *Cô đọng ↔ Kể chuyện*) cùng thái độ và năng lượng cảm xúc chủ đạo.
3. **`syntax_cadence` — Nhịp điệu & Cú pháp:** kết hợp số liệu định lượng do PHP đo (`metrics_json`: độ dài câu/đoạn TB, phân bố câu ngắn–trung–dài, tỷ lệ `?`/`!`) với nhịp xen kẽ câu, câu tỉnh lược chủ ngữ tiếng Việt, nhịp ngắt đoạn.
4. **`lexicon_mechanics` — Hệ Từ vựng, Dấu ấn & Dấu câu:** tầng ngôn ngữ (register), mức độ pha tiếng Anh (code-switching), hư từ/trợ từ đặc trưng tiếng Việt (*nha, nhé, luôn, á...*), cụm cửa miệng & khung chuyển ý, cơ chế dấu câu (`—`, `...`, ngoặc đơn, emoji).
5. **`rhetoric_reasoning` — Tư duy Lập luận & Dẫn chứng:** mạch triển khai (quy nạp / diễn dịch / đối lập), loại dẫn chứng ưu tiên (trải nghiệm thật, số liệu, ẩn dụ đời thường, phản biện định kiến), cách xử lý phản biện.
6. **`discourse_structure` — Kiến trúc Văn bản & Trình bày:** mô thức Mở bài (Hook), cấu trúc Thân bài & chuyển đoạn, kiểu Kết bài & CTA, thói quen định dạng (bullet, heading, in đậm, khoảng trắng).
7. **`guardrails_anchors` — Ranh giới, Chống rò rỉ & Neo giọng:** quy tắc `must_keep` / `anti_patterns` có căn cứ, danh sách cách ly nội dung riêng của bài mẫu (`source_specific_items`), điểm chưa chắc chắn (`uncertainties`) và 2–4 đoạn trích neo giọng (`style_anchors` + `evidence[]`).

### 3.2. Single Source of Truth (`DnaBlueprintService`)
- Toàn bộ `sections` (7 nhóm DNA) và `extra_fields` khai báo 1 lần trong `config/dna_blueprint.php` theo 6 kiểu chuẩn (`text`/`textarea`, `enum`/`multi_enum`, `tags`, `bipolar_scale`, `object_list`, `number`/`boolean`), kèm `enabled`, `supports_state`, `ai_instruction`, `compile_mode`, `compile_template`, `ui.widget`.
- `DnaBlueprintService` tự động phục vụ cả 5 khâu: sinh JSON Schema strict, sinh `<dna_field_guide>` cho Prompt, validate & hydrate tương thích ngược hồ sơ DB cũ, biên dịch `compiled_system_prompt`, và cung cấp metadata cho `DnaFieldRenderer.vue`.

### 3.3. 3 Tầng Hướng dẫn Agent (Không sửa `AiAgentStudio`)
- **Tầng 1 (Role & Policy tĩnh):** `ai_agents.system_prompt` trong `AiAgentStudio` chỉ chứa vai trò và kỷ luật bất biến, không viết cứng tên từng field DNA.
- **Tầng 2 (Field Guide & Schema động):** `<dna_field_guide>` sinh từ `dna_blueprint.php` gửi trong User Prompt; `WritingStyleAnalyzerService::ensureAnalyzerAgent()` gọi `syncOne(..., overwriteCustomized: false)` và tự cập nhật `output_schema_json` khi Blueprint thay đổi.
- **Tầng 3 (Skill chuyên môn):** `VietnameseVoiceCraftSkill` đăng ký vào `AiAgentStudio` để tái sử dụng cho nhiều module.

---

## 4. Database Schema

### `writing_profiles`
| Cột | Kiểu | Nullable | Mô tả |
| :--- | :--- | :--- | :--- |
| `id` | `bigIncrements` | No | Khóa chính |
| `name` | `string(160)` | No | Tên hồ sơ văn phong |
| `slug` | `string(180)` | No | Unique slug (`SlugRegistry` alias `writing_profile`) |
| `description` | `text` | Yes | Mô tả tổng quan chân dung/mục đích |
| `content_type` | `string(40)` | No | `article`, `social_post`, `video_script`, `email`, `general` |
| `objective` | `string(120)` | Yes | Mục tiêu sử dụng chính |
| `language` | `string(12)` | No | Mặc định `'vi'` |
| `status` | `string(24)` | No | `draft`, `analyzing`, `analyzed`, `active`, `failed`, `archived` |
| `is_active` | `boolean` | No | Bật/tắt khả năng sử dụng |
| `is_default` | `boolean` | No | Hồ sơ mặc định |
| `dna_schema_version` | `unsignedSmallInteger` | No | Phiên bản blueprint lúc trích xuất |
| `dna_json` | `json` | Yes | Dữ liệu chuẩn 7 trục DNA + `extra_fields` + `evidence[]` |
| `metrics_json` | `json` | Yes | Chỉ số định lượng tổng hợp do PHP đo |
| `overrides_json` | `json` | Yes | Phần quản trị viên tinh chỉnh thủ công |
| `compiled_system_prompt` | `longText` | Yes | System Prompt DNA biên dịch tự động từ `dna_blueprint` |
| `analysis_meta_json` | `json` | Yes | Metadata lần chạy (`ai_run_id`, `execution_id`, `task_run_id`, `provider`, `model`, `blueprint_hash`, `analyzed_at`) |
| `last_error_code` / `last_error_message` | `string(80)` / `text` | Yes | Lỗi lần phân tích gần nhất (nếu có) |
| `created_by` / `updated_by` | `unsignedBigInteger` | Yes | Audit người thao tác |

### `writing_profile_samples`
Lưu 1–5 bài mẫu nguồn (`source_type`: `paste` | `url` | `file`, `source_label`, `source_url`, `raw_content`, `word_count`, `metrics_json`, `sort_order`).

---

## 5. Luồng Trích xuất & Viết thử (Sequence Diagram)

```mermaid
sequenceDiagram
    autonumber
    actor Admin as Admin UI (WritingProfileCreate)
    participant API as WritingProfileAnalyzeController
    participant Ingest as TextIngestion + Metrics (PHP)
    participant Queue as AnalyzeWritingProfileJob (ai-agent)
    participant Blueprint as DnaBlueprintService
    participant Studio as AgentStudioRunner (writing_style.dna_analyzer)
    participant TC as TaskCenter (SystemTaskRun)

    Admin->>API: POST /profiles/analyze (1-5 samples)
    API->>Ingest: Chuẩn hóa text & tính metrics_json
    API->>TC: Tạo SystemTaskRun (writing_profile.analyze)
    API->>Queue: Dispatch job nền
    API-->>Admin: 202 Accepted (task_run_id)
    Queue->>Blueprint: Lấy <dna_field_guide> + JSON Schema mới nhất
    Queue->>Studio: ensureAnalyzerAgent (sync schema) + runSync(userPrompt)
    Studio-->>Queue: Trả 7 DNA JSON + evidence_ids
    Queue->>TC: Hoàn tất & lưu kết quả tạm trong meta_json
    Admin->>API: Poll GET /profiles/analyses/{taskRun}
    API-->>Admin: Trả 7 trục DNA + logs + compiled preview
    Admin->>API: POST /profiles (Duyệt, chỉnh overrides & Lưu DB)
```

---

## 6. API Endpoints (`/api/v1/admin/writing-style`)

| Method | Endpoint | Quyền | Mô tả |
| :--- | :--- | :--- | :--- |
| `GET` | `/options` | `writing.profile.view` | Trả `dna_blueprint`, enum loại nội dung/trạng thái, danh sách model văn bản khả dụng |
| `GET` | `/profiles` | `writing.profile.view` | Danh sách phân trang, lọc theo status/type/taxonomy + KPI |
| `POST` | `/profiles` | `writing.profile.create` | Lưu hồ sơ mới (kèm mẫu nguồn, 7 DNA, overrides, taxonomy) |
| `GET` | `/profiles/{profile}` | `writing.profile.view` | Chi tiết hồ sơ (đã hydrate theo blueprint), bài mẫu & System Prompt biên dịch |
| `PUT` | `/profiles/{profile}` | `writing.profile.create` | Cập nhật hồ sơ & tự biên dịch lại `compiled_system_prompt` |
| `DELETE` | `/profiles/{profile}` | `writing.profile.manage` | Xóa mềm hồ sơ |
| `POST` | `/samples/extract` | `writing.profile.create` | Trích trước văn bản thuần từ URL (SSRF-safe) hoặc tệp `.txt`/`.md`/`.docx` |
| `POST` | `/profiles/analyze` | `writing.evaluate` | Đẩy job giải mã 7 DNA chạy nền (202 — stateless hoặc phân tích lại) |
| `GET` | `/profiles/analyses/{taskRun}` | `writing.profile.view` | Poll tiến độ, log bước xử lý và kết quả 7 DNA |
| `POST` | `/profiles/{profile}/dna-lab` | `writing.evaluate` | Chạy Phòng thử Văn phong viết bài theo Brief (202) |
| `GET` | `/profiles/dna-lab/{taskRun}` | `writing.profile.view` | Poll kết quả viết thử + trace công cụ của Agent |

---

## 7. Tích hợp Chéo & UI Specs (Vuexy 3)
- **Tích hợp `AiAgentStudio` (1 chiều):** đăng ký `writing_style.list_profiles`, `writing_style.get_dna`, Skill `VietnameseVoiceCraftSkill` và 2 Agent Presets (`writing_style.dna_analyzer`, `writing_style.writer`) qua `app/Register/RegisterAiStudio.php`.
- **Tích hợp `TaskCenter`:** đăng ký 2 Adapter qua `app/Register/RegisterTaskCenter.php` với Timeline Tree chuẩn cho `SystemTaskQueueDialog` & `TaskRunDetailDialog`.
- **UI chuẩn Vuexy (`VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md`):**
  - `DnaFieldRenderer.vue` tự động render đúng control từ `dna_blueprint` trả về qua `GET /options`.
  - `WritingProfileCreate.vue` (dùng chung tạo mới & sửa `?id=` giống `VisualStyleCreate.vue`) + `WritingProfileResultCard.vue` + `AgentLogCard.vue`.
  - `WritingProfileDetailDialog.vue`: khung 3 vùng `AppDialogLayout` gồm Tab 1 (**Hồ sơ 7 DNA**) và Tab 2 (**Phòng thử Văn phong** chạy nền).
