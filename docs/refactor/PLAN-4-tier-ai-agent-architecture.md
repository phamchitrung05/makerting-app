# Kế Hoạch Tái Cấu Trúc & Triển Khai Kiến Trúc AI 4 Tầng (`CoreAi` → `Media` → `AiAgentStudio` → `DNA & Content Modules`)

- **Mã tài liệu:** `REFACTOR-AI-4-TIER-AGENT-STUDIO`
- **Ngày lập:** 29/11/2026
- **Nền tảng hiện tại:** Laravel 12 + `nwidart/laravel-modules` v12 + Vue 3 (Vuexy / Vuetify 3)
- **Mục tiêu cốt lõi:** Đưa **`laravel/ai` (Laravel AI SDK chính chủ)** vào làm động cơ cho module mới **`Modules/AiAgentStudio`** theo kiến trúc **4 tầng phụ thuộc một chiều**, nâng cấp dần từng bước (**Incremental / Additive-First**) để **0% làm gãy** các module đang hoạt động ổn định (`CoreAi`, `Media`, `VisualStyle`).

---

## 1. Kiểm kê Hiện trạng Codebase Trước Khi Sửa (Baseline)

Kết quả rà soát thực tế toàn bộ `Modules/*` tại thời điểm lập kế hoạch:

| Phân nhóm | Module | Hiện trạng thực tế | Chiến lược chuyển đổi an toàn |
| :--- | :--- | :--- | :--- |
| **Hạt nhân nền tảng (Đã chạy ổn định)** | `Core`, `Identity`, `Settings`, `TaskCenter`, `Taxonomy`, `Seo` | Đầy đủ model, registry, middleware, bộ test Feature/Unit xanh. | **Giữ nguyên 100%**; tái sử dụng `PermissionRegistry`, `TaskTrackerContract`, `HasSlug`, `HasTaxonomy`. |
| **Tầng 1 — Hạ tầng AI (Đã chạy ổn định)** | `Modules/CoreAi` (46 files, 6 bộ test) | Đã có `AiProvider` (mã hóa & xoay vòng key), `AiModel`, `ModelResolver`, 6 Drivers (`OpenAi`, `Gemini`, `Anthropic`, `OpenAiCompatible`, `AnthropicCompatible`, `Xpiki`), `AiRun` / `AiRunStep` / `AiUsageLog` / `AiProvenance`. | **Không xóa/sửa chữ ký cũ** (`CoreAiGatewayContract` giữ nguyên). Chỉ **thêm mới** cầu nối runtime & listener cho `laravel/ai`. |
| **Tầng 2 — Tài nguyên trực tiếp (Đã chạy ổn định)** | `Modules/Media` (39 files, 3 bộ test) | Quản lý `MediaAsset`, `MediaSlotRegistry`, sinh ảnh AI trực tiếp qua `CoreAi`. | **Giữ nguyên 100% logic cũ**. Chỉ **thêm mới** các class `Tools/` để đăng ký lên Tầng 3. |
| **Tầng 4 — DNA đã hoàn thiện** | `Modules/VisualStyle` (29 files, 45 tests pass) | Giải mã DNA ảnh 5 phân vùng, Prompt 7 lớp, Phòng thử DNA sinh ảnh lưu vào `Media`. | **Giữ nguyên 100% API/UI hiện có**. Chỉ **thêm mới** các class `Tools/` để Agent Tầng 3/4 tái sử dụng. |
| **Tầng 4+ — Các module khung sạch (Chờ kiến trúc mới)** | `WritingStyle`, `YoutubeIntelligence`, `VideoStudio`, `Blog`, `ContentPlanner`, `SocialPublisher` | Backend đang là khung sạch (`WritingStyleServiceProvider` đã ghi chú rõ chờ gắn kiến trúc Agent mới). | **Không có nợ kỹ thuật cũ** — xây mới trực tiếp trên nền `Modules/AiAgentStudio` ở Giai đoạn 5 & 6. |

> **Nhận xét quan trọng:** Nhờ `CoreAi`, `Media` và `VisualStyle` đã tách biệt sạch và nhóm `WritingStyle` / `Blog` / `SocialPublisher` / `VideoStudio` đang là khung sạch, chúng ta có thể triển khai theo phương pháp **chỉ mở rộng thêm (Additive Refactoring)** — không có bất kỳ bước "đập đi làm lại" gây đứt gãy hệ thống nào.

