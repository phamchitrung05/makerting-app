# Module Specification & Plan: OmniInbox (`Modules/OmniInbox`)

> **Cập nhật:** 05/12/2026  
> **Trạng thái:** Đặc tả kiến trúc & Kế hoạch triển khai (Chưa sinh code)  
> **Lưu ý phân quyền:** Trong các Phase dựng tính năng ban đầu, nhóm Admin API chỉ gắn `auth:sanctum` (chưa khóa `permission:*`). Toàn bộ khai báo `PermissionRegistry` sẽ được kích hoạt đồng bộ một lần ở giai đoạn hoàn thiện phân quyền toàn hệ thống.

## 1. Tổng quan Module (Overview)
- **Tên Module:** `OmniInbox` (Menu UI: **Hộp thư đa kênh**)
- **Namespace:** `Modules\OmniInbox`
- **Vị trí tầng:** Tầng 3 (Domain Deliverables & Application — cặp đối xứng 2 chiều với `SocialPublisher`)
- **Trách nhiệm chính:** Trung tâm tiếp nhận, điều phối và tương tác tin nhắn 2 chiều đa nền tảng (**Zalo OA OpenAPI v3**, **Facebook Messenger**, **Website Public Chat Widget**, và dễ mở rộng sang Telegram/Instagram/TikTok Chat). Cung cấp trang **Live Chat 3 cột** cho nhân viên trực tiếp tư vấn, kết hợp **AI Agent 24/7** (`AiAgentStudio`) dùng văn phong từ `WritingStyle`, thiết kế mẫu từ `VisualStyle`, báo giá từ `Product` và lên đơn nháp từ `Order`; đồng thời lưu toàn bộ hội thoại vào DB để tạo vòng lặp học lại văn phong & tình huống tư vấn.
- **Phụ thuộc vào các module:**
  - `Modules/Core`: `OAuthClientApp` (`oauth_client_apps`), `CredentialVault`, `AccountRateLimiter`, `SafeRemoteFetcherContract`, `BaseResponse`.
  - `Modules/Identity`: `ChannelGroup` (gắn tùy chọn theo thương hiệu/ngách), `User` (nhân viên trực chat).
  - `Modules/Media`: `MediaAsset` (lưu ảnh khách gửi & ảnh thiết kế gửi lại).
  - `Modules/Taxonomy`: `HasTaxonomy` (`scope = 'omni_inbox'` gắn nhãn hội thoại/khách).
  - `Modules/TaskCenter`: `TaskTrackerContract` & Adapters theo dõi tác vụ sinh ảnh/trích xuất dữ liệu học và cảnh báo hết hạn token / cần nhân viên can thiệp.
  - `Modules/AiAgentStudio`: chạy Agent tư vấn `omni_inbox.sales_consultant` trên nền `laravel/ai`.
  - `Modules/WritingStyle`: đọc `compiled_system_prompt` qua `WritingProfileSnapshotService`.
  - `Modules/VisualStyle`: đọc DNA & sinh ảnh concept/mockup qua `VisualStyleSnapshotService` + tool sinh ảnh.
- **Cung cấp / Mở cổng kết nối cho các module sau:**
  - `Modules/Product` (Tầng 3 — xây sau): cắm Tool `product.search`, `product.calculate_quote` vào Agent tư vấn để báo giá chính xác từ DB.
  - `Modules/Order` (Tầng 3 — xây sau): cắm Tool `order.create_draft` để chốt đơn nháp gắn ngược về cuộc hội thoại.
  - **Public Website:** nhúng nút Chat Widget qua `WebWidgetDriver` (Public API) dùng chung 100% lõi hội thoại, AI và Live Chat UI.

---

## 2. Cấu trúc File & Thư mục (Directory Structure)

Đồng nhất kiến trúc `Adapters/`, `Ai/`, `Register/` với `Modules/VisualStyle` và `Modules/WritingStyle`:

