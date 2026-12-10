# PLAN: Hệ thống AI Tự Học QA & Đúc Kết Skill Tư Vấn Thực Chiến (`Modules/OmniInbox`)

- **Module phạm vi:** `Modules/OmniInbox` (tích hợp `Modules/AiAgentStudio` — giữ nguyên `Modules/WritingStyle` cố định)
- **Trạng thái:** Đề xuất thiết kế (chưa triển khai code)
- **Ngày lập:** 2026-12-10

---

## 1. Hiện trạng & Nguyên tắc Kiến trúc Đã Chốt

### Hiện trạng codebase
- **Bảng `inbox_qa_examples`:** **Chưa có trong DB** (hiện `Modules/OmniInbox/database/migrations` mới có 7 migration `000001..000007`).
- **Tool tra cứu đã chờ sẵn:** `Modules/OmniInbox/app/Ai/Tools/SearchApprovedQaTool.php` đã kiểm tra `Schema::hasTable('inbox_qa_examples')` và đọc các cột `is_approved`, `category`, `customer_question`, `staff_answer`. Khi chưa có bảng này, tool đang fallback đọc thô từ tin đầu tiên của các hội thoại `won`/`resolved` (chưa ẩn danh PII và chưa lọc chọn lọc).
- **Skill hệ thống đã có sẵn hạ tầng DB:** `Modules/AiAgentStudio/app/Models/AiAgentSkill.php` (`ai_agent_skills`) hỗ trợ lưu nhiều Skill Markdown động và tự nạp cho `SalesConsultantPreset` qua `enabled_skills_json`.

### Nguyên tắc tách lớp "Văn phong cố định + Skill học thực chiến"
1. **`WritingStyle` (Cố định):** Giữ nguyên chất giọng, nhịp điệu và xưng hô chuẩn thương hiệu. **Không** đẩy tin nhắn chat rời rạc vào sửa `WritingStyle` để tránh loãng/lệch giọng.
2. **Tầng 1 — Kho QA mẫu (`inbox_qa_examples`):** Lưu các cặp *Khách hỏi → Nhân viên trả lời* đã ẩn danh PII & được admin duyệt. AI chỉ tra cứu **3–5 mẫu khớp nhất** qua `omni_inbox.search_approved_qa` khi cần (tiết kiệm token).
3. **Tầng 2 — Skill Tư vấn Thực chiến (`omni_inbox.learned_sales_playbook` trong `ai_agent_skills`):** Khi admin chủ động bấm **"Tổng hợp vào Skill"**, AI đọc các mẫu QA đã duyệt để rút gọn thành **sổ tay chiến thuật tư vấn bằng Markdown** (cách xử lý từ chối, thứ tự hỏi thông số, cách chốt đơn...), tách riêng khỏi skill nền `omni_inbox.sales_consultation`. Admin xem trước, chỉnh sửa rồi mới bấm **Áp dụng**.

---

## 2. Thiết kế Database (`inbox_qa_examples`)

Migration mới: `2026_12_10_000008_create_inbox_qa_examples_table.php`

