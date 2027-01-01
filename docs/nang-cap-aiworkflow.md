# Kế hoạch Nâng cấp Toàn diện Module `AiWorkflow`: Chuẩn hóa Phân cấp 4 Nhóm Node, Tách `PHP Tool` / `AI Tool` Theo Form Động & Bộ Đọc Ý Định Mềm Mại

- **Mã tài liệu:** `PLAN-AI-WORKFLOW-V2`
- **Tệp lưu trữ:** `docs/nang-cap-aiworkflow.md`
- **Ngày lập:** 31/12/2026
- **Trạng thái:** **HOÀN TẤT CHỜ DUYỆT COMMIT (Giai đoạn 1 ✅ · Giai đoạn 2 ✅ · Giai đoạn 3 ✅ · Giai đoạn 4 ✅)**
- **Phạm vi tác động:**
  - `Modules/Core` (Tầng 0 — Contracts & Trait khai báo Schema Tool dùng chung)
  - `Modules/AiAgentStudio` (Tầng 3 — Xuất metadata & schema field của Tool cho Workflow)
  - `Modules/AiWorkflow` (Tầng 3 — 4 Lớp Nhóm Node, `AiToolActionNode`, `WorkflowIntentClassifier`, tách gọn Inspector Drawer & Form động)
  - `Modules/OmniInbox`, `Modules/Order`, `Modules/Product`, `Modules/Imposition`, `Modules/Media`, `Modules/VisualStyle` (Gắn Contract Opt-in cho Tool & gỡ mảng từ khóa cứng ở cầu nối)
- **Quy chuẩn kiến trúc bắt buộc:**
  - [ARCHITECTURE.md](architecture/ARCHITECTURE.md) (Phân tầng 4 lớp một chiều, tuyệt đối không phụ thuộc ngược chéo module)
  - [BACKEND_FOLDER_NAMING_STANDARD.md](architecture/BACKEND_FOLDER_NAMING_STANDARD.md) (Controller `< 350` dòng, Service/Executor `< 450` dòng, tách `Services/<SubDomain>/`)
  - [FRONTEND_FOLDER_NAMING_STANDARD.md](architecture/FRONTEND_FOLDER_NAMING_STANDARD.md) (Tiền tố module `AiWorkflow*`, dùng `AppTextField` / `AppSelect` / `AppTextarea`, icon `tabler-*`, không sửa tay file auto-import)
  - [VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md](architecture/VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md) (`BaseResponse`, block comment tiếng Việt đầy đủ)

---

## 1. Bối cảnh & 4 Điểm Nghẽn Thực Tế Cần Giải Quyết

Qua đối chiếu trực tiếp mã nguồn hiện tại của `Modules/AiWorkflow`, `Modules/AiAgentStudio` và `Modules/OmniInbox`, hệ thống đang gặp **4 điểm nghẽn lớn** khi mở rộng quy mô quy trình tư vấn bán hàng & thiết kế cảm xúc:

### 1.1. Tầng kế thừa Node đang "phẳng", thiếu Lớp Nhóm hành vi & UI bị khóa cứng
- Ở Backend, `AbstractWorkflowNodeExecutor` chỉ là một lớp phẳng đọc ngược metadata về Enum cứng `WorkflowNodeType`. Chưa có **các lớp cha trừu tượng theo từng nhóm hành vi** nên những cơ chế sống còn (như nội suy biến `{{ slots.* }}`, khóa chống chạy đúp `idempotency`, chặn ghi dữ liệu thật khi chạy `Shadow Mode`, bắt lỗi AI tạm thời `AiGatewayException` để Queue tự retry, hay cơ chế neo dừng `pause`) đang viết rải rác ở từng Node.
- Ở Frontend, `AiWorkflowNodeInspectorDrawer.vue` đang phình lên **1.014 dòng** với chuỗi `v-if / v-else-if` khóa cứng cho 8 loại Node và chưa tự render `configSchema()` khi có Node mới kế thừa đăng ký vào.

### 1.2. Node `Chạy công cụ (PHP Tool)` bị dồn cục toàn bộ 34 Tool của AI Studio
- `AiWorkflowCatalogController` đang xuất toàn bộ 34 `StudioToolContract` vào chung ô chọn của Node `PHP Tool` (vốn gắn nhãn **`PHP · 0 token`**), dẫn tới 2 bất cập:
  1. **Trà trộn cả Tool gọi AI tốn phí/token:** như `media.generate_image` (vẽ ảnh AI), `visual_style.propose_exploration_pack` (phối mẫu thiết kế), `product.match_catalog` (gọi LLM khớp sản phẩm), `studio.delegate_to_agent`.
  2. **Lẫn cả Tool nội bộ chỉ dành cho LLM lúc chat:** như `studio.list_resources`, `studio.describe_resource`, `inbox.escalate_to_staff` (trùng với Node Chuyển giao), `workflow.toggle_status`.

### 1.3. Chọn Tool không tự sinh ô nhập liệu (Field) — phải nhớ và gõ tay tên biến
- Khi chọn một Tool trong Node `PHP Tool`, giao diện chỉ hiện bảng `key - value` trống. Người dựng quy trình phải tự nhớ chính xác tên biến tiếng Anh (`entity`, `keyword`, `days`, `width_mm`, `height_mm`...) để gõ tay, rất dễ gõ sai chính tả gây lỗi lúc chạy thật — trong khi bản thân từng Tool đã có sẵn định nghĩa tham số cho LLM.