---

## 2. Kiến trúc 4 Tầng Chuẩn & Quy tắc Phụ thuộc Một Chiều

### 2.1. Sơ đồ Phân tầng Mới

*(Lưu ý: Cụm hạt nhân phi-AI gồm `Core`, `Identity`, `Settings`, `TaskCenter`, `Taxonomy`, `Seo` đóng vai trò nền móng chung bên dưới tất cả các tầng).*

```mermaid
flowchart TD
    subgraph L4["TẦNG 4+: DNA Chuyên môn & Ứng dụng Sản xuất Nội dung"]
        WS["Modules/WritingStyle\n(DNA Văn phong 16 quy tắc)"]
        VS["Modules/VisualStyle\n(DNA Ảnh 5 phân vùng & Prompt 7 lớp)"]
        YT["Modules/YoutubeIntelligence\n(Motif DNA & Kịch bản)"]
        BL["Modules/Blog\n(Bài viết chuẩn SEO + Ảnh minh họa)"]
        VD["Modules/VideoStudio\n(Dựng cảnh TTS + Ảnh + FFmpeg)"]
        SP["Modules/SocialPublisher & ContentPlanner\n(Chiến dịch & Đăng đa kênh)"]
    end

    subgraph L3["TẦNG 3: Xưởng Điều phối AI Agent"]
        AS["Modules/AiAgentStudio\n(Nền tảng laravel/ai + AgentToolRegistry\n+ DB Agents + Guardrails + Playground UI)"]
    end

    subgraph L2["TẦNG 2: Tạo & Quản lý Tài nguyên Trực tiếp"]
        MD["Modules/Media\n(MediaAsset, Lưu trữ file, Sinh ảnh trực tiếp,\nmở rộng Audio/TTS Asset)"]
    end

    subgraph L1["TẦNG 1: Hạ tầng Kết nối LLM & Kế toán AI"]
        CA["Modules/CoreAi\n(AiProvider, AiModel, Xoay vòng API Key,\nModelResolver, Drivers, AiRun, AiUsageLog,\nLaravelAiProviderBridge)"]
    end

    L4 -->|"Gọi Agent đa bước & Đăng ký Tool vào Registry"| AS
    L4 -->|"Lưu/Đọc tài nguyên"| MD
    VS -->|"Tác vụ nguyên tử 1 bước (Vision/Image)"| CA

    AS -->|"Gọi Tool tìm/lưu tài nguyên"| MD
    AS -->|"Lấy Model/Key runtime & Ghi Audit/Chi phí"| CA

    MD -->|"Gọi trực tiếp lệnh nguyên tử (Image/Vision/TTS/STT)"| CA
```

### 2.2. Ba Quy tắc Ranh giới Bắt buộc (Cấm Vi phạm)

1. **Chiều phụ thuộc nghiêm ngặt (`Tầng cao → Tầng thấp`):**
   - `Tầng 1 (CoreAi)` **tuyệt đối không** `use` bất kỳ class nào của `Media`, `AiAgentStudio` hay các module Tầng 4.
   - `Tầng 2 (Media)` chỉ được gọi `Tầng 1 (CoreAi)` — **tuyệt đối không** gọi ngược lên `AiAgentStudio`.
   - `Tầng 3 (AiAgentStudio)` chỉ phụ thuộc cứng vào `Tầng 1 (CoreAi)` (và tùy chọn `Media` cho Tool mặc định) — **tuyệt đối không** import cứng `WritingStyle`, `VisualStyle`, `Blog`...
2. **Giao tiếp ngược từ Tầng 4 vào Tầng 3 qua Registry lúc `boot()`:**
   - Giống hệt `MediaSlotRegistry`, `PermissionRegistry` và `TaskRunRegistry` đang dùng trong dự án: mỗi module Tầng 2 / Tầng 4 tự đăng ký `Tools` và `System Agent Presets` của mình vào `AgentToolRegistry` / `AgentPresetRegistry` trong `ServiceProvider::boot()`.
