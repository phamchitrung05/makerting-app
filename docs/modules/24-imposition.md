# Module 24: Bình File In Ấn Tự Động (`Modules/Imposition`)

- **Tầng kiến trúc:** Tầng 3 (Nghiệp vụ Sản xuất & In ấn)
- **Phụ thuộc cho phép:** `Core` (`BaseResponse`, `SheetPricingDirectoryContract`, `SheetPriceQuoteDto`, `AgentToolRegistryContract`), `Identity` (`PermissionRegistry`), `TaskCenter` (Milestone 2), và dịch vụ đồ họa nội bộ `python-engine/` (`127.0.0.1:8001`).
- **Không phụ thuộc trực tiếp:** `Modules/Product`, `Modules/Order`, `Modules/OmniInbox` (giao tiếp 1 chiều qua `Core` Contracts & `Register/*`).
- **Kế hoạch triển khai chi tiết:** Xem [PLAN-module-imposition.md](../PLAN-module-imposition.md).

---

## 1. Mục tiêu & Quy ước Nghiệp vụ

1. **1 bộ não Python dùng chung cho 2 luồng:** Báo giá nhanh không cần ảnh cho **Agent Hoa / `AiWorkflow`** (`< 20ms`) và bình file sản xuất xuất `.PDF` đa Layer + `.PLT` + `.SVG` trên giao diện Web — bảo đảm số con/tờ lúc báo giá và lúc in khớp 100%.
2. **Quản lý phôi bon chuẩn theo từng khổ giấy:** Mỗi khổ giấy (`33×42`, `33×48`...) có file `.pdf` bon và `.plt` mẫu riêng, được tự động phân tích qua `POST /presets/inspect`.
3. **Quy tắc đơn nhiều nội dung cùng kích thước khác số lượng (vd đơn *Cơm Nắm*):** Mặc định **`separate_sheets`** — tách riêng từng tờ cho từng mẫu (`tờ_i = ceil(SL_i / N)`), cộng tổng số tờ `T = ∑ tờ_i` để áp đúng bậc giá sỉ `DC-A3`.

---

## 2. Cấu trúc Database (3 bảng)

| Bảng | Model | Vai trò |
| :--- | :--- | :--- |
| `imposition_sheet_presets` | `ImpositionSheetPreset` | Khổ giấy chuẩn, lề, `safe_box_json`, tọa độ 4 dấu bon (`marks_json`), đường dẫn `.pdf`/`.plt`, `plt_profile_json`, `cut_layer_config_json`, cờ `is_default`. |
| `imposition_projects` | `ImpositionProject` | Phiên bình file in ấn (liên kết lỏng `order_id`), thông số tem/offset/bleed/gap, `multi_item_policy`, `layout_result_json`, đường dẫn file xuất và `status`. |
| `imposition_items` | `ImpositionItem` | Danh sách từng mẫu tem (`A, B, C...`) trong 1 phiên bình, thông số tách nền Flood-Fill, đường bế SVG và `effective_dpi`. |

---

## 3. Contracts, DTOs & AI Integration

- **Core Contract:** `Modules\Core\Contracts\SheetPricingDirectoryContract` (implement tại `Modules\Product\Services\SheetPricingDirectoryService`) trả `Modules\Core\DTOs\SheetPriceQuoteDto` (hỗ trợ bảo vệ đơn lớn `> 50 tờ` khi bảng giá đóng mốc `max_qty`).
- **Imposition DTOs (`readonly class`):**
  - `Modules\Imposition\DTOs\ImpositionLayoutDto`
  - `Modules\Imposition\DTOs\ImpositionQuoteDto`
  - `Modules\Imposition\DTOs\AnalyzedItemDto`