### 1.4. Ba ổ từ khóa nghiệp vụ code cứng trong PHP làm mất độ linh hoạt cho tư vấn cảm xúc & thiết kế
1. **`WorkflowDispatchBridge::DIRECT_OWNER_ORDER_KEYWORDS` (`Modules/OmniInbox`):** Găm cứng 26 cụm từ đơn hàng (`lên đơn`, `phiếu báo giá`...) bằng `str_contains()`. Vừa **sai khi gặp câu phủ định** (VD chủ shop dặn *"@Hoa khoan lên đơn vội, hỏi thêm gu màu của khách đã"* → bị hiểu nhầm là lệnh lên đơn và hủy oan phiên Workflow), vừa **vi phạm tính trung lập** của cầu nối khi mở rộng sang các Workflow tư vấn thiết kế, duyệt mẫu, CSKH.
2. **`WorkflowEntryGuardEvaluator::DEFAULT_BUYING_KEYWORDS` (`Modules/AiWorkflow`):** Khách hàng mảng thiết kế/quà tặng thường mở lời bằng câu chuyện cảm xúc (*"Sắp tới chị ra dòng trà thảo mộc cho mẹ bầu, muốn tìm bao bì mộc mạc an yên..."*) không chứa chữ *"báo giá"* hay *"in tem"*. Khi `ai_entry_fallback` mặc định tắt, Workflow bỏ lọt không kích hoạt.
3. **`AgentStepResumeClassifier::CHANGE_SIGNAL_WORDS` (`Modules/AiWorkflow`):** Chặn cứng bằng các từ `đổi, sửa, thêm, bớt...` khiến những câu phản hồi tự nhiên của khách như *"500 cái thôi em nhé"* hoặc *"Làm tông nền trầm ấm sang hơn xíu"* không kích hoạt kiểm tra cập nhật thông số.

---

## 2. Kiến trúc Đích & Cam kết Tương thích Ngược 100%

### 2.1. Sơ đồ Tổng thể Kiến trúc Nâng cấp

```mermaid
flowchart TD
    subgraph T0["Tầng 0: Modules/Core (Contracts & Trait Dùng Chung)"]
        WNC["WorkflowNodeContract\n(Gộp Executor + Definition + groupKey)"]
        STC["StudioToolContract"]
        WCTC["WorkflowCallableToolContract (Opt-in)\n+ Trait ExposesWorkflowToolSchema\n- workflowExecutionKind(): 'php' | 'ai'\n- workflowFieldsSchema(): 1 nguồn sinh cả LLM Schema & UI Form"]
        STC -. "Chỉ Tool nào cho phép chạy\ntrong Node mới gắn" .-> WCTC
    end

    subgraph Intent["Cổng Đọc Ý Định 2 Tầng (Không Từ Khóa Nghiệp Vụ Cứng)"]
        RAW["Tin nhắn Khách / Chỉ thị @tag Chủ shop"]
        FAST["Tầng 1 (PHP 0ms · 0đ):\nChỉ lọc Rác kỹ thuật (Tin rỗng, thuần Sticker, câu chào 1–2 chữ)"]
        AICLS["Tầng 2 (WorkflowIntentClassifier · Model Flash/Lite ~0.4s):\n- Phân loại @tag Chủ shop (Tiếp tục WF vs Thoát lên Agent trực tiếp)\n- Đọc hiểu cảm xúc/nhu cầu mở đúng Workflow\n- Nhận diện khách đổi thông số / tinh chỉnh gu thiết kế"]
        RAW --> FAST --> AICLS
    end

    subgraph Groups["Tầng 3: Modules/AiWorkflow — 4 Lớp Nhóm Node Trừu Tượng"]
        G1["1. AbstractTriggerNode\n(Kích hoạt · PHP 0 token)"]
        G2["2. AbstractPhpLogicNode\n(Công cụ & Logic PHP · 0 token\nNội suy biến + Idempotency + Chắn Shadow)"]
        G3["3. AbstractAiNode\n(Trí tuệ AI · LLM / Image Gen\nTự Retry lỗi AI tạm thời + Ghi AiRun)"]
        G4["4. AbstractFlowPauseNode\n(Chờ & Chuyển giao · Neo phiên & Timeout)"]
        WNC --> G1 & G2 & G3 & G4
    end

    subgraph Nodes["9 Node Cụ Thể Trên Thanh Palette"]
        G1 --> N1["TriggerNode ('trigger')"]
        G2 --> N2["ToolActionNode ('tool_action')\nÔ Select chỉ hiện Tool kind = 'php' + Form Field động"]
        G2 --> N3["ConditionNode ('condition')"]
        G3 --> N4["AiRouterNode ('ai_router')"]
        G3 --> N5["AgentStepNode ('agent_step')"]
        G3 --> N6["AiToolActionNode ('ai_tool_action' — MỚI)\nÔ Select chỉ hiện Tool kind = 'ai' + Form Field động"]
        G4 --> N7["CollectBrief / FollowupWait / HandoffEscalate"]
    end

    WCTC == "kind = 'php' + fields" ==> N2
    WCTC == "kind = 'ai' + fields" ==> N6
    AICLS ==> N1 & N5
```