3. **Quy tắc chọn Tầng 1 (`CoreAi`) hay Tầng 3 (`AiAgentStudio`):**
   - **Dùng thẳng Tầng 1 (`CoreAiGatewayContract`):** Khi tác vụ là **1 bước cố định (Input → 1 lệnh AI → Output)**, không cần suy luận chọn công cụ (VD: Test Ping model, tạo 1 ảnh preview trong MediaPicker, giải mã 1 ảnh tham chiếu sang JSON DNA cố định, đọc TTS 1 đoạn văn bản).
   - **Dùng Tầng 3 (`AiAgentStudio`):** Khi tác vụ cần **nhiều bước suy luận, tự tra cứu dữ liệu hoặc phối hợp chéo nhiều module** (VD: phân tích & viết bài theo `WritingStyle`, trong lúc viết tự gọi Tool của `VisualStyle` sinh ảnh bìa + lưu thẳng vào `Media` + trả ID ảnh gắn vào bài viết).

---

## 3. Thiết kế Kỹ thuật Chi tiết Cho Từng Tầng

### 3.1. Tầng 1 — Mở rộng `Modules/CoreAi` (0% Phá vỡ Code Cũ)

Giữ nguyên toàn bộ DTO và method của `CoreAiGatewayContract`. Bổ sung đúng **3 phần mới**:

1. **Cập nhật Capability trên `AiModel`:**
   - Thêm hằng `public const CAP_TOOL_CALLING = 'tool_calling';` vào `Modules\CoreAi\Models\AiModel` (cập nhật validate trong `AiModelStoreRequest` / `AiModelUpdateRequest` và UI cấu hình Model).
2. **`Modules\CoreAi\Services\LaravelAiProviderBridge`:**
   - Sử dụng `ModelResolver` sẵn có để chọn cặp `AiProvider` + `AiModel` khả dụng theo `CAP_TOOL_CALLING` (hoặc theo `providerKey` / `modelId` cụ thể do Agent chỉ định).
   - Ánh xạ `AiProvider::$driver` sang cấu hình provider runtime của `laravel/ai`:
     - `openai` → driver `openai`
     - `openai-compatible` → driver `openai` / `openai-compatible` kèm `url = $provider->base_url`
     - `gemini` → driver `gemini`
     - `anthropic` / `anthropic-compatible` → driver `anthropic` kèm `url` (nếu có)
   - Giải mã key qua `$provider->allKeys()` (tận dụng `CredentialVault`), nạp vào `config('ai.providers.coreai_runtime')`.
   - **Bắt buộc cho Queue Worker:** Trước và sau mỗi lần đổi cấu hình key/url, gọi purge/reset driver cache trên `Laravel\Ai\AiManager` để worker chạy nền dài ngày không dính key cũ của job trước.
   - Cung cấp hàm `executeWithKeyRotation(AiResolvedModelDto $resolved, callable $callback)`: nếu gặp lỗi `429 Rate Limit` hoặc `401 Unauthorized` và provider có `extra_keys_json`, tự động chuyển sang key phụ tiếp theo rồi thử lại.
3. **`Modules\CoreAi\Listeners\LaravelAiTelemetrySubscriber`:**
   - Lắng nghe bộ sự kiện gốc của `laravel/ai`:
     - `PromptingAgent` → khởi tạo `AiRun` (`module`, `operation`, `connection_snapshot_json` không chứa API key).
     - `ToolInvoked` / `StepCompleted` → tạo `AiRunStep` lưu tên tool, thời gian thực thi và tóm tắt đầu ra.
     - `AgentPrompted` → đọc token `usage` (`input_tokens`, `output_tokens`), gọi `$model->estimateCostUsd()` ghi vào bảng `ai_usage_logs`, cập nhật `AiRun::markReady()`.
     - `AgentFailed` → cập nhật `AiRun::markFailed()` kèm mã lỗi chuẩn.

---

### 3.2. Tầng 2 — Mở rộng Nhẹ `Modules/Media`

Không sửa bất kỳ controller, action hay job hiện có nào của `Modules/Media`. Chỉ thêm các **Agent Tools** mỏng bọc lại những Action/Service đã có sẵn:

