# PLAN — Nâng cấp Hệ thống Skill (Phụ thuộc Tool/Resource, Readiness, Impact & Phiên bản)

**Ngày lập:** 21/12/2026  
**Phạm vi:** Mở rộng `Modules/Core` (Contract & DTO tùy chọn), `Modules/AiAgentStudio` (Backend + Vuexy UI), và gắn phụ thuộc thật cho 4 Skill hiện có (`AiAgentStudio`, `OmniInbox`, `WritingStyle`, `VisualStyle`).  
**Tham chiếu:** `AIStudio-Skill-Plan.md`, `docs/PLAN-ai-studio-generic-tools.md`, `docs/architecture/BACKEND_FOLDER_NAMING_STANDARD.md`, `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`.

---

## 1. 4 Mục đích cốt lõi

1. **Gán Skill biết ngay thiếu gì (không còn lỗi ngầm):** Kiểm tra tự động phụ thuộc `Skill → Tool / Resource (+ operation)` và trả trạng thái **`disabled` / `incompatible` / `blocked` / `degraded` / `ready`** kèm danh sách cụ thể phần đang thiếu.
2. **Dùng chung 1 Skill cho nhiều Agent mà không làm rối quyền:** Skill chỉ **khai báo** nhu cầu (**không tự cấp quyền**). Agent nào đủ quyền thì `Sẵn sàng`, Agent nào thiếu quyền thì chỉ bị chặn đúng nhánh/Skill thiếu.
3. **Thu hồi Tool / sửa Skill không gây “sập dây chuyền”:** Có **`Impact Preview`** trước khi gỡ Tool/tắt Skill, và có **snapshot phiên bản (`skill_versions`)** để quay lui (rollback) cả hướng dẫn, file phụ lẫn phụ thuộc.
4. **Tiết kiệm token khi hệ thống lớn lên:** Giữ cơ chế lazy-load `HasSkills` / `LoadSkill` hiện có, **không nạp Skill đang `blocked`** vào prompt runtime, và chuẩn bị sẵn điểm lọc theo phạm vi/từ khóa (`SkillDiscovery`) khi kho Skill vượt > 15–20 Skill.

---

## 2. Nguyên tắc bám sát hệ thống thực tế (không làm thừa)

