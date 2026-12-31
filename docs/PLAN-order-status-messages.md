# Kế hoạch: Tin nhắn tự động theo trạng thái đơn hàng

- **Module chính:** `Modules/Order`. Liên quan: `AiWorkflow`, `OmniInbox`, `Shipping`, `Core`
- **Trạng thái:** Cả ba đợt đã viết xong và đạt test tự động (31/12/2026), chưa nghiệm thu bằng đoạn chat thật, chưa lên VPS. Tự gửi đang tắt mặc định
- **Quy chuẩn:** `AGENTS.md`, `docs/architecture/`

Lập ngày 30/12/2026.

## Mục tiêu

Chủ shop chỉ bấm nút bên Order. Hệ thống tự đóng phiên tư vấn và tự nhắn khách khi đơn làm xong, khi đơn đã giao, kèm số tiền còn lại.

Hiện tại ba nút này chưa nhắn gì cho khách. Phiên tư vấn cũng không đóng khi đơn nháp được xác nhận, nên khách đã chốt vẫn có thể bị nhắc tự động.

Kế hoạch này chỉ gồm tin nhắn sinh ra từ thao tác trên Order. Việc tự đóng phiên khi khách im lặng làm riêng trên sơ đồ quy trình.

## Bấm nút nào thì hệ thống làm gì

+ Xác nhận đơn nháp
+ Hoàn thành
+ Đã giao
+ Đóng phiên tư vấn · Không nhắn khách
+ Chờ 10 phút · Bấm Đã giao trong lúc chờ thì bỏ tin Hoàn thành
+ Đọc lại đơn và chế độ đoạn chat · Số tiền còn lại lấy đúng lúc gửi
+ Gửi khách (highlighted) · AI Tự động 24/7
+ Lưu nháp · Shop đang tiếp quản hoặc để Soạn nháp
+ Dời giờ gửi · Ban đêm, hoặc shop vừa chat tay
+ Xác nhận đơn nháp → Đóng phiên tư vấn
+ Hoàn thành → Chờ 10 phút
+ Đã giao → Chờ 10 phút
+ Chờ 10 phút → Đọc lại đơn và chế độ đoạn chat
+ Đọc lại đơn và chế độ đoạn chat → Gửi khách
+ Đọc lại đơn và chế độ đoạn chat → Lưu nháp
+ Đọc lại đơn và chế độ đoạn chat → Dời giờ gửi

Sau khi phiên đóng, khách nhắn hỏi thì AI vẫn trả lời bình thường, nhưng không mở phiên tư vấn mới trừ khi khách muốn đặt thêm đơn (xem “Bổ sung sau khi đối chiếu code”). Đơn bị hủy thì không nhắn khách.

| Thao tác | Trạng thái trong hệ thống | Việc hệ thống làm |
| --- | --- | --- |
| Xác nhận đơn nháp | `draft` sang `pending`, `processing` hoặc `completed` | Đóng phiên tư vấn, dừng mọi tin nhắc và chào mời |
| Hoàn thành | `orders.status = completed` | Lên lịch tin “đơn làm xong” |
| Đã giao | Phiếu giao `direct_order` sang `delivered` | Bỏ tin Hoàn thành nếu chưa gửi, lên lịch tin “đã giao” |

## Tin nhắn gửi khách

Tin dùng mẫu cố định, không để AI tự viết, để số tiền và trạng thái luôn đúng. Mẫu tin sửa được trong phần cài đặt.

| Trường hợp | Tin nhắn | Ảnh kèm |
| --- | --- | --- |
| Hoàn thành, khách tới lấy | Dạ đơn của mình làm xong rồi ạ, mình ghé lấy lúc nào tiện nha. | Không |
| Hoàn thành, shop giao | Dạ đơn của mình làm xong rồi ạ, bên em chuẩn bị giao cho mình nha. | Không |
| Đã giao, còn thiếu tiền | Dạ đơn của mình đã giao rồi ạ. Phần còn lại là {con_lai}, mình chuyển khoản theo mã QR giúp em nha. Nếu mình đã thanh toán rồi thì bỏ qua tin này giúp em ạ. | Đơn đặt hàng có mã QR |
| Đã giao, đã trả đủ | Dạ đơn của mình đã giao rồi ạ, em cảm ơn mình nhiều nha. | Không |