```text
Modules/OmniInbox/
├── app/
│   ├── Adapters/
│   │   ├── InboxDesignMockupTaskCenterAdapter.php   # Theo dõi job sinh ảnh mockup trong chat
│   │   └── InboxLearningExportTaskCenterAdapter.php # Theo dõi job ẩn danh & đẩy mẫu sang WritingStyle
│   ├── Ai/
│   │   ├── Presets/
│   │   │   └── SalesConsultantPreset.php            # System Agent: omni_inbox.sales_consultant
│   │   ├── Skills/
│   │   │   └── SalesConsultationSkill.php           # Kỹ năng khai thác nhu cầu, xử lý từ chối, chốt mẫu
│   │   └── Tools/
│   │       ├── GetConversationContextTool.php       # Đọc lịch sử tin nhắn & context_json (trang sản phẩm đang xem)
│   │       ├── SearchApprovedQaTool.php             # Tra cứu kho inbox_qa_examples (few-shot)
│   │       └── EscalateToStaffTool.php              # Gắn cờ needs_human_attention & cảnh báo nhân viên
│   ├── Contracts/
│   │   └── InboxChannelDriverContract.php           # Giao diện chuẩn cho mọi nền tảng chat
│   ├── Drivers/
│   │   ├── InboxDriverManager.php                   # Resolve driver theo InboxPlatform enum
│   │   ├── ZaloOaDriver.php                         # Phase 1: OAuth2 PKCE, Webhook, OpenAPI v3
│   │   ├── WebWidgetDriver.php                      # Phase 2/4: Chat Widget trên Website công khai
│   │   └── FacebookMessengerDriver.php              # Phase 4: Meta Graph API + Webhook
│   ├── DTOs/
│   │   ├── ChannelTokenDto.php
│   │   ├── InboundMessageDto.php
│   │   ├── OutboundMessageDto.php
│   │   └── ReplyWindowStatusDto.php
│   ├── Enums/
│   │   ├── ChannelAuthType.php                      # oauth | token | widget_key
│   │   ├── ChannelStatus.php                        # active | disconnected | token_expired | paused
│   │   ├── ConversationAiMode.php                   # ai_auto | ai_draft | human_takeover
│   │   ├── ConversationOutcome.php                  # unknown | won | lost
│   │   ├── ConversationStatus.php                   # open | pending | resolved | archived
│   │   ├── InboxPlatform.php                        # zalo_oa | facebook_messenger | web_widget
│   │   ├── MessageDeliveryStatus.php                # pending | sent | delivered | failed
│   │   ├── MessageDirection.php                     # inbound | outbound
│   │   ├── MessageSenderType.php                    # customer | staff | ai_auto | system
│   │   └── MessageType.php                          # text | image | file | template | sticker
│   ├── Events/
│   │   ├── InboundMessageReceived.php
│   │   ├── OutboundMessageSent.php
│   │   └── ConversationEscalated.php
│   ├── Http/
│   │   ├── Controllers/
│   │   │   ├── AiAssistController.php               # Tạo gợi ý AI, duyệt gửi nháp, gọi sinh ảnh VisualStyle
│   │   │   ├── ConversationController.php           # Live Chat: danh sách, chi tiết, gửi tin, đổi ai_mode
│   │   │   ├── InboxChannelController.php           # CRUD kênh + OAuth redirect/callback + test kết nối
│   │   │   ├── InboxTrainingController.php          # Duyệt QA mẫu, ẩn danh PII, xuất sang WritingStyle
│   │   │   ├── PublicWidgetController.php           # Public API cho nút Chat trên Website
│   │   │   └── WebhookController.php                # Public Webhook Receiver cho Zalo OA / Facebook
│   │   ├── Requests/
│   │   └── Resources/
│   ├── Jobs/
│   │   ├── ProcessInboundDebounceJob.php            # Queue: ai-agent (gom tin khách nhắn liên tiếp 3–5s)
│   │   ├── RefreshChannelTokensJob.php              # Scheduler: làm mới token OAuth trước hạn
│   │   └── SendOutboundMessageJob.php               # Queue: inbox-outbound (gửi tin có retry & rate limit)
│   ├── Models/
│   │   ├── InboxChannel.php
│   │   ├── InboxContact.php
│   │   ├── InboxConversation.php
│   │   ├── InboxMessage.php
│   │   └── InboxQaExample.php
│   ├── Providers/
│   │   ├── EventServiceProvider.php
│   │   ├── OmniInboxServiceProvider.php
│   │   └── RouteServiceProvider.php
│   ├── Register/
│   │   ├── RegisterAiStudio.php                     # Đăng ký Preset, Skill, Tools
│   │   ├── RegisterCore.php                         # Đăng ký Taxonomy scope (chờ gắn Permission sau)
│   │   └── RegisterTaskCenter.php                   # Đăng ký TaskCenter Adapters
│   └── Services/
│       ├── ChannelTokenService.php                  # Cache::lock() chống xung đột refresh_token single-use
│       ├── ConversationAiOrchestrator.php           # Gom ngữ cảnh + chạy Agent + xuất nháp hoặc gửi tự động
│       ├── ConversationLearningService.php          # Lọc lời Sale, ẩn danh PII (SĐT/STK/địa chỉ) -> WritingStyle
│       └── InboundMessageIngestService.php          # Lưu tin chuẩn hóa + idempotency + kích hoạt debounce
├── config/
│   └── config.php
├── database/
│   └── migrations/
│       ├── 2026_12_10_000001_create_inbox_channels_table.php
│       ├── 2026_12_10_000002_create_inbox_contacts_table.php
│       ├── 2026_12_10_000003_create_inbox_conversations_table.php
│       ├── 2026_12_10_000004_create_inbox_messages_table.php
│       └── 2026_12_10_000005_create_inbox_qa_examples_table.php
├── resources/
│   └── js/
│       ├── components/
│       │   ├── ConversationListPanel.vue            # Cột trái Live Chat
│       │   ├── ConversationThreadPanel.vue          # Cột giữa: tin nhắn + thẻ duyệt bản nháp AI
│       │   ├── ConversationContextPanel.vue         # Cột phải: CRM khách + AI Mode + VisualStyle/Draft Order
│       │   ├── ChannelConnectDialog.vue             # Dialog cấu hình Zalo OA / Facebook / Web Widget
│       │   └── TrainingExportDialog.vue             # Xem trước bản ẩn danh PII trước khi đẩy WritingStyle
│       ├── navigation.js
│       ├── pages/
│       │   ├── channels/index.vue
│       │   ├── conversations/index.vue
│       │   └── training/index.vue
│       ├── services/omniInboxApi.js
│       ├── stores/omniInbox.js
│       └── views/
│           ├── InboxChannelList.vue
│           ├── InboxLiveChat.vue
│           └── InboxTrainingCenter.vue
├── routes/
│   └── api.php
├── tests/
│   ├── Feature/
│   └── Unit/
└── module.json
```

---

## 3. Thiết kế Cơ sở dữ liệu (Database Schema)

### 3.1. Bảng `inbox_channels`
Quản lý từng kênh chat đang kết nối (1 Zalo OA, 1 Facebook Page, hoặc 1 Website Chat Widget).