### 2.2. Nguyên tắc Phân quyền Độc lập giữa Workflow Node và AI Agent
- **Độc lập hoàn toàn với `enabled_tools_json` của AI Agent kênh:** Node `PHP Tool` (`tool_action`) và Node `AI Tool` (`ai_tool_action`) được động cơ `WorkflowGraphRunner` gọi trực tiếp từ `AgentToolRegistryContract`. Nhờ vậy, Chủ shop có thể **tắt** không cho Agent tư vấn tự ý gọi các tool nhạy cảm/tốn phí (như sinh ảnh AI, phối mẫu, tạo đơn nháp) khi chat tự do, nhưng khi đi đúng vào bước trên đường ray Workflow thì Node vẫn chạy chuẩn xác 100%.
- **Giữ chặt bảo mật Spatie RBAC:** Khi thực thi Node Tool, hệ thống kiểm tra `requiredPermission()` dựa trên `$input->userId ?? $context['workflow_owner_id']` (người tạo/xuất bản Workflow), ngăn chặn nhân viên không đủ quyền tự dựng quy trình vượt cấp.

### 2.3. Cam kết Tương thích Ngược 100% (0 Gãy Quy trình Đang Chạy)
1. **Không đổi mã `type` và cấu trúc lưu DB của các Node cũ:**
   - Node Công cụ PHP giữ nguyên `type = 'tool_action'`, `data.tool_key`, `data.arguments` và 2 cổng `success` / `error`.
   - Toàn bộ quy trình hiện có trong DB (`sales_sticker_decal_quote`, `sales_order_flex_consult_design` bản `published v1`), quy trình hệ thống `order_debt_alert_daily` và bộ Starter Templates chạy tiếp bình thường mà **không cần migrate sửa dữ liệu `graph_json` cũ**.
2. **Lớp đệm Legacy Fallback an toàn:**
   - Nếu một phiên bản quy trình cũ đã xuất bản gọi một `tool_key` cũ hoặc có truyền thêm tham số ngoài schema mới, bộ thực thi vẫn cho chạy bình thường (chỉ chặn nghiêm khi tạo/xuất bản phiên bản mới trên Canvas nếu chọn sai loại `php` vs `ai`), và giao diện hiển thị khu vực *"Tham số bổ sung (cũ)"* để không bao giờ làm mất cấu hình đã lưu.

---

## 3. Đặc tả Thiết kế Kỹ thuật Chi tiết

### 3.1. Tầng 0 (`Modules/Core`) — Hệ Hợp đồng Node & Opt-in Tool Schema

1. **Chuẩn hóa `Modules\Core\Contracts\WorkflowNodeContract`:**
   - Kế thừa cả `WorkflowNodeExecutorContract` và `HasWorkflowNodeDefinitionContract` (giữ nguyên 2 interface cũ để không phá bất kỳ nơi nào đang type-hint).
   - Chuẩn hóa 4 hằng số nhóm gốc cho phương thức `groupKey(): string`:
     - `GROUP_TRIGGER = 'trigger'` (*Kích hoạt*)
     - `GROUP_AI = 'ai'` (*Trí tuệ AI*)
     - `GROUP_PHP_LOGIC = 'php_logic'` (*Công cụ & Logic PHP*)
     - `GROUP_FLOW_PAUSE = 'flow_pause'` (*Chờ & Chuyển giao*)

2. **Hợp đồng Opt-in cho Tool: `Modules\Core\Contracts\WorkflowCallableToolContract`:**
   - Chỉ những `StudioToolContract` nào `implements WorkflowCallableToolContract` mới được xuất hiện trong ô Select của Node Workflow:
     ```php
     interface WorkflowCallableToolContract
     {
         public const KIND_PHP = 'php'; // Thuần PHP / DB / Python nội bộ — 0 token LLM
         public const KIND_AI  = 'ai';  // Có gọi LLM hoặc Model Sinh ảnh AI

         /** Bản chất thực thi thực sự của Tool để phân vào đúng Node PHP Tool hay AI Tool. */
         public function workflowExecutionKind(): string;

         /** Nhãn nhóm nghiệp vụ tiếng Việt hiển thị gom nhóm trong ô Select (vd: 'Đơn hàng & Báo giá'). */
         public function workflowCategoryLabel(): string;

         /**
          * Khai báo danh sách các trường tham số đầu vào của Tool.
          *
          * Mỗi phần tử gồm:
          * - key: string (tên tham số truyền vào handle)
          * - label: string (nhãn tiếng Việt hiển thị trên Form)
          * - type: 'text' | 'textarea' | 'number' | 'integer' | 'boolean' | 'select' | 'tags' | 'json'
          * - description: string (mô tả dùng chung cho cả LLM JsonSchema & hint trên UI)
          * - required: bool (mặc định false)
          * - default: mixed (giá trị mặc định khi vừa chọn Tool)
          * - placeholder: ?string (ví dụ: '{{ slots.qty }}')
          * - options: ?list<array{value: string|int, label: string}> (dành cho type = 'select')
          *
          * @return list<array<string, mixed>>
          */
         public function workflowFieldsSchema(): array;
     }
     ```

