# PLAN: Tích Hợp Luồng Zalo Cá Nhân & Trợ Lý AI Nhóm 3 Bên (`zca-js` + `Modules/OmniInbox`)

- **Module phạm vi:** `Modules/OmniInbox` + Node.js Sidecar `services/zca-bridge`
- **Trạng thái:** Đã hoàn tất code M1 + M2 + M3 và cấu hình M4 (sẵn sàng chạy thực tế & test nhóm 3 bên)
- **Ngày lập:** 2026-12-10
- **Tài liệu liên quan:**
  - `docs/architecture/BACKEND_FOLDER_NAMING_STANDARD.md`
  - `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`
  - `docs/omni-inbox/PLAN-ai-assistant.md`
  - `https://tdung.gitbook.io/zca-js`

---

## 1. Mục tiêu & Bài toán Nghiệp vụ

Bổ sung nền tảng **`zalo_personal` (Zalo Cá nhân)** chạy song song với `facebook_messenger` và `zalo_oa` trong `Modules/OmniInbox`, đáp ứng đồng thời **2 kịch bản sử dụng**:

1. **Trợ lý AI trong Nhóm 3 bên (`ThreadType.Group`):**
   - Nhóm gồm: **Chủ shop (nick Zalo chính)** + **Trợ lý AI (nick Zalo phụ chạy `zca-js`)** + **Khách hàng**.
   - Khi **Chủ shop đang online và nhắn vào nhóm**: Trợ lý AI **tự động im lặng nhường lời** trong `owner_pause_minutes` phút (mặc định 20 phút), nhưng vẫn chạy ngầm chế độ `analysisOnly: true` để cập nhật Tóm tắt, Bộ sườn 3 chặng và bóc thông tin CRM.
   - Khi **Chủ shop bận / không phản hồi** sau `group_grace_seconds` giây (mặc định 35 giây): Trợ lý AI tự động đọc toàn bộ bối cảnh nhóm (kể cả giá/cam kết chủ shop đã chốt trước đó) và trả lời thay cho khách hàng.
2. **Chat 1-1 trực tiếp (`ThreadType.User`):**
   - Khách nhắn trực tiếp vào nick Zalo phụ CSKH → vận hành giống hoàn toàn luồng 1-1 của `zalo_oa` / `facebook_messenger`, hỗ trợ gộp hội thoại đa kênh theo `phone_normalized` (`0909111222`).

> **Lợi ích an toàn cốt lõi:** Nick Zalo chính của chủ shop **không bao giờ** chạy bot; chỉ nick phụ đóng vai *Trợ lý CSKH* mới đăng nhập qua `zca-js`.

---

## 2. Đối chiếu Kiến trúc: `zalo_oa` hiện tại vs `zalo_personal` mới

Khoảng **70–75% hạ tầng `Modules/OmniInbox` được tái sử dụng nguyên vẹn** (`InboundMessageIngestService`, `ScheduleInboundAiDebounce`, `ConversationAiOrchestrator`, `ConversationGroupingService`, `ContactPhoneNormalizerService`, Reverb Real-time, Live Chat UI 3 cột).

| Hạng mục | `zalo_oa` hiện tại (`ZaloOaDriver`) | `zalo_personal` mới (`ZaloPersonalDriver`) |
| :--- | :--- | :--- |
| **Giao tiếp nhận tin** | Zalo đẩy Webhook HTTP trực tiếp vào `WebhookController` | Node.js Sidecar (`services/zca-bridge`) giữ WebSocket `api.listener`, ký HMAC đẩy vào `WebhookController` |
| **Đăng nhập & Gia hạn** | OAuth v4 PKCE (`OAuthCapableDriverContract`), auto refresh token | Quét QR (`QrSessionCapableDriverContract`), lưu mã hóa `{ cookie, imei, user_agent, own_uid }` qua `CredentialVault` |
| **Gửi tin & Typing** | OpenAPI v3 (`/v3.0/oa/message/cs`) | HTTP nội bộ sang `zca-bridge` → `api.sendMessage()` + `api.sendTypingEvent()` |
| **Cửa sổ trả lời** | Giới hạn 48h CS (`checkReplyWindow`) | Không giới hạn 48h (`canSendFreeReply = true`), kiểm soát bằng rate-limit chống spam |
| **Loại hội thoại** | Chỉ 1-1 (`user`) | Cả **1-1 (`user`)** và **Nhóm nhiều người (`group`)** với cơ chế nhận diện `owner_zalo_uids` |