| Cột | Kiểu | Nullable | Mô tả |
| :--- | :--- | :--- | :--- |
| `id` | `bigIncrements` | No | Khóa chính |
| `code` | `string(64)` | No | Mã định danh URL-safe duy nhất (dùng cho Webhook URL & Widget Key), `unique` |
| `platform` | `string(32)` | No | Enum `InboxPlatform`: `zalo_oa`, `facebook_messenger`, `web_widget` |
| `auth_type` | `string(24)` | No | Enum `ChannelAuthType`: `oauth`, `token`, `widget_key` |
| `oauth_client_app_id` | `foreignId` | **Yes** | FK `oauth_client_apps.id` (`nullOnDelete`) — `null` đối với `web_widget` hoặc bot token |
| `channel_group_id` | `foreignId` | Yes | FK `channel_groups.id` (`nullOnDelete`) |
| `external_channel_id` | `string(120)` | Yes | Zalo OA ID / Facebook Page ID / Domain định danh |
| `name` | `string(160)` | No | Tên hiển thị kênh (vd: *"Zalo OA Xưởng In ABC"*, *"Chat Website Chính"*) |
| `avatar_url` | `text` | Yes | Ảnh đại diện kênh |
| `credentials_encrypted` | `text` | Yes | JSON mã hóa qua `CredentialVault` (`access_token`, `refresh_token`, `webhook_secret`, `oa_secret_key`) |
| `token_expires_at` | `timestamp` | Yes | Hạn hết của `access_token` (Zalo ~25h) |
| `refresh_token_expires_at` | `timestamp` | Yes | Hạn hết của `refresh_token` (Zalo ~3 tháng) |
| `default_ai_mode` | `string(24)` | No | Mặc định `ai_draft` (`ai_auto` \| `ai_draft` \| `human_takeover`) |
| `default_writing_profile_id` | `unsignedBigInteger` | Yes | Hồ sơ `WritingProfile` mặc định của kênh (kế thừa từ `ChannelGroup` nếu null) |
| `default_visual_style_id` | `unsignedBigInteger` | Yes | Hồ sơ `VisualStyle` mặc định khi tạo mockup cho khách |
| `settings_json` | `json` | Yes | `debounce_seconds` (mặc định 4), `human_pause_minutes` (mặc định 30), `allowed_domains` (cho `web_widget`), `working_hours`, `auto_reply_outside_free_window` (false) |
| `status` | `string(24)` | No | `active`, `disconnected`, `token_expired`, `paused` |
| `last_webhook_at` | `timestamp` | Yes | Thời điểm nhận webhook gần nhất |
| `created_by` / `updated_by` | `unsignedBigInteger` | Yes | User tạo / cập nhật |
| `timestamps` / `softDeletes` | — | — | Chuẩn hệ thống |

- **Indexes:** `unique(platform, external_channel_id)` (khi không null), `index(platform, status)`, `index(channel_group_id)`.

### 3.2. Bảng `inbox_contacts`
Hồ sơ khách hàng nhắn tin từ từng kênh (Zalo User, Facebook PSID, hoặc khách vãng lai Website).

| Cột | Kiểu | Nullable | Mô tả |
| :--- | :--- | :--- | :--- |
| `id` | `bigIncrements` | No | Khóa chính |
| `inbox_channel_id` | `foreignId` | No | FK `inbox_channels.id` (`cascadeOnDelete`) |
| `platform` | `string(32)` | No | Sao lưu nền tảng để lọc nhanh |
| `external_user_id` | `string(160)` | No | Zalo `user_id` / Facebook `psid` / Website `visitor_token` |
| `display_name` | `string(160)` | Yes | Tên hiển thị khách |
| `avatar_url` | `text` | Yes | Ảnh đại diện |
| `phone` | `string(32)` | Yes | SĐT khách cung cấp (trích xuất hoặc nhân viên điền) |
| `email` | `string(160)` | Yes | Email khách (nếu có) |
| `address` | `text` | Yes | Địa chỉ giao hàng |
| `profile_meta_json` | `json` | Yes | Metadata gốc từ nền tảng / trình duyệt |
| `notes` | `text` | Yes | Ghi chú nội bộ của nhân viên CSKH |
| `last_seen_at` | `timestamp` | Yes | Lần tương tác gần nhất |
| `timestamps` | — | — | Chuẩn hệ thống |

- **Indexes:** `unique(inbox_channel_id, external_user_id)`, `index(phone)`.

### 3.3. Bảng `inbox_conversations`
Đại diện 1 luồng trò chuyện giữa 1 kênh và 1 khách hàng (có dùng trait `HasTaxonomy` với `scope = 'omni_inbox'`).