3. **Trait Dùng chung `Modules\Core\Traits\ExposesWorkflowToolSchema` (Viết Schema 1 lần cho cả LLM & UI):**
   - Cung cấp hàm `buildSdkSchemaFromWorkflowFields(JsonSchema $schema): array`: tự động dịch `workflowFieldsSchema()` sang đúng đối tượng `JsonSchema` (`string()`, `integer()`, `number()`, `boolean()`, `enum()`, `required()`, `description()`) để `toSdkTool()` tái sử dụng trực tiếp — **xóa bỏ hoàn toàn rủi ro sửa tham số Tool mà quên sửa Form UI**.
   - Cung cấp hàm `validateWorkflowToolArguments(array $arguments, bool $strict): array`: tự động kiểm tra các trường `required` (chấp nhận cả giá trị tĩnh lẫn chuỗi biến nội suy `{{ ... }}`) để `WorkflowGraphValidator` báo lỗi ngay trên Canvas trước khi xuất bản.

4. **Hợp đồng Phân loại Chỉ thị Cầu nối: `Modules\Core\Contracts\WorkflowTurnClassifierContract`:**
   - Đặt ở `Modules/Core` để `Modules/OmniInbox` (Tầng 4) gọi xuống `Modules/AiWorkflow` (Tầng 3) phân loại tin nhắn `@tag` của Chủ shop mà không cần import class của `AiWorkflow` và không cần giữ mảng từ khóa `DIRECT_OWNER_ORDER_KEYWORDS` trong `OmniInbox`.

---

### 3.2. Phân loại Rạch ròi Danh mục Tool Hiện có trong Hệ thống

| Phân nhóm | Danh sách Tool cụ thể | Hiển thị ở đâu? |
| :--- | :--- | :--- |
| **Nhóm A — `KIND_PHP` (`0 token`)**<br>*(Gắn `WorkflowCallableToolContract` với `KIND_PHP`)* | • `studio.query_data` *(Tra cứu dữ liệu hệ thống theo Entity)*<br>• `studio.aggregate_data` *(Thống kê / Đếm / Tổng hợp số liệu)*<br>• `studio.search_knowledge` *(Tìm trong Kho Tri thức)*<br>• `order.upsert_draft_from_chat` *(Tạo / Cập nhật Đơn hàng nháp)*<br>• `order.render_quote_image` *(Kết xuất ảnh Phiếu báo giá PNG bằng GD/HTML)*<br>• `order.list_due_debts` *(Liệt kê đơn đến hạn công nợ)*<br>• `order.send_debt_alert` *(Gửi cảnh báo công nợ phòng Điều hành)*<br>• `imposition.quote` *(Tính bình trang & Báo giá nhanh theo kích thước)*<br>• `media.attach_library_image` *(Đính kèm ảnh có sẵn từ Thư viện Media)*<br>• `inbox.update_contact_info` *(Cập nhật SĐT / Địa chỉ hồ sơ khách)*<br>• `visual_style.search` *(Tìm kiếm Visual Style & Chất liệu Hybrid)*<br>• `visual_style.resolve_mix` *(Phối trộn công thức 8 DNA 4 lớp — 0đ)*<br>• `visual_style.select_taste_variant` *(Khóa phương án & Lưu hồ sơ gu khách)* | Chỉ hiện trong ô Select của **Node Chạy công cụ PHP (`tool_action`)** |
| **Nhóm B — `KIND_AI` *(Có gọi LLM / Sinh ảnh)***<br>*(Gắn `WorkflowCallableToolContract` với `KIND_AI`)* | • `media.generate_image` *(Sinh ảnh AI trực tiếp lưu Media)*<br>• `visual_style.propose_exploration_pack` *(Lập & Sinh bộ ảnh đa phương án bắt gu)*<br>• `product.match_catalog` *(Khớp sản phẩm đời thường bằng LLM + fallback)*<br>• `imposition.analyze_and_quote` *(Tách nền Vision/Python ảnh mẫu & tính bình file)*<br>• `studio.executive_summary` *(Tổng hợp báo cáo điều hành bằng AI)*<br>• `studio.search_web` & `studio.search_web_images` *(Tìm kiếm Web / Ảnh tham khảo)* | Chỉ hiện trong ô Select của **Node Chạy công cụ AI (`ai_tool_action`)** |
| **Nhóm C — Nội bộ Chat Agent**<br>*(KHÔNG gắn `WorkflowCallableToolContract`)* | • `studio.list_resources`, `studio.describe_resource`, `studio.save_knowledge`, `studio.system_health_check`, `studio.delegate_to_agent`<br>• `inbox.escalate_to_staff`, `inbox.reply_quote`, `inbox.send_message`, `inbox.get_conversation_context`, `inbox.search_messages`, `inbox.archive_message_media`<br>• `workflow.control_run`, `workflow.inspect_runs`, `workflow.toggle_status` | **Ẩn hoàn toàn khỏi Node Tool của Workflow** *(chỉ dùng cho Agent khi trò chuyện)* |

---

### 3.3. Tầng 3 (`Modules/AiWorkflow`) — 4 Lớp Nhóm Node & Nhân Chạy Tool Dùng Chung

Tổ chức lại thư mục `Modules/AiWorkflow/app/Services/Nodes/` sạch sẽ, mỗi file `< 350` dòng:

1. **`Services/Nodes/Groups/` (4 Lớp Nhóm Trừu Tượng kế thừa `AbstractWorkflowNodeExecutor`):**
   - **`AbstractTriggerNode`**: cố định `groupKey() = 'trigger'`, `category() = 'trigger'`, `executionMode() = 'php'`, `pausesExecution() = false`, `allowedSourceHandles() = ['out']`.
   - **`AbstractPhpLogicNode`**: cố định `groupKey() = 'php_logic'`, `executionMode() = 'php'`, đóng gói sẵn helper `interpolateArguments()`, kiểm tra khóa `idempotency` qua `WorkflowRunStateManager`, chắn an toàn `Shadow Mode` và định tuyến cổng `error` (`routeErrorOrFail()`).
   - **`AbstractAiNode`**: cố định `groupKey() = 'ai'`, `executionMode() = 'llm'`, đóng gói sẵn `shouldPropagateTransientAiError()` (để `WorkflowGraphRunner` hoàn tác trạng thái tick và giao Queue tự retry khi mạng/provider AI chập chờn), chuẩn hóa ghi `aiExecutionId` và chắn `Shadow Mode` cho các thao tác tạo dữ liệu thật.
   - **`AbstractFlowPauseNode`**: cố định `groupKey() = 'flow_pause'`, `executionMode() = 'pause'`, `pausesExecution() = true`, đóng gói sẵn logic chuẩn hóa `timeout_seconds` và cổng `timeout`.

2. **`Services/Nodes/Support/WorkflowToolInvocationRunner.php`:**
   - Trích xuất phần thực thi Tool dùng chung (kiểm tra quyền `workflow_owner_id`, nội suy biến `{{ slots.* }}` / `{{ state.* }}`, kiểm tra `Shadow Mode`, kiểm tra `idempotency`, tách `extract_first_item`, gom `attachments` đẩy vào khay bàn giao cho Agent kênh `queue_attachments_for_channel`).
   - **`ToolActionNodeExecutor` (`type = 'tool_action'`, kế thừa `AbstractPhpLogicNode`):** ủy quyền qua `WorkflowToolInvocationRunner`, khi validate trên Canvas chỉ cho phép chọn Tool có `workflowExecutionKind() === 'php'` (vẫn giữ tương thích ngược cho bản đã publish cũ).
   - **`AiToolActionNodeExecutor` (`type = 'ai_tool_action'`, kế thừa `AbstractAiNode` — MỚI):** ủy quyền qua `WorkflowToolInvocationRunner`, chỉ nhận Tool có `workflowExecutionKind() === 'ai'`, nếu Tool ném `AiGatewayException` tạm thời sẽ tự động kích hoạt cơ chế retry của `AbstractAiNode`!

---

### 3.4. Tầng 3 (`Modules/AiWorkflow`) — Bộ Đọc Ý Định Siêu Nhẹ (`WorkflowIntentClassifierService`)

Đặt tại `Modules/AiWorkflow/app/Services/Intent/WorkflowIntentClassifierService.php` (`< 320` dòng), dùng `CoreAiGatewayContract::executeStructured()` với cấu hình model nhẹ/nhanh riêng trong `config/config.php` (`aiworkflow.intent_classifier.provider_key`, `aiworkflow.intent_classifier.model_id` — ưu tiên dòng Flash / Flash-Lite, tự fallback về model mặc định nếu để trống):

1. **Lọc Rác Kỹ Thuật Tầng 1 (`0ms · 0 token` — Không chứa từ khóa nghiệp vụ):**
   - `TechnicalNoiseFilter`: chỉ chặn tin rỗng, tin thuần Sticker/Emoji, hoặc câu xã giao 1–3 từ đứng độc lập (`"Alo"`, `"Hi shop"`, `"Cảm ơn shop"`) khi hội thoại **chưa** có phiên Workflow đang mở.
2. **Đọc Chỉ thị `@tag` của Chủ shop (`classifyOwnerSummonDirective` — Cài đặt `WorkflowTurnClassifierContract`):**
   - Gỡ bỏ hoàn toàn mảng `DIRECT_OWNER_ORDER_KEYWORDS` trong `WorkflowDispatchBridge.php`.
   - Khi Chủ shop/Nhân viên `@tag` bot trong hội thoại đang gắn Workflow, AI nhẹ đọc câu chỉ thị + tên bước Workflow hiện tại và trả JSON `{ decision: "continue_workflow" | "direct_agent_takeover" | "pause_for_human", reason: string }`:
     - *"Khoan lên đơn nhé, hỏi khách thích phong cách hộp quà ấm áp hay tối giản"* → `continue_workflow` (bơm thông tin vào Workflow đi tiếp).
     - *"@Hoa chốt tạo đơn nháp 1000 tem 5cm giá 350k và xuất phiếu gửi anh Tuấn luôn"* → `direct_agent_takeover` (hủy phiên chờ Workflow, chuyển thẳng xuống Agent kênh full tool xử lý dứt điểm).
3. **Đọc Tín hiệu Mở Quy trình Tư vấn & Cảm xúc (`classifyEntryIntent` trong `WorkflowEntryGuardEvaluator`):**
   - Khi `entry_mode = 'buying_signal'`:
     - Bước 1: Qua `TechnicalNoiseFilter` (tin rỗng / sticker / chào ngắn → từ chối `0 token`).
     - Bước 2: Nếu khách gửi ảnh mẫu hoặc khớp từ khóa nhanh (nếu Admin có điền từ khóa đường tắt) → mở ngay `0 token`.
     - Bước 3 (**Mặc định bật `ai_entry_fallback = true`**): Gọi `WorkflowIntentClassifierService` đối chiếu tin nhắn khách với `workflow.name + workflow.description + trigger.entry_instruction`. Khách tâm sự cảm xúc, ý tưởng thương hiệu, nhu cầu thiết kế bao bì đều được nhận diện mượt mà không cần khớp chữ cứng!