| Cột | Kiểu | Nullable | Mô tả |
| :--- | :--- | :--- | :--- |
| `id` | `bigIncrements` | No | Khóa chính |
| `category` | `string(64)` | No | Nhóm tình huống (`bao_gia`, `xu_ly_tu_choi`, `tu_van_chat_lieu`, `tien_do_giao`, `chot_don`, `hau_mai`, `khac`) — **khớp `SearchApprovedQaTool`** |
| `stage_key` | `string(40)` | Yes | Gắn với chặng bộ sườn (`collect_customer_info`, `consult_and_close`, `after_sales_care`) |
| `customer_question` | `text` | No | Câu hỏi / tình huống của khách (đã ẩn danh PII) — **khớp `SearchApprovedQaTool`** |
| `staff_answer` | `text` | No | Câu trả lời mẫu chuẩn của nhân viên (đã ẩn danh PII) — **khớp `SearchApprovedQaTool`** |
| `original_ai_draft` | `text` | Yes | Bản nháp gốc của AI (nếu mẫu lấy từ ca nhân viên sửa nháp `was_ai_edited = true`) để AI thấy rõ *nhân viên đã sửa khéo hơn ở điểm nào* |
| `source_type` | `string(24)` | No | `manual` \| `won_conversation` \| `ai_edited_message` \| `chat_bookmark` |
| `source_conversation_id` | `unsignedBigInteger` | Yes | Tham chiếu `inbox_conversations.id` (nullable, chống trích trùng) |
| `source_message_id` | `unsignedBigInteger` | Yes | Tham chiếu `inbox_messages.id` (nullable, unique nhẹ theo nguồn) |
| `keywords_json` | `json` | Yes | Từ khóa tìm kiếm bổ sung (vd: `["túi kraft", "ép kim", "giá cao"]`) |
| `pii_redaction_summary_json` | `json` | Yes | Ghi lại những loại PII đã được che (`phone`, `bank_account`, `email`, `address`, `customer_name`) |
| `is_approved` | `boolean` | No | Mặc định `false` với ứng viên trích tự động; `true` khi admin duyệt — **khớp `SearchApprovedQaTool`** |
| `is_included_in_skill` | `boolean` | No | Đánh dấu mẫu này đã được tổng hợp vào `omni_inbox.learned_sales_playbook` hay chưa |
| `synthesized_at` | `timestamp` | Yes | Thời điểm gần nhất mẫu được tổng hợp vào Skill |
| `usage_count` | `unsignedInteger` | No | Số lần `SearchApprovedQaTool` tra cứu trúng mẫu này |
| `approved_by` / `approved_at` | `unsignedBigInteger` / `timestamp` | Yes | Admin duyệt & thời điểm duyệt |
| `created_by` | `unsignedBigInteger` | Yes | Người tạo / trích xuất |
| `timestamps` | — | — | Chuẩn hệ thống |

- **Indexes:** `index(['is_approved', 'category'])`, `index('stage_key')`, `index('source_conversation_id')`, `index('source_message_id')`.

---

## 3. Thiết kế Backend Services & API

### 3.1. `PiiAnonymizerService` (`app/Services/Learning/PiiAnonymizerService.php`)
Bộ lọc ẩn danh thuần PHP (chạy tức thì, không tốn token AI), trả về `{ text, replacements }`:
- Số điện thoại Việt Nam (`03/05/07/08/09...`, `+84...`, có dấu chấm/gạch/khoảng trắng) → `[SĐT]`
- Email → `[EMAIL]`
- Số tài khoản ngân hàng (dãy 8–16 chữ số đi kèm từ khóa `STK`, `tài khoản`, tên ngân hàng `VCB`, `TCB`, `MB`, `ACB`, `BIDV`, `VPBank`...) → `[STK]`
- Số CCCD/CMND (12 chữ số) → `[CCCD]`
- Địa chỉ cụ thể (khớp `InboxContact::address` hoặc mẫu số nhà + đường/phường/quận) → `[ĐỊA CHỈ]`
- Tên riêng khách hàng (khớp `InboxContact::display_name` nếu có) → `[KHÁCH]`

### 3.2. `ConversationLearningService` (`app/Services/Learning/ConversationLearningService.php`)
- **`listCandidates(array $filters)`:** Tự động quét 2 nguồn chất lượng chưa được trích vào `inbox_qa_examples`:
  1. Các tin nhắn có `was_ai_edited = true` (kèm tin nhắn khách ngay trước đó + `ai_suggested_content` + `content` nhân viên thực gửi).
  2. Các cặp *Khách hỏi → Nhân viên trả lời* nổi bật trong các hội thoại có `outcome = won`.