- **KHÔNG** tạo `SkillRegistry` thứ hai — mở rộng trực tiếp [AgentSkillRegistry.php](file:///d:/web/makerting-app/Modules/AiAgentStudio/app/Registries/AgentSkillRegistry.php).
- **KHÔNG** chuyển 4 Skill PHP hiện có sang thư mục rời `SKILL.md` + `manifest.json` — giữ nguyên kiến trúc **PHP (`StudioSkillContract`) + DB (`ai_agent_skills`) + `files_json` (`LoadSkill`)**.
- **KHÔNG** tạo Tool giả `printing.calculate_price` — kiểm chứng ngay trên **4 Skill thật** và **17 Tool / 14 Resource thật** vừa hoàn tất ở kế hoạch Generic Tools.
- **Tương thích ngược tuyệt đối:** dùng interface phụ tùy chọn `HasSkillDependenciesContract` và cột nullable `dependencies_json`:
  - `dependencies_json = null` → **`legacy_unmapped`** (Skill cũ chưa khai báo phụ thuộc → giữ nguyên hành vi cũ, không tự chặn).
  - `dependencies_json` có khai báo rõ (kể cả mảng rỗng `[]`) → **`pure_instruction`** hoặc kiểm tra chặt theo `required / optional / conditional`.

---

## 3. Hiện trạng (Baseline)

- **4 Skill thật đang đăng ký:**
  1. `studio.central_assistant` ([CentralAssistantSkill.php](file:///d:/web/makerting-app/Modules/AiAgentStudio/app/Ai/Skills/CentralAssistantSkill.php)) — đang nhắc trực tiếp các Tool trong Markdown nhưng backend chưa kiểm tra.
  2. `omni_inbox.sales_consultation` ([SalesConsultationSkill.php](file:///d:/web/makerting-app/Modules/OmniInbox/app/Ai/Skills/SalesConsultationSkill.php)) — đang nhắc `studio.query_data`, `studio.search_knowledge`, `omni_inbox.update_contact_info`, `omni_inbox.escalate_to_staff`, `media.generate_image`.
  3. `writing_style.vietnamese_voice_craft` ([VietnameseVoiceCraftSkill.php](file:///d:/web/makerting-app/Modules/WritingStyle/app/Ai/Skills/VietnameseVoiceCraftSkill.php)) — thuần hướng dẫn (4 file `references/*`, `channels/*`).
  4. `visual_style.landscape_photography` ([LandscapePhotographySkill.php](file:///d:/web/makerting-app/Modules/VisualStyle/app/Ai/Skills/LandscapePhotographySkill.php)) — thuần hướng dẫn (0 file phụ).
- **Đã có sẵn:** bảng `ai_agent_skills`, `AgentSkillSyncService` (bảo vệ bản Admin sửa), `ValidSkillFilesRule` (tối đa 20 file / 256 KB / chống path traversal), lazy-load `LoadSkill`, và UI CRUD (`AiSkillList.vue`, `AiSkillFormFields.vue`, `AiSkillFilesEditor.vue`, `AiSkillsPickerDialog.vue`).
- **Khoảng trống:** chưa chống ghi đè ở `AgentSkillRegistry`, chưa có khai báo phụ thuộc, chưa có `ReadinessResolver`, chưa có `ImpactAnalyzer`, chưa có bảng `ai_agent_skill_versions` lưu snapshot rollback, và `AgentStudioRunner` vẫn nạp cả Skill thiếu Tool vào prompt.

---

## 4. Bản đồ phụ thuộc mục tiêu cho 4 Skill thật

| Skill | `tools.required` | `tools.optional` | `tools.conditional` | `resources` | Ghi chú |
|---|---|---|---|---|---|
| **`studio.central_assistant`** | `studio.executive_summary`, `studio.query_data`, `studio.aggregate_data` | `studio.list_resources`, `studio.describe_resource`, `studio.search_knowledge`, `studio.save_knowledge`, `system.health_check`, `studio.delegate_agent`, `omni_inbox.search_messages`, `omni_inbox.archive_message_media` | — | `order:count` *(required)*, `order_item:sum` *(optional)* | Kiểm chứng **Generic Tool + Resource + operation** (`SK07`) |
| **`omni_inbox.sales_consultation`** | `omni_inbox.update_contact_info`, `omni_inbox.escalate_to_staff` | `studio.query_data`, `studio.search_knowledge`, `omni_inbox.reply_quote` | `media.generate_image` *(when: `auto_generate_image_enabled`)* | `product:query` *(optional)*, `order:query` *(optional)* | Kiểm chứng **đa Tool + nhánh tùy chọn & điều kiện** (`SK04–SK06`) |
| **`writing_style.vietnamese_voice_craft`** | `[]` | `[]` | `[]` | `[]` | Kiểm chứng **Skill thuần hướng dẫn** (`SK03`) |
| **`visual_style.landscape_photography`** | `[]` | `[]` | `[]` | `[]` | Kiểm chứng **Skill thuần hướng dẫn** (`SK03`) |

> Mã điều kiện (`when`) do backend ánh xạ sang predicate PHP an toàn (vd: `auto_generate_image_enabled`), **không dùng `eval`**.

---

## 5. Danh sách Task triển khai chi tiết

### Task S1 — Contract phụ thuộc, Schema & chống ghi đè `AgentSkillRegistry`
- **Mục tiêu:** Đặt nền dữ liệu và hợp đồng phụ thuộc mà không làm vỡ bất kỳ Skill/Agent hiện có nào.
- **Công việc:**
  1. Tạo trong `Modules/Core/app/`:
     - `Contracts/HasSkillDependenciesContract.php` — method `dependencies(): SkillDependencySetDto`.
     - `DTOs/SkillDependencySetDto.php` (`readonly class`): `requiredTools`, `optionalTools`, `conditionalTools`, `resources` (`[{resource, operation, required}]`), `knowledgeDomains`, `requiredSkills` (+ `empty()` cho Skill thuần hướng dẫn, `toArray()`, `fromArray()`).
     - `DTOs/SkillReadinessResultDto.php` (`readonly class`): `skillCode`, `version`, `agentCode`, `status` (`disabled | incompatible | blocked | degraded | ready`), `executable`, `mappingMode` (`declared | pure_instruction | legacy_unmapped`), `availableTools`, `missingRequiredTools`, `missingOptionalTools`, `missingResources`, `blockedBranches`, `reasons`.
  2. Chống ghi đè âm thầm ở `AgentSkillRegistry::register()` (cùng class → idempotent; khác class trùng `code` → ném `InvalidArgumentException`).
  3. Migration bổ sung `Modules/AiAgentStudio/database/migrations/2026_12_22_000001_add_dependencies_json_to_ai_agent_skills_table.php`:
     - Thêm cột nullable `dependencies_json` vào `ai_agent_skills` (giữ `null` cho bản ghi cũ).
  4. Tạo config `Modules/AiAgentStudio/config/skills.php`:
     - `enforcement_mode`: `'warn'` *(mặc định giai đoạn đầu — chỉ cảnh báo & ghi log)* hoặc `'enforce'` *(chặn không nạp Skill `blocked` vào prompt)*.
     - `max_skills_per_run`: `5` *(ngưỡng kiểm soát token khi kho lớn)*.
  5. Cập nhật `AiAgentSkill` model (`$fillable`, `casts`, `dependencySet()`), `AgentSkillSyncService` (sync `dependencies_json` không ghi đè bản Admin đã tùy biến), `ValidSkillDependenciesRule`, `StoreAiAgentSkillRequest`, `UpdateAiAgentSkillRequest`, `AiAgentSkillResource`.
- **Nghiệm thu:** `SK01`, `SK02`, `SK03`, `SK16`.

---

### Task S2 — `SkillReadinessResolver`, `SkillImpactAnalyzer`, Runtime Hook & API
- **Mục tiêu:** Tính sẵn sàng chính xác theo cặp `(Agent × Skill)`, phân tích ảnh hưởng trước khi gỡ Tool/tắt Skill, và bảo vệ runtime.
- **Công việc:**
  1. Tạo các class gọn (`< 300` dòng/file) trong `Modules/AiAgentStudio/app/Services/Skills/`:
     - `SkillDependencyValidator.php` — phát hiện Tool/Resource không tồn tại, mã `when` lạ, và **vòng lặp `Skill → Skill`** (`SK02`, `SK13`).
     - `SkillReadinessResolver.php` — tính `SkillReadinessResultDto` theo đúng thứ tự ưu tiên:
       1. Skill tắt (`is_active = false`) → `disabled`
       2. Khai báo hỏng / Tool không còn đăng ký → `incompatible`
       3. Thiếu `required` Tool hoặc `required` Resource+operation → `blocked`
       4. Thiếu `optional` Tool/Resource hoặc thiếu Tool của nhánh `conditional` → `degraded`
       5. Đủ hết (hoặc `pure_instruction` `[]` / `legacy_unmapped` `null`) → `ready`
       *(Đồng thời kiểm tra cả quyền Spatie `requiredPermission()` của user nếu có `context->userId()`!)*
     - `SkillImpactAnalyzer.php` — khi truyền `{tool_keys_removed}` hoặc `{resource_keys_removed}` hoặc `{skill_code}` → trả danh sách **Agent + Skill** bị chuyển sang `blocked` / `degraded` (`SK20`).
  2. Tạo Controller mỏng `Modules/AiAgentStudio/app/Http/Controllers/AiSkillReadinessController.php` (`< 200` dòng) + `routes/api.php`:
     - `GET /api/v1/admin/ai-agent-studio/agents/{ai_agent}/skills/readiness` (`permission:agent.view`)
     - `POST /api/v1/admin/ai-agent-studio/skills/validate` (`permission:agent.view`)
     - `POST /api/v1/admin/ai-agent-studio/skills/impact` (`permission:agent.view`)
  3. Gắn hook vào `AgentStudioRunner::resolveEnabledSkills()`:
     - Ở chế độ `'warn'`: vẫn nạp như cũ, ghi cảnh báo log khi gặp `blocked` / `degraded`.
     - Ở chế độ `'enforce'`: bỏ qua Skill `blocked`/`disabled` khỏi prompt (tiết kiệm token & tránh LLM gọi Tool không có quyền!), **vẫn giữ Skill `degraded` và `ready`**.
- **Nghiệm thu:** `SK01`, `SK03`, `SK04`, `SK05`, `SK06`, `SK07`, `SK13`, `SK20`.

---

### Task S3 — Gắn phụ thuộc cho 4 Skill thật & Giao diện Vuexy
- **Mục tiêu:** Đưa toàn bộ trạng thái sẵn sàng, editor phụ thuộc và cảnh báo ảnh hưởng lên UI quản trị.
- **Công việc:**
  1. Gắn `HasSkillDependenciesContract` vào 4 Skill thật:
     - `CentralAssistantSkill.php`
     - `SalesConsultationSkill.php`
     - `VietnameseVoiceCraftSkill.php` (`empty()`)
     - `LandscapePhotographySkill.php` (`empty()`)
  2. Frontend (`Modules/AiAgentStudio/resources/js/`, tuân thủ `FRONTEND_FOLDER_NAMING_STANDARD.md`):
     - `utils/aiSkillMeta.js` — nhãn/màu/icon cho 5 trạng thái (`ready`, `degraded`, `blocked`, `incompatible`, `disabled`) & `mappingMode` (`legacy_unmapped`, `pure_instruction`, `declared`).
     - `services/aiSkillApi.js` — thêm `validateDependencies()`, `agentSkillReadiness(agentId)`, `previewImpact(payload)`.
     - `components/AiSkillDependenciesEditor.vue` — chọn Tool `required / optional / conditional` và Resource `resource + operation` trong trang tạo/sửa Skill (có nút **Kiểm tra hợp lệ**).
     - `components/dialogs/AiSkillImpactDialog.vue` — popup cảnh báo trước khi gỡ Tool hoặc tắt Skill dùng chung.
     - Cập nhật `views/AiSkillList.vue` (cột **Phụ thuộc / Loại khai báo**), `components/AiSkillFormFields.vue` (nhúng `AiSkillDependenciesEditor`), `components/dialogs/AiSkillsPickerDialog.vue` (badge trạng thái sẵn sàng theo Agent đang sửa + liệt kê Tool/Resource thiếu — **không tự tick thêm quyền**!).
     - Cập nhật `views/AiAgentEdit.vue` (hiện bảng readiness Skill ngay trên tab cấu hình Agent + gọi `AiSkillImpactDialog` khi bỏ Tool ảnh hưởng tới Skill đang bật).
- **Nghiệm thu:** ESLint 0 lỗi/cảnh báo, `npm run build` sạch, test UI gán/gỡ Skill & Tool thật trên local.

---

### Task S4 — Lịch sử phiên bản & Rollback (`ai_agent_skill_versions`) *(Làm sau S1–S3)*
- **Mục tiêu:** Đảm bảo chủ shop sửa Skill / `files_json` / `dependencies_json` sai vẫn quay lui được trong 1 click mà không ảnh hưởng quyền Agent hiện tại.
- **Công việc:**
  1. Migration tạo bảng `ai_agent_skill_versions` (`skill_id`, `version`, `name`, `description`, `instructions`, `files_json`, `dependencies_json`, `checksum`, `created_by`, `published_at`).
  2. Service `Modules/AiAgentStudio/app/Services/Skills/SkillVersionService.php`: tự chụp snapshot khi cập nhật/publish/sync-restore; hỗ trợ `rollback(AiAgentSkill $skill, int $version)` (khôi phục nội dung + `files_json` + `dependencies_json`, **không đổi `enabled_tools_json` của Agent** — `SK15`).
  3. API `GET /skills/{id}/versions`, `POST /skills/{id}/rollback/{version}` + dialog `AiSkillVersionsDialog.vue` trên trang sửa Skill.
- **Nghiệm thu:** `SK15`, `SK16`.

---

### Task S5 — Kiểm thử tổng thể & Chuyển đổi an toàn
- **Mục tiêu:** Đảm bảo toàn bộ `SK01–SK07`, `SK13`, `SK15`, `SK16`, `SK20` xanh và không hồi quy `AiAgentStudio` / `OmniInbox`.
- **Công việc:**
  1. Unit/Feature test: `SkillDependenciesAndReadinessTest.php` + `SkillImpactAndVersionsTest.php`.
  2. Chạy ở chế độ `enforcement_mode = 'warn'` trước ở local/staging, kiểm tra bảng readiness của **Center Agent** và **Agent tư vấn**, rồi mới chuyển sang `'enforce'` khi chủ xác nhận.
  3. Ghi chú rollback: đổi `enforcement_mode` về `'warn'` (không xóa dữ liệu cũ).

---

## 6. Thứ tự thực hiện đề xuất
- **Đợt 1:** `Task S1` → `Task S2` *(nền Backend + Resolver + Impact + API + tests)*.
- **Đợt 2:** `Task S3` *(gắn phụ thuộc 4 Skill thật + giao diện Vuexy cảnh báo sẵn sàng & ảnh hưởng)*.
- **Đợt 3 (tùy chọn):** `Task S4` *(bảng snapshot `ai_agent_skill_versions` & rollback)* → `Task S5` *(tổng kiểm thử)*.