4. **Đọc Phản hồi & Đổi ý Tự nhiên ở Bước Chờ (`AgentStepResumeClassifier`):**
   - Gỡ bỏ rào từ khóa cứng `CHANGE_SIGNAL_WORDS` (`đổi, sửa, thêm, bớt...`).
   - Chỉ giữ đường tắt `0 token` cho câu đồng ý ngắn thuần túy (`"Ok"`, `"Chốt nhé"`, `"Duyệt mẫu này"`, `"Đúng rồi em"` — `<= 4` từ, không kèm con số hay tính từ mô tả mới). Mọi câu phản hồi dài hơn hoặc có con số/mô tả mới đều được đưa qua 1 lượt gọi Structured AI nhẹ duy nhất để vừa phân nhánh vừa bắt chính xác thông số/cảm xúc khách muốn chỉnh.

---

### 3.5. Giao diện Frontend (`Modules/AiWorkflow/resources/js/`) — Form Field Động & Tách Gọn Drawer

1. **Bổ sung thẻ Node mới `AiWorkflowAiToolActionNode.vue`:**
   - Đặt trong `components/nodes/`, tái sử dụng `AiWorkflowBaseNodeCard.vue`, màu `success`, icon `tabler-sparkles`, hiển thị rõ tên Tool AI đã chọn + biến lưu kết quả `state.<output_key>` và 2 cổng `success` / `error`.
2. **Tạo `components/inspector/AiWorkflowToolFieldsEditor.vue` (`< 320` dòng — Dùng chung cho `PHP Tool` & `AI Tool`):**
   - Nhận prop `toolKind` (`'php'` hoặc `'ai'`) → lọc đúng danh sách Tool từ `store.catalog.tools` có `is_workflow_callable === true && workflow_kind === toolKind`, gom nhóm đẹp theo `workflow_category`.
   - Khi người dùng chọn Tool trong `AppAutocomplete`:
     - Đọc mảng `selectedTool.workflow_fields` để **tự động vẽ đúng các ô nhập liệu** (`AppTextField` cho `text`/`number`, `AppTextarea` cho `textarea`/`json`, `AppSelect` cho `select`, `VSwitch` cho `boolean`), hiển thị dấu `*` cho trường `required`, `hint` tiếng Việt và tự điền `default` nếu chưa có giá trị.
     - Ngay dưới/cạnh các ô văn bản có dãy chip chèn biến nhanh (`{{ message }}`, `{{ slots.* }}`, `{{ state.* }}`) vào đúng ô đang đặt con trỏ (focus).
     - **Giữ bộ nhớ đệm tạm theo từng Tool (`draftArgumentsByTool[toolKey]`)** trong suốt phiên mở Drawer: khi đổi từ Tool A sang Tool B, `node.data.arguments` được cập nhật sạch theo đúng các trường của Tool B, nhưng nếu lỡ bấm nhầm chọn quay lại Tool A thì toàn bộ chữ vừa gõ ở Tool A vẫn còn nguyên!
     - Nếu mở một workflow cũ có chứa tham số tùy biến nằm ngoài `workflow_fields`, tự hiển thị hộp thu gọn *"Tham số bổ sung (tương thích bản cũ)"* để xem/sửa/xóa an toàn.
3. **Tạo `components/inspector/AiWorkflowDynamicSchemaFields.vue` (`< 220` dòng):**
   - Tự động dựng form cấu hình từ `nodeCatalogItem.config_schema` cho bất kỳ Node cụ thể mới nào do các module khác cắm thêm sau này mà không cần sửa code Drawer.
4. **Thu gọn `AiWorkflowNodeInspectorDrawer.vue` xuống `< 350` dòng & nâng cấp `AiWorkflowNodePalette.vue`:**
   - Tách nốt `AiWorkflowRouterEditor.vue` và `AiWorkflowConditionEditor.vue` sang `components/inspector/`.
   - `AiWorkflowNodePalette.vue` gom nhóm trực tiếp theo `group_key` (`trigger`, `ai`, `php_logic`, `flow_pause`) trả về từ API Catalog — mọi Node mới kế thừa từ nhóm nào sẽ tự động đứng đúng vào nhóm đó trên thanh kéo thả bên trái.

---

## 4. Lộ trình Triển khai Từng Bước (4 Giai đoạn · 10 Tasks)

### Giai đoạn 1 — Hợp đồng Core, 4 Lớp Nhóm Node & Node `Chạy công cụ AI` (3 Tasks)

- [x] **Task 1.1 — Tạo Contracts & Trait chuẩn ở Tầng 0 (`Modules/Core`)**
  - Tạo `WorkflowNodeContract` (chuẩn hóa 4 hằng `GROUP_TRIGGER`, `GROUP_AI`, `GROUP_PHP_LOGIC`, `GROUP_FLOW_PAUSE`).
  - Tạo `WorkflowCallableToolContract` (`KIND_PHP`, `KIND_AI`, `workflowExecutionKind()`, `workflowCategoryLabel()`, `workflowFieldsSchema()`).
  - Tạo trait `ExposesWorkflowToolSchema` (tự động build `JsonSchema` cho SDK LLM + tự động validate tham số bắt buộc cho Workflow Validator).
  - Tạo `WorkflowTurnClassifierContract` cho cầu nối chỉ thị Chủ shop.