- `Modules\Media\Ai\Tools\SearchMediaAssetsTool`: Tìm ảnh/video/audio có sẵn trong thư viện theo từ khóa, `kind`, `folder` (quyền yêu cầu: `media.view`).
- `Modules\Media\Ai\Tools\GenerateDirectAiImageTool`: Bọc `CoreAiGatewayContract::generateImage()` + `StoreGeneratedMediaAction::executeContent()` để sinh ảnh nhanh khi không cần áp `VisualStyle` và lưu thẳng vào `media_assets` (quyền yêu cầu: `media.upload`).

---

### 3.3. Tầng 3 — Xây Mới `Modules/AiAgentStudio` (Trên nền `laravel/ai`)

#### a) Cấu trúc Database (`Modules/AiAgentStudio/database/migrations`)
1. **Các bảng mặc định của `laravel/ai`:** `agent_conversations`, `agent_conversation_messages` (lưu lịch sử hội thoại chuẩn của SDK).
2. **Bảng `ai_agents` (Quản lý hồ sơ Agent động & Agent hệ thống):**
   - `id` (bigint PK)
   - `code` (varchar 80 unique — VD: `writing.article_composer`, `blog.seo_editor`)
   - `name` (varchar 160), dùng trait `HasSlug` (`sluggable_type = 'ai_agent'`)
   - `module_scope` (varchar 60 index — VD: `'general' | 'writing_style' | 'visual_style' | 'blog' | 'social'`)
   - `description` (text nullable)
   - `system_prompt` (longText — chỉ dẫn vai trò cốt lõi của Agent)
   - `ai_provider_id` (FK nullable `ai_providers.id` nullOnDelete — để null sẽ tự chọn qua `ModelResolver`)
   - `ai_model_id` (FK nullable `ai_models.id` nullOnDelete)
   - `temperature` (decimal 3,2 default `0.40`)
   - `max_steps` (tinyint unsigned default `6` — chặn lặp vô hạn)
   - `max_tokens` (int unsigned default `4096`)
   - `enabled_tools_json` (json — mảng mã tool được phép dùng, VD `["visual_style.list", "visual_style.generate_image", "media.search"]`)
   - `output_schema_json` (json nullable — khi cần ép Agent trả JSON cấu trúc cố định)
   - `is_system` (boolean default `false` — Agent mặc định của module không cho xóa cứng, chỉ cho tinh chỉnh prompt/model)
   - `is_active` (boolean default `true`)
   - `version` (int unsigned default `1`)
   - `created_by`, `updated_by`, `timestamps`.
3. **Bảng `ai_agent_executions` (Liên kết Trace giữa Agent Studio ↔ CoreAi ↔ TaskCenter):**
   - `id` (uuid PK)
   - `ai_agent_id` (FK `ai_agents.id` cascadeOnDelete)
   - `conversation_id` (uuid/varchar nullable — nối sang `agent_conversations`)
   - `ai_run_id` (uuid nullable — nối sang `ai_runs` của `CoreAi`)
   - `task_run_id` (uuid nullable — nối sang `system_task_runs` của `TaskCenter` khi chạy ngầm)
   - `initiated_by` (FK nullable `users.id`)
   - `channel_group_id` (FK nullable `channel_groups.id`)
   - `status` (`'queued' | 'running' | 'completed' | 'failed' | 'cancelled'`)
   - `input_summary` (text), `output_text` (longText nullable), `output_data_json` (json nullable), `tool_trace_json` (json nullable)
   - `error_code`, `error_message`, `started_at`, `completed_at`, `timestamps`.

#### b) Contracts, Registry & Bảo mật Phân quyền Tool
- **`StudioToolContract`:**
  - `key(): string` (VD: `'visual_style.generate_image'`)
  - `module(): string` (VD: `'visualstyle'`)
  - `label(): string` & `description(): string` (hiển thị tiếng Việt trên giao diện chọn Tool của Studio)
  - `requiredPermission(): ?string` (VD: `'visual.generate'`)
  - `toSdkTool(AgentExecutionContext $context): \Laravel\Ai\Tools\Tool`