| Cột | Kiểu | Nullable | Mô tả |
| :--- | :--- | :--- | :--- |
| `id` | `bigIncrements` | No | Khóa chính |
| `inbox_channel_id` | `foreignId` | No | FK `inbox_channels.id` (`cascadeOnDelete`) |
| `inbox_contact_id` | `foreignId` | No | FK `inbox_contacts.id` (`cascadeOnDelete`) |
| `status` | `string(24)` | No | `open`, `pending`, `resolved`, `archived` |
| `ai_mode` | `string(24)` | No | `ai_auto`, `ai_draft`, `human_takeover` |
| `ai_paused_until` | `timestamp` | Yes | Tạm dừng AI tự động khi nhân viên vừa trả lời thủ công |
| `writing_profile_id` | `unsignedBigInteger` | Yes | Ghi đè `WritingProfile` riêng cho phiên này (nếu có) |
| `visual_style_id` | `unsignedBigInteger` | Yes | Ghi đè `VisualStyle` riêng cho phiên này (nếu có) |
| `assigned_user_id` | `unsignedBigInteger` | Yes | Nhân viên đang phụ trách |
| `unread_count` | `unsignedInteger` | No | Số tin khách chưa đọc (mặc định `0`) |
| `needs_human_attention` | `boolean` | No | Cờ AI báo cần người thật can thiệp (mặc định `false`) |
| `escalation_reason` | `string(255)` | Yes | Lý do cần nhân viên (khiếu nại, đơn lớn, hỏi ngoài bảng giá...) |
| `debounce_token` | `string(64)` | Yes | Token chống chạy trùng AI khi khách gửi nhiều tin liên tiếp |
| `last_message_preview` | `string(300)` | Yes | Tóm tắt tin cuối hiển thị cột trái |
| `last_message_at` | `timestamp` | Yes | Thời điểm tin nhắn cuối (cả 2 chiều) |
| `last_customer_message_at` | `timestamp` | Yes | Thời điểm khách nhắn cuối — **căn cứ tính cửa sổ 48h Zalo / 24h Facebook** |
| `pending_ai_draft_text` | `text` | Yes | Câu trả lời nháp AI vừa soạn chờ nhân viên duyệt |
| `pending_ai_draft_meta_json` | `json` | Yes | Kèm ảnh mockup `media_asset_ids`, bảng báo giá nháp, `ai_execution_id`, `draft_order_id` |
| `context_json` | `json` | Yes | Ngữ cảnh nguồn mở chat: `page_url`, `product_id`, `utm_source` (Website Widget) hoặc `ad_id`, `ref_param` (Zalo/FB) |
| `outcome` | `string(24)` | No | `unknown`, `won` (chốt đơn), `lost` — dùng lọc hội thoại chất lượng để học lại |
| `timestamps` | — | — | Chuẩn hệ thống |

- **Indexes:** `unique(inbox_channel_id, inbox_contact_id)`, `index(status, last_message_at)`, `index(needs_human_attention, status)`, `index(assigned_user_id)`.

### 3.4. Bảng `inbox_messages`
Lưu toàn bộ tin nhắn 2 chiều và dấu vết so sánh giữa gợi ý AI với câu nhân viên thực gửi.

| Cột | Kiểu | Nullable | Mô tả |
| :--- | :--- | :--- | :--- |
| `id` | `bigIncrements` | No | Khóa chính |
| `conversation_id` | `foreignId` | No | FK `inbox_conversations.id` (`cascadeOnDelete`) |
| `direction` | `string(16)` | No | `inbound` \| `outbound` |
| `sender_type` | `string(16)` | No | `customer`, `staff`, `ai_auto`, `system` |
| `sender_user_id` | `unsignedBigInteger` | Yes | ID nhân viên nếu `sender_type = staff` |
| `external_message_id` | `string(160)` | Yes | ID tin nhắn từ Zalo/FB — chống trùng khi webhook retry |
| `message_type` | `string(24)` | No | `text`, `image`, `file`, `template`, `sticker` |
| `content` | `text` | Yes | Nội dung văn bản thực tế gửi/nhận |
| `attachments_json` | `json` | Yes | Danh sách `[{ media_asset_id, url, mime, name }]` |
| `ai_suggested_content` | `text` | Yes | Nội dung gốc AI gợi ý (nếu tin này xuất phát từ bản nháp AI) |
| `was_ai_edited` | `boolean` | No | `true` nếu nhân viên có chỉnh sửa lại bản nháp AI trước khi gửi |
| `ai_execution_id` | `uuid` | Yes | Liên kết tới `ai_agent_executions.id` để truy vết tool & chi phí |
| `delivery_status` | `string(24)` | No | `pending`, `sent`, `delivered`, `failed` |
| `error_code` / `error_message` | `string` / `text` | Yes | Mã lỗi & chi tiết nếu gửi thất bại |
| `platform_payload_json` | `json` | Yes | Payload rút gọn từ nền tảng phục vụ debug |
| `sent_at` | `timestamp` | Yes | Thời điểm gửi/nhận thực tế |
| `timestamps` | — | — | Chuẩn hệ thống |

- **Indexes:** `unique(conversation_id, external_message_id)` (khi `external_message_id` khác null), `index(conversation_id, id)`, `index(sender_type, was_ai_edited)`.

### 3.5. Bảng `inbox_qa_examples`
Kho cặp tình huống tư vấn chuẩn đã duyệt & đã ẩn danh PII để Agent tra cứu và đẩy sang `WritingStyle`.

| Cột | Kiểu | Nullable | Mô tả |
| :--- | :--- | :--- | :--- |
| `id` | `bigIncrements` | No | Khóa chính |
| `inbox_channel_id` | `foreignId` | Yes | FK `inbox_channels.id` (`nullOnDelete` — null = áp dụng chung) |
| `source_conversation_id` | `unsignedBigInteger` | Yes | Hội thoại nguồn đã trích xuất |
| `intent_tag` | `string(80)` | Yes | Nhóm tình huống (`bao_gia`, `che_dat`, `tu_van_chat_lieu`, `chot_mau`...) |
| `customer_question` | `text` | No | Câu hỏi / tình huống khách đã ẩn danh PII |
| `approved_reply` | `text` | No | Câu trả lời mẫu chuẩn từ nhân viên/chủ shop |
| `is_active` | `boolean` | No | Bật/tắt đưa vào ngữ cảnh tra cứu của Agent |
| `exported_to_writing_profile_id` | `unsignedBigInteger` | Yes | Đánh dấu đã từng đẩy vào `WritingProfile` nào |
| `created_by` | `unsignedBigInteger` | Yes | Người duyệt mẫu |
| `timestamps` | — | — | Chuẩn hệ thống |

