# PLAN: Nâng cấp AI Assistant cho OmniInbox (Tóm tắt theo phiên offline, Đề xuất hành động & 3 Gợi ý trả lời thông minh)

- **Module phạm vi:** `Modules/OmniInbox` (tích hợp `Modules/AiAgentStudio`, `Modules/WritingStyle`, `Modules/VisualStyle`)
- **Trạng thái:** Đề xuất thiết kế (chưa triển khai code)
- **Ngày lập:** 2026-12-08

---

## 1. Bối cảnh & Hiện trạng code

Hiện tại khối **AI Assistant** trong sidebar phải của màn hình Live Chat (`OmniChatContextSidebar.vue`) đang gồm 3 mục, nhưng Agent (`omni_inbox.sales_consultant`) **chưa điều khiển được đầy đủ**:

| # | Mục trên UI (`OmniChatContextSidebar.vue`) | Nguồn dữ liệu hiện tại (`OmniChatWorkspace.vue`) | Trạng thái điều khiển bởi Agent |
|---|---|---|---|
| 1 | **Tóm tắt hội thoại** | `pendingAiDraftMeta?.summary \|\| raw?.escalation_reason \|\| CHAT_AI_SUMMARY` | **Chưa** — `ConversationAiOrchestrator` không ghi key `summary` vào `pending_ai_draft_meta_json`, luôn rơi về chuỗi tĩnh `CHAT_AI_SUMMARY` (trừ khi có `escalation_reason`). |
| 2 | **Đề xuất hành động tiếp theo** | Truyền thẳng hằng số tĩnh `CHAT_AI_NEXT_ACTIONS` | **Chưa (100% tĩnh)** — chưa nối backend/Agent. |
| 3 | **Gợi ý trả lời thông minh** | Lấy `pendingAiDraftText` làm dòng 1 + ghép `CHAT_AI_SMART_REPLIES.slice(0, 2)` | **Mới được 1/3** — dòng 1 là nháp thật từ Agent (nếu có), 2 dòng sau vẫn là dữ liệu mẫu tĩnh. |

### Nguyên nhân gốc trong backend
1. `SalesConsultantPreset` (`Modules/OmniInbox/app/Ai/Presets/SalesConsultantPreset.php`) đang để `'output_schema_json' => null` và chỉ yêu cầu Agent trả về **1 đoạn text thuần duy nhất** (tin nhắn gửi khách).
2. `ConversationAiOrchestrator` (`Modules/OmniInbox/app/Services/ConversationAiOrchestrator.php`) lưu kết quả vào `pending_ai_draft_text` và `pending_ai_draft_meta_json`. Hai cột này bị **xóa về `null`** mỗi khi:
   - Chế độ `ai_auto` gửi tin tự động (`ai_auto_queued`), hoặc
   - Nhân viên bấm duyệt nháp (`AiAssistController::approveDraft`), hoặc
   - Nhân viên bấm hủy nháp (`AiAssistController::discardDraft`).
   Do đó nếu lưu dữ liệu **AI Assistant** chung vào `pending_ai_draft_meta_json`, thông tin tóm tắt & gợi ý sẽ bị mất trắng sau khi gửi tin.
3. Module `AiAgentStudio` đã hỗ trợ sẵn `output_schema_json` qua `DynamicJsonSchemaBuilder` và `DynamicStructuredStudioAgent`, trả về `$result->structuredData` trong `AgentStudioRunner::runSync()`. Ta có thể tận dụng để Agent trả về **JSON có cấu trúc trong 1 lần gọi duy nhất**.

---

## 2. Yêu cầu & Thiết kế chi tiết 3 mục AI Assistant

### 2.1. Mục 1: Tóm tắt hội thoại theo từng đợt offline / mốc đã xem

#### Bài toán thực tế
- Nhân viên bận việc hoặc rời ca (ví dụ `09:00 – 12:00`), trong lúc đó khách nhắn nhiều tin (thậm chí AI Auto có thể đã trả lời xen kẽ vài lượt).
- Khi nhân viên quay lại lúc `12:00`, AI Assistant cần tóm tắt **diễn biến trong khoảng thời gian offline `09:00 – 12:00`** để nhân viên nắm nhanh tình hình.
- Sau khi nhân viên đã xem hội thoại, ở đợt offline tiếp theo (ví dụ `14:00 – 16:00`) nếu khách nhắn tiếp, Agent sẽ chỉ tóm tắt **phần mới phát sinh từ sau mốc đã xem gần nhất**.