- **`AgentToolRegistry` (Singleton):** Nơi mọi module đăng ký `StudioToolContract`.
- **`AuthorizedSdkToolWrapper`:** Bọc bên ngoài mọi Tool trước khi đưa cho `laravel/ai`. Ngay khi LLM gọi Tool:
  1. Kiểm tra `$context->user` có quyền `requiredPermission()` (guard `admin`) hay không — kể cả khi chạy trong Queue Job! Nếu thiếu quyền → trả thông báo từ chối an toàn cho Agent, tuyệt đối không thực thi Action.
  2. Ghi log thời gian chạy + đầu vào/đầu ra (đã lọc dữ liệu nhạy cảm) vào `tool_trace_json`.
  3. Chống lặp lỗi: nếu LLM gọi lặp cùng 1 Tool với cùng tham số lỗi quá 2 lần liên tiếp → ngắt sớm để bảo vệ quota token.

#### c) Chỉ dùng 3 DTO Nghiệp vụ Riêng (Không viết lại DTO LLM)
1. `AgentExecutionContext`: giữ `userId`, `channelGroupId`, `conversationId`, `variables` runtime.
2. `AgentRunInputDto`: giữ `agentCodeOrId`, `prompt`, `attachments`, `context`, `overrideModelId`.
3. `AgentRunResultDto`: giữ `executionId`, `conversationId`, `text`, `structuredData`, `toolTraces`, `aiRunId`, `usage`.

#### d) `DynamicStudioAgent` & `AgentStudioRunner`
- `DynamicStudioAgent` cài đặt trực tiếp các interface chuẩn của `laravel/ai` (`Agent`, `HasTools`, `Conversational`, và bản con `DynamicStructuredStudioAgent` thêm `HasStructuredOutput`), nạp động `system_prompt`, `max_steps`, danh sách `AuthorizedSdkToolWrapper` từ bản ghi `AiAgent`.
- `AgentStudioRunner` cung cấp 2 chế độ gọi cho các module Tầng 4:
  - `runSync(AgentRunInputDto $input): AgentRunResultDto` (cho chat ngắn / tác vụ nhanh).
  - `dispatchJob(AgentRunInputDto $input): SystemTaskRun` (đẩy `RunStudioAgentJob` lên queue `ai-agent` timeout 300s, tích hợp sẵn `SystemTaskQueuePopup` của `TaskCenter`).

---

### 3.4. Tầng 4+ — Chuẩn hóa Module DNA & Sản xuất Nội dung

1. **`Modules/VisualStyle` (Giữ nguyên + Thêm Tool):**
   - Đăng ký 3 Tool vào `AgentToolRegistry`:
     - `visual_style.list_active`: Tìm danh sách phong cách hình ảnh đang `active` (theo từ khóa/danh mục) kèm danh sách `shots`.
     - `visual_style.preview_prompt`: Ghép trước Prompt 7 lớp.
     - `visual_style.generate_image`: Gọi chính `GenerateImageFromDnaAction` đã có sẵn → sinh ảnh chuẩn DNA thương hiệu → tự động lưu vào `Modules/Media` → trả về `{ media_asset_id, preview_url, aspect_ratio }` cho Agent!
2. **`Modules/WritingStyle` (Xây mới sạch trên nền `AiAgentStudio`):**
   - Phần định nghĩa quy tắc tĩnh (`WritingProfile`, 16 `RULE_KEYS`, `LengthTier`, `validateEvidence` bằng `str_contains` chống bịa trích dẫn, `WritingProfileSnapshotService`) nằm gọn trong `Modules/WritingStyle`.
   - Phần AI chuyển sang dùng **System Agents** đăng ký trong `AiAgentStudio`:
     - Agent `writing.style_analyzer`: Phân tích bài mẫu → trả JSON structured khớp 16 `RULE_KEYS` + `evidence`.
     - Agent `writing.sandbox_composer`: Nhận Snapshot văn phong + chủ đề → lập dàn ý → viết bài hoàn chỉnh; **nếu người dùng bật tùy chọn "Tạo kèm ảnh minh họa"**, Agent tự gọi Tool `visual_style.generate_image` (hoặc `media.generate_image`), lưu ảnh vào `Modules/Media` và gắn luôn ảnh vào kết quả bài viết!
   - Đồng thời đăng ký Tool `writing_style.compile_snapshot` lên `AgentToolRegistry` để sau này Agent của `Blog` / `SocialPublisher` lấy được giọng văn chuẩn.

---

## 4. Lộ trình Thực Thi Dần Dần 6 Giai Đoạn (Cổng Kiểm Chứng Chặt Chẽ)

