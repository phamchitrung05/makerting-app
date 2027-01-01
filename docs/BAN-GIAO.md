# Bàn giao giữa các máy

> Dành cho Claude ở phiên mới. Cập nhật lần cuối: 01/01/2027. Khi file này lệch với code hoặc git, tin code và git.
> Repo đang công khai: không ghi email, token, dữ liệu khách vào đây.

## 1. Cách làm việc đã thống nhất

- **Claude** nắm cấu trúc hệ thống, viết đề bài, tự chạy test, đọc diff và sửa lỗi nhỏ. **Gemini** (qua lệnh `agy`) viết code theo đề bài. **Chủ dự án** duyệt commit, gộp, đẩy.
- Chỉ giao Gemini phần sửa hoặc thêm chính xác: file, hàm, chữ ký, ngữ cảnh cần thiết. Lý do: để Gemini tự dò hệ thống thì phần lớn token tốn vào việc đọc code.
- Độ mạnh: Carbon > Neon > Helium. Mặc định dùng Neon; Carbon chỉ cho việc khó; Helium cho việc nhỏ lặp lại.
- Việc giao Gemini làm ở nhánh và worktree riêng. Việc chủ dự án giao thẳng cho Claude thì sửa trên `main`.
- Không tự đổi tài khoản Google. Hết hạn mức thì báo.
- Quy trình đầy đủ: `AGENTS.md`, `CLAUDE.md`, skill `.claude/skills/giao-task-gemini/`.

## 2. Đã làm ngày 30/12/2026

Theo `docs/PLAN-visual-style-semantic-ingredients-and-taste-loop.md`:

| Task | Nội dung | Trạng thái |
| :--- | :--- | :--- |
| 1.1–1.4 | Tự sinh mô tả chất liệu, tìm theo nghĩa, đồng bộ vector, sửa nhanh mô tả trên giao diện | Xong, đã gộp |
| 2.1–2.2 | Bảng dữ liệu; lập 3/4/6 phương án khác nhau và tạo ảnh từng mẫu | Xong, đã gộp |
| 2.3 | Chốt mẫu (kể cả ghép "nền B, chữ A"), khóa công thức, nhớ gu khách theo loại ấn phẩm | Xong, đã gộp |
| 2.4 | API, tab "Phối nhiều mẫu & chốt gu", 2 công cụ cho AI Art Director | Xong, đã gộp |
| 3.1–3.2 | Test tổng hợp, cấu hình chi phí, chương hướng dẫn "Phối đa phương án" trong `docs/guides/visual-styles-guide.html` | Xong |

Ngoài plan: sửa nút trên thẻ chất liệu, ảnh thẻ rõ hơn, ẩn ảnh của Visual Style khỏi kho chất liệu.

Rà soát module `VisualStyle` theo `docs/architecture/`: tách service và controller quá dài, chuyển kiểm tra đầu vào sang FormRequest, đủ comment cho method PHP, ESLint sạch, dialog dùng chung `AppDialogLayout`, bỏ code và file mẫu không dùng, chặn thêm các cách viết địa chỉ nội bộ khi tải ảnh từ web.

## 2b. Đang làm: DNA riêng cho từng ngăn chất liệu

Theo `docs/PLAN-visual-style-ingredient-dna.md`:

- Task 0.1 và 1.1–1.5 xong, đã gộp và đưa lên VPS ngày 31/12/2026 (có 1 migration thêm 2 cột). Từ task 3.1–3.3, cả 5 ngăn chất liệu đều có DNA riêng; ảnh đã giải mã trước đó vẫn dùng 8 DNA chung cho tới khi giải mã lại.
- **Mốc 1.6: chủ dự án tạm chấp nhận.** Agent `visual_style.ingredient_analyzer` trên VPS đã đổi sang `gpt-6.3-astra`. Ảnh chữ #5 vẫn khó; chủ dự án dự định nối model mạnh hơn sau.
- **Task 2.1 và 2.2 (ngăn Bảng màu) đã code xong ngày 01/01/2027**, do Codex viết, Claude review; đã lên VPS cùng ngày (bản `0f2d303`). Không có migration. Bảng màu tạo từ ảnh, từ chất liệu có sẵn hoặc từ mã màu/liên kết Color Hunt, không gọi AI. Đã thử giao diện với số đo giả lập; **chưa thử với Python engine thật và MySQL**.
- Bấm "Đo lại màu" sẽ ghi đè vai trò màu đã sửa tay.
- **Task 2.3 (ghép màu theo vai trò, đọc ý màu của khách, ô "Hệ thống hiểu") đã code xong ngày 01/01/2027**, do Codex viết, Claude review; đã lên VPS cùng ngày (bản `0f2d303`). Không có migration. Đã thử giao diện với AI giả lập; **chưa thử với AI thật**.
  - Đo bằng 30 câu mẫu: `php artisan visual-style:color-intent-eval` (miễn phí, từ khóa đúng 26/30). Thêm `--live` thì gọi AI thật, **có phí**, phải hỏi chủ dự án trước.
  - Chọn model bằng `VISUAL_STYLE_COLOR_INTENT_PROVIDER` và `VISUAL_STYLE_COLOR_INTENT_MODEL`; để trống là mặc định hệ thống.
  - Khi lên VPS: Art Director và skill 2D đang có **không tự nhận** hướng dẫn mới về màu, vì đồng bộ mặc định giữ nội dung cũ. Phải cập nhật riêng, và xem trước kẻo ghi đè phần đã sửa tay.
