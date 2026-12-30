---
name: giao-task-gemini
description: Giao một task viết code cho Gemini (qua agy CLI) trong git worktree riêng, rồi Claude chạy test và review. Dùng khi người dùng muốn giao việc cho Gemini hoặc triển khai một task trong docs/PLAN-*.md bằng Gemini.
---

# Giao task cho Gemini

Claude nắm cấu trúc hệ thống, quyết định sửa ở đâu và review. Gemini chỉ viết đúng phần được chỉ định. Người dùng duyệt.

## 1. Chuẩn bị

1. Đọc plan và code liên quan. Đối chiếu tên hàm, đường dẫn trong plan với code thật. Tra hết nơi gọi, ràng buộc và mẫu test trước khi giao, để Gemini không phải tự dò.
2. Chia nhỏ: mỗi lần giao sửa khoảng 1-4 file và đọc không quá 8 file. Nhiều hơn thì tách tiếp.
3. Tạo worktree từ nhánh hiện tại, đặt ngoài thư mục project:
   `git worktree add -b gemini/<ten-task> ../makerting-app-gemini/<ten-task>`
   Worktree chỉ có những gì đã commit: `AGENTS.md` phải được commit trước.

## 2. Viết đề bài

Chép `mau-de-bai.md` thành `.claude/tasks/<ten-task>.md` (git bỏ qua thư mục này) rồi điền.
- Mỗi chỗ sửa ghi rõ file, hàm, số dòng, hiện tại ra sao và đổi thành gì. Mỗi chỗ thêm mới ghi rõ chữ ký và ví dụ vào/ra.
- Chép sẵn chữ ký hàm, DTO, tên cột và hàm giả lập test mà Gemini cần. Số dòng lấy từ worktree, ngay trước khi giao.
- Không viết hộ toàn bộ thân hàm: nếu đề bài đã gần bằng code thì Claude tự sửa luôn (khoảng dưới 20 dòng).

Không đưa token, nội dung `.env` hay dữ liệu khách thật vào đề bài.

## 3. Chọn model

| Độ khó | Model |
| :--- | :--- |
| Khó: thuật toán, logic nhiều bước, lỗi khó | `gemini-4-carbon-high` |
| Mặc định: service, API, màn hình, nối code, test | `gemini-4-neon-high` |
| Nhỏ, lặp đi lặp lại | `gemini-helium-medium` |

Việc vừa có đề bài rất rõ có thể thử `gemini-4-neon-medium`; review không đạt thì quay lại `high`.
Xem model hiện có: `agy models`. Xem hạn mức trước khi giao: `USERPROFILE="$(cygpath -w ~/.agy-worker)" HOME="$(cygpath -w ~/.agy-worker)" agy usage`.

## 4. Giao việc

Chạy bằng Bash ở chế độ nền (`run_in_background`):

`bash .claude/skills/giao-task-gemini/run-gemini.sh <model> <worktree> <de-bai.md> [conversation_id]`

- Script dùng hồ sơ `agy` riêng ở `~/.agy-worker`, vì hồ sơ chính bị treo do chờ MCP và có sẵn quyền `git push`.
- Gemini chỉ sửa được file; lệnh hệ thống bị từ chối. Không thêm `--dangerously-skip-permissions`.
- Kết quả in ra `conversation_id`; truyền lại ở vòng sau để Gemini nhớ ngữ cảnh.
- Hết hạn mức thì báo người dùng. Không tự đổi sang tài khoản Google khác.

## 5. Kiểm tra

1. `git -C <worktree> status --short` và đọc toàn bộ diff, kể cả file mới.
2. Chạy test của module, test cũ liên quan; sửa giao diện thì thêm eslint và `npm run build`.
   - Worktree chưa có `vendor`: chạy `composer install` trong đó. **Không** tạo link tới `vendor` của thư mục chính, vì autoload sẽ nạp code ở thư mục chính và test nhầm code.
3. Soát lần lượt:
   - Đúng phạm vi và tiêu chí của đề bài
   - Logic, trường hợp rỗng/lỗi, tương thích SQLite và MySQL
   - Phân quyền, rò rỉ dữ liệu khách
   - Ranh giới module, giới hạn số dòng, comment khớp hành vi
   - Test có thật sự bắt được lỗi không, có test cũ nào bị sửa hay xóa không

## 6. Trả lại hoặc kết thúc

- Lỗi nhỏ, khoảng dưới 20 dòng: Claude tự sửa, thêm test cho lỗi đó.
- Chưa đạt: viết đề bài vòng sau, nêu file, dòng, lỗi và kết quả mong muốn. Tối đa 2 vòng, sau đó Claude tự sửa.
- Đạt: báo người dùng đã làm gì, test nào đã chạy, điểm còn lo. Chờ đồng ý rồi mới commit hoặc gộp.