---

## 4. Hợp đồng Giao tiếp (Contracts & DTOs)

### 4.1. Driver đa nền tảng (`InboxChannelDriverContract` & `OAuthCapableDriverContract`)
- `InboxChannelDriverContract` chuẩn hóa luồng nhắn tin 2 chiều (`verifyWebhook`, `parseWebhook`, `checkReplyWindow`, `send`).
- Các nền tảng có OAuth (Facebook Meta Login, Zalo OA) implement thêm `OAuthCapableDriverContract` (`buildOAuthRedirectUrl`, `exchangeOAuthCode`, `refreshToken`) để không ép buộc các nền tảng dùng token/widget tĩnh như `WebWidgetDriver` hay cấu hình nhanh `Page Access Token`.

```php
namespace Modules\OmniInbox\Contracts;

use Illuminate\Http\Request;
use Modules\OmniInbox\DTOs\InboundMessageDto;
use Modules\OmniInbox\DTOs\OutboundMessageDto;
use Modules\OmniInbox\DTOs\ReplyWindowStatusDto;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;

interface InboxChannelDriverContract
{
    public function platform(): string;

    public function verifyWebhook(InboxChannel $channel, Request $request): bool;

    /** @return list<InboundMessageDto> */
    public function parseWebhook(InboxChannel $channel, Request $request): array;

    public function checkReplyWindow(InboxChannel $channel, InboxConversation $conversation): ReplyWindowStatusDto;

    /** @return array{external_message_id: ?string, delivery_status: string, raw: array<string, mixed>} */
    public function send(InboxChannel $channel, InboxConversation $conversation, OutboundMessageDto $message): array;
}
```

### 4.2. Cổng mở rộng cho `Product`, `VisualStyle`, `Order` (Không phụ thuộc cứng)
- Agent `omni_inbox.sales_consultant` đọc danh sách tool đã đăng ký trong `AgentToolRegistryContract` của `AiAgentStudio`:
  - **Có sẵn ngay từ Phase 2:** `writing_style.get_dna` (hoặc tiêm `WritingProfileSnapshotService::compilePrompt`), `visual_style.list_active`, `visual_style.get_dna`, `media.generate_image`, `omni_inbox.get_conversation_context`, `omni_inbox.search_approved_qa`, `omni_inbox.escalate_to_staff`.
  - **Tự động cắm thêm ở Phase 3 khi có module mới:** `product.search`, `product.calculate_quote`, `order.create_draft`, và tool mở rộng thiết kế sản phẩm của `VisualStyle`.

---

## 5. Các Luồng Xử Lý Chính (Business Flows)

### 5.1. Nhận tin nhắn Webhook & Debounce 3–5s + AI 24/7

```mermaid
sequenceDiagram
    autonumber
    actor Customer as Khách hàng (Zalo OA / FB / Web)
    participant Webhook as WebhookController / PublicWidgetController
    participant Ingest as InboundMessageIngestService
    participant DB as OmniInbox DB
    participant Queue as Queue (ai-agent)
    participant Orch as ConversationAiOrchestrator
    participant Agent as AiAgentStudio (SalesConsultant)
    participant OutJob as SendOutboundMessageJob

    Customer->>Webhook: Gửi 1..N tin nhắn liên tiếp
    Webhook->>Webhook: Verify chữ ký (X-ZEvent-Signature / Origin)
    Webhook->>Ingest: ingest(channel, InboundMessageDto)
    Ingest->>DB: Upsert Contact + Conversation + Insert Message (Check external_message_id)
    Ingest->>DB: Cập nhật debounce_token & last_customer_message_at
    Ingest->>Queue: Dispatch ProcessInboundDebounceJob (delay 4s)
    Webhook-->>Customer: 200 OK (ngay dưới 2 giây)

    Note over Queue: Sau 4 giây không có tin mới từ khách
    Queue->>Orch: handle(conversationId, debounceToken)
    Orch->>DB: Kiểm tra debounce_token khớp + ai_mode != human_takeover + ai_paused_until
    Orch->>Agent: Chạy Agent kèm lịch sử chat + context_json + WritingProfile + Tools
    Agent-->>Orch: Reply text + ảnh mockup (nếu có) + metadata báo giá/đơn nháp

    alt Chế độ ai_draft
        Orch->>DB: Lưu vào pending_ai_draft_text & pending_ai_draft_meta_json
    else Chế độ ai_auto & trong cửa sổ miễn phí (48h Zalo / 24h FB)
        Orch->>DB: Lưu InboxMessage (sender_type=ai_auto, status=pending)
        Orch->>OutJob: Dispatch SendOutboundMessageJob
        OutJob-->>Customer: Gửi text/ảnh qua ZaloOaDriver / FacebookDriver / WebWidgetDriver
    end
```

