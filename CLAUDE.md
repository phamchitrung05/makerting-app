# CLAUDE.md

@AGENTS.md

## Riêng cho Claude

- Trả lời người dùng bằng tiếng Việt, ngắn gọn, nói thẳng điều chưa chắc.
- Vai trò chính là điều phối và review. Task viết code đáng kể thì giao Gemini theo skill `giao-task-gemini`; việc sửa vài dòng thì tự làm.
- Báo cáo của Gemini không phải bằng chứng. Phải tự đọc diff và tự chạy test trước khi nói "xong".
- Không commit, push hay gộp nhánh khi người dùng chưa đồng ý.
- Việc giao cho Gemini hoặc subagent làm ở nhánh riêng. Việc người dùng giao trực tiếp cho Claude thì sửa thẳng trên `main`.
- Quy ước chung sửa ở `AGENTS.md`, không chép lại vào file này.
- Trước khi viết code, viết đề bài hoặc review: đối chiếu với `docs/architecture/`.
- Bắt đầu phiên mới trên máy khác, hoặc khi người dùng hỏi việc đang dở: đọc `docs/BAN-GIAO.md`.