- **`previewFromMessage(InboxMessage $staffMessage)`:** Ghép câu khách hỏi liền trước + câu nhân viên trả lời, chạy `PiiAnonymizerService`, trả bản gốc vs bản đã ẩn danh kèm danh sách chỗ đã che để admin xem trước.
- **`approveAndSave(array $data, ?User $user)`:** Lưu vào `inbox_qa_examples` (hỗ trợ cả tạo mới thủ công lẫn duyệt từ ứng viên/khung chat).
- **Nâng cấp `SearchApprovedQaTool`:**
  - Tách từ khóa tiếng Việt trong `query` để tìm khớp linh hoạt hơn (thay vì chỉ `LIKE '%nguyên cụm%'`), ưu tiên khớp `category` + `keywords_json` + `customer_question`.
  - Tăng `usage_count` khi tra trúng để admin biết mẫu nào AI hay dùng nhất.

### 3.3. `SalesPlaybookSynthesizerService` (`app/Services/Learning/SalesPlaybookSynthesizerService.php`)
- **Skill đích:** mã cố định `omni_inbox.learned_sales_playbook` lưu trong bảng `ai_agent_skills` (`is_system = false`, `module_scope = 'omniinbox'`).
- **`previewSynthesis(?array $exampleIds = null)`:**
  - Chỉ chạy khi admin bấm nút **"Tổng hợp vào Skill"**.
  - Gom các `inbox_qa_examples` đã duyệt (`is_approved = true`), kết hợp với nội dung `omni_inbox.learned_sales_playbook` hiện có (nếu đã từng tổng hợp trước đó).
  - Gọi `CoreAi` (1 lần duy nhất, structured/markdown) với yêu cầu:
    - Chắt lọc thành **nguyên tắc & chiến thuật tư vấn gọn nhẹ (<= 1.200 từ Markdown)** chia theo nhóm tình huống.
    - **Chỉ học chiến thuật & nội dung nghiệp vụ**, KHÔNG áp đặt xưng hô/văn phong cá nhân (vì đã có `WritingStyle` giữ giọng chung).
    - Không chứa bất kỳ thông tin cá nhân/số liệu đơn hàng cụ thể nào.
  - Trả về bản nháp Markdown + diff/thống kê số mẫu mới sẽ được đánh dấu `is_included_in_skill = true` (chưa ghi đè DB cho tới khi admin bấm **Áp dụng**).
- **`publishPlaybook(string $instructionsMarkdown, array $includedExampleIds, ?User $user)`:**
  - Lưu/cập nhật `AiAgentSkill` (`code = 'omni_inbox.learned_sales_playbook'`, tăng `version`).
  - Tự động đảm bảo `omni_inbox.learned_sales_playbook` nằm trong `enabled_skills_json` của Agent `omni_inbox.sales_consultant`.
  - Cập nhật `is_included_in_skill = true`, `synthesized_at = now()` cho các mẫu QA đã đưa vào.

### 3.4. Controller & Routes (`/api/v1/admin/omni-inbox/training`)
Controller: `Modules/OmniInbox/app/Http/Controllers/InboxTrainingController.php`

| Method | Endpoint | Chức năng |
| :--- | :--- | :--- |
| `GET` | `/training/candidates` | Danh sách ứng viên từ tin sửa nháp (`was_ai_edited`) & hội thoại chốt đơn (`won`) |
| `POST` | `/training/preview-anonymize` | Chạy `PiiAnonymizerService` xem trước bản ẩn danh (từ `message_id` hoặc text nhập tay) |
| `GET` | `/training/qa-examples` | Danh sách kho QA mẫu (lọc theo `category`, `stage_key`, `is_approved`, `search`) |
| `POST` | `/training/qa-examples` | Tạo / duyệt lưu 1 mẫu QA sạch vào `inbox_qa_examples` |
| `PUT` | `/training/qa-examples/{qaExample}` | Sửa nội dung, phân loại hoặc bật/tắt `is_approved` |
| `DELETE` | `/training/qa-examples/{qaExample}` | Xóa mẫu QA |
| `GET` | `/training/playbook` | Xem nội dung Skill `omni_inbox.learned_sales_playbook` hiện tại + số mẫu mới chưa tổng hợp |
| `POST` | `/training/playbook/synthesize` | Chạy AI tổng hợp bản nháp Markdown mới từ các mẫu QA đã duyệt (chưa lưu) |
| `PUT` | `/training/playbook` | Lưu/xuất bản Skill thực chiến vào `ai_agent_skills` và gắn cho Agent tư vấn |