- `{con_lai}` = `total_amount` − `paid_amount`, đọc lại ngay lúc gửi. Ví dụ tổng 308.000đ, đã cọc 100.000đ thì ghi 208.000đ.
- Gọi khách là “mình” vì hệ thống không chắc khách là anh hay chị.
- Không dùng câu “em ghi nhận” và không thêm câu đệm.

## Quy tắc khi gửi

1. **Mỗi đơn, mỗi loại tin chỉ gửi 1 lần.** Khóa duy nhất theo `order_id` + loại tin, kể cả khi bấm nút nhiều lần hoặc job chạy lại.
2. **Chờ 10 phút rồi mới gửi.** Trong lúc chờ, trang Order có nút “Hủy gửi” cho tin đó.
3. **Bấm Hoàn thành rồi Đã giao liền nhau thì chỉ gửi tin Đã giao.** Hệ thống bắt đơn phải Hoàn thành mới bấm Đã giao được, nên trường hợp này sẽ rất hay gặp.
4. **Đọc lại đơn ngay trước khi gửi.** Đơn đã hủy hoặc đã hoàn tiền thì không gửi. Tiền vừa thu đủ thì đổi sang mẫu “đã trả đủ”.
5. **Không nhắn ban đêm.** Tin rơi vào khoảng 23:00–10:00 (giờ Việt Nam) thì dời tới 10:00.
6. **Shop vừa chat tay thì đợi.** AI đang tạm dừng (`ai_paused_until`) thì dời tới lúc hết tạm dừng, không bỏ tin.
7. **Tôn trọng chế độ của đoạn chat.** “AI Tự động 24/7” thì gửi. “AI Soạn nháp” và “Nhân viên tiếp quản” thì lưu nháp để shop bấm gửi.
8. **Không có đoạn chat thì báo shop.** Đơn thiếu `conversation_id` hiện dòng “Chưa báo khách: đơn chưa gắn đoạn chat” trên trang Order.
9. **Tạo ảnh lỗi vẫn gửi phần chữ,** đổi câu thành “Phần còn lại là {con_lai} ạ” và bỏ chữ “mã QR”.
10. **Đơn ký gửi chưa áp dụng.** Đơn này giao nhiều đợt, tin “đã giao” sẽ sai.
11. **Sau 5 ngày khách chưa trả đủ thì báo chủ shop, không nhắn khách.** Tính từ lúc tin Đã giao được gửi, báo 1 lần, ghi mã đơn, tên khách và số tiền còn lại. Đọc lại đơn trước khi báo; đã thu đủ thì không báo.

## Chỗ cần sửa trong mã

Phần lớn nền đã có sẵn: đơn lưu `conversation_id`, có hàm đóng phiên và hàm gửi tin ra Zalo. Phần thiếu là hai tín hiệu mới và một lớp lên lịch gửi.

### Dùng lại

| Cần làm | Có sẵn trong mã |
| --- | --- |
| Đóng phiên tư vấn | `WorkflowDispatcherContract::cancelActiveRuns('inbox_conversation', $conversationId, $reason)` |
| Gửi tin cho khách | `WorkflowChannelResponderRegistryContract::get('inbox_conversation')->sendReply(...)` |
| Lưu nháp cho shop duyệt | `saveDraftForApproval(...)` cùng contract trên |
| Biết đơn vừa hoàn thành | Event `OrderCompleted`, phát từ `OrderService::create()` và `update()` |
| Ảnh đơn có mã QR | `OrderQuoteImageService::buildDocumentFromOrder($order, 'order')` rồi `renderAndStore()` |

### Thêm mới

