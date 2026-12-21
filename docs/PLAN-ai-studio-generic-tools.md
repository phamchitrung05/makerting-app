# PLAN — Nâng cấp Generic Tool & Resource Registry cho AiAgentStudio

**Ngày lập:** 21/12/2026  
**Phạm vi:** Mở rộng `Modules/AiAgentStudio`, `Modules/Core` (Contract tùy chọn), `Modules/Order`, `Modules/Customer` và giao diện Vuexy trong `Modules/AiAgentStudio/resources/js/`.  
**Tham chiếu đặc tả:** `AIStudio-Implementation-Spec.md`, `AIStudio-Generic-Tool-Plan.md`.

---

## 1. Mục tiêu & Nguyên tắc kiến trúc

Mục tiêu là nâng cấp bộ **Generic Tool** tập trung tại `AiAgentStudio` để Agent (đặc biệt là Center Agent) có thể tự linh hoạt ghép truy vấn, lọc theo toán tử (`eq`, `gt`, `gte`, `lt`, `in`), đếm/tính tổng (`count`, `sum`, `group_by`) trên mọi nguồn dữ liệu (`QueryableEntity`) mà các module nghiệp vụ tự đăng ký — **không đẻ thêm Tool đọc lẻ** và **không phá vỡ kiến trúc module 1 chiều**.

### Nguyên tắc bắt buộc
1. **Không tạo Registry thứ hai:** Mở rộng trực tiếp `QueryableEntityRegistry` và `QueryableEntityContract` đang chạy (không tạo song song `ResourceRegistry` mới).
2. **Giữ đúng chiều phụ thuộc 1 chiều:**
   - Code **lõi dùng chung** (`GenericTools`, Registry, Validator, Planner, Aggregate) nằm tại `Modules/AiAgentStudio`.
   - **Nguồn dữ liệu (`Entities`), báo cáo (`Reports`), Tool đặc thù (`Tools`), Preset, Skill** nằm trong `Modules/{Module}/app/Ai/` của chính module sở hữu và tự đăng ký qua `RegisterAiStudio.php`.
3. **Tách rõ Dữ liệu vs Hành động:**
   - **Dữ liệu (đọc/lọc/đếm/gom nhóm)** → đi qua bộ Generic Tool (`list_resources`, `describe_resource`, `query_data`, `aggregate_data`).
   - **Hành động đặc thù (gửi Zalo, tạo ảnh, chuyển nhân viên, tạo đơn, tính giá)** → giữ dạng Specific/Integration Tool gọi trực tiếp qua `AgentToolRegistry` + `AuthorizedSdkToolWrapper`.
4. **Tương thích ngược hoàn toàn:** Dùng interface phụ tùy chọn (`Has*Contract`) ở `Modules/Core/app/Contracts/` để 13 entity và 14 tool hiện tại không bắt buộc phải sửa đồng loạt trong 1 lần.

---

## 2. Hiện trạng trước khi triển khai (Baseline)

- **Số Tool đang đăng ký:** **14 Tool** *(đã hoàn tất gộp `omni_inbox.search_approved_qa` về `studio.search_knowledge` ngày 21/12/2026 qua migration `2026_12_21_000001_replace_legacy_search_approved_qa_tool_in_ai_agents_table.php`)*:
  - **Generic (6):** `studio.query_data`, `studio.executive_summary`, `studio.search_knowledge`, `studio.save_knowledge`, `studio.delegate_agent`, `system.health_check`
  - **Specific (6):** `omni_inbox.get_conversation_context`, `omni_inbox.search_messages`, `omni_inbox.archive_message_media`, `omni_inbox.escalate_to_staff`, `omni_inbox.update_contact_info`, `omni_inbox.reply_quote`
  - **Integration (2):** `omni_inbox.send_message`, `media.generate_image`
- **Số nguồn dữ liệu (`QueryableEntity`) đã đăng ký:** **13 entity** (`order`, `order_management`, `customer`, `customer_stock`, `inventory`, `payment`, `shipping`, `product`, `inbox_conversation`, `task_run`, `media`, `visual_style`, `writing_style`).
- **Số `ReportMetricProvider` đã đăng ký:** **8 domain** (`order`, `customer`, `customer_stock`, `inventory`, `payment`, `shipping`, `omni_inbox`, `task_center`).
- **Thư mục AI chuẩn:** 13 module có AI đều tuân thủ `Modules/{Module}/app/Register/RegisterAiStudio.php` và `Modules/{Module}/app/Ai/{Entities,Reports,Tools,Skills,Presets}/`.