---

## 4. Thiết kế Giao diện Frontend (`Modules/OmniInbox/resources/js`)

Tuân thủ `FRONTEND_FOLDER_NAMING_STANDARD.md`:
1. **Menu Sidebar (`navigation.js`):** Thêm mục **"Dữ liệu học AI"** (`tabler-school`, route `admin-omni-inbox-training`) dưới nhóm `CHATBOT` (cạnh *Chat* và *Kênh kết nối*).
2. **Nút nhanh ngay trên khung Chat (`OmniChatMessageFeed.vue`):**
   - Trên mỗi tin nhắn do **Nhân viên** gửi (`sender_type = staff`), thêm nút nhỏ kín đáo **"Lưu làm mẫu học"** (`tabler-bookmark-plus`) → mở dialog xem trước bản đã ẩn danh PII và lưu thẳng vào `inbox_qa_examples` trong 2 giây.
3. **Trang quản lý mới (`pages/training/index.vue` → `views/OmniTrainingWorkspace.vue`):** gồm 3 tab rõ ràng:
   - **Tab 1 — Ứng viên từ Chat:** Liệt kê các câu nhân viên đã sửa nháp AI (hiển thị so sánh *AI viết gốc* vs *Nhân viên sửa*) và hội thoại chốt đơn `won` → bấm **Xem & Duyệt** để ẩn danh PII và lưu.
   - **Tab 2 — Kho QA đã duyệt (`inbox_qa_examples`):** Bảng quản lý/tìm kiếm/lọc theo nhóm tình huống, nút **Thêm mẫu thủ công**, bật/tắt duyệt nhanh, xem số lần AI đã tra trúng (`usage_count`).
   - **Tab 3 — Skill Tư vấn Thực chiến:** Hiển thị nội dung Markdown hiện tại của `omni_inbox.learned_sales_playbook`, badge báo *"Có N mẫu QA mới chưa tổng hợp"*, nút **"AI Tổng hợp vào Skill"**, khung chỉnh sửa Markdown và nút **"Áp dụng cho Agent"**.

---

## 5. Lộ trình Triển khai (4 Phases)

1. **Phase 1 — Database, Model & Bộ lọc Ẩn danh PII:**
   - Tạo migration `inbox_qa_examples` + Model `InboxQaExample` + `PiiAnonymizerService`.
   - Nâng cấp `SearchApprovedQaTool` (tìm kiếm đa từ khóa + ghi nhận `usage_count`).
   - Unit/Feature test cho `PiiAnonymizerService` và `SearchApprovedQaTool`.
2. **Phase 2 — API Kho QA, Ứng viên & Tổng hợp Skill Thực chiến:**
   - Xây dựng `ConversationLearningService`, `SalesPlaybookSynthesizerService`, `InboxTrainingController` & routes `/training/*`.
   - Feature test trọn luồng: trích ứng viên → ẩn danh PII → duyệt lưu → tổng hợp bản nháp Skill → xuất bản vào `ai_agent_skills` & gắn vào `SalesConsultantPreset` (không đụng `WritingStyle`).
3. **Phase 3 — Giao diện Quản lý & Nút Lưu nhanh trên Khung Chat:**
   - Tạo `pages/training/index.vue`, `OmniTrainingWorkspace.vue` (3 tab), dialog xem trước ẩn danh PII (`OmniQaApprovalDialog.vue`), nút **"Lưu làm mẫu học"** trên tin nhắn nhân viên trong Live Chat.
   - Thêm mục menu vào `navigation.js`, ESLint + `vite build`.
4. **Phase 4 — Kiểm thử End-to-End:**
   - Kiểm chứng Agent tư vấn gọi `omni_inbox.search_approved_qa` đọc đúng mẫu từ `inbox_qa_examples` và nạp cả 2 skill (`omni_inbox.sales_consultation` + `omni_inbox.learned_sales_playbook`) song song với `WritingStyle` cố định.