- [x] **Task 1.2 — Xây dựng 4 Lớp Nhóm Node Trừu Tượng & Chuyển đổi 8 Node hiện có**
  - Tạo 4 lớp nhóm trong `Modules/AiWorkflow/app/Services/Nodes/Groups/`: `AbstractTriggerNode`, `AbstractPhpLogicNode`, `AbstractAiNode`, `AbstractFlowPauseNode`.
  - Chuyển 8 Node hiện có sang kế thừa đúng lớp nhóm tương ứng; cập nhật `WorkflowNodeRegistry::toCatalogList()` xuất thêm `group_key`.
  - Đảm bảo 100% chữ ký `type()`, `allowedSourceHandles()` và cấu trúc `graph_json` cũ giữ nguyên tuyệt đối.

- [x] **Task 1.3 — Tách `WorkflowToolInvocationRunner` & Bổ sung `AiToolActionNodeExecutor` (`ai_tool_action`)**
  - Thêm case `AiToolAction = 'ai_tool_action'` vào `WorkflowNodeType` (`Chạy công cụ AI (AI Tool)`, nhóm `ai`, icon `tabler-sparkles`, màu `success`, cổng `['success', 'error']`).
  - Tạo `WorkflowToolInvocationRunner` dùng chung cho `ToolActionNodeExecutor` (`KIND_PHP`) và `AiToolActionNodeExecutor` (`KIND_AI`), tích hợp kiểm định các trường `required` từ `workflowFieldsSchema()` khi `strict = true`.
  - Đăng ký `AiToolActionNodeExecutor` vào `AiWorkflowServiceProvider`.

---

### Giai đoạn 2 — Gắn Schema Động cho Hệ sinh thái Tool & Xuất API Catalog (2 Tasks)

- [x] **Task 2.1 — Nâng cấp `AgentToolRegistry` xuất Metadata & Schema Field cho Workflow**
  - Cập nhật `Modules/AiAgentStudio/app/Registries/AgentToolRegistry.php::toMetadataList()` xuất thêm: `is_workflow_callable`, `workflow_kind`, `workflow_category`, `workflow_fields`.

- [x] **Task 2.2 — Gắn `WorkflowCallableToolContract` + `ExposesWorkflowToolSchema` cho các Tool Nhóm A (`PHP`) & Nhóm B (`AI`)**
  - Gắn cho toàn bộ **13 Tool `KIND_PHP`** (đặc biệt ưu tiên kiểm tra kỹ 3 tool đang chạy trong workflow thực tế: `studio.query_data`, `order.upsert_draft_from_chat`, `order.send_debt_alert`, cùng nhóm `imposition.quote`, `order.render_quote_image`, `visual_style.*`, `media.attach_library_image`...).
  - Gắn cho **7 Tool `KIND_AI`** (`media.generate_image`, `visual_style.propose_exploration_pack`, `product.match_catalog`, `imposition.analyze_and_quote`, `studio.executive_summary`, `studio.search_web`, `studio.search_web_images`).
  - Giữ nguyên **14 Tool Nhóm C** không gắn contract để tự động ẩn sạch khỏi danh sách chọn của Workflow Node.

---

### Giai đoạn 3 — Frontend Canvas: Node `AI Tool`, Form Field Động & Tách Gọn Drawer (2 Tasks)

- [x] **Task 3.1 — Component `AiWorkflowToolFieldsEditor.vue`, `AiWorkflowDynamicSchemaFields.vue` & Tách gọn Drawer `< 350` dòng**
  - Xây dựng `AiWorkflowToolFieldsEditor.vue`: lọc Tool theo `php` / `ai`, gom nhóm theo `workflow_category`, tự sinh các ô nhập theo `workflow_fields` khi đổi Tool trong ô Select, chèn nhanh chip biến `{{ slots.* }}` / `{{ state.* }}` vào đúng ô đang focus, giữ nháp theo từng Tool và hỗ trợ hộp tham số tương thích cũ.
  - Xây dựng `AiWorkflowDynamicSchemaFields.vue`, `AiWorkflowRouterEditor.vue`, `AiWorkflowConditionEditor.vue` để rút gọn `AiWorkflowNodeInspectorDrawer.vue` xuống dưới `350` dòng đúng chuẩn dự án.

- [x] **Task 3.2 — Thẻ Canvas `AiWorkflowAiToolActionNode.vue` & Phân nhóm Palette Động**
  - Tạo `AiWorkflowAiToolActionNode.vue`, đăng ký `ai_tool_action` vào `AiWorkflowCanvasWorkspace.vue` và `aiWorkflowMeta.js`.
  - Cập nhật `AiWorkflowNodePalette.vue` gom nhóm động theo `group_key` cho cả 9 Node chuẩn và mọi Node mở rộng tương lai.

---

### Giai đoạn 4 — Bộ Đọc Ý Định Siêu Nhẹ (`WorkflowIntentClassifier`) & Kiểm thử Toàn diện (3 Tasks)

- [x] **Task 4.1 — Xây dựng `TechnicalNoiseFilter` + `WorkflowIntentClassifierService` & Gỡ Từ khóa Cứng ở Cầu nối `OmniInbox`**
  - Thêm cấu hình `intent_classifier` (`provider_key`, `model_id`, `timeout`) vào `Modules/AiWorkflow/config/config.php`.
  - Cài đặt `WorkflowIntentClassifierService` (`implements WorkflowTurnClassifierContract`) và đăng ký vào container trong `AiWorkflowServiceProvider`.
  - Cập nhật `Modules/OmniInbox/app/Services/Orchestrator/WorkflowDispatchBridge.php`: xóa mảng cứng `DIRECT_OWNER_ORDER_KEYWORDS`, chuyển sang gọi `WorkflowTurnClassifierContract` (có fallback an toàn nếu chưa cấu hình AI) để phân biệt chuẩn xác câu phủ định, câu góp ý thiết kế và lệnh chốt đơn trực tiếp của Chủ shop.