1. **Event `OrderConfirmed`** trong `OrderService`. Phát khi trạng thái đi từ `draft` sang `pending`, `processing` hoặc `completed`. Không dựa vào `confirmed_at`, vì cột này không được ghi khi đơn sang `pending`.
2. **Event `OrderDelivered`** đặt ở module Order, phát từ `ShippingGuardService::applyStatusTransition()` khi phiếu `direct_order` chuyển sang `delivered`. Đặt ở đây thì bấm từ trang Order hay trang Vận chuyển đều chạy. Hàm này nằm trong transaction, nên event phải phát sau commit (`ShouldDispatchAfterCommit`).
3. **Bảng `order_customer_notices`**: `order_id`, `conversation_id`, `type`, `status`, `scheduled_at`, `sent_at`, `message_id`, `skip_reason`; khóa duy nhất `(order_id, type)`.
4. **Listener và job gửi tin** trong module Order, chỉ gọi qua contract ở Core, không import thẳng OmniInbox hay AiWorkflow.
5. **Trang Order** hiện trạng thái từng tin (chờ gửi, đã gửi, lưu nháp, lỗi), nút “Hủy gửi” và “Gửi lại”.
6. **Cài đặt**: bật/tắt từng loại tin, sửa mẫu, số phút chờ, khung giờ không nhắn, số ngày báo chủ shop.
7. **Tin báo chủ shop sau 5 ngày**: job chạy mỗi ngày, tìm đơn có tin Đã giao gửi đủ 5 ngày mà `total_amount` > `paid_amount`. Gửi vào phòng Điều hành trên Zalo (`is_executive_room`) qua một contract mới ở Core, OmniInbox hiện thực theo cách `ExecutiveZaloBridgeService::dispatchReply()` đang gửi. Shop chưa có phòng này thì hiện cảnh báo trên trang Order. Mẫu: “Đơn {ma_don} của {ten_khach} đã giao 5 ngày, còn thiếu {con_lai}.”

### Dễ vướng

- **`sendReply()` bỏ tin khi shop đang tiếp quản hoặc vừa chat tay.** Hàm trả về `skipped` với lý do `human_intervened_after_llm`. Job phải tự dời lịch, không coi là đã gửi. `saveDraftForApproval()` cũng bị chặn như vậy; muốn lưu nháp lúc này cần truyền `initiated_manual_draft = true`.
- **`sendReply()` trả `ok` mới là vào hàng đợi.** Gửi Zalo lỗi thì `inbox_messages.delivery_status` là `failed` và job gửi không tự thử lại. Trạng thái tin trên trang Order phải lấy từ cột này.
- **Cách nhận hàng mặc định là `pickup`.** Đơn nháp AI tạo mà không chọn cách giao sẽ thành “khách tới lấy”, nên có thể mời nhầm khách ghé xưởng. Form xác nhận đơn cần bắt chọn cách nhận hàng.
- **Ảnh đơn chỉ ghi tổng tiền lớn, và mã QR là ảnh tĩnh không có số tiền.** Nên thêm hai dòng “Đã thanh toán” và “Còn lại” vào `print.blade.php` khi đơn đã có cọc.
- **Không dùng lại trigger `order.completed_unpaid`.** Trigger này quét mỗi giờ, tính cả đơn chưa giao, và dùng để báo công nợ cho chủ shop.

### Lỗi nên sửa cùng lúc

Khách cũ đặt đơn thứ hai trong cùng đoạn chat thì AI có thể không lên được đơn nháp. `OrderChatDraftService::upsertDraftFromChat()` lấy đơn AI mới nhất của đoạn chat mà không lọc trạng thái `draft`, rồi báo lỗi nếu đơn đó đã xác nhận. Điểm này đọc từ mã, chưa chạy thử.

Cách sửa là phân biệt khách đặt thêm với khách sửa đơn cũ:

| Tình huống | Hệ thống làm |
| --- | --- |
| Đoạn chat đang có đơn `draft` | Cập nhật đơn nháp đó, như hiện nay |
| Đơn cũ đã xác nhận, khách đặt thêm | Tạo đơn nháp mới, không đụng đơn cũ |
| Đơn cũ đã xác nhận, khách muốn sửa | Không tạo đơn, báo shop sửa tay |
| Khách nói chưa rõ | AI hỏi: “Dạ mình đặt thêm đơn mới hay đổi đơn cũ ạ?” |