#### Hai bẫy kỹ thuật cần tránh
1. **`unread_count` bị reset quá sớm:** `ConversationController::show()` hiện đặt `unread_count = 0` ngay khi gọi `GET /conversations/{id}`, trong khi `OmniChatWorkspace.vue` có gọi `fetchConversation()` ngầm khi polling. Nếu mở sẵn tab rồi đi ra ngoài, hoặc polling chạy ngầm, `unread_count` sẽ không còn phản ánh đúng việc nhân viên đã thực sự đọc hay chưa.
2. **`ai_auto` reset `unread_count = 0`:** Khi Agent tự động trả lời (`ConversationAiOrchestrator`), `unread_count` bị set về `0` — khiến nhân viên offline không thấy còn tin chưa đọc dù thực tế nhân viên chưa hề xem đoạn chat giữa khách và AI Auto.

#### Giải pháp: Watermark `staff_last_seen_message_id` + tách cột `ai_insights_json`
1. **Theo dõi mốc nhân viên thực sự đã xem:**
   - Thêm trên bảng `inbox_conversations`:
     - `staff_last_seen_message_id` (`unsignedBigInteger`, nullable): ID của `InboxMessage` mới nhất mà nhân viên đã xem.
     - `staff_last_seen_at` (`timestamp`, nullable): Thời điểm nhân viên xác nhận xem.
   - Quy tắc cập nhật watermark:
     - **Tăng lên** khi: nhân viên chủ động mở hội thoại trên tab đang hiển thị (`mark_seen=1`), bấm nút **"Đánh dấu đã xem"**, gửi tin nhắn thủ công, hoặc duyệt nháp AI (`approveDraft`).
     - **Không tự động tăng** khi: `ai_auto` gửi tin trả lời khách, hoặc background polling tải lại hội thoại khi tab ẩn/không có thao tác xem mới.
2. **Cách đưa ngữ cảnh vào `ConversationAiOrchestrator::buildPrompt()`:**
   - Chia lịch sử chat (trong giới hạn `maxHistoryMessages`) thành 2 vùng rõ ràng:
     - **Vùng A — Ngữ cảnh nền (trước hoặc bằng `staff_last_seen_message_id`):** lấy một số tin gần nhất trước mốc xem, gắn nhãn `[ĐÃ XEM TRƯỚC ĐÓ]` để Agent hiểu mạch sản phẩm/đơn hàng.
     - **Vùng B — Đoạn mới phát sinh (sau `staff_last_seen_message_id`):** gắn nhãn `[PHÁT SINH KHI NHÂN VIÊN CHƯA XEM]`, kèm mốc thời gian đầu–cuối (ví dụ `09:08 – 11:47`) và số lượng tin nhắn của khách / AI Auto trong đoạn này.
3. **Vòng đời hiển thị trên UI (không bị hụt thông tin khi vừa bấm vào xem):**
   - **09:00–12:00 (offline, khách nhắn `#101 → #108`):** Agent phân tích vùng B (`#101 → #108`) và lưu bản tóm tắt vào `ai_insights_json` kèm metadata `{ window_from_message_id: 101, window_to_message_id: 108, window_from_at, window_to_at, delta_messages_count }`.
   - **12:00 (nhân viên bấm vào xem):**
     - `staff_last_seen_message_id` được cập nhật lên `#108` (`staff_last_seen_at = 12:00`).
     - **Quan trọng:** Bản tóm tắt của đợt `09:08–11:47` vẫn được giữ nguyên trong `ai_insights_json` để nhân viên đọc (chỉ đổi badge trạng thái từ `Chưa xem • Đợt 09:08 – 11:47` sang `Đã xem • Đợt 09:08 – 11:47`).
   - **14:00–16:00 (offline tiếp, khách nhắn `#109 → #112`):**
     - Phát hiện có tin mới `id > staff_last_seen_message_id` (`#108`).
     - Agent tóm tắt riêng đoạn mới `#109 → #112` (`14:10 – 15:45`) và cập nhật đè lên `ai_insights_json`.
   - **Trường hợp biên:**
     - Hội thoại chưa từng có `staff_last_seen_message_id`: coi tất cả tin gần nhất là chưa xem (tối đa `maxHistoryMessages`).
     - Không có tin mới nào kể từ lần xem cuối mà nhân viên bấm **"Phân tích lại"**: Agent tóm tắt ngắn trạng thái hiện tại của hội thoại và ghi rõ `"Không có tin mới kể từ <giờ đã xem>"`.

