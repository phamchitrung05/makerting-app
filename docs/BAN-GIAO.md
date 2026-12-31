# Bàn giao giữa các máy

> Dành cho Claude ở phiên mới. Cập nhật lần cuối: 31/12/2026. Khi file này lệch với code hoặc git, tin code và git.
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

- Task 0.1 và 1.1–1.5 xong, đã gộp và đưa lên VPS ngày 31/12/2026 (có 1 migration thêm 2 cột). Mới ngăn Kiểu chữ có DNA riêng; các ngăn khác vẫn dùng 8 DNA chung.
- **Đang chờ mốc duyệt 1.6:** chủ dự án giải mã lại ảnh chữ #5 và 3–5 ảnh chữ khác kiểu trên VPS. Đạt mới làm giai đoạn 2; chưa đạt thì chỉnh hướng dẫn trong `config/ingredient_dna/typography.php`.
- Kết quả thử ảnh #5 ngày 31/12/2026: **chưa đạt**. `claude-opus-5-5` (đang dùng, qua dịch vụ trung gian) đọc sai chữ mọi lần và hay bỏ sót hình ẩn, quầng sáng. `gpt-6.3-astra` nhận đúng mái cổng, đốm lửa, quầng sáng, dòng lồng nhau, nhưng vẫn hay đọc sai chữ và sót ngôi sao. Chờ chủ dự án quyết định đổi model của agent `visual_style.ingredient_analyzer`.
- Đề xuất, chưa làm: cho nhân viên sửa "Chữ trên ảnh mẫu" khi AI đọc sai.
- Thêm DNA cho ngăn mới: thêm một file trong `config/ingredient_dna/`, khai báo quyền ngăn ở `VisualIngredientDnaBridge`.
- Chưa xử lý, để cho task 2.3: brief chỉ ghi tên màu ("nền đỏ", "nền trắng chữ đỏ") và mô tả tông màu cũ.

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