- **Phân quyền (`RegisterIdentity`):** `imposition.view`, `imposition.create`, `imposition.export`, `imposition.manage_presets`.
- **AI Tool (`RegisterAiStudio`):** `imposition.calculate_and_quote` (đã bật sẵn trên `SalesConsultantPreset` — Agent Hoa, nối thẳng sang `order.upsert_draft_from_chat` và `order.render_quote_image`).
- **TaskCenter (`RegisterTaskCenter`):** `ImpositionExportTaskCenterAdapter` (`module: imposition`, `taskType: imposition.export`) theo dõi tiến trình nền `GenerateImpositionExportJob`.
- **Lịch dọn rác tự động:** `php artisan imposition:cleanup-temp {--days=} {--dry-run}` chạy hằng ngày `03:30` (dọn phiên nháp/lỗi chưa gắn `order_id` quá hạn và thư mục tạm mồ côi).

---

## 4. API & Hạ tầng `python-engine/` (Milestone 1 & 2)

- **Laravel Admin API (`/api/v1/admin/imposition/*`):**
  - `GET /engine-health` — kiểm tra kết nối Python Engine.
  - `GET/POST/PUT/DELETE /presets`, `POST /presets/{preset}/set-default` — quản lý phôi khổ giấy & upload tự đọc `.pdf` bon / `.plt`.
  - `POST /quote` — tính bình bài & tạm tính giá `DC-A3` tức thì.
  - `GET/POST /projects`, `GET/PUT/PATCH/DELETE /projects/{project}` — quản lý phiên bình file (`IMP-DDMMYY-XXX`).
  - `POST /projects/{project}/link-order` — gắn/gỡ liên kết lỏng `order_id`.
  - `POST /projects/{project}/items/analyze`, `PATCH/DELETE /projects/{project}/items/{item}`, `GET /projects/{project}/items/{item}/preview` — upload/re-analyze tách nền Flood-Fill, cập nhật số lượng và stream ảnh preview (`processed|bleed|original`).
  - `POST /projects/{project}/preview-layout` — trả sơ đồ tọa độ bình bài (`placements`) + tạm tính giá `DC-A3`.
  - `POST /projects/{project}/export` (`202 Accepted`) & `GET /projects/{project}/download/{pdf|plt|svg}` — xuất đa trang PDF Form XObject + `.PLT` + `.SVG` qua Queue `TaskCenter` & tải file qua path-jail.
- **Python Graphics Engine (`python-engine/`, `127.0.0.1:8001`):**
  - Bảo mật: `X-Internal-Token` (`hmac.compare_digest`, fail-closed) + `realpath` path-jail trong `storage/app/imposition/`.
  - Endpoints hiện có: `GET /health`, `POST /internal/verify-path`, `POST /layout/calculate`, `POST /presets/inspect`, `POST /items/analyze`, `POST /exports/generate`.

---

## 5. Giao diện Frontend (Vuetify 3 Vuexy — Milestone 3)

- **Menu & Route:** Mục **Bình file In ấn** nằm dưới nhóm `SHOP` (`Modules/Imposition/resources/js/navigation.js`), trỏ tới `/admin/imposition` (`admin-imposition`).
- **Tab Cài đặt `Bình file & Phôi in`:** Tích hợp trong `Modules/Settings` (`/admin/settings/general?tab=imposition`) qua `ImpositionSettingsTab.vue` + `SheetPresetDialog.vue` — quản lý phôi `.pdf` bon & `.plt` mẫu riêng cho từng khổ giấy và theo dõi trạng thái Python Engine.
- **Studio Bình File 3 vùng kiểu Illustrator (`Modules/Imposition/resources/js/pages/index.vue`):**
  - Trái (`ImpositionItemsSidebar.vue`): kéo-thả nhiều ảnh mẫu, chỉnh tách nền Flood-Fill & xem đường bế phủ trực tiếp trên nền caro.
  - Giữa (`ImpositionArtboardCanvas.vue`): Artboard thước đo `mm` trên/trái, 4 dấu bon + 2 vạch định hướng, bật/tắt 5 layer bằng nút mắt, zoom/pan mượt, chuyển tab Artboard theo từng mẫu `A/B/C`.
  - Phải (`ImpositionPropertiesPanel.vue`): chỉnh kích thước/offset/bleed/gap, tạm tính giá `DC-A3`, gắn `order_id` (`LinkOrderDialog.vue`), xuất PDF/PLT/SVG qua Queue `TaskCenter` & tải trực tiếp.