---

### 2.2. Mục 2: Đề xuất hành động tiếp theo (`next_actions`)

Agent trả về mảng **2–3 hành động cụ thể theo tình huống của khách**, phân nhóm để nhân viên xử lý ngay thay vì đọc hướng dẫn chung chung:

| `category` | Mục tiêu nghiệp vụ | Ví dụ cụ thể Agent sinh ra | Hướng mở rộng thao tác nhanh (tuỳ chọn) |
|---|---|---|---|
| `sales` | Chốt đơn / khai thác thông tin còn thiếu | *"Hỏi khách số lượng dự kiến (500 hay 1.000 túi) và định lượng giấy để báo giá chính xác."* | Gắn tag/gợi ý nội dung hỏi nhanh |
| `crm` | Đồng bộ dữ liệu khách vào `InboxContact` & Tag | *"Khách vừa gửi SĐT 09xx... trong chat — cần lưu vào hồ sơ CRM và gắn tag `Chờ báo giá`."* | Hiện nút `Áp dụng` gọi `PATCH /conversations/{id}` |
| `ops` | Cảnh báo cửa sổ 24h/48h, mockup ảnh hoặc chuyển nhân viên | *"Khách yêu cầu xem trước mẫu in logo — nên bật sinh mockup theo VisualStyle"* hoặc *"Còn 2h hết cửa sổ miễn phí Messenger, ưu tiên xin Zalo/SĐT."* | Cảnh báo màu sắc theo mức ưu tiên (`high` / `normal`) |

---

### 2.3. Mục 3: Gợi ý trả lời thông minh (`smart_replies`)

Thay cho 1 câu thật + 2 câu tĩnh, Agent trả về **3 phương án phản hồi hoàn chỉnh theo 3 chiến lược khác nhau**, đồng thời **bám đúng DNA `WritingProfile`**, giữ đúng cặp xưng hô tiếng Việt (`em ↔ anh/chị` hoặc `mình ↔ bạn`) và `SearchApprovedQaTool`:

1. **Phương án 1 — `Khuyên dùng` (Đầy đủ / Trực diện):**
   - Trả lời trọn vẹn câu hỏi mới nhất của khách + câu dẫn tự nhiên sang bước tiếp theo.
   - Đồng bộ làm nội dung `reply_text` (hiển thị thành nháp chính `pending_ai_draft_text` nếu ở chế độ `ai_draft`, hoặc gửi đi nếu ở chế độ `ai_auto`).
2. **Phương án 2 — `Hỏi nhanh` (Ngắn gọn / Thu thập dữ kiện):**
   - 1–2 câu súc tích đi thẳng vào thông tin còn thiếu (kích thước, số lượng, mẫu, địa chỉ nhận), hợp nhịp chat nhanh trên Zalo/Messenger.
3. **Phương án 3 — `Chốt khéo` (Phương án mềm / Xử lý lưỡng lự):**
   - Dùng khi khách cân nhắc giá, chưa tiện trả lời ngay, hoặc cần xin SĐT/Zalo/lịch gửi ảnh demo mockup.

Mỗi item trên UI hiển thị **nhãn chiến lược**, đoạn text xem trước và nút **Dùng** (điền `full_text` vào ô nhập tin nhắn để nhân viên kiểm tra/sửa trước khi gửi).

---

## 3. Thiết kế kiến trúc & Phạm vi thay đổi theo từng lớp

### 3.1. Database & Model (`Modules/OmniInbox`)
- **Migration mới:** bổ sung vào bảng `inbox_conversations`:
  - `staff_last_seen_message_id` (`unsignedBigInteger`, nullable, index)
  - `staff_last_seen_at` (`timestamp`, nullable)
  - `ai_insights_json` (`json`, nullable)
