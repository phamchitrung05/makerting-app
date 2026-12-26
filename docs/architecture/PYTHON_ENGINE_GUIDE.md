# QUY CHUẨN TÍCH HỢP & MỞ RỘNG DỊCH VỤ PYTHON (`services/python-engine`)

- **Mã tài liệu:** `PYTHON-ENGINE-GUIDE`
- **Ngày ban hành:** 26/12/2026
- **Phạm vi:** Toàn bộ các tính năng Python phụ trợ kết nối với Laravel Modular Monolith (`makerting-app`)
- **Tài liệu liên quan:**
  - [ARCHITECTURE.md](ARCHITECTURE.md)
  - [BACKEND_FOLDER_NAMING_STANDARD.md](BACKEND_FOLDER_NAMING_STANDARD.md)
  - [PLAN-module-imposition.md](../PLAN-module-imposition.md)

---

## 1. Mục tiêu & Nguyên tắc nền tảng

Khi bổ sung các tính năng cần xử lý đồ họa, OpenCV, PDF, toán học tối ưu, OCR hoặc tự động hóa đặc thù bằng Python, hệ thống áp dụng mô hình **1 Python Engine dùng chung nhiều Feature** (giống mô hình `Modules/` của Laravel) đặt tại `services/python-engine/` (song song với `services/zca-bridge/`).

### Lý do chọn mô hình gộp chung (mặc định)
- Hạ tầng VPS hiện tại (~1,9 GB RAM, 1 vCPU) chạy chung MySQL, PHP-FPM, Queue Workers, Reverb và ZCA Bridge — việc mở quá nhiều service Python rời rạc dễ gây thiếu RAM (mỗi tiến trình Uvicorn tốn nền ~80–120 MB RAM).
- Dùng chung 1 môi trường ảo `.venv`, 1 cấu hình Supervisor, 1 cổng nội bộ (`127.0.0.1:8001`), 1 lớp xác thực (`X-Internal-Token`) và 1 hàm kiểm soát đường dẫn an toàn (`realpath` path-jail).
- Cô lập mã nguồn từng nghiệp vụ bằng `APIRouter` của FastAPI để dễ bảo trì và không ảnh hưởng chéo.

---

## 2. Quy tắc quyết định: Gộp chung hay Tách service riêng?

| Tiêu chí | Gộp chung `services/python-engine/` (Mặc định) | Tách service riêng (vd `services/<ten>/`, port `8002`) |
| :--- | :--- | :--- |
| **Đặc điểm tác vụ** | OpenCV nhẹ, xử lý PDF, tính toán layout/báo giá, QR/barcode, Excel, chuyển đổi file nhẹ | Dùng model AI/Deep Learning nặng (PyTorch, `rembg`/ONNX, OCR nặng), tác vụ dễ treo/OOM |
| **Phiên bản thư viện** | Tương thích chung với `requirements.txt` hiện tại | Xung đột phiên bản (`numpy`, `torch`, phiên bản Python) |
| **Tài nguyên RAM** | Tối ưu (~100–150 MB RAM nền cho toàn bộ engine) | Tốn thêm 1 tiến trình nền + `.venv` riêng (cân nhắc nâng RAM VPS hoặc tách máy) |
| **Vận hành & Deploy** | 1 file Supervisor, 1 port `127.0.0.1:8001`, 1 token | Thêm file Supervisor, port nội bộ và cấu hình URL riêng |

---

## 3. Cấu trúc thư mục chuẩn (`services/python-engine/`)

Mỗi tính năng (app con) nằm gọn trong 1 thư mục riêng dưới `app/features/<feature_name>/`, không trộn lẫn logic vào nhau hay nhét vào `main.py`:

```text
services/python-engine/
├── .venv/                       # Môi trường ảo Python (KHÔNG commit Git)
├── .env.example                 # Mẫu biến môi trường (INTERNAL_TOKEN, ALLOWED_BASE_DIRS...)
├── requirements.txt             # Danh sách thư viện dùng chung (khóa version ổn định)
├── app/
│   ├── main.py                  # Khởi tạo FastAPI, gắn middleware auth & include các router
│   ├── core/                    # Thành phần dùng chung toàn engine
│   │   ├── config.py            # Đọc cấu hình từ env (port, token, giới hạn file, thư mục cho phép)
│   │   ├── security.py          # Middleware kiểm tra X-Internal-Token & helper realpath path-jail
│   │   └── health.py            # Endpoint GET /health
│   └── features/                # Mỗi "app con" Python là 1 thư mục độc lập
│       ├── imposition/          # Feature 1: Bình bài tem nhãn
│       │   ├── router.py        # Khai báo các endpoint (APIRouter)
│       │   ├── schemas.py       # Pydantic request/response DTOs
│       │   └── services/        # Thuật toán & xử lý nghiệp vụ riêng của imposition
│       └── <feature_moi>/       # Feature 2+: Thêm mới theo đúng cấu trúc này
│           ├── router.py
│           ├── schemas.py
│           └── services/
└── tests/                       # pytest theo từng feature
    ├── test_imposition/
    └── test_<feature_moi>/
```

### Quy ước ranh giới
- **`app/core/`** chỉ chứa cấu hình, bảo mật, logging, health check và tiện ích kỹ thuật thuần — **không** chứa logic nghiệp vụ.
- **`app/features/<A>/`** không import chéo vào `app/features/<B>/`; nếu có hàm tiện ích dùng chung cho 2+ feature thì đưa xuống `app/core/`.
- Mọi endpoint nghiệp vụ đặt prefix rõ ràng theo tên feature: `/api/<feature_name>/...` (vd: `/api/imposition/layout/calculate`, `/api/pdf-tools/merge`).