---

## 3. Kiến trúc Tổng thể

```mermaid
flowchart LR
    Zalo["Zalo Web / Cloud\n(WebSocket)"] <-->|"zca-js api.listener\n& sendMessage"| Bridge["services/zca-bridge\n(Node.js + Express/Fastify\n1 listener / channel)"]

    Bridge -->|"POST Webhook nội bộ\nHeader: X-Zca-Bridge-Signature"| Webhook["Modules/OmniInbox\nWebhookController\n-> ZaloPersonalDriver"]

    Webhook --> Ingest["InboundMessageIngestService\n(Phân vai Owner vs Customer\n& Pause AI khi Owner nhắn)"]
    Ingest --> Debounce["ScheduleInboundAiDebounce\n(Grace 35s cho Group\nhoặc analysisOnly=true)"]
    Debounce --> AI["ConversationAiOrchestrator\n(Multi-speaker Prompt\nWritingStyle + VisualStyle + Tools)"]

    AI -->|"SendOutboundMessageJob\n+ TypingIndicator"| Driver["ZaloPersonalDriver\n-> ZaloPersonalBridgeClient"]
    Driver -->|"HTTP nội bộ\nHeader: X-Bridge-Secret"| Bridge

    Admin["Admin SPA (Vue 3 + Pinia)\nChannelConnectDialog + Live Chat"] <-->|"REST API + Reverb WS"| Webhook
```

---

## 4. Giai đoạn 1 — Node.js Bridge Service (`services/zca-bridge`)

### 4.1. Cấu trúc thư mục
Đặt độc lập tại thư mục gốc `services/zca-bridge/` (không trộn vào Vite frontend `resources/js`):

```text
services/zca-bridge/
├── package.json              # zca-js, express (hoặc fastify), dotenv, pino
├── .env.example              # PORT, BRIDGE_SECRET, LARAVEL_BASE_URL, WEBHOOK_HMAC_SECRET
├── ecosystem.config.cjs      # Cấu hình PM2 cho production/VPS
└── src/
    ├── server.js             # Khởi tạo HTTP server, middleware xác thực X-Bridge-Secret
    ├── sessionManager.js     # Map<channelCode, SessionState>: QR, restore, listener, reconnect
    ├── webhookClient.js      # Chuẩn hóa event zca-js -> ký HMAC-SHA256 -> POST về Laravel
    └── rateLimiter.js        # Hàng đợi gửi tin cách nhau 1.5–3s (jitter) chống khóa nick
```

### 4.2. REST API nội bộ của `zca-bridge` (bắt buộc header `X-Bridge-Secret`)

| Method & Endpoint | Mục đích | Output chính |
| :--- | :--- | :--- |
| `GET /health` | Kiểm tra service sống & số phiên đang online | `{ ok: true, active_sessions: 2 }` |
| `POST /sessions/:code/qr` | Gọi `zalo.loginQR()`, bắt callback QR | `{ state: "qr_pending", qr_base64: "data:image/png;base64,...", expires_in: 90 }` |
| `GET /sessions/:code/status` | Poll trạng thái phiên (Admin UI poll 2s/lần khi quét QR) | `{ state: "connected", own_uid, display_name, avatar_url, credentials?: { cookie, imei, user_agent } }` *(chỉ trả `credentials` 1 lần khi vừa hoàn tất QR để Laravel lưu vào Vault)* |
| `POST /sessions/:code/restore` | Khởi phục phiên từ `{ cookie, imei, user_agent }` đã lưu ở DB Laravel | `{ ok: true, state: "connected", own_uid }` |
| `POST /sessions/:code/disconnect` | Dừng `api.listener`, giải phóng session trong RAM | `{ ok: true, state: "disconnected" }` |
| `POST /sessions/:code/send` | Gửi tin nhắn (`thread_id`, `thread_type`, `content`, `attachments[]`) | `{ ok: true, external_message_id, sent_at_ms }` |
| `POST /sessions/:code/typing` | Gọi `api.sendTypingEvent(threadId, threadType)` | `{ ok: true }` |
| `POST /sessions/:code/find-user` | Gọi `api.findUser({ phone })` hỗ trợ tra cứu theo SĐT | `{ ok: true, user: { uid, display_name, avatar_url } }` |

