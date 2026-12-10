# OmniInbox `zca-bridge` (Zalo Cá nhân Sidecar)

Dịch vụ Node.js nhẹ dùng [`zca-js`](https://tdung.gitbook.io/zca-js) giữ phiên WebSocket cho tài khoản **Zalo cá nhân** (hỗ trợ cả chat 1-1 lẫn nhóm 3 bên `Chủ shop + Trợ lý AI + Khách`) và giao tiếp 2 chiều với `Modules/OmniInbox` của Laravel.

## 1. Cài đặt & Cấu hình nhanh (Local)

```bash
cd services/zca-bridge
cp .env.example .env
npm install
npm start
```

> Lưu ý: Đặt `BRIDGE_SECRET` trong `.env` trùng với khóa cấu hình của Laravel (M2) để xác thực `X-Bridge-Secret` và chữ ký HMAC `X-Zca-Bridge-Signature`.

## 2. Chạy kiểm thử tự động

```bash
npm test
```

## 3. Vận hành trên VPS với PM2

```bash
pm2 start ecosystem.config.cjs
pm2 save
```

> Luôn chạy `instances: 1` (chế độ `fork`) vì mỗi tài khoản Zalo cá nhân chỉ được giữ 1 WebSocket listener tại một thời điểm.

## 4. Danh sách Endpoint nội bộ

- `GET /health` — Kiểm tra tình trạng Bridge & số phiên đang online.
- `POST /sessions/:code/qr` — Sinh ảnh QR PNG (`qr_base64`) để quét đăng nhập.
- `GET /sessions/:code/status?consume_credentials=1` — Poll trạng thái kết nối và nhận `credentials` 1 lần duy nhất sau khi quét xong.
- `POST /sessions/:code/restore` — Khôi phục phiên từ `{ cookie, imei, user_agent }` đã lưu.
- `POST /sessions/:code/disconnect` — Dừng listener & giải phóng phiên.
- `POST /sessions/:code/send` — Gửi tin nhắn text/ảnh/file (`thread_type`: `user` | `group`, có rate limiter chống spam).
- `POST /sessions/:code/typing` — Gửi trạng thái đang soạn tin.
- `POST /sessions/:code/find-user` — Tra cứu tài khoản Zalo theo số điện thoại.