### Khoảng trống cần giải quyết
1. `AgentToolRegistry::register()` và `QueryableEntityRegistry::register()` đang ghi đè âm thầm nếu 2 class khác nhau trùng key (`$this->tools[$key] = $tool;` / `$this->entities[$key] = $entity;`).
2. `StudioToolContract` chưa có phân loại `tool_type` (`generic` / `specific` / `integration`) và `impact_level` (`read` / `write` / `external`).
3. `studio.query_data` chưa hỗ trợ toán tử `op` (`eq`, `gt`, `gte`, `lt`, `in`), chưa có `has_more` / `next_cursor`, chưa trả `trace_id` trong response JSON, chưa báo lỗi mã chuẩn khi truyền trường cấm hoặc toán tử lạ.
4. Chưa có Generic Tool `studio.aggregate_data` (`count`, `sum`, `group_by` động), `studio.list_resources`, `studio.describe_resource`.
5. Frontend `AiAgentStudio` chưa có trang **Nguồn dữ liệu (`Resources`)**, chưa có **Preview chỉ đọc**, và `AiToolList.vue` chưa có bộ lọc theo loại Tool.

---

## 3. Ánh xạ từ Đặc tả → Dự án thực tế

| Khái niệm trong Plan gốc | Thành phần thực tế trong Repo |
|---|---|
| `ResourceRegistry` / `ResourceContract` | Mở rộng `QueryableEntityRegistry` & `QueryableEntityContract` |
| `OrderAIProvider` / `CrmAIProvider` | Dùng lại `Modules/Order/app/Register/RegisterAiStudio.php` & `Modules/Customer/app/Register/RegisterAiStudio.php` |
| `Modules/AIStudio/GenericTools/` | Tạo `Modules/AiAgentStudio/app/GenericTools/` |
| `resources/js/pages/ai-studio/resources/` | Đặt trong module: `Modules/AiAgentStudio/resources/js/pages/resources/` + `navigation.js` |
| `orders` & `customers` mẫu | Dùng `order`, `order_management`, `customer` thật của dự án |

---

## 4. Danh sách Task chi tiết

### Task 1 — Chuẩn hóa phân loại Tool & chống ghi đè Registry (`GT1`)
- **Mục tiêu:** Chặn xung đột key khi đăng ký, gắn nhãn rõ 3 nhóm Tool (`generic` / `specific` / `integration`) mà không làm gãy code cũ.
- **Công việc:**
  1. Tạo interface tùy chọn `Modules/Core/app/Contracts/HasToolMetadataContract.php`:
     - `toolType(): string` (`generic` | `specific` | `integration`)
     - `impactLevel(): string` (`read` | `write` | `external`)
     - *(Không sửa trực tiếp `StudioToolContract` để 14 Tool cũ hoặc module bên ngoài không bị lỗi `missing method`.)*
  2. Triển khai phân loại cho **14 Tool hiện có** (6 `generic`, 6 `specific`, 2 `integration`) và xuất thêm `tool_type`, `impact_level` trong `AgentToolRegistry::toMetadataList()`.
  3. Chống ghi đè âm thầm trong `AgentToolRegistry::register()` và `QueryableEntityRegistry::register()`:
     - Đăng ký lại **cùng class** (idempotent khi boot/reload/test) → bỏ qua an toàn.
     - Đăng ký **khác class** nhưng **trùng key** → ném `InvalidArgumentException` chỉ rõ 2 class đang xung đột.
- **File chính:**
  - `Modules/Core/app/Contracts/HasToolMetadataContract.php` *(mới)*
  - `Modules/AiAgentStudio/app/Registries/AgentToolRegistry.php`
  - `Modules/AiAgentStudio/app/Registries/QueryableEntityRegistry.php`
  - `Modules/AiAgentStudio/app/Http/Controllers/AiAgentCatalogController.php`
- **Nghiệm thu:** `G01` (đăng ký lặp cùng định nghĩa an toàn; khác class trùng key báo lỗi rõ ràng).

---

