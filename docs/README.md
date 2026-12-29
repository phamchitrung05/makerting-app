# Tài liệu Dự án (`makerting-app`)

**Cập nhật:** 02/12/2026

Thư mục `docs/` lưu trữ toàn bộ thiết kế kiến trúc, kế hoạch triển khai, đặc tả API và quy ước phát triển của hệ thống Marketing & Tự động hóa Nội dung AI đa kênh theo kiến trúc **Laravel Modules (`nwidart/laravel-modules`)**.

---

## 1. Kế hoạch & Kiến trúc Hệ thống

| Tài liệu | Mô tả nội dung |
| :--- | :--- |
| **[PLAN.md](PLAN.md)** | **Kế hoạch tổng thể & Đặc tả kiến trúc chi tiết toàn hệ thống:** phân tầng 15 Modules (4 tầng một chiều), chi tiết bảng Database, Shared Traits, DTOs Input/Output, Registries/Adapters, luồng YouTube Motif DNA & Auto Video Edit, lập lịch đăng đa kênh (Facebook, YouTube, TikTok), chuẩn mở rộng Plugin tương lai và checklist triển khai từng bước (`Phase 0` → `Phase 6`). |
| **[PLAN-writing-profile.md](PLAN-writing-profile.md)** | **Kế hoạch xây dựng Module Writing Profile (`Modules/WritingStyle`):** Kiến trúc **Blueprint-Driven DNA** (`config/dna_blueprint.php`), Bộ 7 Tiêu chí DNA Văn phong chuẩn hóa (PHP định lượng + AI định tính có bằng chứng), 3 tầng hướng dẫn Agent (0 sửa đổi `AiAgentStudio`), cấu trúc thư mục đồng nhất `VisualStyle`, Phòng thử Văn phong và lộ trình 6 Phase. |
| **[PLAN-consignment-shipping-payment.md](PLAN-consignment-shipping-payment.md)** | **Kế hoạch Phân loại Đơn hàng & 3 Module `CustomerStock`, `Shipping`, `Payment`:** Kiến trúc 1 chiều cho quy trình đơn lấy 1 lần (`one_time`) vs đơn in sẵn ký gửi (`consignment`), tự nhập kho ký gửi qua Event `OrderCompleted`, xuất giao nhiều đợt (`Shipping`), thu tiền/công nợ nhiều đợt (`Payment`) và tích hợp AI Agent tra cứu. |
| **[PLAN-module-imposition.md](PLAN-module-imposition.md)** | **Kế hoạch Module Bình file In ấn Tự động (`Modules/Imposition`):** Tích hợp `Laravel 12` + `Vue 3 / Vuetify 3` + `Python FastAPI Graphics Engine` (`127.0.0.1:8001`), tách nền Tầng 1 OpenCV Flood-Fill, dùng phôi `.pdf` bon & `.plt` thật của xưởng, và dùng chung 1 bộ tính layout cho cả báo giá nhanh Agent Hoa / `AiWorkflow` lẫn xuất file sản xuất. |
| **[PLAN-visual-styles-v2.md](PLAN-visual-styles-v2.md)** | **Kế hoạch nâng cấp Visual Styles V2 (`Modules/VisualStyle`):** Hệ thống 8 DNA, 6 Preset thiết kế 2D/3D, đa ảnh tham chiếu + Crop, Python CIE Lab/Hash Analyzer, Diff/Rollback, Playground tìm & phối 3 lớp (0đ), phản hồi vận hành và công tắc tự chọn theo Agent. |
| **[PLAN-visual-style-ingredients.md](PLAN-visual-style-ingredients.md)** | **Kế hoạch Kho Chất liệu Thiết kế, Tích hợp Pinterest Cá nhân & Web Search (`CoreAi`):** Hạ tầng `CoreAiWebSearchContract` (`Serper` `/search`, `/images`, `/lens` + 2 Tool `AiAgentStudio`), Kho Chất liệu 5 ngăn, nạp mẫu khách đã chốt, đồng bộ OAuth2 Pinterest API v5 (0đ LLM) và Page `/admin/visual-style/ingredients`. |
| **[architecture/ARCHITECTURE.md](architecture/ARCHITECTURE.md)** | **Đặc tả kiến trúc 4 tầng:** Nguyên tắc phụ thuộc 1 chiều, chuẩn giao tiếp Module (Traits, DTOs, Contracts, Events), kiến trúc Media 2 lớp, mô hình đa kênh và hạ tầng 5 nhóm Queue Workers. |
| **[architecture/VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md](architecture/VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md)** | **Chuẩn kiến trúc UI/UX & Backend nền tảng:** thang chữ Typography, bố cục trang Thêm/Sửa 2 cột (`8/4`), khung Dialog 3 vùng `AppDialogLayout`, viewport `PerfectScrollbar`, chuẩn `BaseResponse` và mẫu comment tiếng Việt bắt buộc cho PHP/Vue. |
| **[architecture/PYTHON_ENGINE_GUIDE.md](architecture/PYTHON_ENGINE_GUIDE.md)** | **Quy chuẩn tích hợp & mở rộng dịch vụ Python (`services/python-engine`):** quy tắc gộp chung vs tách service riêng, cấu trúc thư mục `app/features/<name>`, bảo mật `X-Internal-Token` + `realpath` path-jail và quy trình 5 bước thêm app Python mới. |