- **Task 2.4 và 3.1–3.3 đã code xong ngày 01/01/2027**, do Codex viết, Claude review; đã lên VPS cùng ngày (bản `0f2d303`). Không có migration. Đã thử giao diện với dữ liệu mẫu; **chưa giải mã thử 3 ngăn mới bằng AI thật, chưa chạy trên MySQL**.
  - Phối nhiều mẫu có góc "Đổi bảng màu" khi kho có bảng màu hợp yêu cầu; trong bộ 4 mẫu, góc này thay "Đổi họa tiết nhấn". Khách đã nêu màu thì không thử bảng màu nào. Nhân viên có thể chọn sẵn một bảng màu.
  - Chất liệu nền có `recolorable = false` (gỗ, kraft) giữ màu nền gốc, chữ lấy màu dễ đọc nhất trong bảng. Khách yêu cầu màu nền thì theo khách, kèm cảnh báo. Luật ở `VisualBackgroundMaterialRule`; lúc chốt ghép chéo thì qua `VisualExplorationHybridMaterial`.
  - Họa tiết bị cấm được lọc khỏi bản phối bằng `VisualStyleMixMotifFilter`. Bản đã chốt chỉ lọc lại khi khách có lệnh cấm mới.
  - Ngăn Họa tiết chỉ đổi kỹ thuật vẽ, nét, cách tô; không đổi kiểu tạo hình và tỷ lệ đầu/thân của nhân vật.
- **Task 4.1 và phần test, tài liệu của 4.2 xong ngày 01/01/2027**, do Codex viết, Claude review; đã lên VPS cùng ngày (bản `0f2d303`). Không có migration.
  - `php artisan visual-style:reanalyze-ingredients` chỉ đếm ảnh chưa có DNA riêng. Thêm `--run --limit=N` mới gọi AI, **có phí, phải hỏi chủ dự án trước**. Nên chạy thử vài ảnh mỗi ngăn rồi mới chạy nhiều.
  - `VisualIngredientDnaFullFlowTest` chạy trọn luồng giải mã 5 ngăn → phối → chốt → sửa màu, chỉ giả lập AI và Python.
  - Đã sửa `VisualReference::latestAnalysis()`: đổi vùng cắt trong lúc đang giải mã không còn làm mất bản DNA đang dùng.
- **Giai đoạn 5 (5.1–5.5: lọc màu rác, hai màu chính, 9 kiểu phối) đã code xong ngày 01/01/2027**, do Codex viết, Claude review; **đã lên VPS cùng ngày** (`1ca4774`), kèm hộp Sửa bảng màu làm lại theo dạng thẻ. Không có migration, không gọi AI.
  - Bảng đã lưu trước đó giữ nguyên, kể cả màu rác, cho tới khi bấm "Đo lại màu" hoặc mở ra chọn kiểu phối.
  - Khi phối, bảng trong kho chỉ góp tối đa 5 màu. Bản phối đã chốt không bị tính lại.
  - Test toàn bộ: 228/234 file đạt, 6 file lỗi là 6 file có từ trước. Trên VPS đã đo lại bằng Python thật và thử quy tắc tránh màu trên MariaDB (chỉ đọc): #20 và #22 ra đúng 4 màu. Chưa thử lưu bảng trên VPS.
  - Để đợt sau: nút "Nhờ AI chọn", skill vòng màu cho Art Director, kiểm tra chữ chìm nền trên ảnh AI đã vẽ.