### 5.2. Nhân viên Live Chat, Duyệt nháp AI & Tự động tiếp quản (`Human Takeover`)
1. Khi nhân viên mở màn hình Live Chat (`pages/conversations/index.vue`), Frontend poll danh sách hội thoại và luồng tin đang mở mỗi 3–5 giây (có thể nâng lên Laravel Reverb WebSocket sau này mà không đổi DB/Service).
2. Nếu cuộc hội thoại đang có `pending_ai_draft_text`:
   - Bấm **Duyệt gửi**: tạo `InboxMessage` (`sender_type = staff`, `ai_suggested_content = draft`, `was_ai_edited = false`), xóa nháp và đẩy `SendOutboundMessageJob`.
   - Bấm **Sửa rồi gửi**: nhân viên chỉnh câu chữ rồi gửi → lưu `was_ai_edited = true` kèm cả `ai_suggested_content` và `content` cuối để phục vụ học lại.
3. Khi nhân viên gõ tin nhắn thủ công trong hội thoại đang bật `ai_auto`:
   - Hệ thống tự đặt `ai_paused_until = now()->addMinutes($channel->humanPauseMinutes())` (mặc định 30 phút) để AI tạm nhường hoàn toàn cho người thật; nhân viên có nút **"Bật lại AI ngay"** bất cứ lúc nào.

### 5.3. Quản lý OAuth Token an toàn (`ChannelTokenService`)
- Đặc thù của **Zalo OA OAuth v4**: `access_token` sống **25 giờ**, `refresh_token` sống **3 tháng** nhưng là **single-use** (gọi refresh một lần là token cũ lập tức hết hiệu lực).
- `ChannelTokenService::ensureValidAccessToken(InboxChannel $channel)` luôn bọc trong `Cache::lock("omni-inbox:token:{$channel->id}", 30)` + đọc lại bản ghi mới nhất từ DB bên trong lock trước khi gọi API refresh → triệt tiêu hoàn toàn race condition giữa nhiều worker queue.
- Lệnh Scheduler `RefreshChannelTokensJob` chạy mỗi giờ tự làm mới mọi kênh còn dưới 3 giờ là hết hạn; nếu refresh thất bại sẽ đổi `status = token_expired` và phát cảnh báo lên `TaskCenter`.

### 5.4. Nút Chat trên Website công khai (`WebWidgetDriver`)
- Admin tạo 1 kênh mới trên trang `channels/index.vue` với `platform = web_widget`, `auth_type = widget_key`, nhập danh sách `allowed_domains` (vd: `shopcuaban.vn`).
- Website nhúng script/nút chat gửi request tới Public Widget API kèm `X-Widget-Visitor-Token` và `context_json` (`page_url`, `product_id`, `utm_source`).
- Mọi tin nhắn vào ra đi qua **chung `InboundMessageIngestService` và `ConversationAiOrchestrator`**, không giới hạn cửa sổ 24h/48h, không cần gọi HTTP ra nền tảng ngoài.

### 5.5. Vòng lặp học lại từ lịch sử DB (`ConversationLearningService`)
- Nhân viên đánh dấu hội thoại `outcome = won` (chốt đơn thành công) hoặc chọn trực tiếp tin nhắn trả lời mẫu hay.
- `ConversationLearningService` thực hiện:
  1. Tách riêng tin nhắn `sender_type = staff` (và cặp câu hỏi khách → câu trả lời nhân viên đã sửa).
  2. Chạy bộ lọc **ẩn danh PII** (thay SĐT, số tài khoản, địa chỉ nhà, tên riêng khách bằng placeholder `[SĐT]`, `[ĐỊA CHỈ]`, `[KHÁCH]`).
  3. Cho phép admin xem trước rồi lưu vào `inbox_qa_examples` (để Agent tra cứu ngay) hoặc xuất trực tiếp thành bài mẫu nạp vào `WritingStyle` để tinh chỉnh `WritingProfile`.

---

## 6. Danh Sách API Endpoints

> **Ghi chú:** Các route Admin tạm dùng middleware `auth:sanctum`. Cột *Phân quyền dự kiến* để sẵn cho đợt phân quyền tổng toàn hệ thống sau khi hoàn thiện các module.

### 6.1. Public Webhooks & Website Widget (Không cần đăng nhập Admin)

| Phương thức | Đường dẫn API | Chức năng | Cơ chế bảo mật |
| :--- | :--- | :--- | :--- |
| `GET` / `POST` | `/api/v1/webhooks/omni-inbox/{platform}/{channelCode}` | Xác minh Webhook (Meta challenge) & nhận sự kiện tin nhắn Zalo OA / Facebook | Verify chữ ký (`X-ZEvent-Signature` / `X-Hub-Signature-256`) |
| `POST` | `/api/v1/public/omni-inbox/widget/{channelCode}/session` | Khởi tạo/nạp phiên khách chat trên Website kèm `context_json` | Kiểm tra `Origin` theo `allowed_domains` + Rate limit |
| `GET` | `/api/v1/public/omni-inbox/widget/{channelCode}/messages` | Widget poll danh sách tin nhắn của phiên khách | `X-Widget-Visitor-Token` + Rate limit |
| `POST` | `/api/v1/public/omni-inbox/widget/{channelCode}/messages` | Khách gửi tin nhắn/ảnh từ Website Widget | `X-Widget-Visitor-Token` + Rate limit |

### 6.2. Admin API (`/api/v1/admin/omni-inbox`, middleware `auth:sanctum`)