### 4.3. Hợp đồng Webhook đẩy từ Bridge về Laravel
- **URL đích:** `POST {LARAVEL_BASE_URL}/api/v1/webhooks/omni-inbox/zalo_personal/{channelCode}`
- **Xác thực:** Header `X-Zca-Bridge-Signature: sha256=<HMAC_SHA256(rawBody, bridge_secret)>`
- **Payload chuẩn:**

```json
{
  "event_id": "zca_msg_1733830000_99123",
  "event_type": "message",
  "thread_id": "g_8842910293",
  "thread_type": "group",
  "thread_name": "Đơn in túi giấy - Chị Lan",
  "sender_uid": "293847561029",
  "sender_name": "Chị Lan",
  "sender_avatar": "https://...",
  "is_self": false,
  "message_type": "text",
  "content": "Shop ơi báo giá giúp chị 1000 túi kraft nhé",
  "attachments": [],
  "sent_at_ms": 1733830000000
}
```

- Khi phiên bị văng (`listener` đóng bất thường hoặc hết hạn cookie), Bridge gửi `event_type: "session.disconnected"` để Laravel chuyển `inbox_channels.status = 'error'` và báo Admin quét lại QR.

---

## 5. Giai đoạn 2 — Backend Laravel (`Modules/OmniInbox`)

Tuân thủ chặt `docs/architecture/BACKEND_FOLDER_NAMING_STANDARD.md` (Controller mỏng, tách Driver + Sub-client + Parser + Service).

### 5.1. Database & Migration
- Tạo 1 migration nhỏ: `Modules/OmniInbox/database/migrations/2026_12_10_000008_add_thread_type_to_inbox_conversations_table.php`
  - Thêm cột `thread_type` (`string(16)`, default `'user'`, index) vào `inbox_conversations` để phân biệt `'user'` vs `'group'`.
- Không cần tạo bảng mới:
  - **Credentials mã hóa** (`inbox_channels.credentials_encrypted` qua `CredentialVault`): `cookie`, `imei`, `user_agent`, `own_uid`, `bridge_secret`.
  - **Cấu hình trợ lý nhóm** (`inbox_channels.settings_json`):
    - `owner_zalo_uids` (`list<string>`): danh sách UID Zalo của chủ shop & nhân viên nội bộ.
    - `group_enabled` (`bool`, mặc định `true`): bật/tắt nhận tin nhắn từ nhóm.
    - `allow_direct_1on1` (`bool`, mặc định `true`): bật/tắt nhận tin nhắn 1-1.
    - `group_reply_mode` (`'away_auto' | 'mention_only' | 'after_hours'`, mặc định `'away_auto'`).
    - `group_grace_seconds` (`int`, mặc định `35`): thời gian chờ chủ shop trả lời trước khi AI đáp.
    - `owner_pause_minutes` (`int`, mặc định `20`): thời gian tạm dừng AI trong nhóm sau khi chủ shop nhắn.
    - `mention_keywords` (`list<string>`, mặc định `['@Trợ lý', '@AI']`).
    - `after_hours_window` (`{ start: '21:00', end: '08:00' }`).
  - **Metadata người gửi theo từng tin nhắn** (`inbox_messages.platform_payload_json`): lưu `sender_uid`, `sender_name`, `sender_role` (`owner | customer | ai`), `thread_type`.

### 5.2. Enum & Contracts
1. `Modules/OmniInbox/app/Enums/InboxPlatform.php`:
   - Thêm `case ZaloPersonal = 'zalo_personal'` (`label: 'Zalo Cá nhân'`, `icon: 'tabler-message-circle-user'`, `color: 'primary'`, thêm vào `isImplemented()`).