- Khi tìm đơn để cập nhật, chỉ lấy đơn đang `draft`.
- Thêm tham số `is_new_order` cho công cụ lên đơn nháp của AI. AI chỉ bật khi khách đặt thêm.
- Không còn đơn `draft`, đơn gần nhất đã xác nhận và `is_new_order` không bật thì vẫn báo lỗi như hiện nay. Nếu tự tạo đơn mới ở trường hợp này, khách chỉ đổi số lượng cũng thành hai đơn và shop dễ in trùng.
- Đơn mới lấy số lượng, kích thước theo lần đặt này, không chép từ đơn cũ.

AI cũng cần biết đơn đã giao chưa và còn thiếu bao nhiêu khi khách hỏi. `ConversationOrderSummaryService` hiện chưa trả `paid_amount`, số còn lại và trạng thái giao hàng; nên bổ sung ba trường này.

## Bổ sung sau khi đối chiếu code (31/12/2026)

### Chặn mở lại phiên tư vấn (Đợt 1)

Đóng phiên chỉ kết thúc phiên hiện tại. Tin sau đó của khách đi qua cổng vào quy trình (`WorkflowEntryGuardEvaluator`), và câu hỏi về đơn cũ vẫn có thể khớp từ khóa mua hàng, ví dụ “decal của mình xong chưa em”. Khi đó phiên mới mở ra và khách lại bị nhắc.

- Đoạn chat có đơn đã xác nhận trong 30 ngày gần đây thì **bỏ qua đường tắt theo từ khóa và theo ảnh gửi kèm**.
- Chỉ mở phiên khi khách nói rõ muốn đặt thêm, hoặc AI phân loại (có đọc đoạn chat gần nhất) kết luận khách muốn đặt đơn mới. AI lỗi hoặc không chắc thì không mở.
- Không mở phiên thì AI của kênh vẫn trả lời tự do, không có tin nhắc.
- Chủ shop gọi AI trong đoạn chat thì không bị chặn.
- Phiên bị hủy trong lúc AI đang soạn câu trả lời không được tự sống lại khi AI xong việc.
- Đóng luôn phiên nhắc “đơn nháp chưa xác nhận” của đúng đơn đó (`order_draft`).

### Đợt 1 đã làm ở đâu

| Phần | File chính |
| --- | --- |
| Phát event khi đơn đổi trạng thái | `OrderStatusEventDispatcher`, `OrderConfirmed` |
| Đóng phiên `inbox_conversation` và `order_draft` | `CloseConsultingSessionOnOrderConfirmedListener` |
| Chặn mở lại phiên | `ConfirmedOrderSignalResolver` (OmniInbox), `WorkflowEntryGuardEvaluator` (AiWorkflow) |
| Phiên đã hủy không sống lại | `WorkflowRunCancellationGuard`, `WorkflowGraphRunner` |
| Đơn thứ hai, `is_new_order` | `OrderChatDraftService`, `UpsertChatDraftOrderTool` |
| AI biết đã trả, còn lại, trạng thái giao | `ConversationOrderSummaryService`, `CustomerProfileMemory` |

- Việc chặn mở lại phiên chỉ áp dụng cho quy trình có `entry_mode = buying_signal`. Quy trình để `always` vẫn mở phiên với mọi tin nhắn.
- Khi lên VPS: chạy `queue:restart`, rồi thêm tay “Kịch bản D” và câu “Tôn trọng khóa trạng thái” mới vào skill `order.chat_draft_and_quote`. Không bấm khôi phục mặc định: bản trên VPS đã được chỉnh khác bản gốc và sẽ mất phần chỉnh đó.

### Tin nháp phải lưu riêng (Đợt 2)