- [x] **Task 4.2 — Nâng cấp `WorkflowEntryGuardEvaluator` & `AgentStepResumeClassifier` cho Tư vấn Cảm xúc & Thiết kế**
  - Đổi mặc định `ai_entry_fallback` sang `true` cho chế độ `buying_signal` (chỉ gọi sau khi đã qua `TechnicalNoiseFilter` lọc tin rỗng/sticker/chào ngắn `0 token` và không trúng từ khóa đường tắt), đối chiếu linh hoạt với mô tả mục tiêu của từng Workflow.
  - Cập nhật `AgentStepResumeClassifier`: bỏ rào từ khóa cứng `CHANGE_SIGNAL_WORDS`, chỉ fast-path `0 token` cho câu xác nhận ngắn thuần túy (`<= 4` từ, không số, không tính từ mới), đảm bảo bắt trúng mọi câu khách đổi số lượng hoặc tinh chỉnh cảm xúc thiết kế.

- [x] **Task 4.3 — Bộ Feature Test, Kiểm tra Tương thích Ngược & Build Frontend**
  - `WorkflowNodeHierarchyAndToolSchemaTest.php`:
    - Kiểm chứng 4 lớp nhóm Node, lọc tách bạch 100% Tool `KIND_PHP` vs `KIND_AI` vs Tool ẩn Nhóm C.
    - Kiểm chứng Validator bắt lỗi thiếu trường `required` của Tool ngay khi publish, đồng thời cho phép các workflow cũ (`sales_sticker_decal_quote`, `sales_order_flex_consult_design`, `order_debt_alert_daily`) chạy tương thích ngược 100%.
    - Kiểm chứng quyền chạy `AiToolActionNode` theo `workflow_owner_id` ngay cả khi Agent kênh không được bật tool đó trong `enabled_tools_json`, và tự propagate `AiGatewayException` tạm thời để retry.
  - `WorkflowIntentClassifierTest.php`:
    - Kiểm chứng câu phủ định của Chủ shop (*"@Hoa khoan lên đơn, hỏi thêm màu khách thích"*) **không** làm hủy phiên Workflow, trong khi lệnh chốt trực tiếp vẫn thoát sang Agent kênh chuẩn xác.
    - Kiểm chứng tin nhắn khách mở lời bằng cảm xúc/ý tưởng thiết kế (không có từ *"báo giá"*) vẫn mở đúng Workflow, còn tin Sticker/chào ngắn bị lọc `0 token`.
    - Kiểm chứng khách nhắn *"500 cái thôi em"* hoặc *"cho nền trầm ấm hơn"* kích hoạt đúng nhánh `slot_changed`.
  - Chạy `php artisan test Modules/AiWorkflow/tests Modules/OmniInbox/tests`, `npx eslint` và `npm run build` đạt `0` lỗi.

---

## 5. Tiêu chí Nghiệm thu (Definition of Done)

1. **Phân cấp Node chuẩn mực:** Mọi Node trong `AiWorkflow` đều đi qua `WorkflowNodeContract` và kế thừa rõ ràng từ 1 trong 4 lớp nhóm (`AbstractTriggerNode`, `AbstractPhpLogicNode`, `AbstractAiNode`, `AbstractFlowPauseNode`); thêm Node mới ở module khác tự vào đúng nhóm trên Palette và tự có form cấu hình từ `configSchema()`.
2. **Tách sạch `PHP Tool` & `AI Tool` kèm Form động:** Ô Select của `PHP Tool` chỉ hiện công cụ thuần PHP `0 token`; ô Select của `AI Tool` chỉ hiện công cụ có dùng AI; các tool nội bộ chat của Agent tự ẩn sạch. Chọn Tool nào là các trường nhập liệu tiếng Việt của riêng Tool đó hiện ra ngay, đổi Tool thì bộ trường tự đổi theo.
3. **Độc lập quyền Agent & Bảo toàn 100% quy trình hiện có:** Agent kênh không được cấp tool vẫn chạy được tool đó khi đi qua Node đã được Chủ shop gắn trong Workflow; toàn bộ workflow đang `published` và mẫu hệ thống chạy trơn tru không cần sửa lại dữ liệu DB.
4. **Đọc hiểu ý định mềm mại không phụ thuộc từ khóa cứng:** Không còn mảng từ khóa đơn hàng cứng trong `WorkflowDispatchBridge` hay rào cứng `CHANGE_SIGNAL_WORDS`; hệ thống hiểu đúng cả câu phủ định của chủ shop lẫn lời tâm sự cảm xúc/tinh chỉnh thiết kế tự nhiên của khách mà vẫn lọc sạch tin rác/sticker ở mức `0 token`.
5. **Code gọn & Test xanh 100%:** `AiWorkflowNodeInspectorDrawer.vue` giảm từ `1.014` dòng xuống `< 350` dòng; toàn bộ test `AiWorkflow` & `OmniInbox` trên SQLite `:memory:` và `npm run build` đạt `100%`.