2. `Modules/OmniInbox/app/Enums/ChannelAuthType.php`:
   - Thêm `case QrSession = 'qr_session'` (`label: 'Quét mã QR (Zalo Cá nhân)'`).
3. Tạo mới `Modules/OmniInbox/app/Contracts/QrSessionCapableDriverContract.php` (tương tự `OAuthCapableDriverContract`):
   - `startQrLogin(InboxChannel $channel): array`
   - `pollQrStatus(InboxChannel $channel): array`
   - `restoreSession(InboxChannel $channel): array`
   - `disconnectSession(InboxChannel $channel): void`

### 5.3. Driver mới (`Modules/OmniInbox/app/Drivers/`)
- `Drivers/ZaloPersonalDriver.php` — implement `InboxChannelDriverContract`, `TypingIndicatorDriverContract`, `QrSessionCapableDriverContract`:
  - `checkReplyWindow()` trả `canSendFreeReply = true` (không bị giới hạn 48h như Zalo OA).
  - `send()` đọc `thread_type` từ `$conversation->thread_type` và `external_user_id` (chính là `thread_id` của User hoặc Group) gọi sang `ZaloPersonalBridgeClient`.
  - `sendTypingIndicator()` gọi `/sessions/{code}/typing`.
- `Drivers/ZaloPersonal/ZaloPersonalBridgeClient.php`: wrapper gọi HTTP nội bộ sang `config('omniinbox.zca_bridge.url')` kèm `X-Bridge-Secret` & timeout ngắn.
- `Drivers/ZaloPersonal/ZaloPersonalWebhookParser.php`: xác thực HMAC `X-Zca-Bridge-Signature`, phân loại `owner` vs `customer` dựa trên `owner_zalo_uids` & `is_self`, tạo `InboundMessageDto`.
- Đăng ký `ZaloPersonalDriver` vào `InboxDriverManager` trong `OmniInboxServiceProvider`.

### 5.4. Nâng cấp Ingest, Debounce & Prompt cho Nhóm 3 bên
1. **Mở rộng `InboundMessageDto.php`** (giữ tương thích ngược 100% nhờ default values):
   - Thêm `public string $threadType = 'user'`, `public ?string $threadTitle = null`, `public string $senderRole = 'customer'`, `public ?string $senderUid = null`.
2. **`InboundMessageIngestService.php`:**
   - Gán `thread_type` khi tạo `InboxConversation`; với `group`, dùng `threadTitle` làm tên hiển thị ban đầu trên `InboxContact` (`external_user_id = thread_id`).
   - Lưu `sender_uid`, `sender_name`, `sender_role` vào `inbox_messages.platform_payload_json`.
   - **Nhánh Chủ shop nhắn trong nhóm (`senderRole === 'owner'`):**
     - Ghi `InboxMessage` với `direction = outbound`, `sender_type = staff` (không tăng `unread_count`).
     - Đặt `ai_paused_until = now()->addMinutes($ownerPauseMinutes)` và cập nhật `debounce_token` mới (vô hiệu hóa mọi job AI đang chờ).
     - Phát `ConversationUpdated` (real-time lên Live Chat) + đẩy `ProcessInboundDebounceJob(..., analysisOnly: true)` để AI vẫn cập nhật ngầm Tóm tắt & Bộ sườn 3 chặng.
   - **Nhánh lệnh nhanh của Chủ shop trong nhóm (tùy chọn tiện ích):**
     - Nếu chủ shop nhắn `/ai on` → xóa `ai_paused_until` để AI tiếp quản ngay lập tức.
     - Nếu chủ shop nhắn `/ai off` → khóa `ai_mode = human_takeover` cho nhóm đó.
3. **`ScheduleInboundAiDebounce.php`:**
   - Với `thread_type === 'group'`, kiểm tra thêm điều kiện kích hoạt (`group_reply_mode`):
     - `mention_only`: nếu tin mới nhất không chứa `mention_keywords` → ép `analysisOnly = true`.
     - `after_hours`: nếu đang trong giờ hành chính → ép `analysisOnly = true`.
     - `away_auto`: dùng độ trễ `group_grace_seconds` (mặc định 35s) thay vì debounce 4s thông thường, để nếu chủ shop nhắn vào trong vòng 35s thì AI tự động hủy lượt trả lời.