Mỗi đoạn chat chỉ có một ô nháp (`pending_ai_draft_text`), bị ghi đè hoặc xóa khi AI trả lời, khi AI soạn nháp khác và khi shop chat tay. Vì vậy tin đơn hàng **không dùng `saveDraftForApproval()`**.

- Nội dung và ảnh của tin lưu trong `order_customer_notices`; thêm cột `content`, `attachments_json` và trạng thái `awaiting_approval`.
- Tin hiện thành thẻ riêng trên trang Order và trong đoạn chat, có nút “Gửi” và “Hủy”.
- Hai đơn trong cùng đoạn chat có hai thẻ riêng.
- Khi bấm “Gửi” phải đọc lại đơn và số tiền còn lại trước khi gửi.

### Phạm vi Đợt 2 (chủ shop chốt 31/12/2026)

- Khách đặt tại xưởng không có đoạn chat là bình thường: không soạn tin và không hiện cảnh báo. Quy tắc 8 ở trên không còn áp dụng.
- Form đơn có ô chọn đoạn chat của khách, **không bắt buộc** và không tự chọn sẵn.
- Shop tự bấm gửi nên chưa cần khung giờ đêm và chờ khi shop đang chat; hai quy tắc này chuyển sang Đợt 3.
- Shop bấm gửi được ở mọi chế độ đoạn chat, qua `ConversationMessengerContract` (không dùng `sendReply()`, vì hàm này không gửi khi đoạn chat ở “Nhân viên tiếp quản” hoặc “Soạn nháp”).
- Bấm gửi mà số tiền đã đổi so với lúc soạn: hệ thống soạn lại và yêu cầu xem lại, không gửi số cũ.
- Mẫu tin, thời gian chờ và công tắc bật/tắt đặt trong `Modules/Order/config/config.php`; màn hình cài đặt làm ở Đợt 3.
- **Chủ shop đang cân nhắc, chưa làm:** tự hủy tin khi phiếu giao bị xóa hoặc chuyển về chưa giao; đổi câu “đơn đã giao” cho khách tới lấy.

### Đợt 2 đã làm ở đâu

- **Lên lịch, soạn, gửi/hủy:** `Modules/Order/app/Services/CustomerNotice/`; bảng `order_customer_notices`; lệnh `order:prepare-customer-notices` chạy mỗi phút, tạo ảnh trong `PrepareOrderCustomerNoticeJob` (queue `default`).
- **Nhận biết Đã giao:** `OrderDelivered` phát từ `ShippingGuardService::applyStatusTransition()`. Đơn đã giao trước rồi mới bấm Hoàn thành thì không báo "làm xong" nữa.
- **Gửi vào đoạn chat:** `ConversationMessengerContract` (Core), cài đặt ở `ConversationMessengerService` (OmniInbox). Không đụng nháp AI, không đánh dấu tin khách là đã đọc.
- **Ảnh đơn:** đơn đã thu tiền thì ô số to là "CÒN LẠI", có thêm dòng tổng và "Đã thanh toán". Đơn chưa thu giữ nguyên.
- **Giao diện:** `OrderCustomerNoticePanel.vue` dùng ở tab "Tin báo khách" và trên khung soạn tin của chat; `OrderConversationSelect.vue` trong form đơn.
- **Khi đưa lên VPS:** chạy migration, build giao diện, `queue:restart`, và chắc chắn lịch chạy mỗi phút đang bật. Chỉ đơn bấm Hoàn thành/Đã giao sau lúc đó mới có tin.

### Phạm vi Đợt 3 (chủ shop chốt 31/12/2026)