### Task 2 — Xây dựng lõi `GenericTools`, hỗ trợ `op`, `DateRangeResolver` & `aggregate_data` (`GT2` & `GT3`)
- **Mục tiêu:** Gom toàn bộ logic Generic Tool vào `Modules/AiAgentStudio/app/GenericTools/` để LLM tùy biến lọc, đếm, cộng tổng và phân nhóm bằng SQL trực tiếp.
- **Công việc:**
  1. Thêm config tập trung `Modules/AiAgentStudio/config/generic_tools.php`:
     - `default_limit` (20), `max_limit` (100), `max_filters` (10), `max_in_values` (50), `max_groups` (100), `default_timezone` (`Asia/Ho_Chi_Minh`).
  2. Thêm 2 contract tùy chọn ở `Modules/Core/app/Contracts/`:
     - `SupportsTypedFiltersContract` — khai báo schema từng field (`type`, `unit`, `filter_ops`, `sortable`, `groupable`, `aggregate_ops`) và nhận danh sách filter đã kiểm duyệt `[{field, op, value}]`.
     - `SupportsAggregationContract` — thực thi `aggregate(AggregatePlan $plan, AgentExecutionContextContract $context)` (`count`, `sum`, `group_by`).
  3. Tạo bộ lõi trong `Modules/AiAgentStudio/app/GenericTools/`:
     - `Validation/FilterValidator.php`: kiểm tra `field`, `op`, kiểu dữ liệu, giới hạn; trả mã lỗi chuẩn (`INVALID_FILTER`, `FIELD_FORBIDDEN`, `QUERY_LIMIT_EXCEEDED`) thay vì bỏ qua âm thầm.
     - `Support/DateRangeResolver.php`: chuẩn hóa múi giờ `Asia/Ho_Chi_Minh`, luôn dùng khoảng nửa mở **`[day_start, next_day_start)`** (không dùng `<= endOfDay()`).
     - `Application/AggregateExecutor.php`: xử lý `count`, `sum`, `group_by` qua `SupportsAggregationContract`, kiểm quyền trước khi chạy, trả `0` khi tập rỗng, trả lỗi quyền khi thiếu quyền (tuyệt đối không trả `0` khi bị từ chối quyền).
     - Bổ sung `has_more`, `next_cursor` (ổn định theo khóa chính khi trùng sort) và `trace_id` trong phản hồi.
  4. Mở rộng `StudioDataQueryExecutor.php` & `studio.query_data` để chấp nhận song song:
     - Format cũ: `filters_json` (key-value phẳng — giữ tương thích ngược).
     - Format mới: `filters: [{field, op, value}]`.
  5. Đăng ký thêm 3 Generic Tool mới (đủ bộ 4 Generic Tool chuẩn Spec):
     - `studio.list_resources` — chỉ liệt kê các entity Agent được phép xem (`allowed_query_entities` + quyền Spatie).
     - `studio.describe_resource` — trả schema chi tiết (fields, types, ops, aggregate, group_by, giới hạn) đã lọc theo quyền.
     - `studio.aggregate_data` — thực thi `count`, `sum`, `group_by` động.
     - *(Giữ `studio.executive_summary` cho báo cáo cố định nhanh của Center Agent.)*
- **Nghiệm thu:** `G02`, `G03`, `G04`, `G07`, `G08`, `G09`, `G10`, `G12`, `G13`.

---

### Task 3 — Nâng cấp các Entity ưu tiên (`Order`, `Customer` + tùy chọn `order_item`)
- **Mục tiêu:** Chứng minh 1 bộ Generic Tool trả lời đủ các tình huống kinh doanh thực tế trên dữ liệu thật.
- **Công việc:**
  1. `Modules/Order/app/Ai/Entities/OrderQueryEntity.php` & `OrderManagementQueryEntity.php`:
     - Triển khai `SupportsTypedFiltersContract` + `SupportsAggregationContract`.
     - Mở lọc `created_at` (`gte`, `lt`), `status` (`eq`, `in`), `payment_status` (`eq`, `in`), `total_amount` (`gt`, `gte`, `lt`).
     - Mở `aggregate`: `count` (không đếm trùng khi nối `items`), `sum(total_amount)`, `group_by` (`status`, `payment_status`, `customer_id`).
     - Giữ tuyệt đối nguyên tắc ẩn `internal_note` ở `OrderQueryEntity` (chỉ có ở `OrderManagementQueryEntity` với quyền `order.manage`).
  2. `Modules/Customer/app/Ai/Entities/CustomerQueryEntity.php`:
     - Triển khai `SupportsTypedFiltersContract` + `SupportsAggregationContract`.
     - Mở lọc `created_at` (`gte`, `lt`), `last_order` (`lt`, `gte` — phục vụ *"khách chưa mua lại trong 30 ngày"*), giữ tìm `keyword` theo `address` (*"Quy Nhơn"*).
     - Mở `count` theo kỳ (*"khách mới hôm nay"*).
  3. *(Tùy chọn)* Tạo `Modules/Order/app/Ai/Entities/OrderItemQueryEntity.php` (`order_item`) hỗ trợ `sum(quantity)`, `sum(line_total)`, `group_by(product_id, product_name)` để trả lời *"thống kê sản phẩm bán chạy"*.
  4. Cập nhật `CentralAssistantPreset.php`: bật `studio.aggregate_data` (và `studio.list_resources`, `studio.describe_resource` khi cần) cho Center Agent; **không** tự mở rộng quyền cho Agent tư vấn.