4. **`ConversationAiOrchestrator.php` (`buildPrompt()`):**
   - Với hội thoại `group`, hiển thị rõ vai trò và tên người nhắn trong mục `## 5. LỊCH SỬ TIN NHẮN GẦN ĐÂY`:
     - `[Chủ shop - Trung]`, `[Khách - Chị Lan]`, `[Trợ lý AI]`.
   - Bổ sung đoạn quy tắc nhóm: *tuyệt đối tuân thủ mức giá/chốt đơn Chủ shop vừa nhắn; xưng hô đúng vai Trợ lý của shop; không nhắc lại câu hỏi Chủ shop đã giải quyết.*

### 5.5. Admin API Routes & Artisan Command
- Bổ sung vào `Modules/OmniInbox/routes/api.php` (nhóm `auth:sanctum`):
  - `POST /api/v1/admin/omni-inbox/channels/{channel}/qr/start`
  - `GET  /api/v1/admin/omni-inbox/channels/{channel}/qr/status` (khi `state === 'connected'` và có `credentials` → mã hóa lưu `CredentialVault`, cập nhật `status = active`, `external_channel_id = own_uid`, `name`/`avatar_url` nếu trống)
  - `POST /api/v1/admin/omni-inbox/channels/{channel}/qr/restore`
  - `POST /api/v1/admin/omni-inbox/channels/{channel}/qr/disconnect`
- Tạo command `php artisan omni-inbox:zca-restore-sessions` để tự động phục hồi các kênh `zalo_personal` đang `active` sang `zca-bridge` sau khi khởi động lại server.

---

## 6. Giai đoạn 3 — Frontend Admin (`Modules/OmniInbox/resources/js`)

Tuân thủ `FRONTEND_FOLDER_NAMING_STANDARD.md` và nguyên tắc **Pinia Single Source of Truth** (`stores/omniInbox.js`):

1. **Service & Pinia Store:**
   - `services/omniInboxApi.js`: thêm `startChannelQr(id)`, `pollChannelQrStatus(id)`, `restoreChannelQr(id)`, `disconnectChannelQr(id)`.
   - `stores/omniInbox.js`: thêm actions tương ứng + cập nhật trạng thái kênh trong `channels` khi kết nối/ngắt phiên thành công.
2. **UI Quét QR & Cấu hình Trợ lý Nhóm:**
   - Tách component mới `components/dialogs/ZaloPersonalQrPanel.vue` (nhúng vào `ChannelConnectDialog.vue` để tránh làm file dialog phình to):
     - Hiển thị nút **Tạo mã QR đăng nhập**, khung QR PNG kèm thanh đếm ngược 90s, tự poll trạng thái 2s/lần (tự dừng `clearInterval` khi đóng dialog hoặc login xong).
     - Form cấu hình trợ lý nhóm bằng `AppTextField` / `AppSelect` / `VSwitch`: bật nhóm 3 bên, danh sách `owner_zalo_uids`, chế độ trả lời nhóm (`Trực thay khi tôi bận` / `Chỉ khi @Tag` / `Ngoài giờ hành chính`), thời gian nhường lời (`35s`), thời gian tạm ngưng khi chủ shop nhắn (`20 phút`).
3. **UI Màn hình Live Chat:**
   - `data/omniChatStaticData.js`: thêm `zalo_personal` vào `PLATFORM_BRANDS` (nhãn `Zalo Cá nhân`, badge `ZP`, màu thương hiệu phân biệt rõ với `Zalo OA`).
   - `components/chat/OmniChatThreadList.vue`: gắn chip nhỏ `Nhóm` (`tabler-users-group`) cho hội thoại `thread_type === 'group'`.
   - `components/chat/OmniChatMessageFeed.vue`: với hội thoại `group`, hiển thị tên nhỏ + vai trò người gửi trên từng bong bóng (`Chị Lan`, `Chủ shop (Zalo)`, `Trợ lý AI`) để nhân viên theo dõi mạch nhóm rõ ràng.