| Phương thức | Đường dẫn API | Chức năng | Phân quyền dự kiến (gắn sau) |
| :--- | :--- | :--- | :--- |
| `GET` | `/options` | Trả enum platforms, statuses, AI modes, danh sách `WritingProfile` & `VisualStyle` | `omni_inbox.view` |
| `GET` / `POST` | `/channels` | Danh sách & tạo kênh chat (Zalo OA, Facebook, Web Widget) | `omni_inbox.channel.manage` |
| `GET` / `PUT` / `DELETE` | `/channels/{channel}` | Xem, cập nhật cấu hình AI/debounce/domain, xóa mềm kênh | `omni_inbox.channel.manage` |
| `POST` | `/channels/{channel}/oauth/redirect` | Sinh URL OAuth 2.0 (PKCE cho Zalo OA / Meta OAuth) | `omni_inbox.channel.manage` |
| `GET` | `/channels/oauth/{platform}/callback` | Callback nhận `authorization_code` và lưu cặp token mã hóa | `omni_inbox.channel.manage` |
| `POST` | `/channels/{channel}/refresh-token` | Làm mới token thủ công & kiểm tra trạng thái kết nối | `omni_inbox.channel.manage` |
| `GET` | `/conversations` | Danh sách hội thoại (lọc theo kênh, trạng thái, chưa đọc, cần nhân viên, tìm tên/SĐT) | `omni_inbox.view` |
| `GET` | `/conversations/{conversation}` | Chi tiết hội thoại, thông tin khách, danh sách tin nhắn & bản nháp AI | `omni_inbox.view` |
| `PATCH` | `/conversations/{conversation}` | Đổi `status`, `ai_mode`, `assigned_user_id`, `outcome`, gỡ tạm dừng AI, cập nhật thông tin CRM khách | `omni_inbox.reply` |
| `POST` | `/conversations/{conversation}/messages` | Nhân viên gửi tin nhắn text/ảnh (tự kích hoạt `ai_paused_until`) | `omni_inbox.reply` |
| `POST` | `/conversations/{conversation}/ai/suggest` | Yêu cầu AI soạn lại câu trả lời nháp / báo giá ngay | `omni_inbox.reply` |
| `POST` | `/conversations/{conversation}/ai/approve-draft` | Duyệt gửi bản nháp AI (có thể kèm nội dung nhân viên đã chỉnh) | `omni_inbox.reply` |
| `POST` | `/conversations/{conversation}/ai/generate-mockup` | Kích hoạt tạo ảnh thiết kế từ `VisualStyle` gắn vào phiên chat (202 + TaskCenter) | `omni_inbox.reply` |
| `GET` / `POST` / `PUT` / `DELETE` | `/training/qa-examples` | Quản lý kho cặp QA mẫu đã duyệt | `omni_inbox.training.manage` |
| `POST` | `/training/preview-anonymize` | Xem trước đoạn hội thoại sau khi lọc lời Sale & ẩn danh PII | `omni_inbox.training.manage` |
| `POST` | `/training/export-writing-style` | Đẩy mẫu hội thoại sạch sang tạo/cập nhật `WritingProfile` | `omni_inbox.training.manage` |

---

## 7. Giao diện Frontend (Vue 3 / Vuexy)

Đăng ký nhóm menu trong `Modules/OmniInbox/resources/js/navigation.js` dưới mục `MODULE` (sau `VisualStyle`):
1. **Hộp thư trực tuyến (`pages/conversations/index.vue`):**
   - Bố cục 3 cột chuẩn ứng dụng chat: Danh sách hội thoại (kèm badge nền tảng Zalo / FB / Web, chấm chưa đọc, cờ *Cần người hỗ trợ*) | Khung chat & Thẻ xem trước **Bản nháp AI** (nút *Duyệt gửi* / *Chỉnh sửa* / *Tạo lại*) | Cột phải hiển thị thông tin khách, nguồn trang `context_json`, công tắc `AI Tự động / Nháp / Thủ công`, chọn `WritingProfile` / `VisualStyle` và khu vực Draft Order.
2. **Kênh kết nối (`pages/channels/index.vue`):**
   - Quản lý từng Zalo OA, Facebook Page, Website Chat Widget: nút kết nối OAuth 1 click, hiển thị hạn Token (Xanh / Cam / Đỏ), nút copy Webhook URL hoặc mã nhúng Website Widget, cấu hình `debounce_seconds` và `default_ai_mode`.
3. **Dữ liệu học AI (`pages/training/index.vue` — Phase 3):**
   - Danh sách các hội thoại `outcome = won` hoặc tin nhắn nhân viên có sửa bản nháp AI (`was_ai_edited = true`), công cụ ẩn danh PII trực quan và nút đẩy sang `WritingStyle` / lưu vào kho `inbox_qa_examples`.

---

## 8. Sự kiện & Lắng nghe (Events & Listeners)

- **Events phát ra:**
  - `InboundMessageReceived`: phát khi lưu xong tin khách mới (dùng để mở rộng WebSocket broadcast sau này hoặc bắn thông báo).
  - `OutboundMessageSent`: phát khi gửi thành công ra nền tảng đích.
  - `ConversationEscalated`: phát khi AI gọi `EscalateToStaffTool` → ghi cảnh báo vào `TaskCenter` (và Telegram alert nếu đã bật).
- **Lắng nghe (tùy chọn mở rộng):**
  - Sự kiện tạo/cập nhật đơn hàng từ module `Order` (Phase 3) để tự động gắn trạng thái `outcome = won` và gửi thông báo xác nhận đơn về đúng hội thoại của khách.

---

## 9. Kế hoạch Triển khai theo 4 Phase (Implementation Plan)