- **Nghiệm thu:** `G03`, `G04`, `G05`, `G06`, `G15`.

---

### Task 4 — Giao diện quản trị Vuexy tập trung (`GT4`)
- **Mục tiêu:** Quản lý chặt chẽ Tool, Nguồn dữ liệu (`Resources`) và chạy thử chỉ đọc ngay trên giao diện Admin.
- **Công việc:**
  1. **Nâng cấp trang Tool** (`Modules/AiAgentStudio/resources/js/views/AiToolList.vue`):
     - Thêm cột & bộ lọc **Loại Tool** (`Generic` / `Specific` / `Integration`) và **Mức tác động** (`read` / `write` / `external`).
  2. **Thêm màn hình `Nguồn dữ liệu` (`Resources`):**
     - Thêm menu vào `Modules/AiAgentStudio/resources/js/navigation.js`.
     - Tạo `Modules/AiAgentStudio/resources/js/pages/resources/index.vue` & `views/AiResourceList.vue` hiển thị: module sở hữu, danh sách trường (`type`, `unit`), toán tử `op`, phép `aggregate`/`group_by`, quyền Spatie bắt buộc, danh sách Agent đang được cấp.
  3. **Thêm API & UI `Preview / Playground` chỉ đọc:**
     - Backend: `POST /api/v1/admin/ai-agent-studio/query-entities/{key}/preview` *(chạy qua chính `StudioDataQueryExecutor` / `AggregateExecutor`, hỗ trợ chọn mô phỏng theo 1 Agent cụ thể — luôn áp giao quyền người thử ∩ Agent; không mở endpoint chạy SQL)*.
     - Frontend: chọn chế độ `query` / `aggregate`, filter builder (`field` + `op` + `value`), xem bảng kết quả phân trang + JSON thô + `trace_id`.
  4. **Cải thiện dialog chọn Tool/Resource khi sửa Agent:** hiển thị nhãn `Generic`/`Specific`/`Integration` và cảnh báo nếu quyền chưa khớp.
- **Nghiệm thu:** `G14`, kiểm tra `npx eslint` và `npm run build` sạch lỗi.

---

### Task 5 — Kiểm thử nghiệm thu & Vận hành (`GT5`)
- **Mục tiêu:** Xác nhận số liệu chính xác, không lộ dữ liệu, không hồi quy trước khi lên VPS.
- **Công việc:**
  1. Unit/Feature test cho `GenericTools` bám theo `G01–G16`:
     - Ranh giới `00:00` ngày kế tiếp (`< next_day_start`).
     - Không đếm trùng đơn hàng khi có nhiều dòng sản phẩm.
     - Lọc `payment_status = unpaid` + `total_amount > 1.000.000`.
     - Tập rỗng trả `0`, thiếu quyền trả lỗi `permission_denied` / `FIELD_FORBIDDEN`.
     - Sai `op`, sai kiểu, trường cấm bị chặn trước khi query DB.
     - Preview theo Agent hạn chế không mở rộng phạm vi quyền.
     - Chống ghi đè key khác class trong Registry.
  2. Chạy hồi quy `AiAgentStudio` + `OmniInbox`.
  3. Kiểm tra `eslint`, `npm run build`.
  4. Ghi nhận hướng dẫn bật/tắt (qua config hoặc quyền Agent) và triển khai VPS khi chủ hệ thống xác nhận.

---

## 5. Lộ trình thực hiện theo đợt

- **Đợt 1 (Backend lõi — ưu tiên):** Task 1 → Task 2 → Task 3 (+ test PHPUnit xanh).
- **Đợt 2 (Frontend Vuexy):** Task 4 (`AiToolList`, trang `Nguồn dữ liệu`, `Preview / Playground`) + `eslint` & `build`.
- **Đợt 3 (Nghiệm thu & Deploy):** Task 5 + chạy migration `2026_12_21_000001_replace_legacy_search_approved_qa_tool_in_ai_agents_table.php` trên VPS + deploy.

---

## 6. Chiến lược khôi phục (Rollback)
- Toàn bộ nâng cấp dùng **interface phụ tùy chọn** và **không xóa dữ liệu cũ**.
- Nếu phát sinh vấn đề sau khi phát hành: tắt quyền gọi `studio.aggregate_data` / `studio.list_resources` / `studio.describe_resource` trên Agent (hoặc flag trong `config/generic_tools.php`); `studio.query_data` với `filters_json` cũ và `studio.executive_summary` vẫn hoạt động bình thường.