> **Quy tắc vận hành bắt buộc:** Chỉ chuyển sang giai đoạn kế tiếp khi **toàn bộ lệnh kiểm chứng (Verification Gate)** của giai đoạn hiện tại báo XANH 100%. Mỗi giai đoạn tương ứng 1 hoặc vài commit nhỏ, độc lập, dễ rollback.

---

### Giai đoạn 0 — Cài đặt `laravel/ai` & Cô lập Cấu hình (Không Đổi Hành Vi Hệ Thống)
- **Việc cần làm:**
  1. Cài `composer require laravel/ai` ở `composer.json` gốc.
  2. Publish file `config/ai.php` và migration hội thoại của `laravel/ai` (kiểm tra kỹ tên bảng không đụng các bảng `ai_*` sẵn có của `Modules/CoreAi`: `ai_providers`, `ai_models`, `ai_runs`, `ai_run_steps`, `ai_provenances`).
  3. Không đăng ký route công khai dư thừa; giữ nguyên toàn bộ cấu hình của `Modules/CoreAi`.
- **Cổng kiểm chứng (Gate 0):**
  - `php artisan migrate --pretend` kiểm tra sạch xung đột tên bảng.
  - `php artisan test` toàn dự án phải pass 100% như trước khi cài.

---

### Giai đoạn 1 — Nâng cấp Tầng 1 (`Modules/CoreAi` Bridge & Telemetry)
- **Việc cần làm:**
  1. Thêm `AiModel::CAP_TOOL_CALLING` vào `Modules/CoreAi` (Model, Request, UI chọn capability).
  2. Viết `LaravelAiProviderBridge` (resolve model từ DB → bơm config runtime cho `laravel/ai` → purge cache `AiManager` → hỗ trợ xoay vòng key phụ).
  3. Viết `LaravelAiTelemetrySubscriber` ghi tự động `AiRun`, `AiRunStep`, `AiUsageLog` từ các event của `laravel/ai`.
  4. Viết Unit/Feature test dùng `Agent::fake()` / mock HTTP chứng minh: gọi 1 Agent nháp của `laravel/ai` qua `LaravelAiProviderBridge` dùng đúng key trong bảng `ai_providers` và tự sinh bản ghi `ai_runs` + `ai_usage_logs`.
- **Cam kết an toàn:** **0 dòng sửa đổi** vào `CoreAiGateway::executeStructured/generateImage/synthesizeSpeech/transcribeAudio`.
- **Cổng kiểm chứng (Gate 1):**
  - `php artisan test Modules/CoreAi`
  - `php artisan test Modules/Media`
  - `php artisan test Modules/VisualStyle`

---

### Giai đoạn 2 — Khởi tạo Tầng 3 Backend (`Modules/AiAgentStudio`)
- **Việc cần làm:**
  1. Tạo module mới `Modules/AiAgentStudio` (cập nhật `modules_statuses.json`, `PermissionRegistry` với các quyền `agent.view`, `agent.create`, `agent.manage`, `agent.execute`).
  2. Tạo migrations cho `ai_agents` và `ai_agent_executions`.
  3. Xây dựng `StudioToolContract`, `AgentToolRegistry`, `AgentPresetRegistry`, `AuthorizedSdkToolWrapper`.
  4. Xây dựng `DynamicStudioAgent`, `AgentStudioRunner` (cả `runSync` và `RunStudioAgentJob` nối `TaskCenter`).
  5. Mở bộ API Admin chuẩn `BaseResponse` tại `/api/v1/admin/ai-agent-studio/agents` (CRUD, `/options`, `/tools`, `POST /{agent}/run`, `GET /executions/{taskRun}`).
- **Cổng kiểm chứng (Gate 2):**
  - `php artisan migrate` & rollback test sạch sẽ.
  - Feature test đầy đủ cho CRUD Agent, chặn quyền Spatie trên Tool (`403` / từ chối thực thi tool khi user thiếu quyền), chặn vượt `max_steps`, và chạy job bất đồng bộ qua `TaskCenter`.

---