- **Còn lại của plan:** đã sao lưu và đưa lên VPS ngày 01/01/2027. Lệnh xem trước báo 1 ảnh Kiểu chữ (#8) cần giải mã lại, chưa chạy. Prompt Art Director trên VPS vẫn là bản cũ, chưa có hướng dẫn màu và "Mượn Bảng màu"; phải cho chủ dự án xem trước khi cập nhật.
- Test toàn bộ module ngày 01/01/2027: 224/230 file đạt. 6 file lỗi có từ trước: 4 file AiAgentStudio, `InventoryApiTest` và `OrderApiTest` (test còn đòi xóa đơn trong khi chức năng xóa đơn đã tắt).
- **Lỗi có từ trước, chưa sửa:** `VisualStyleMixLayerMerger::resolveBaseStyleSnapshot()` đọc cột `dna_snapshot_json` không tồn tại (cột thật là `dna_json`), nên phối theo một phiên bản Style cũ vẫn lấy DNA hiện tại.
- Kết quả thử ảnh #5 ngày 31/12/2026: **chưa đạt**. `claude-opus-5-5` (model cũ, qua dịch vụ trung gian) đọc sai chữ mọi lần và hay bỏ sót hình ẩn, quầng sáng. `gpt-6.3-astra` nhận đúng mái cổng, đốm lửa, quầng sáng, dòng lồng nhau, nhưng vẫn hay đọc sai chữ và sót ngôi sao.
- Đề xuất, chưa làm: cho nhân viên sửa "Chữ trên ảnh mẫu" khi AI đọc sai.
- Thêm DNA cho ngăn mới: thêm một file trong `config/ingredient_dna/`, khai báo quyền ngăn ở `VisualIngredientDnaBridge`.

## 2c. Đổi đường dẫn quản trị

- **Xong và đã lên VPS ngày 01/01/2027** (`14fc47e`). Có 1 migration cài đặt thêm `site.admin_path`, mặc định `admin` nên đưa lên không đổi gì cho tới khi sửa trong Cài đặt.
- Cách làm và lệnh khôi phục: xem mục 3.3 trong `docs/modules/03-settings.md`.

## 3. Quyết định nên nhớ

- AI ở đây là **AI Art Director cho nhân viên dùng**, không phải AI chat với khách.
- Luồng phối: Visual Style làm nền → chất liệu thay từng phần → yêu cầu riêng của khách. Ảnh khách duyệt phải phân tích DNA và thành Visual Style thì agent mới chọn làm nền.
- Mỗi job chỉ tạo 1 ảnh, tối đa 2 job cùng lúc, không tự thử lại vì mỗi ảnh tốn phí.
- Chốt mẫu thì sao chép nguyên công thức đã xem, không tính lại. Các lần sửa sau giữ công thức đó.
- Tên và thông tin khách cũ phải được lọc trước khi gửi cho AI.

## 4. Còn tồn

- **Chưa thử với AI thật:** chất lượng ảnh và dấu tiếng Việt trên ảnh chưa biết. Hai công cụ của Art Director mới qua test, chưa chat thử.
- Chốt kiểu ghép xong, tab chưa có nút tạo ảnh bản cuối; hiện phải nhắn Art Director kèm mã ca.
- Agent Art Director đã có trong CSDL không tự nhận công cụ mới: khôi phục mặc định trong AI Agent Studio (sẽ ghi đè phần đã chỉnh).
- 6 file test lỗi từ trước vì test cũ hơn code. `AiAgentStudio` (danh sách công cụ, thực thể đã thêm): `CentralAssistantPresetTest`, `StudioPilotEntitiesQueryTest`, `ToolMetadataAndRegistryGuardTest`, `ResourcePreviewApiTest`. `OrderApiTest` và `InventoryApiTest` vẫn chờ xóa được đơn, trong khi chức năng xóa đơn đã bị khóa.
- Tải ảnh từ web chưa phân giải DNS trước khi tải: tên miền công khai trỏ về IP nội bộ chưa bị chặn.

## 5. Chuẩn bị trên máy khác

Git không mang theo: `.env`, CSDL, file ảnh, đề bài trong `.claude/tasks/`, hồ sơ đăng nhập Gemini và lịch sử trò chuyện của Claude.

1. `git pull`, `composer install`, `npm install`. Cần PHP 8.3 trở lên: `php` của XAMPP có thể là 8.2 và làm `artisan` báo lỗi, khi đó gọi thẳng bản PHP mới hơn.
2. Sao lưu CSDL của máy đó rồi chạy `php artisan migrate` (có 2 migration ngày 30/12/2026 và 1 migration ngày 31/12/2026).
3. **Trước khi bật worker hoặc `composer dev`, xem bảng `jobs`:** tin nhắn cũ còn tồn trong hàng đợi có thể bị gửi thật cho khách. Chỉ cần tạo ảnh thì chạy `php artisan queue:work --queue=ai-media --tries=1 --timeout=360`.
4. Muốn giao việc cho Gemini: cài `agy` và đăng nhập. Script tự tạo hồ sơ riêng `~/.agy-worker`; trên một máy đã thử, hồ sơ trống tự nhận đăng nhập có sẵn nhưng hạn mức khác hồ sơ chính, nên kiểm tra đúng tài khoản trước khi giao. Hồ sơ `agy` chính từng bị treo do chờ MCP. Kiểm tra bằng lệnh `agy usage` nêu trong skill.