- Mỗi loại tin có ba chế độ: không soạn, soạn sẵn cho shop bấm gửi, **tự gửi**. Mặc định là shop bấm gửi; chủ shop tự bật sau khi thử trên đơn thật.
- Tin nhắc tiền cũng tự gửi, vì mẫu đã có câu “Nếu mình đã thanh toán rồi thì bỏ qua tin này giúp em ạ”.
- Trong lúc chờ tự gửi, shop vẫn bấm gửi sớm hoặc hủy được. Chuyển sang tự gửi chỉ áp dụng cho tin soạn sau đó, không gửi dồn các tin cũ đang chờ.
- Trước khi tự gửi kiểm tra lại: phiếu giao không còn “Đã giao” hoặc đơn không còn “Hoàn thành” thì giữ tin, chờ shop.
- Báo nợ tính từ **ngày giao** (không phải ngày gửi tin) để có cả đơn khách đặt tại xưởng. Gộp một tin mỗi ngày lúc 10:00, mỗi đơn báo một lần, đơn nợ cũ báo dồn trong những tin đầu tiên. Điểm này thay cho quy tắc 11 ở trên.
- Cài đặt nằm ở trang riêng “Tin báo đơn hàng”, không làm trong Workflow, vì Workflow chỉ có mẫu và giờ chờ cho tin nhắc tư vấn.

### Đợt 3 đã làm ở đâu

- **Cài đặt:** nhóm `order_notices` (`Modules/Order/config/setting.php`, `OrderNoticeSettings`), trang Cài đặt → “Tin báo đơn hàng” (`OrderNoticeSettingsTab.vue`). Code chỉ đọc qua `OrderNoticeConfig`.
- **Tự gửi:** `OrderCustomerNoticeAutoSender`, gọi từ `AutoSendOrderCustomerNoticeJob`; lệnh `order:prepare-customer-notices` mỗi phút quét cả tin đến giờ soạn lẫn tin đến giờ tự gửi. Cột `auto_send_at` là giờ sẽ gửi, `hold_reason` là lý do dừng tự gửi. Phần dùng chung với nút Gửi nằm ở `OrderCustomerNoticeRowGuard`.
- **Điều kiện của đoạn chat:** `ConversationMessengerContract::sendAutomatic()` kiểm tra lại chế độ và `ai_paused_until` ngay lúc ghi tin.
- **Gửi lỗi bất ngờ:** tin giữ lại chờ shop, không thử lại mỗi phút.
- **Báo nợ:** `Modules/Order/app/Services/DebtAlert/`, bảng `order_debt_alerts`, lệnh `order:send-debt-alert` lúc 10:00 giờ Việt Nam. Tối đa 20 đơn một tin, phần còn lại báo hôm sau. Lần trước gửi lỗi thì báo lại.
- **Phòng nhận tin báo nợ:** `OwnerRoomMessengerContract`, cài ở `OwnerRoomMessengerService`. Chỉ chọn phòng được bật tay, chat riêng với chủ shop, hoặc nhóm có tin của chủ shop. Người lạ nhắn vào kênh Điều hành không bao giờ được chọn.
- **Khi đưa lên VPS:** chạy migration (gồm cả settings), đồng bộ quyền `settings.order_notices.*`, build giao diện, `queue:restart`. Báo nợ bật sẵn, nên 10:00 sáng gần nhất sau khi lên VPS chủ shop sẽ nhận tin gộp các đơn nợ cũ.

### Lưu ý cho Đợt 2 và 3

- **Đơn chưa gắn đoạn chat:** phần lớn đơn tạo tay không có `conversation_id` nên không nhắn được. Cần cách gắn đoạn chat khi tạo hoặc sửa đơn.
- **Đơn ghi thiếu tiền:** rà lại đơn đã thu nhưng chưa cập nhật trước khi bật gửi tự động, tránh nhắc tiền nhầm.
- **Facebook:** quá khung trả lời miễn phí thì tin chỉ được lưu chờ duyệt.
- **Múi giờ:** hệ thống chạy UTC; khung 23:00–10:00 phải tính theo `Asia/Ho_Chi_Minh`.
- **`applyStatusTransition()` có thể chạy lại khi phiếu đã `delivered`:** chỉ phát `OrderDelivered` khi trạng thái trước đó khác `delivered`.

## Thứ tự làm và nghiệm thu

Làm theo ba đợt, mỗi đợt chạy ổn mới sang đợt sau.