### Giai đoạn 3 — Nối Tool Tầng 2 (`Media`) & Tầng 4 (`VisualStyle`) Vào Registry
- **Việc cần làm:**
  1. Thêm `SearchMediaAssetsTool` & `GenerateDirectAiImageTool` trong `Modules/Media/app/Ai/Tools/`, đăng ký an toàn trong `MediaServiceProvider::boot()` (kiểm tra `$this->app->bound(AgentToolRegistry::class)` để `Media` không phụ thuộc cứng vào `AiAgentStudio`!).
  2. Thêm `ListVisualStylesTool`, `PreviewDnaPromptTool`, `GenerateImageFromDnaTool` trong `Modules/VisualStyle/app/Ai/Tools/`, đăng ký trong `VisualStyleServiceProvider::boot()`.
- **Cam kết an toàn:** Không sửa bất kỳ file hiện hành nào của `Media` và `VisualStyle` ngoài vài dòng đăng ký trong `ServiceProvider::boot()`.
- **Cổng kiểm chứng (Gate 3):**
  - Test gọi thử 1 Agent được cấp quyền `visual_style.generate_image`: Agent gọi Tool → ảnh lưu thật vào `media_assets` → trả đúng `media_asset_id` & `preview_url`.
  - Chạy lại toàn bộ `php artisan test Modules/Media Modules/VisualStyle Modules/AiAgentStudio`.

---

### Giai đoạn 4 — Giao diện Admin Vuexy cho `Modules/AiAgentStudio`
- **Việc cần làm (tuân thủ nghiêm `VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md`):**
  1. Thêm mục **AI Agent Studio** vào Sidebar (`navigation.js`).
  2. Trang **Danh sách Agent** (4 thẻ KPI, lọc theo `module_scope` & trạng thái, bật/tắt nhanh, nhân bản Agent).
  3. Trang **Tạo / Chỉnh sửa Agent** (bố cục 2 cột 8/4: trái là Tên, Slug, System Prompt, Output Schema; phải là chọn Provider/Model từ `CoreAi`, thanh trượt `temperature`/`max_steps`, và danh sách bật/tắt Tools gom nhóm trực quan theo từng Module).
  4. **Dialog / Khung Phòng thử Agent (Playground)** chuẩn `AppDialogLayout` 3 vùng: chat nhiều lượt, hiển thị rõ từng bước Agent suy nghĩ → gọi Tool nào → tham số/kết quả gì → ảnh Media vừa sinh ra → tổng token & chi phí USD.
- **Cổng kiểm chứng (Gate 4):**
  - `npx eslint Modules/AiAgentStudio` (0 lỗi, 0 cảnh báo).
  - `npm run build` xanh 100%.

---

### Giai đoạn 5 — Triển khai `Modules/WritingStyle` Trên Kiến trúc Agent Mới
- **Việc cần làm:**
  1. Dựng lại phần lõi dữ liệu `WritingProfile` (16 `RULE_KEYS`, `LengthTier`, `validateEvidence`, `WritingProfileSnapshotService`, `HasSlug`, `HasTaxonomy`) trong `Modules/WritingStyle`.
  2. Đăng ký 2 System Agents mặc định vào `AiAgentStudio` (`writing.style_analyzer` & `writing.sandbox_composer`) và Tool `writing_style.compile_snapshot`.
  3. Nối lại các endpoint API của `Modules/WritingStyle` với giao diện Vue sẵn có — hỗ trợ luôn kịch bản trong Phòng thử/Viết bài: **viết theo DNA văn phong + tự gọi Tool sinh ảnh từ `VisualStyle` lưu thẳng vào `Modules/Media`**.
- **Cổng kiểm chứng (Gate 5):**
  - Toàn bộ Feature/Unit test của `WritingStyle` + test tích hợp liên tầng (`WritingStyle` → `AiAgentStudio` → `VisualStyle` → `Media` → `CoreAi`) xanh 100%.
  - `eslint` + `npm run build` xanh.

---

### Giai đoạn 6 — Mở rộng Cho Các Module Sản Xuất (`Blog`, `YoutubeIntelligence`, `VideoStudio`, `SocialPublisher`)
- Mọi module mới ở Tầng 4/5 từ đây về sau chỉ cần tuân theo đúng 1 khuôn mẫu thống nhất:
  1. Xử lý CRUD, phân quyền và logic nghiệp vụ tất định trong chính module đó.
  2. Đăng ký các Action quan trọng thành `StudioToolContract` vào `AgentToolRegistry`.
  3. Khai báo các System Agent mẫu của module vào `AgentPresetRegistry` và gọi `AgentStudioRunner` cho các luồng AI nhiều bước.