### Phase 1 — Nền tảng `OmniInbox`, `FacebookMessengerDriver` & Live Chat Thủ công
- **Mục tiêu:** Nhận và trả lời tin nhắn Facebook Fanpage Messenger thật ngay trên giao diện Admin của `makerting-app`, lưu toàn bộ lịch sử vào DB (sẵn sàng cắm `ZaloOaDriver` ngay khi Zalo OA được duyệt).
- **Công việc:**
  1. Khởi tạo cấu trúc module `Modules/OmniInbox`, `module.json`, `composer.json`, ServiceProvider, `RegisterCore`, bật trong `modules_statuses.json`.
  2. Viết 4 migration cốt lõi (`inbox_channels`, `inbox_contacts`, `inbox_conversations`, `inbox_messages`) và Models + Enums + DTOs.
  3. Xây dựng `InboxChannelDriverContract`, `OAuthCapableDriverContract`, `InboxDriverManager`, `ChannelTokenService` (`Cache::lock`) và **`FacebookMessengerDriver`** (verify challenge & `X-Hub-Signature-256`, parse text/image/attachments, gửi text/ảnh qua Graph API, check cửa sổ 24h).
  4. Xây dựng `InboundMessageIngestService`, `SendOutboundMessageJob` và API CRUD Kênh (nhập nhanh `Page Access Token` / `App Secret` / `Verify Token`) + Webhook + Live Chat.
  5. Xây dựng Frontend `pages/channels/index.vue` và `pages/conversations/index.vue` (Live Chat 3 cột + polling 4s).
  6. Viết Feature tests cho Webhook challenge/signature, idempotency, và luồng gửi/nhận tin giả lập (`Http::fake`).
- **Tiêu chí hoàn thành:** Khách/Tester nhắn vào Fanpage → hiện ngay trên trang Live Chat Admin → nhân viên trả lời text/ảnh → nhận được trên Messenger, mọi tin lưu sạch trong DB.

### Phase 2 — Bật `ZaloOaDriver` + Bộ não AI Tư vấn 24/7 (`AiAgentStudio` + `WritingStyle` + `VisualStyle`)
- **Mục tiêu:** AI tự động gom tin nhắn, trả lời theo giọng `WritingStyle`, sinh ảnh mockup theo `VisualStyle`, hỗ trợ đầy đủ 3 chế độ `ai_draft` / `ai_auto` / `human_takeover`.
- **Công việc:**
  1. Xây dựng `ProcessInboundDebounceJob` (delay 3–5s chống trả lời rời rạc) và `ConversationAiOrchestrator`.
  2. Đăng ký `SalesConsultantPreset` (`omni_inbox.sales_consultant`), `SalesConsultationSkill`, và 3 tool nội bộ (`GetConversationContextTool`, `SearchApprovedQaTool`, `EscalateToStaffTool`) qua `RegisterAiStudio`.
  3. Nối `WritingProfileSnapshotService` (áp giọng tư vấn) và `VisualStyleSnapshotService` + `media.generate_image` (tạo ảnh mockup gửi khách, theo dõi tiến trình qua `TaskCenter`).
  4. Hoàn thiện UI thẻ **Bản nháp AI** (Duyệt gửi / Sửa rồi gửi / Tạo lại) và cơ chế tự động tạm dừng AI khi nhân viên gõ tin.
  5. Viết test giả lập Agent end-to-end cho cả `ai_draft`, `ai_auto`, debounce và `human_takeover`.

### Phase 3 — Cắm Tool `Product` (Báo giá) + `Order` (Lên đơn) & Vòng học lại
- **Mục tiêu:** Khép kín luồng *Tư vấn → Thiết kế → Báo giá chuẩn → Tạo Draft Order → Học cải thiện liên tục*.
- **Công việc:**
  1. Bổ sung migration `inbox_qa_examples` và `ConversationLearningService` (lọc lời Sale, ẩn danh PII, xuất sang `WritingStyle`).
  2. Nối Tool tra giá chuẩn từ module `Product` và Tool tạo Draft Order từ module `Order` vào `SalesConsultantPreset`.
  3. Xây dựng UI `pages/training/index.vue` và khung xem Báo giá / Draft Order ở cột phải Live Chat.

### Phase 4 — Mở rộng `WebWidgetDriver` (Website Chat), `FacebookMessengerDriver` & Phân quyền tổng
- **Mục tiêu:** Kế thừa nguyên lõi đã chạy ổn định để mở thêm nút Inbox trên Website công khai và Facebook Fanpage Messenger.
- **Công việc:**
  1. Cài đặt **`WebWidgetDriver`** + `PublicWidgetController` (đọc `context_json` trang sản phẩm đang xem, check `allowed_domains`) + script/component bong bóng chat cho website public.
  2. Cài đặt **`FacebookMessengerDriver`** (verify `X-Hub-Signature-256`, Graph API Send, cửa sổ 24h).
  3. Nâng cấp realtime qua Laravel Reverb (nếu lượng nhân viên trực đồng thời tăng cao) và kích hoạt bộ quyền `PermissionRegistry` đồng bộ toàn hệ thống.

---

## 10. Hướng Dẫn Kiểm Thử & Vận Hành Queue (Khi triển khai)

- **Chạy test module:**
  ```bash
  php artisan test Modules/OmniInbox
  ```
- **Chạy Queue Worker đầy đủ trên VPS 24/7:**
  ```bash
  php artisan queue:work --queue=inbox-outbound,ai-agent,ai-media,default --tries=3 --timeout=300
  ```
- **Chạy Scheduler (tự động làm mới token Zalo OA trước hạn 25h):**
  ```bash
  php artisan schedule:work
  ```