1. **Đóng phiên khi xác nhận đơn**, chặn mở lại phiên, sửa lỗi đơn thứ hai. Đợt này chưa nhắn gì cho khách.
2. **Tin Hoàn thành và Đã giao ở chế độ lưu nháp.** Mọi tin lưu trong `order_customer_notices` và chờ shop bấm gửi, kiểm tra nội dung và số tiền trên đơn thật.
3. **Bật gửi tự động** từng loại tin trong cài đặt, sau khi chủ shop đồng ý. Thêm tin báo chủ shop sau 5 ngày.

Nghiệm thu bằng đoạn chat thử, không dùng khách thật:

- [ ] Xác nhận đơn nháp: phiên tư vấn đóng, khách không nhận tin nhắc nào nữa, khách hỏi thì AI vẫn trả lời.
- [ ] Sau khi xác nhận đơn, khách hỏi “decal của mình xong chưa”: AI trả lời, không mở phiên mới, không nhắc.
- [ ] Sau khi xác nhận đơn, khách nói “đặt thêm đơn mới”: phiên tư vấn mới mở bình thường.
- [ ] Tin đơn hàng đang chờ duyệt, AI hoặc shop chat thêm: tin vẫn còn nguyên.
- [ ] Bấm Hoàn thành: sau 10 phút khách nhận đúng 1 tin.
- [ ] Bấm Hoàn thành rồi Đã giao trong 10 phút: khách chỉ nhận tin Đã giao.
- [ ] Đơn 308.000đ, đã cọc 100.000đ, bấm Đã giao: tin ghi 208.000đ và có ảnh đơn kèm mã QR.
- [ ] Đơn đã trả đủ, bấm Đã giao: tin không nhắc tiền.
- [ ] Thu đủ tiền trong 10 phút chờ: tin đổi sang mẫu “đã trả đủ”.
- [ ] Đơn đã giao đủ 5 ngày (kể cả đơn đặt tại xưởng) còn thiếu tiền: chủ shop nhận 1 tin gộp lúc 10:00, khách không nhận thêm tin.
- [ ] Khách trả đủ trước 5 ngày: chủ shop không nhận tin báo.
- [ ] Bấm “Hủy gửi” trong lúc chờ: khách không nhận tin.
- [ ] Xác nhận giao từ trang Vận chuyển: kết quả giống bấm từ trang Order, không gửi trùng.
- [ ] Bấm lúc 23:30: tin gửi lúc 10:00 hôm sau.
- [ ] Shop vừa chat tay: tin gửi sau khi hết thời gian tạm dừng.
- [ ] Đoạn chat ở “Nhân viên tiếp quản”: tin chờ shop bấm gửi, thẻ tin ghi rõ lý do.
- [ ] Bấm nhầm Đã giao rồi chuyển phiếu về chưa giao: tin không tự gửi.
- [ ] Đơn đã từng gửi ảnh lúc chốt: ảnh đơn trong tin Đã giao vẫn gửi được, không bị bộ lọc ảnh trùng bỏ mất.
- [ ] Đơn không gắn đoạn chat (khách đặt tại xưởng): không có tin nào, không hiện cảnh báo.
- [ ] Đơn cũ đã xác nhận, khách đặt thêm: AI tạo đơn nháp mới, đơn cũ giữ nguyên.
- [ ] Đơn cũ đã xác nhận, khách đổi số lượng: không có đơn mới, shop nhận được thông báo.
- [ ] Đang có đơn nháp, khách đổi số lượng: đơn nháp đó được cập nhật, không sinh đơn thứ hai.

## Chủ shop đã chốt

Các phần trên đã theo những mức dưới đây.

| Câu hỏi | Đã chốt |
| --- | --- |
| Chờ bao lâu rồi mới gửi? | 10 phút |
| Không nhắn trong khung giờ nào? | 23:00– 10:00 |
| Đoạn chat đang “Nhân viên tiếp quản” thì sao? | Lưu nháp, shop tự bấm gửi |
| Khách chưa trả tiền có nhắc lần hai không ? | Không nhắn cho khách nhưng nhắn cho chủ shop sau 5 ngày đã nhắn cho khách |
