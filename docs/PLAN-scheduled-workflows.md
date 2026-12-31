# Kế hoạch: Workflow hẹn lịch và chuyển báo nợ sang workflow

- **Module chính:** `Modules/AiWorkflow`. Liên quan: `Core`, `OmniInbox`, `Order`, `Settings`
- **Trạng thái:** Xong cả 3 đợt, đã gộp vào `main` và đưa lên VPS ngày 31/12/2026. Chưa thử báo cáo với AI thật
- **Quy chuẩn:** `AGENTS.md`, `docs/architecture/`

Lập ngày 31/12/2026.

## Mục tiêu

Việc chạy theo giờ được tạo và chỉnh trên màn hình workflow, không thêm lệnh riêng trong code cho từng việc. Báo nợ 10:00 là việc đầu tiên chuyển sang.

## Hiện trạng (đã đối chiếu code)

| Phần | Hiện tại |
| :--- | :--- |
| Trigger `schedule_cron` | Có tên trong `WorkflowTriggerRegistry` và trên canvas, nhưng không có chỗ đặt giờ và không có gì kích hoạt |
| Gửi vào phòng Điều hành | Workflow chỉ có đầu ra `inbox_conversation` cho khách; `InboxWorkflowChannelResponder::isPausedForHuman()` coi phòng Điều hành là luôn tạm dừng |
| Center Agent trong workflow | `AgentStepNodeExecutor` chỉ chặn `studio.central_assistant` khi `correlation_type = inbox_conversation`; loại khác thì chạy được |
| Báo nợ | `OrderDebtAlertService::sendDailyAlert()`, lịch cứng trong `OrderServiceProvider` |
| Chống báo lặp | Bảng `order_debt_alerts`, mỗi đơn một dòng |
| Chạy thử (sandbox) | `ToolActionNodeExecutor` chỉ chặn công cụ ghi dữ liệu ở chế độ shadow, **không** chặn ở sandbox |

## Sau khi chuyển

```text
[Lịch: hằng ngày 10:00] → [Công cụ: Gửi báo nợ (số ngày = 5)] → Nhóm "Báo Cáo Malibu"
```

- Đổi giờ, ngày trong tuần, số ngày nợ, bật hoặc tắt: làm trên workflow.
- Danh sách đơn và số tiền vẫn do code tính và ghép thành tin. Không gọi AI, nên không sai số và không mất tin khi AI lỗi.
- Việc ghi nhớ đơn đã báo vẫn nằm trong cùng transaction với việc gửi, như hiện nay.

Báo cáo cần lời văn thì dùng dạng thứ hai (Đợt 3):

```text
[Lịch: hằng ngày 08:00] → [Center Agent: "Tóm tắt đơn gấp và tồn kho dưới 5.000"] → Nhóm "Báo Cáo Malibu"
```

## Đợt 1 — Workflow chạy được theo lịch

1. **Cấu hình lịch trên node Trigger** (`node.data.schedule`, lấy từ phiên bản đã xuất bản):
   - `frequency`: `daily`, `weekly`, `monthly`; `time`: `HH:mm`; `weekdays`; `month_day` (tháng thiếu ngày thì chạy ngày cuối tháng).
   - Giờ Việt Nam. Không cho nhập biểu thức cron.
   - Kiểm tra khi lưu và khi xuất bản; thiếu giờ thì không cho xuất bản.
2. **Bảng `ai_workflow_schedule_slots`:** `workflow_id`, `slot_at`, `status`, `run_id`, `error`; unique (`workflow_id`, `slot_at`). Đây là chốt chống chạy trùng.
3. **Service `WorkflowScheduleCalculator`:** tính lượt gần nhất đã tới giờ và lượt kế tiếp.
4. **Lệnh `ai-workflow:run-scheduled`** chạy mỗi phút: tìm workflow `schedule_cron` đang bật, giữ chỗ lượt, dispatch `RunScheduledWorkflowJob`.
   - Máy chủ dừng rồi chạy lại: chạy bù nếu trễ không quá 60 phút, quá thì ghi `missed`.
   - Lượt trước thời điểm xuất bản không chạy bù.
