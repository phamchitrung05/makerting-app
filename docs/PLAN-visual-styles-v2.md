# Kế hoạch nâng cấp Visual Styles V2 (8 DNA + Đa ảnh tham chiếu + Thiết kế cho khách)

- **Ngày ban hành:** 28/12/2026
- **Kiến trúc chuẩn:** Laravel 12 Modular Monolith (`BACKEND_FOLDER_NAMING_STANDARD.md`), Python Engine dùng chung (`PYTHON_ENGINE_GUIDE.md`), Vue 3 + Vuexy.
- **Quyết định hạ tầng:**
  - Giữ nguyên 100% dữ liệu & 5 khóa DNA gốc (`composition`, `camera`, `lighting`, `environment`, `color_mood`) + Tab 6 `subject_rules` độc lập; bổ sung 3 nhóm DNA thiết kế (`typography`, `illustration`, `decoration`) và 6 Preset loại thiết kế.
  - Dùng chung `services/python-engine` (`/api/visual-styles/*`) tận dụng `opencv-python-headless`, `Pillow`, `numpy`, `scikit-learn` sẵn có — chưa dựng thêm PostgreSQL thứ 2 hay image encoder nặng RAM trên VPS.

## Tiến độ triển khai

### Giai đoạn 1 — Nền 8 DNA, Đa ảnh tham chiếu, Python Analyzer & Versioning (Hoàn tất ✅)
- `Task 1.1` Migration 4 bảng mới (`visual_references`, `visual_style_references`, `visual_reference_analyses`, `visual_style_versions`) + 4 cột V2 trên `visual_styles` + 5 Enum + 4 Model + lệnh `php artisan visual-style:backfill-v2` (idempotent).
- `Task 1.2` Cấu hình `config/dna_v2.php` (8 DNA + 6 Preset loại thiết kế + `subject_rule_roles`), `VisualStyleDnaAdapter` tương thích ngược `5 → 8 DNA`, lọc thông số ống kính cho thiết kế 2D trong `VisualStyleSnapshotService`, mở rộng `/styles/options`.
- `Task 1.3` Python feature `services/python-engine/app/features/visual_styles/` (`/api/visual-styles/analyze-image`, `/check-duplicates`: EXIF, crop, loại pixel trong suốt, K-Means CIE Lab, SHA-256/pHash/dHash, path-jail) + `VisualStylePythonClient` qua `PythonEngineClientContract`.
- `Task 1.4` `VisualStyleDnaDefinition::schemaV2()` / `normalizeDnaV2()`, Agent Preset `visual_style.dna_analyzer_v2`, `VisualReferenceService`, `VisualStyleAnalyzerService::analyzeReferenceV2()` (chống ghi đè theo `reference_revision`), và `VisualStyleAggregationService` (đúng mẫu số vai trò, loại phản ví dụ, khử trùng họ ảnh, tôn trọng khóa trường, chỉ ghi nháp kèm bảng Diff).
- `Task 1.5` `VisualStyleVersionService` (`publishDraft`, `rollbackToVersion` giữ nguyên nháp dở, `listVersions`), `AnalyzeVisualReferenceJob` (Queue + TaskCenter), `VisualReferenceController`, `VisualStyleV2Controller` & 13 REST API routes V2.
- `Task 1.6` Giao diện Vue 3 / Vuexy V2 (`VisualStyleV2WorkspacePanel`, `VisualStyleDna8EditorCard`, `VisualStyleReferencesPanel` có Crop, `VisualStyleDiffPublishPanel`, `VisualStyleVersionsPanel`) nhúng sạch vào `VisualStyleEdit.vue`.
- `Task 1.7` Kiểm thử tổng thể Python `pytest`, toàn bộ Unit + Feature PHPUnit `Modules/VisualStyle/tests`, kiểm tra idempotency backfill & build production Vite.

### Giai đoạn 2 — Tìm Style Thông minh, Playground & DNA Mixing cho Agent Thiết kế (Tiếp theo)
- Index vector mô tả 8 DNA (dùng `CoreAiEmbeddingContract` + `VectorIndexContract` sẵn có, tách riêng khỏi Q&A).
- Giao diện Playground test Top 3 Style + lý do (0 tốn tiền sinh ảnh).
- DNA Mixing 3 lớp (`Style` + `Brief` + `Print Profile`) & khóa phiên bản khi khách chỉ sửa 1 chi tiết (vd: sửa SĐT).
- Đăng ký 2 tool `visual_style.search` & `visual_style.resolve_mix` + Skill Thiết kế Tem Nhãn / Bao Bì 2D cho `visual_style.art_director`.

### Giai đoạn 3 — Bộ 30 Brief Kiểm thử & Phản hồi Vận hành (Sau Giai đoạn 2)
- Đo Top-1 / Top-3 / `no_match` trên 30 brief độc lập (text / ảnh / kết hợp) và ca nghiệm thu xuyên suốt (nhãn dâu → xoài nền be, tên CHÚT 40×70mm).
- Lưu phản hồi nhân viên (`visual_matches`) tách rõ lỗi gu vs lỗi nội dung/chữ.