---

## 4. Quy chuẩn Bảo mật & Giao tiếp với Laravel

1. **Chỉ lắng nghe nội bộ (`127.0.0.1`):**
   - Không mở port `8001` ra internet; Uvicorn chạy với `--host 127.0.0.1 --port 8001`.
2. **Xác thực bằng Header `X-Internal-Token`:**
   - Mọi request từ Laravel (trừ `/health`) bắt buộc gửi header `X-Internal-Token` khớp biến môi trường `INTERNAL_TOKEN` ở cả `.env` Laravel và `.env` Python.
3. **Khóa vùng đường dẫn (`realpath` path-jail):**
   - Do Laravel truyền đường dẫn file trên ổ cứng sang Python (*pass-by-path*), Python bắt buộc chuẩn hóa bằng `os.path.realpath()` và từ chối mọi đường dẫn nằm ngoài danh sách `ALLOWED_BASE_DIRS` (chỉ trỏ vào các thư mục con được phép trong `storage/app/`).
4. **Đồng nhất user hệ điều hành trên VPS:**
   - Chạy tiến trình Uvicorn dưới cùng user Linux với PHP-FPM (`malibuprint`) để tránh lỗi phân quyền đọc/ghi file thành phẩm.
5. **Tác vụ nặng chạy qua Queue Laravel:**
   - Endpoint tính toán nhanh (`< 50ms`, như `/layout/calculate`) có thể gọi đồng bộ có timeout ngắn.
   - Endpoint xử lý file nặng (ảnh lớn, xuất PDF/PLT, xử lý hàng loạt) bắt buộc chạy qua Laravel Queue Job và gắn `TaskCenter` để không làm nghẽn PHP-FPM.

---

## 5. Quy trình 5 bước khi thêm một app Python mới

### Trường hợp A — Gộp chung vào `services/python-engine/` (Khuyến nghị)

1. **Tạo thư mục feature:**
   - Tạo `services/python-engine/app/features/<ten_app>/` gồm `router.py`, `schemas.py` và thư mục `services/`.
2. **Đăng ký router vào `app/main.py`:**
   ```python
   from app.features.<ten_app>.router import router as <ten_app>_router

   app.include_router(<ten_app>_router, prefix="/api/<ten-app>", tags=["<ten-app>"])
   ```
3. **Cập nhật thư viện (nếu có):**
   - Thêm package (kèm version) vào `services/python-engine/requirements.txt`.
   - Kiểm tra không xung đột với các feature hiện có.
   - Cài đặt trên local: `.venv\Scripts\pip install -r requirements.txt` (Windows) hoặc `.venv/bin/pip install -r requirements.txt` (Linux).
4. **Gọi từ Laravel qua `PythonEngineClientContract` (`Modules/Core`):**
   - **Không** tự viết lại HTTP client hay lưu trùng URL/Token ở từng module. Trong `Modules/<ModuleName>/app/Services/`, tiêm `Modules\Core\Contracts\PythonEngineClientContract` (đã bind sẵn ở Tầng 0 `Modules/Core`, đọc `config('core.python_engine.*')` và tự gắn `X-Internal-Token`) rồi gọi `$this->pythonEngine->postJson('/api/<ten-app>/...', $payload, $timeout)`.
   - Nếu cần thêm thư mục đọc/ghi mới trong `storage/app/`, bổ sung vào `PYTHON_ENGINE_ALLOWED_BASE_DIRS` trên `.env` của Python Engine.
   - Kiểm tra trạng thái sống dùng chung tại `GET /api/v1/admin/core/python-engine/health` (hiển thị tại **Cài đặt → API & Tích hợp**).
5. **Kiểm thử & Deploy VPS:**
   - Chạy `pytest` trên local.
   - Push code lên Git → trên VPS chạy `git pull` → kích hoạt `.venv/bin/pip install -r requirements.txt` (nếu `requirements.txt` thay đổi) → `supervisorctl restart malibuprint-python-engine` → kiểm tra `GET http://127.0.0.1:8001/health`.

### Trường hợp B — Tách thành service riêng (chỉ khi có lý do bắt buộc)

1. Tạo thư mục mới tại `services/<ten_service>/` theo đúng cấu trúc `app/core/` + `app/features/` ở mục 3.
2. Cấp phát cổng nội bộ mới chưa dùng (vd `127.0.0.1:8002`) và `INTERNAL_TOKEN` riêng.
3. Tạo môi trường ảo `.venv/` riêng (không commit Git).
4. Thêm cấu hình Supervisor riêng (`/etc/supervisor/conf.d/malibuprint-<ten_service>.conf`) chạy dưới user `malibuprint` và ghi chú mức RAM tiêu thụ dự kiến trước khi đưa lên VPS.
5. Cấu hình `base_url` + `internal_token` riêng trong `config/` của Module Laravel tương ứng.

---

## 6. Checklist trước khi Deploy lên VPS

- [ ] `.venv/` và `.env` đã nằm trong `.gitignore` (tuyệt đối không commit lên Git).
- [ ] `requirements.txt` đã khóa version tương thích Linux (ưu tiên package wheel sẵn, tránh đòi build binary hệ thống nặng).
- [ ] `main.py` vẫn bind `127.0.0.1` và bật kiểm tra `X-Internal-Token`.
- [ ] Mọi thao tác đọc/ghi đường dẫn từ request đều đi qua helper path-jail.
- [ ] Service chạy dưới user `malibuprint` và đã kiểm tra `free -h` sau khi khởi động lại trên VPS.
- [ ] Không làm hỏng các endpoint `/health` và các feature cũ đang chạy.