5. **Đầu ra phòng Điều hành:** `ExecutiveRoomWorkflowResponder` ở `OmniInbox`, `channelType() = executive_room`. Chỉ nhận phòng đạt điều kiện như `OwnerRoomMessengerService` (bật tay, chat riêng với chủ shop, hoặc nhóm có tin của chủ shop).
   - Thêm vào `OwnerRoomMessengerContract`: liệt kê phòng hợp lệ và gửi vào phòng theo ID. Giữ nguyên hai hàm đang có.
6. **Giao diện:** component mới `AiWorkflowScheduleTriggerEditor.vue` (không thêm vào `AiWorkflowNodeInspectorDrawer.vue`, file này đã 1.002 dòng): chọn tần suất, giờ bằng `AppDateTimePicker`, nhóm nhận, dòng "Lần chạy tới". Danh sách workflow hiện lần chạy tới và kết quả lần trước.

`WorkflowGraphRunner.php` đã 573 dòng nên không thêm logic vào đó.

## Đợt 2 — Chuyển báo nợ

1. **Công cụ gửi `order.send_debt_alert`** (`Modules/Order/app/Ai/Tools/SendOrderDebtAlertTool.php`): tham số `days`, `room_id`; gọi `OrderDebtAlertService`. Service nhận `days` và phòng qua tham số thay vì đọc cài đặt.
   - Yêu cầu quyền `settings.order_notices.manage`. Không gắn vào agent nào, đặc biệt là agent tư vấn khách.
   - Không có đơn tới hạn thì trả `ok: true`, `sent: false` và không gửi gì.
   - **Sandbox và shadow chỉ trả nội dung xem trước**, không gửi, không ghi `order_debt_alerts`.
2. **Công cụ chỉ đọc `order.list_due_debts`** (`Modules/Order/app/Ai/Tools/ListDueDebtsTool.php`): tham số `days`, `limit` (tối đa 50).
   - Dùng chung bước lọc đơn, ngày giao và số tiền với công cụ gửi, để hai nơi không lệch số. Tách phần này khỏi bước "bỏ đơn đã báo" trong `OrderDebtAlertService::dueOrders()`.
   - Trả **mọi** đơn đang nợ quá hạn, kể cả đơn đã báo, kèm cờ `already_alerted`; có tổng số đơn và tổng tiền của toàn bộ, không chỉ phần trong `limit`.
   - Không gửi tin, không ghi `order_debt_alerts`.
   - Trả mã đơn, tên khách, ngày giao, số tiền còn thiếu. Không trả số điện thoại hay địa chỉ.
   - Chỉ gắn cho Center Agent (`studio.central_assistant`), yêu cầu quyền xem đơn hàng. Không gắn cho agent tư vấn khách.
   - Center Agent trên VPS có thể đã được chỉnh tay: thêm riêng công cụ này vào danh sách đang bật, không khôi phục mặc định.
3. **Workflow hệ thống "Báo nợ mỗi sáng"** (`order_debt_alert_daily`): lệnh tạo một lần, lấy đúng số ngày và trạng thái bật/tắt đang lưu trong cài đặt. Đã có thì bỏ qua, không ghi đè phần chủ shop đã chỉnh.
4. **Bỏ lịch cứng** `order:send-debt-alert` trong `OrderServiceProvider`. Giữ lệnh để chạy tay khi cần.
5. **Trang Cài đặt → "Tin báo đơn hàng":** thẻ "Báo nợ cho chủ shop" đổi thành trạng thái và nút mở workflow, để không có hai nơi cùng chỉnh.

Cả hai công cụ đăng ký trong `Modules/Order/app/Register/RegisterAiStudio.php`. Đặt ở `Order` vì cách tính nợ và bảng `order_debt_alerts` nằm ở đây; `Payment` đang tính nợ theo đơn Hoàn thành, không xét ngày giao, nên không dùng chung được.

Chuyển đổi không gây báo lặp: `order_debt_alerts` giữ nguyên, đơn đã báo bằng cách cũ sẽ không báo lại.

## Đợt 3 — Báo cáo do Center Agent viết