---

## 5. Ma Trận Rủi Ro & Cơ Chế Phòng Lỗi Sớm

| Rủi ro tiềm ẩn | Hậu quả nếu bỏ sót | Cơ chế chặn lỗi ngay từ thiết kế |
| :--- | :--- | :--- |
| **1. Phụ thuộc ngược từ `Media` (Tầng 2) lên `AiAgentStudio` (Tầng 3)** | Lỗi khởi động container hoặc vòng lặp phụ thuộc giữa các module. | Đặt interface mỏng `StudioToolContract` + `AgentToolRegistryContract` ở `Modules/Core` (Tầng 0), hoặc kiểm tra `$this->app->bound(...)` khi `Media` đăng ký Tool. `Media` không bao giờ gọi `AgentStudioRunner`. |
| **2. Queue Worker giữ cache API Key cũ trong `laravel/ai`** | Đổi API key trên Admin UI hoặc xoay vòng key phụ nhưng worker vẫn dùng key cũ gây lỗi 401/429. | `LaravelAiProviderBridge` luôn xóa instance driver vừa cache trên `AiManager` trước mỗi lượt khởi chạy Agent và trong vòng retry xoay key. |
| **3. Lỗ hổng leo thang quyền hạn qua Agent** | Nhân sự chỉ có quyền xem bài viết nhưng chat nhờ Agent xóa/xuất bản hoặc sinh ảnh trái phép. | `AgentExecutionContext` bắt buộc mang `initiated_by` (`user_id`). `AuthorizedSdkToolWrapper` kiểm tra `$user->can($tool->requiredPermission())` ở **từng lần gọi Tool**, kể cả trong Queue Job nền. |
| **4. Agent bị kẹt vòng lặp gọi Tool vô hạn gây tốn tiền AI** | Tốn hàng chục nghìn token cho 1 request lỗi. | Khóa trần `max_steps` (mặc định 6, tối đa 15) + bộ đếm phát hiện gọi trùng `(tool_key + args_hash)` lỗi 2 lần liên tiếp sẽ dừng ngay và trả thông báo rõ ràng. |
| **5. Timeout HTTP khi Agent gọi Tool sinh ảnh lâu** | Request web bị đứt kết nối 504 Gateway Timeout. | Các tác vụ Agent có bật Tool nặng (`generate_image`, thu thập URL...) bắt buộc chạy qua `dispatchJob()` (HTTP `202 Accepted` + theo dõi qua `TaskCenter` / polling giống luồng `VisualStyle`). |
| **6. Đụng tên bảng DB giữa `laravel/ai` và `Modules/CoreAi`** | Lỗi migration làm hỏng bảng hiện có. | Kiểm tra bằng `php artisan migrate --pretend` ngay ở Giai đoạn 0; giữ riêng tiền tố `ai_agents` / `ai_agent_executions` không trùng `ai_runs` / `ai_models` / `ai_providers`. |

---

## 6. Checklist Nghiệm Thu Chung Cho Mỗi Giai Đoạn (Definition of Done)

Trước khi chốt hoàn thành bất kỳ giai đoạn nào trong 6 giai đoạn trên, bắt buộc đạt đủ 5 điều kiện:
1. Tuân thủ chuẩn kiến trúc & comment tiếng Việt trong [`docs/architecture/VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md`](../architecture/VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md) (§2–4 cho Vue/Dialog, §6–7 cho PHP/JS comments).
2. Không có bất kỳ class nào ngoài `Modules/CoreAi` (và `laravel/ai` thông qua `LaravelAiProviderBridge`) tự đọc `.env` API key hay mở kết nối HTTP thẳng tới OpenAI/Gemini/Anthropic.
3. Mọi lượt chạy Agent đều sinh đầy đủ bản ghi `ai_runs` + `ai_usage_logs` để không thất thoát thống kê chi phí.
4. `php artisan test` toàn hệ thống XANH 100%.
5. `npx eslint` (0 lỗi) và `npm run build` XANH 100% (với các giai đoạn có thay đổi Frontend).
