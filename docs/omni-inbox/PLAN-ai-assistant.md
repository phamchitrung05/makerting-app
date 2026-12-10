# PLAN: Nâng cấp AI Assistant & Bộ sườn Công việc cho OmniInbox

- **Module phạm vi:** `Modules/OmniInbox` (tích hợp `Modules/AiAgentStudio`, `Modules/WritingStyle`, `Modules/VisualStyle`)
- **Trạng thái:** Đang hoàn thiện thiết kế (đã gộp UI 4 tab; chờ chốt điểm mở trước khi code backend Phase 1–4)
- **Ngày cập nhật:** 2026-12-10

> [!NOTE]
> **Phạm vi điều chỉnh ngày 2026-12-10:**
> - **Tạm hoãn** phần **Gợi ý trả lời thông minh (`smart_replies`)** ở sidebar sang phase sau.
> - Đưa **AI Assistant**, **Công việc**, **Ghi chú nội bộ**, **Lịch sử** thành **4 tab nằm chung** trong [OmniChatContextInfoTab.vue](file:///d:/web/makerting-app/Modules/OmniInbox/resources/js/components/tabs/OmniChatContextInfoTab.vue).
> - Định hình tab **Công việc** là **Bộ sườn 3 chặng** của hội thoại; mục **Đề xuất hành động tiếp theo** trong **AI Assistant** sẽ bám sát trạng thái bộ sườn này để gợi ý việc cần làm.

---

## 1. Bối cảnh & Hiện trạng code

Hiện tại trên màn hình Live Chat, khối 4 tab trong [OmniChatContextInfoTab.vue](file:///d:/web/makerting-app/Modules/OmniInbox/resources/js/components/tabs/OmniChatContextInfoTab.vue) gồm **AI Assistant | Công việc | Ghi chú nội bộ | Lịch sử**, nhưng dữ liệu vẫn chưa được Agent (`omni_inbox.sales_consultant`) điều khiển đầy đủ:

| # | Tab / Mục trên UI | Nguồn dữ liệu hiện tại (`useOmniChatWorkspace.js` / `OmniChatWorkspace.vue`) | Trạng thái backend & Agent |
|---|---|---|---|
| 1 | **AI Assistant → Tóm tắt hội thoại** | `pendingAiDraftMeta?.summary \|\| raw?.escalation_reason \|\| CHAT_AI_SUMMARY` | **Chưa** — `ConversationAiOrchestrator` không ghi `summary` vào `pending_ai_draft_meta_json`, luôn rơi về `CHAT_AI_SUMMARY` (trừ khi có `escalation_reason`). |
| 2 | **AI Assistant → Đề xuất hành động tiếp theo** | Truyền thẳng hằng số tĩnh `CHAT_AI_NEXT_ACTIONS` | **Chưa (100% tĩnh)** — chưa bám theo bộ sườn công việc và ngữ cảnh hội thoại. |
| 3 | **Công việc (Bộ sườn 3 chặng)** | `internalTasks` khởi tạo từ `CHAT_INITIAL_TASKS` trong memory | **Chưa lưu DB** — mất khi reload và dùng chung giữa các hội thoại. |
| 4 | **Ghi chú nội bộ** | Placeholder tĩnh | **Chưa lưu DB** — cần lưu ghi chú text riêng theo từng hội thoại. |

### Nguyên nhân gốc trong backend
1. `SalesConsultantPreset` (`Modules/OmniInbox/app/Ai/Presets/SalesConsultantPreset.php`) đang để `'output_schema_json' => null` và chỉ yêu cầu Agent trả về **1 đoạn text thuần duy nhất** (tin nhắn gửi khách).
2. `ConversationAiOrchestrator` (`Modules/OmniInbox/app/Services/ConversationAiOrchestrator.php`) lưu kết quả vào `pending_ai_draft_text` và `pending_ai_draft_meta_json`. Hai cột này bị **xóa về `null`** mỗi khi:
   - Chế độ `ai_auto` gửi tin tự động (`ai_auto_queued`), hoặc
   - Nhân viên bấm duyệt nháp (`AiAssistController::approveDraft`), hoặc
   - Nhân viên bấm hủy nháp (`AiAssistController::discardDraft`).
   Do đó cần tách riêng dữ liệu phân tích **AI Assistant** & **Bộ sườn Công việc** khỏi `pending_ai_draft_*` để không bị mất sau khi gửi tin.
3. Module `AiAgentStudio` đã hỗ trợ sẵn `output_schema_json` qua `DynamicJsonSchemaBuilder` và `DynamicStructuredStudioAgent`, trả về `$result->structuredData` trong `AgentStudioRunner::runSync()`.
   - Lưu ý kỹ thuật khi đồng bộ: `AgentPresetSyncService::syncOne($preset, false)` chỉ tự điền `output_schema_json` khi DB đang là `null` và **không tự ghi đè `system_prompt`** nếu agent đã tồn tại. Khi nâng cấp preset ở Phase 2 cần đồng bộ chủ động (`syncOne($preset, true)` hoặc migration đồng bộ có kiểm soát), đồng thời giữ nguyên logic `first_reply_greeting`, `special_case_scenarios` và `typing_on` trong `ConversationAiOrchestrator.php`.

---

## 2. Thiết kế chi tiết AI Assistant & Bộ sườn Công việc

### 2.1. Tóm tắt hội thoại theo từng đợt offline / mốc đã xem (`staff_last_seen_message_id`)

#### Bài toán thực tế
- Nhân viên bận việc hoặc rời ca (ví dụ `09:00 – 12:00`), trong lúc đó khách nhắn nhiều tin (thậm chí AI Auto có thể đã trả lời xen kẽ vài lượt).
- Khi nhân viên quay lại lúc `12:00`, AI Assistant cần tóm tắt **diễn biến trong khoảng thời gian offline `09:00 – 12:00`** để nhân viên nắm nhanh tình hình.
- Sau khi nhân viên đã xem hội thoại, ở đợt offline tiếp theo (ví dụ `14:00 – 16:00`) nếu khách nhắn tiếp, Agent sẽ chỉ tóm tắt **phần mới phát sinh từ sau mốc đã xem gần nhất**.

#### Hai bẫy kỹ thuật cần tránh (đã xác nhận trong code)
1. **`unread_count` bị reset quá sớm:** `ConversationController::show()` hiện đặt `unread_count = 0` ngay khi gọi `GET /conversations/{id}`, trong khi polling vẫn chạy nền.
2. **`ai_auto` reset `unread_count = 0`:** Trong `ConversationAiOrchestrator.php`, khi `AiAuto` gửi tin tự động, `unread_count` bị set về `0` — khiến nhân viên offline không biết có tin nhắn mới chưa xem.

#### Giải pháp: Watermark `staff_last_seen_message_id` + tách cột `ai_insights_json`
1. **Theo dõi mốc nhân viên thực sự đã xem:**
   - Thêm trên bảng `inbox_conversations`:
     - `staff_last_seen_message_id` (`unsignedBigInteger`, nullable, index): ID của `InboxMessage` mới nhất mà nhân viên đã xem.
     - `staff_last_seen_at` (`timestamp`, nullable): Thời điểm nhân viên xác nhận xem.
   - Quy tắc cập nhật watermark:
     - **Tăng lên** khi: nhân viên chủ động mở hội thoại trên tab đang hiển thị (`mark_seen=1`), bấm nút **"Đánh dấu đã xem"**, gửi tin nhắn thủ công, hoặc duyệt nháp AI (`approveDraft`).
     - **Không tự động tăng** khi: `ai_auto` gửi tin trả lời khách, hoặc background polling tải lại hội thoại (`mark_seen=0`).
2. **Cách đưa ngữ cảnh vào `ConversationAiOrchestrator::buildPrompt()`:**
   - Chia lịch sử chat (trong giới hạn `maxHistoryMessages`) thành 2 vùng rõ ràng:
     - **Vùng A — Ngữ cảnh nền (`id <= staff_last_seen_message_id`):** lấy một số tin gần nhất trước mốc xem, gắn nhãn `[ĐÃ XEM TRƯỚC ĐÓ]` để Agent hiểu mạch sản phẩm/đơn hàng.
     - **Vùng B — Đoạn mới phát sinh (`id > staff_last_seen_message_id`):** gắn nhãn `[PHÁT SINH KHI NHÂN VIÊN CHƯA XEM]`, kèm mốc thời gian đầu–cuối (ví dụ `09:08 – 11:47`) và số lượng tin nhắn của khách / AI Auto trong đoạn này.
3. **Vòng đời hiển thị trên UI (không bị mất tóm tắt khi vừa bấm vào xem):**
   - **09:00–12:00 (offline, khách nhắn `#101 → #108`):** Agent phân tích vùng B (`#101 → #108`) và lưu bản tóm tắt vào `ai_insights_json` kèm metadata `{ window_from_message_id: 101, window_to_message_id: 108, window_from_at, window_to_at, delta_messages_count }`.
   - **12:00 (nhân viên bấm vào xem):**
     - `staff_last_seen_message_id` tăng lên `#108` (`staff_last_seen_at = 12:00`).
     - **Quan trọng:** Bản tóm tắt của đợt `09:08–11:47` vẫn giữ nguyên trong `ai_insights_json` để nhân viên đọc (chỉ đổi badge trạng thái từ `Chưa xem • Đợt 09:08 – 11:47` sang `Đã xem • Đợt 09:08 – 11:47`).
   - **14:00–16:00 (offline tiếp, khách nhắn `#109 → #112`):**
     - Phát hiện có tin mới `id > staff_last_seen_message_id` (`#108`).
     - Agent tóm tắt riêng đoạn mới `#109 → #112` (`14:10 – 15:45`) và cập nhật đè lên `ai_insights_json`.
   - **Trường hợp biên:**
     - Hội thoại chưa từng có `staff_last_seen_message_id`: coi tất cả tin gần nhất là chưa xem (tối đa `maxHistoryMessages`).
     - Không có tin mới kể từ lần xem cuối mà nhân viên bấm **"Phân tích lại"**: Agent tóm tắt ngắn trạng thái hiện tại và ghi rõ `"Không có tin mới kể từ <giờ đã xem>"`.

---

### 2.2. Tab Công việc = Bộ sườn 3 chặng của hội thoại (`conversation_stages` / `workflow_tasks`)

Mỗi cuộc hội thoại đi qua **bộ sườn 3 chặng chuẩn** (lưu riêng theo từng hội thoại, đồng thời khai báo danh mục chặng ở một nơi cấu hình chung để sau này dễ tùy biến trong Cài đặt):

| # | `stage_key` | Tên chặng trên tab Công việc | Tiêu chí hoàn thành |
|---|---|---|---|
| 1 | `collect_customer_info` | **1. Lấy thông tin khách hàng** | Đã có thông tin liên hệ chính (SĐT / địa chỉ / email trong `InboxContact`) và nhu cầu cơ bản (sản phẩm, kích thước, số lượng). |
| 2 | `consult_and_close` | **2. Tư vấn chốt đơn** | Đã tư vấn/báo giá/gửi mẫu và khách xác nhận chốt đơn (hoặc nhân viên đánh dấu hoàn thành / CRM chuyển sang `Đã chốt đơn`). |
| 3 | `after_sales_care` | **3. Tư vấn về sau** | Đã xử lý bước hậu mãi sau chốt: xác nhận file in/giao hàng, hỏi thăm hài lòng, hỗ trợ đơn tiếp theo hoặc follow-up lại. |

#### Nguyên tắc đồng bộ giữa AI và Nhân viên
- **Không ghi đè lựa chọn tay của nhân viên:** mỗi chặng lưu trạng thái `done`, `source` (`'ai'` | `'staff'`), `manual_override` (`boolean`), `updated_at`, `note` (lý do ngắn từ AI hoặc nhân viên).
  - Nếu `manual_override = false`: AI được tự động cập nhật `done` khi nhận diện hội thoại đã đạt tiêu chí (và Chặng 1 kiểm tra thêm dữ liệu thật trên `InboxContact` qua `UpdateContactInfoTool`).
  - Nếu `manual_override = true` (nhân viên tự tick hoặc bỏ tick): các lần chạy AI sau **không được ghi đè** trạng thái của chặng đó.
- Cho phép thêm các **công việc phát sinh** bên dưới 3 chặng bộ sườn (lưu DB theo từng hội thoại, không dùng chung state tĩnh).

---

### 2.3. Đề xuất hành động tiếp theo (`next_actions`) bám theo Bộ sườn Công việc

Thay vì gợi ý chung chung, prompt đưa trực tiếp trạng thái hiện tại của **3 chặng bộ sườn** và dữ liệu `InboxContact` vào cho Agent. Agent sinh ra **2–3 hành động tiếp theo** gắn với chặng đang cần xử lý (`stage_key` + `category` + `priority`):

| Chặng đang mở / chưa xong | Hướng đề xuất hành động của AI | Nhãn liên kết trên UI |
|---|---|---|
| Chưa xong `collect_customer_info` | Nhắc xin các trường còn thiếu (ví dụ SĐT, địa chỉ giao hàng, số lượng/quy cách dự kiến) hoặc lưu SĐT khách vừa nhắn vào CRM. | Badge `1. Lấy thông tin` (`crm` / `sales`) |
| Đã xong chặng 1, đang ở `consult_and_close` | Đề xuất báo giá chi tiết, gửi ảnh mẫu / tạo mockup `VisualStyle`, xử lý băn khoăn về giá hoặc mời chốt đơn. | Badge `2. Chốt đơn` (`sales` / `ops`) |
| Đã xong chặng 1 & 2, chuyển sang `after_sales_care` | Nhắc gửi tiến độ sản xuất/vận chuyển, xác nhận nhận hàng hài lòng, hoặc gợi ý ưu đãi đơn kế tiếp. | Badge `3. Về sau` (`sales` / `ops`) |

---

### 2.4. Tab Ghi chú nội bộ & Tab Lịch sử
- **Tab Ghi chú nội bộ:** Tách hoàn toàn khỏi danh sách Công việc; lưu các ghi chú text của nhân viên theo từng hội thoại (kèm người tạo & thời gian).
- **Tab Lịch sử:** Hiển thị các mốc thực tế của hội thoại (mốc xem, thay đổi trạng thái/AI mode, cập nhật bộ sườn công việc, tương tác kênh).

---

## 3. Thiết kế kiến trúc & Phạm vi thay đổi theo từng lớp

### 3.1. Database & Model (`Modules/OmniInbox`)
- **Migration mới** trên `inbox_conversations` (và bảng phụ nếu tách ghi chú nội bộ):
  - `staff_last_seen_message_id` (`unsignedBigInteger`, nullable, index)
  - `staff_last_seen_at` (`timestamp`, nullable)
  - `ai_insights_json` (`json`, nullable) — lưu `{ summary, next_actions, window_from_message_id, window_to_message_id, window_from_at, window_to_at, delta_messages_count, updated_at, execution_id }`
  - `work_checklist_json` (`json`, nullable) — lưu trạng thái 3 chặng bộ sườn (`stages`) + công việc phát sinh (`extra_tasks`) theo từng hội thoại (hoặc tách bảng riêng nếu cần query báo cáo sau này; lưu `json` trên `inbox_conversations` giúp Phase 1 gọn nhẹ, và nếu cần thống kê tỷ lệ đạt chặng nhanh có thể cân nhắc bổ sung cột/bảng ở lúc chốt Phase 1).
  - Bảng `inbox_conversation_notes` (hoặc cột JSON có cấu trúc `{ id, user_id, user_name, content, created_at }` cho ghi chú nội bộ).
- **`InboxConversation` & `InboxConversationResource`:**
  - Trả đầy đủ `staff_last_seen_message_id`, `staff_last_seen_at`, `ai_insights_json`, trạng thái bộ sườn 3 chặng và ghi chú nội bộ.

### 3.2. Structured Output cho Agent (`SalesConsultantPreset`)
- Cập nhật `Modules/OmniInbox/app/Ai/Presets/SalesConsultantPreset.php`:
  - Khai báo `output_schema_json` tương thích `DynamicJsonSchemaBuilder` (đã lược bỏ `smart_replies` do hoãn sang phase sau):
    ```php
    'output_schema_json' => [
        'type' => 'object',
        'properties' => [
            'reply_text' => [
                'type' => 'string',
                'description' => 'Câu trả lời chính tốt nhất gửi trực tiếp cho khách hàng, đúng xưng hô và WritingProfile DNA.',
            ],
            'summary' => [
                'type' => 'string',
                'description' => 'Tóm tắt cô đọng các diễn biến mới nhất trong đoạn chưa xem của hội thoại (tiếng Việt, 2-4 câu).',
            ],
            'stage_updates' => [
                'type' => 'object',
                'properties' => [
                    'collect_customer_info' => ['type' => 'boolean'],
                    'consult_and_close'     => ['type' => 'boolean'],
                    'after_sales_care'      => ['type' => 'boolean'],
                ],
                'required' => ['collect_customer_info', 'consult_and_close', 'after_sales_care'],
            ],
            'next_actions' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'title'     => ['type' => 'string'],
                        'stage_key' => ['type' => 'string', 'enum' => ['collect_customer_info', 'consult_and_close', 'after_sales_care']],
                        'category'  => ['type' => 'string', 'enum' => ['sales', 'crm', 'ops']],
                        'priority'  => ['type' => 'string', 'enum' => ['high', 'normal']],
                    ],
                    'required' => ['title', 'stage_key', 'category', 'priority'],
                ],
            ],
        ],
        'required' => ['reply_text', 'summary', 'stage_updates', 'next_actions'],
    ]
    ```
  - Cập nhật `defaultSystemPrompt()` để Agent hiểu cách phân biệt vùng `[ĐÃ XEM TRƯỚC ĐÓ]` vs `[PHÁT SINH KHI NHÂN VIÊN CHƯA XEM]`, đọc trạng thái bộ sườn 3 chặng hiện tại và trả JSON chuẩn (kèm fallback parse an toàn nếu model trả text thường).

### 3.3. Service, Controller & API Routes
- **`ConversationAiOrchestrator` (`app/Services/ConversationAiOrchestrator.php`):**
  - Hỗ trợ mode chuẩn (`ai_auto` / `ai_draft` / `forceDraftOnly`) và chế độ chỉ phân tích (`analysisOnly: true`).
  - Trong `buildPrompt()`: tách đoạn trước/sau `staff_last_seen_message_id` và đính kèm trạng thái hiện tại của **Bộ sườn Công việc 3 chặng** + CRM contact.
  - Khi lưu kết quả: cập nhật `ai_insights_json` độc lập, merge `stage_updates` vào các chặng chưa bị `manual_override = true` (riêng `collect_customer_info` cũng đối chiếu dữ liệu CRM thực tế), và giữ nguyên `first_reply_greeting`, `special_case_scenarios`, `typing_on`.
- **`ConversationController` & `AiAssistController` & `routes/api.php`:**
  - Bổ sung tham số `mark_seen` trên `GET /conversations/{conversation}` (để polling ngầm `mark_seen=0` không làm mất mốc chưa xem) và endpoint `POST /conversations/{conversation}/mark-seen`.
  - Endpoint `POST /conversations/{conversation}/ai-insights/refresh` để nhân viên bấm phân tích lại **AI Assistant** bất cứ lúc nào.
  - Endpoint cập nhật tick tay **Bộ sườn Công việc** & công việc phát sinh + endpoint lưu **Ghi chú nội bộ** theo hội thoại.
  - Khi `sendMessage` hoặc `approveDraft` thành công: tự động tiến `staff_last_seen_message_id` lên tin mới nhất trước khi gửi tin phản hồi.

### 3.4. Frontend (theo cấu trúc file đã tách mới nhất)
- **`Modules/OmniInbox/resources/js/utils/omniChatMapper.js`:**
  - Cập nhật `mapOmniConversationToUi()` để map `aiInsights`, `staffLastSeenMessageId`, `staffLastSeenAt`, `workChecklist`, `internalNotes`.
- **`Modules/OmniInbox/resources/js/composables/useOmniChatWorkspace.js`:**
  - `activeAiSummary`, `activeAiNextActions`, `activeWorkStages`, `activeInternalNotes`: đọc dữ liệu thật từ hội thoại đang chọn; chỉ fallback khi chưa có `ai_insights_json`.
  - Tách `selectConversation` (`markSeen: true` khi tab visible) và fallback polling (`markSeen: false`).
  - Kết nối API cập nhật bộ sườn 3 chặng, ghi chú nội bộ và nút **Phân tích lại**.
- **`Modules/OmniInbox/resources/js/components/tabs/OmniChatContextInfoTab.vue` (đã gộp sẵn khung 4 tab):**
  - **Tab 1 — `AI Assistant`:** Nút **Phân tích lại**, badge khung giờ & trạng thái xem (`Chưa xem • Đợt 09:08–11:47` / `Đã xem`), Tóm tắt hội thoại, Đề xuất hành động tiếp theo (kèm nhãn chặng bộ sườn, `category`, `priority`). *(Đã bỏ phần Gợi ý trả lời thông minh).*
  - **Tab 2 — `Công việc`:** Hiển thị **Bộ sườn 3 chặng** (progress `x/3`, trạng thái hoàn thành từ AI hoặc nhân viên, click tick/bỏ tick giữ nguyên ý nhân viên) + danh sách công việc phát sinh.
  - **Tab 3 — `Ghi chú nội bộ`:** Form thêm và danh sách ghi chú lưu theo hội thoại.
  - **Tab 4 — `Lịch sử`:** Các mốc tương tác/công việc thật của hội thoại.
- **`Modules/OmniInbox/resources/js/components/chat/OmniChatContextSidebar.vue` & `OmniChatWorkspace.vue`:**
  - Truyền props & events giữa composable và `OmniChatContextInfoTab.vue`.

---

## 4. Lộ trình thực hiện đề xuất

1. **Phase 1 — Database, Watermark, Bộ sườn Công việc & Ghi chú nội bộ:**
   - Migration bổ sung `staff_last_seen_message_id`, `staff_last_seen_at`, `ai_insights_json`, cấu trúc lưu **Bộ sườn 3 chặng** & **Ghi chú nội bộ**.
   - Cập nhật `InboxConversation`, `InboxConversationResource`, `ConversationController` (`mark_seen` / polling safe, tiến watermark khi `sendMessage` / `approveDraft`), API tick bộ sườn & lưu ghi chú.
2. **Phase 2 — Agent Schema & Orchestrator:**
   - Nâng cấp `SalesConsultantPreset` (`output_schema_json` gồm `reply_text`, `summary`, `stage_updates`, `next_actions`) và đồng bộ chủ động vào `AiAgentStudio`.
   - Cập nhật `ConversationAiOrchestrator` (phân vùng trước/sau `staff_last_seen_message_id`, đưa bộ sườn 3 chặng vào prompt, merge `stage_updates` tôn trọng `manual_override`, lưu `ai_insights_json`, hỗ trợ `analysisOnly`) + endpoint `ai-insights/refresh`.
3. **Phase 3 — Nối dữ liệu Frontend (trên layout 4 tab):**
   - Nối store + `omniChatMapper.js` + `useOmniChatWorkspace.js` + `OmniChatWorkspace.vue` + `OmniChatContextSidebar.vue` + `OmniChatContextInfoTab.vue`.
4. **Phase 4 — Kiểm thử kịch bản:**
   - Test kịch bản offline delta (`08:55` → offline `09:05–11:50` có `ai_auto` xen kẽ → mở xem `12:00` → offline tiếp `14:10–15:45`).
   - Test bộ sườn 3 chặng (`manual_override` không bị AI ghi đè, `next_actions` bám đúng chặng còn thiếu) & ghi chú nội bộ theo từng hội thoại.
   - Test structured output + tools trên `DynamicStructuredStudioAgent`, fallback an toàn khi model trả text thường, và duyệt/hủy nháp không làm mất `ai_insights_json`.

---

## 5. Điểm cần chốt trước khi code Phase 1

1. **Thời điểm tự động chạy phân tích AI Assistant (`ai_insights_json` & cập nhật bộ sườn):**
   - *Phương án A (Khuyên dùng):* Khi có tin khách mới đến, luôn cập nhật `ai_insights_json` + đánh giá bộ sườn (kể cả khi kênh/hội thoại đang ở chế độ `ai_draft` hoặc nhân viên đang offline không bật `ai_auto`), để hễ quay lại mở máy là có sẵn tóm tắt + tiến độ + hành động tiếp theo.
   - *Phương án B:* Chỉ cập nhật khi AI được chạy tạo nháp/auto hoặc khi nhân viên bấm nút **Phân tích lại**.