---

## 2. Đặc tả Chi tiết 15 Core Modules (`docs/modules/`)

Mỗi module đều có tài liệu đặc tả cấu trúc thư mục, database schema, contracts/traits, sequence diagram luồng nghiệp vụ và UI specs:

| # | Tài liệu Module | Tầng | Mục đích & Trách nhiệm chính |
| :--- | :--- | :--- | :--- |
| 01 | **[01-core.md](modules/01-core.md)** | Tầng 0 | Foundation: Base models, ServiceResult, BaseResponse, chuẩn Comment tiếng Việt |
| 02 | **[02-identity.md](modules/02-identity.md)** | Tầng 0 | User, RBAC Roles/Permissions, gom cụm kênh `ChannelGroup` |
| 03 | **[03-settings.md](modules/03-settings.md)** | Tầng 0 | Spatie Settings, cấu hình hệ thống, AI keys, social quotas |
| 04 | **[04-task-center.md](modules/04-task-center.md)** | Tầng 0 | Async jobs monitor, health check, Telegram alerts |
| 05 | **[05-taxonomy.md](modules/05-taxonomy.md)** | Tầng 1 | Phân loại dùng chung: `HasSlug`, `HasCategories`, `HasTags` |
| 06 | **[06-media.md](modules/06-media.md)** | Tầng 1 | Quản lý media Spatie: `MediaAsset`, `HasThumbnail`, Media Picker modal |
| 07 | **[07-seo.md](modules/07-seo.md)** | Tầng 1 | Siêu dữ liệu SEO: `HasSeoMeta`, Meta title/desc, OpenGraph, Canonical |
| 08 | **[08-core-ai.md](modules/08-core-ai.md)** | Tầng 1 | Gateway AI trung tâm: Text, Structured JSON, Vision, Image, TTS, Audit Provenance |
| 09 | **[09-writing-style.md](modules/09-writing-style.md)** | Tầng 2 | Writing Profile: Trích xuất 7 trục DNA văn phong chuẩn hóa (PHP định lượng + AI định tính có bằng chứng), tách dữ kiện mẫu, biên dịch System Prompt & Phòng thử Văn phong |
| 10 | **[10-visual-style.md](modules/10-visual-style.md)** | Tầng 2 | Image DNA: 5 phân vùng thị giác, Prompt 7 lớp, sinh ảnh nhất quán lưu vào Media |
| 11 | **[11-youtube-intelligence.md](modules/11-youtube-intelligence.md)** | Tầng 2 | Trinh sát kênh YouTube: bóc tách mô-típ kịch bản `ChannelMotifDna`, sinh kịch bản phân cảnh |
| 12 | **[12-video-studio.md](modules/12-video-studio.md)** | Tầng 2 | Dựng video tự động: TTS word-level, hiệu ứng Ken Burns, Audio ducking, Subtitle `.ass`, FFmpeg |
| 13 | **[13-blog.md](modules/13-blog.md)** | Tầng 3 | Bài viết ứng dụng mẫu: dùng 6 Shared Traits, quy trình viết bài 3 bước AI, Quality Gate |
| 14 | **[14-content-planner.md](modules/14-content-planner.md)** | Tầng 3 | Lịch phát hành nội dung đa kênh: Campaigns, Slots, Calendar kéo thả, dispatch tự động |
| 15 | **[15-social-publisher.md](modules/15-social-publisher.md)** | Tầng 3 | Xuất bản mạng xã hội: Facebook, YouTube, TikTok, xoay vòng OAuth App quota, Jitter rate limiter |

- Tham khảo tiêu chuẩn viết tài liệu module: **[docs/modules/TEMPLATE.md](modules/TEMPLATE.md)**
- Chỉ mục chi tiết các module: **[docs/modules/README.md](modules/README.md)**