1. Node Agent chạy `studio.central_assistant` với quyền của tài khoản Admin đã gắn cho phòng Điều hành (`executive_admin_user_id`). Chưa gắn thì không chạy và báo lý do.
2. Lượt theo lịch chỉ được dùng công cụ đọc: không nhắn khách, không tạo hay sửa đơn, không ghi kho tri thức.
3. **Khi AI lỗi:** thử lại 2 lần cách nhau 5 phút, vẫn lỗi thì gửi một dòng vào nhóm: "Báo cáo <tên> hôm nay chưa tạo được, em sẽ thử lại vào lượt sau."
4. Mẫu workflow có sẵn để chọn: tóm tắt đầu ngày, tồn kho thấp, đơn trễ hẹn giao.

## Không làm trong kế hoạch này

- Tin báo khách khi đơn hoàn thành hoặc đã giao: gắn với từng đơn, không phải việc theo giờ, giữ như hiện nay.
- Lệnh cũ `payment:dispatch-debt-workflow-report`: chưa workflow nào dùng nên không gửi gì. Để nguyên, dọn sau khi Đợt 2 chạy ổn.

## Đưa lên VPS

1. Build giao diện ở máy local rồi chép lên, `migrate --force`, `config:cache`, `route:cache`.
2. `ai-workflow:install-system`: tạo và bật workflow "Báo nợ mỗi sáng". **Bỏ sót bước này thì không còn tin báo nợ**, vì lịch cứng đã gỡ.
3. Thêm riêng `order.list_due_debts` vào công cụ đang bật của Center Agent.
4. `queue:restart`.

Đưa lên ngoài khung 09:55–10:05 để không trùng lúc đổi từ lịch cũ sang lịch mới.

## Khác với bản lập ban đầu

- Phòng nhận tin chọn trên node Kích hoạt (`room_id`), không phải tham số của công cụ gửi. Để trống thì gửi vào phòng Điều hành mới nhất.
- Cột `slot_at` dùng `dateTime`: MariaDB tự đổi giá trị cột `timestamp` đầu tiên mỗi lần cập nhật dòng, làm mất chốt chống chạy trùng.
- Lượt đang chạy mà tiến trình bị ngắt thì ghi lỗi và báo, không chạy lại, vì không biết chắc tin đã gửi hay chưa.
- Quy trình đang tắt khi tới giờ được ghi `skipped`, nên bật lại không gửi bù.
- Bỏ API `order/debt-alerts/status`; thẻ trong Cài đặt đọc trạng thái từ API của AiWorkflow.
- `HasToolMetadataContract::impactLevel()` quyết định công cụ nào chỉ đọc. Công cụ chưa khai báo thì lượt theo lịch không được dùng.

## Nghiệm thu

- [x] Đổi giờ trên workflow rồi xuất bản: chạy đúng giờ mới, không cần sửa code.
- [x] Hai tiến trình lịch chạy cùng lúc: chỉ có một tin.
- [x] Máy chủ dừng lúc 10:00, chạy lại 10:30: vẫn gửi. Chạy lại lúc 13:00: không gửi, ghi `missed`.
- [x] Bấm chạy thử trên canvas: chỉ hiện nội dung xem trước, nhóm không nhận tin.
- [x] Đơn đã báo bằng cách cũ: không báo lại sau khi chuyển.
- [x] Không có đơn nợ tới hạn: không gửi gì.
- [ ] (Công cụ đã test, chưa hỏi thử với AI thật) Hỏi Center Agent trong nhóm "đơn nào giao quá 5 ngày chưa trả đủ": số đơn và số tiền khớp cách tính của tin báo nợ, có cả đơn đã báo, và không phát sinh tin báo nợ.
- [x] Agent tư vấn khách không gọi được hai công cụ nợ.
- [x] Người lạ nhắn vào kênh Điều hành: phòng của họ không xuất hiện trong danh sách chọn.
- [x] Tắt workflow: hôm sau không gửi.
- [x] AI lỗi ở báo cáo Đợt 3: nhóm nhận đúng một dòng báo, không lặp.