---

## 7. Giai đoạn 4 — Kiểm thử, Bảo mật & Vận hành

### 7.1. Kiểm thử tự động
- **Backend PHPUnit** (`Modules/OmniInbox/tests/Feature/ZaloPersonalTest.php`):
  1. Đăng ký `ZaloPersonalDriver`, hiển thị `zalo_personal` ready trong `/options`.
  2. Chặn webhook sai chữ ký `X-Zca-Bridge-Signature` (HTTP 403).
  3. Flow quét QR (`qr/start` → `qr/status` mock Bridge) lưu mã hóa `cookie/imei/user_agent` vào `CredentialVault` và không bao giờ lộ ra API response.
  4. Nhóm 3 bên — khách nhắn: lưu `thread_type = 'group'`, lên lịch `ProcessInboundDebounceJob` với delay `group_grace_seconds` (`35s`).
  5. Nhóm 3 bên — chủ shop (`owner_zalo_uids`) nhắn trong vòng `35s`: lưu `Outbound / Staff`, đặt `ai_paused_until`, đổi `debounce_token` (hủy lượt AI trả lời cũ) và chỉ chạy `analysisOnly: true`.
  6. `ConversationAiOrchestrator::buildPrompt()` gắn đúng nhãn `[Chủ shop - ...]` và `[Khách - ...]` trong lịch sử nhóm.
  7. Gửi tin nhắn + typing qua `ZaloPersonalDriver` gửi đúng `thread_type` (`user` / `group`) sang Bridge.
  8. Gộp hội thoại theo `phone_normalized` hoạt động giữa `facebook_messenger` + `zalo_oa` + `zalo_personal`.
- **Frontend:** `eslint` 0 lỗi + `npm run build` thành công.

### 7.2. Quy tắc An toàn & Chống khóa Tài khoản Zalo
- **Bắt buộc dùng nick/SIM Zalo phụ** đóng vai Trợ lý CSKH, không dùng tài khoản cá nhân chính.
- **Không tự động tạo nhóm hàng loạt từ bot:** Chính chủ shop tạo nhóm rồi mời nick Trợ lý vào.
- **Rate limit tại `zca-bridge`:** Hàng đợi gửi tối thiểu cách nhau 1.5–3 giây + jitter ngẫu nhiên, không bắn broadcast hàng loạt.
- **Cảnh báo mất phiên:** Khi Bridge bắn `session.disconnected`, hiển thị ngay trạng thái lỗi trên trang *Kênh kết nối* để admin quét lại QR kịp thời.

---

## 8. Lộ trình Triển khai Đề xuất (4 Milestones)

| Milestone | Phạm vi | Tiêu chí hoàn thành (Definition of Done) |
| :--- | :--- | :--- |
| **M1 — Bridge MVP** | `services/zca-bridge/` (`zca-js` + QR + Listener + Send + Rate Limiter) | Chạy local `npm start`, quét QR bằng nick Zalo phụ thành công, log được tin nhắn 1-1 & Group. |
| **M2 — Backend Driver & Group Logic** | `ZaloPersonalDriver`, `QrSessionCapableDriverContract`, migration `thread_type`, Owner Pause & Grace Window, Prompt Group, `ZaloPersonalTest` | Toàn bộ test `ZaloPersonalTest` + bộ test cũ `OmniInbox` pass 100%. |
| **M3 — Frontend QR & Group Chat UI** | `ZaloPersonalQrPanel.vue`, cập nhật `ChannelConnectDialog`, `OmniChatThreadList`, `OmniChatMessageFeed`, `omniInbox` store | Quét QR trực tiếp từ màn hình Admin, thấy tin nhóm phân biệt tên người gửi, ESLint & `npm run build` pass. |
| **M4 — Thử nghiệm thực tế & PM2** | Test thực tế nhóm 3 bên (Chủ shop + AI + Khách), cấu hình `ecosystem.config.cjs` + `omni-inbox:zca-restore-sessions` | Thử nghiệm 24h ổn định: chủ shop nhắn → AI im lặng; chủ shop bận > 35s → AI trả lời đúng giọng & cập nhật CRM. |