- **`InboxConversation` (`app/Models/InboxConversation.php`):**
  - Thêm các cột trên vào `$fillable` và `casts()` (`staff_last_seen_message_id => 'integer'`, `staff_last_seen_at => 'datetime'`, `ai_insights_json => 'array'`).
- **`InboxConversationResource` (`app/Http/Resources/InboxConversationResource.php`):**
  - Trả thêm `staff_last_seen_message_id`, `staff_last_seen_at`, `ai_insights_json` (và/hoặc trường tính sẵn `unseen_since_checkpoint_count` nếu cần hiển thị badge).

### 3.2. Structured Output cho Agent (`SalesConsultantPreset`)
- Cập nhật `Modules/OmniInbox/app/Ai/Presets/SalesConsultantPreset.php`:
  - Khai báo `output_schema_json` tương thích `DynamicJsonSchemaBuilder`:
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
            'next_actions' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'title'    => ['type' => 'string'],
                        'category' => ['type' => 'string', 'enum' => ['sales', 'crm', 'ops']],
                        'priority' => ['type' => 'string', 'enum' => ['high', 'normal']],
                    ],
                    'required' => ['title', 'category', 'priority'],
                ],
            ],
            'smart_replies' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'strategy' => ['type' => 'string', 'enum' => ['recommended', 'concise', 'soft_close']],
                        'label'    => ['type' => 'string'],
                        'text'     => ['type' => 'string'],
                    ],
                    'required' => ['strategy', 'label', 'text'],
                ],
            ],
        ],
        'required' => ['reply_text', 'summary', 'next_actions', 'smart_replies'],
    ]
    ```
  - Cập nhật `defaultSystemPrompt()` để Agent hiểu cách đọc phần `[ĐÃ XEM TRƯỚC ĐÓ]` vs `[PHÁT SINH KHI NHÂN VIÊN CHƯA XEM]` và sinh đúng 4 trường JSON trên (kèm fallback parse an toàn nếu model trả text thường).

### 3.3. Service, Controller & API Routes
- **`ConversationAiOrchestrator` (`app/Services/ConversationAiOrchestrator.php`):**
  - Hỗ trợ mode chạy linh hoạt:
    - Chạy chuẩn (`ai_auto` / `ai_draft` / `forceDraftOnly`): lấy `structuredData` (fallback về `$result->text` nếu provider không trả structured). Lưu `ai_insights_json` riêng biệt (chứa `summary`, `next_actions`, `smart_replies`, `window_from_message_id`, `window_to_message_id`, `window_from_at`, `window_to_at`, `delta_messages_count`, `updated_at`, `execution_id`) và xử lý `reply_text` cho `auto_sent` hoặc `pending_ai_draft_text` như cũ.
    - Chế độ chỉ phân tích (`analysisOnly: true`): chỉ cập nhật `ai_insights_json` cho AI Assistant (không gửi tin, không tạo/đè `pending_ai_draft_text` nếu không muốn, bỏ qua `human_takeover` / `ai_paused_until`).
  - Trong `buildPrompt()`: lọc rõ đoạn tin trước và sau `staff_last_seen_message_id`, đính kèm khoảng thời gian offline (`window_from_at → window_to_at`).
- **`ConversationController` & `AiAssistController` & `routes/api.php`:**
  - Tách hoặc bổ sung tham số `mark_seen` trên `GET /conversations/{conversation}` (để polling ngầm không làm mất mốc chưa xem) và thêm endpoint `POST /conversations/{conversation}/mark-seen`.
  - Thêm endpoint `POST /conversations/{conversation}/ai-insights/refresh` để nhân viên chủ động bấm làm mới **AI Assistant** trên sidebar bất cứ lúc nào.
  - Khi `sendMessage` hoặc `approveDraft` thành công: tự động tiến `staff_last_seen_message_id` lên tin mới nhất của hội thoại trước khi gửi tin phản hồi.

### 3.4. Frontend (`OmniChatWorkspace.vue` & `OmniChatContextSidebar.vue`)
- **`OmniChatWorkspace.vue`:**
  - Cập nhật `mapConversationToUi()` để map `aiInsights: conv.ai_insights_json || null`, `staffLastSeenMessageId`, `staffLastSeenAt`.
  - `activeAiSummary`, `activeAiNextActions`, `activeAiSmartReplies`: ưu tiên đọc dữ liệu thật từ `aiInsights`; chỉ fallback về dữ liệu hướng dẫn khi hội thoại chưa có `ai_insights_json`.
  - Truyền thêm prop cho `OmniChatContextSidebar`: metadata khung giờ tóm tắt (vd `09:08 – 11:47 • 6 tin mới`), trạng thái đã xem/chưa xem, loading state khi đang phân tích lại.
  - Tách rõ lời gọi `fetchConversation(id, { markSeen: true })` khi user chủ động click hội thoại lúc tab visible, còn fallback polling truyền `markSeen: false`.
- **`OmniChatContextSidebar.vue`:**
  - Header **AI Assistant**: bổ sung nút **Phân tích lại** (icon refresh/sparkles) và chip hiển thị khung thời gian của bản tóm tắt (`09:08 – 11:47` / `Chưa đọc` / `Đã xem`).
  - Khối **Đề xuất hành động tiếp theo**: hiển thị icon/màu theo `category` (`sales` / `crm` / `ops`) và mức độ ưu tiên.
  - Khối **Gợi ý trả lời thông minh**: hiển thị nhãn chiến lược (`Khuyên dùng`, `Hỏi nhanh`, `Chốt khéo`) cho cả 3 phương án và giữ nút **Dùng** đổ vào khung soạn thảo.

---

## 4. Lộ trình thực hiện đề xuất

1. **Phase 1 — Database & Watermark Tracking:**
   - Tạo migration thêm `staff_last_seen_message_id`, `staff_last_seen_at`, `ai_insights_json`.
   - Cập nhật `InboxConversation`, `InboxConversationResource`, `ConversationController` (`mark_seen` / polling safe) và cập nhật watermark khi `sendMessage` / `approveDraft`.
2. **Phase 2 — Agent Schema & Orchestrator:**
   - Nâng cấp `SalesConsultantPreset` sang `output_schema_json` (và đồng bộ lại preset vào `AiAgentStudio`).
   - Cập nhật `ConversationAiOrchestrator` (khoanh vùng trước/sau `staff_last_seen_message_id`, lưu `ai_insights_json`, hỗ trợ `analysisOnly`) và thêm endpoint `ai-insights/refresh`.
3. **Phase 3 — Giao diện AI Assistant:**
   - Nối store + `OmniChatWorkspace.vue` + `OmniChatContextSidebar.vue` cho đủ 3 mục, badge khung giờ tóm tắt và nút **Phân tích lại**.
4. **Phase 4 — Kiểm thử kịch bản:**
   - Test kịch bản mẫu: mốc đã xem `08:55` → nhận tin offline `09:05–11:50` (cả khi có `ai_auto` xen kẽ) → mở xem lúc `12:00` (vẫn thấy tóm tắt `09:05–11:50`, watermark tiến lên) → nhận tin mới `14:10–15:45` (tóm tắt chỉ phần `14:10–15:45`).
   - Test `pending_ai_draft_text` vẫn hoạt động bình thường, fallback không lỗi khi AI không trả structured JSON, và test trường hợp hủy/duyệt nháp không làm mất `ai_insights_json`.

---

## 5. Điểm cần chốt trước khi code

1. **Thời điểm tự động chạy phân tích AI Assistant:**
   - *Phương án A (Khuyên dùng):* Khi có tin khách mới đến, luôn cập nhật `ai_insights_json` (kể cả khi kênh/hội thoại đang ở chế độ `ai_draft` hoặc nhân viên đang offline không bật `ai_auto`), để hễ quay lại mở máy là có sẵn tóm tắt + gợi ý đọc ngay.
   - *Phương án B:* Chỉ cập nhật khi AI được chạy tạo nháp/auto hoặc khi nhân viên bấm nút **Phân tích lại**.
2. **Hành vi nút "Dùng" ở Gợi ý trả lời thông minh:**
   - Giữ nguyên đổ text vào ô soạn tin để nhân viên rà lại rồi gửi (an toàn nhất), hay thêm tùy chọn **Gửi ngay** cạnh nút **Dùng**?
