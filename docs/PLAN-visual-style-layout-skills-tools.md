# PLAN: Nâng cấp Tư duy Bố cục, Skill Chuyên môn & Tool cho VisualStyle Art Director

- **Module chính:** `Modules/VisualStyle` (tùy chọn mở rộng `Modules/Media` ở Task 3.2 phụ).
- **Tài liệu trực quan đi kèm:** `docs/guides/visual-style-architecture-flow.html`
- **Tình trạng nền (đã có đến commit `09e42c9`):**
  - 6 ngăn chất liệu (`full_design`, `typography`, `layout_frame`, `background_texture`, `color_palette`, `decoration_motif`) + cầu nối `VisualIngredientDnaBridge`.
  - Động cơ 9 kiểu hòa sắc OKLCH (`VisualColorHarmonyService`, `VisualPaletteHarmonySuggestionService`, `VisualColorMetrics` WCAG ≥ 4.5).
  - Bộ tìm kiếm đa kênh 5 ngăn (`VisualIngredientMatcherService`), bộ trộn 3+1 lớp (`VisualStyleMixResolverService`), 4 lá chắn PHP an toàn in ấn, 4 Tool AI cơ bản (`search`, `resolve_mix`, `propose_exploration_pack`, `select_taste_variant`) và 2 Skill (`print_2d_design`, `landscape_photography`).

---

## Mục tiêu tổng thể

1. **Siết chặt DNA Bố cục (`layout_frame` & `composition`):** Không chỉ lưu khung/vị trí vùng mà giải mã được **tư duy bố cục** — vai chính (`focal_role`), thứ bậc đọc 1→2→3 (`hierarchy`), mật độ chữ chịu tải (`text_density`), và cách hình–chữ tương tác (`image_text_relation`).
2. **Cấp thêm 2 Tool PHP 0-token cho Agent Thiết kế:** Giúp `visual_style.art_director` tự tính 9 kiểu hòa sắc OKLCH đạt WCAG ≥ 4.5 (`visual_style.suggest_color_harmony`) và lục riêng từng ngăn chất liệu (`visual_style.search_ingredients`) mà không bịa HEX hay phải gọi lại `search` toàn kho.
3. **Chuẩn hóa Prompt 5 Khối Cô đọng & Ảnh Tham chiếu có vai trò:** Cô đọng prompt gửi model tạo ảnh (~1.200–2.200 ký tự) với khối `LAYOUT MAP` rõ ràng và gắn vai trò cho ảnh cắt `crop_rect` để không bị "dính bóng ma" bố cục cũ.
4. **Hoàn thiện Bộ 4 Skill & Refactor Preset Nhạc trưởng:** Tách kiến thức sâu về Phối màu (`color_harmony`) và Tư duy Bố cục 4 bước (`layout_and_composition`) thành Skill nạp theo nhu cầu (`LoadSkill`), nâng cấp `print_2d_design`, giữ `VisualStyleArtDirectorPreset` gọn nhẹ.

---

## Giai đoạn 1 — Siết DNA Bố cục & Dọn lỗi nền (Nền tảng dữ liệu)

### Task 1.1 — Sửa lỗi đọc snapshot phiên bản Style
- **File:** `Modules/VisualStyle/app/Services/Mixing/VisualStyleMixLayerMerger.php`
- **Vấn đề:** `resolveBaseStyleSnapshot()` đang đọc `$ver->dna_snapshot_json` trong khi cột thật của `visual_style_versions` (`VisualStyleVersion::$fillable`) là `dna_json`.
- **Hành vi mới:**
  - Đổi sang đọc `$ver->dna_json` khi có bản ghi `VisualStyleVersion` khớp `(visual_style_id, version_number)`.
  - Cập nhật test `VisualStyleMixResolverServiceTest.php` dùng cột `dna_json` và bổ sung test chứng minh khi `VisualStyle.dna_json` đã bị sửa nháp nhưng yêu cầu `styleVersion` cũ thì `resolveBaseStyleSnapshot()` lấy đúng DNA từ `VisualStyleVersion.dna_json`.

### Task 1.2 — Bổ sung 4 trường Tư duy Bố cục cho DNA & Ngăn `layout_frame`
- **Files:**
  - `Modules/VisualStyle/config/dna_v2.php`
  - `Modules/VisualStyle/config/ingredient_dna/layout_frame.php`
  - `Modules/VisualStyle/tests/Feature/VisualLayoutFrameAndMotifDnaTest.php`
- **Hành vi mới:**
  1. Thêm 2 trường mới vào `dna_v2.php` (`extended_fields.composition`):
     - `text_density` (`enum`): `minimal` (Ít chữ / thoáng), `moderate` (Chữ vừa phải), `dense` (Nhiều chữ / thông tin dày).
     - `image_text_relation` (`enum`): `separate_zones` (Tách vùng rõ ràng), `framed_badge` (Lồng trong khung/huy hiệu), `curved_around` (Chữ uốn quanh hình), `overlapping_frame` (Hình chạm/tràn nhẹ qua viền), `text_over_clean_area` (Chữ đặt trên khoảng trống của ảnh/hình).
  2. Đưa đủ 4 trường tư duy bố cục vào `config/ingredient_dna/layout_frame.php` với `maps_to => 'composition.*'`:
     - `focal_role` (`enum`, tái dùng định nghĩa từ `dna_v2.php`, `maps_to => 'composition.focal_role'`)
     - `hierarchy` (`string_list`, tái dùng từ `dna_v2.php`, `max_items => 6`, `maps_to => 'composition.hierarchy'`)
     - `text_density` (`enum`, tái dùng từ `dna_v2.php`, `maps_to => 'composition.text_density'`)
     - `image_text_relation` (`enum`, tái dùng từ `dna_v2.php`, `maps_to => 'composition.image_text_relation'`)
  3. Nâng cấp `analysis_focus` trong `layout_frame.php` để Vision AI tập trung đọc vai chính, thứ bậc mắt nhìn 1→2→3, sức chứa chữ và quan hệ hình–chữ (vẫn cấm ghi màu sắc, kiểu chữ cụ thể và nội dung chữ thật trên mẫu).
  4. Xác nhận `VisualIngredientDnaSchemaService`, `VisualIngredientDnaBridge`, `VisualIngredientDnaPresenter` và `VisualStyleDnaV2SchemaService` hoạt động trơn tru với 4 trường mới (kể cả dữ liệu cũ chưa có 4 trường này).
- **Test:** Cập nhật `VisualLayoutFrameAndMotifDnaTest` kiểm tra schema strict, normalize, validation sai enum, bridge sang `composition`, trộn vào `VisualStyleMixResolverService` và presenter tiếng Việt.

---

## Giai đoạn 2 — 2 Tool PHP 0-token cho Agent Thiết kế

### Task 2.1 — Tool `visual_style.suggest_color_harmony`
- **File mới:** `Modules/VisualStyle/app/Ai/Tools/SuggestColorHarmonyTool.php`
- **Tái dùng:** `VisualPaletteHarmonySuggestionService`, `VisualColorHarmonyService`, `VisualColorMetrics`, `VisualColorHarmony`.
- **Chức năng:**
  - Đầu vào: `anchor_hexes` (1–3 mã HEX), `harmony_type` (tùy chọn trong 9 kiểu OKLCH), `lock_mode` (`strict_palette` / `brand_preservation` / `expand_neutral`), `avoid_colors`, `prefer_light_background`.
  - Đầu ra: góc màu & kiểu nhận diện (`detected`, `hue_difference`), bảng màu đề xuất kèm đánh giá tương phản chữ/nền **WCAG ≥ 4.5**, và khối `recommended_color_intent` sẵn sàng truyền vào `visual_style.resolve_mix` / `propose_exploration_pack`.
  - 0 token LLM, không DB nặng, validation chặt mã HEX.

### Task 2.2 — Tool `visual_style.search_ingredients`
- **File mới:** `Modules/VisualStyle/app/Ai/Tools/SearchVisualIngredientsTool.php`
- **Tái dùng:** `VisualIngredientMatcherService::matchCandidatesBySection()`.
- **Chức năng:**
  - Đầu vào: `query_text`, `categories` (1 hoặc vài ngăn trong 5 ngăn: `typography`, `layout_frame`, `background_texture`, `color_palette`, `decoration_motif`), `avoid_colors`, `text_density` (ưu tiên chấm khớp/lọc cho ngăn `layout_frame`), `limit` (mặc định 3/ngăn).
  - Đầu ra: ứng viên rút gọn gồm `ref_id`, `dna_source_token` (`"ref:{id}"`), `recommended_dna_section`, `summary`, đặc trưng nổi bật theo ngăn và `allow_image_gen`. Không trả ảnh `revoked` hoặc chưa đủ điều kiện.

### Task 2.3 — Đăng ký 2 Tool mới
- **File:** `Modules/VisualStyle/app/Register/RegisterAiStudio.php`
- **Test:** Feature test cho cả 2 tool (happy path, lỗi đầu vào, lọc `avoid_colors`, kiểm tra không rò rỉ ảnh thu hồi).

---

## Giai đoạn 3 — Biên dịch Prompt 5 Khối Cô đọng & Chiến lược Ảnh Tham chiếu

### Task 3.1 — Nâng cấp `VisualExplorationPromptCompiler` sang cấu trúc 5 khối cô đọng
- **File:** `Modules/VisualStyle/app/Services/Exploration/VisualExplorationPromptCompiler.php`
- **Chức năng:**
  - Biên dịch rõ ràng 5 khối: `FORMAT & MEDIUM`, `EXACT TEXT TO RENDER` / `DESIGN DETAILS`, `LAYOUT MAP` (tổng hợp tự nhiên từ `composition` gồm cả 4 trường mới), `COLOR ROLES` (HEX + vai trò + tránh màu cấm), `ART STYLE & SURFACE` (+ chỉ dẫn ảnh tham chiếu nếu có) và `negative_prompt`.
  - Cô đọng mục tiêu ~1.200–2.200 ký tự, ưu tiên giữ nguyên vẹn `EXACT TEXT` và `LAYOUT MAP`, giữ toàn bộ lớp bảo vệ `VisualContentScrubber`.

### Task 3.2 — Gắn vai trò cho Ảnh Tham chiếu chọn lọc
- **File:** `Modules/VisualStyle/app/Services/Exploration/VisualExplorationReferenceImageCollector.php` (+ kiểm tra `VisualExplorationGenerationService.php`)
- **Chức năng:**
  - Gắn vai trò cho từng ảnh cắt (`style_texture`, `typography_style`, `layout_structure`), chỉ giữ tối đa 2 ảnh cần thiết và bỏ qua ảnh bố cục gốc khi khách đổi mật độ chữ mạnh để `LAYOUT MAP` điều khiển hoàn toàn.
  - *(Tùy chọn duyệt riêng)* Mở rộng `Modules/Media/app/Ai/Tools/GenerateDirectAiImageTool.php` nhận thêm danh sách `reference_media_ids` kèm vai trò.

---

## Giai đoạn 4 — Bộ Skill Chuyên môn & Nâng cấp Agent `visual_style.art_director`

### Task 4.1 — Tạo Skill `visual_style.color_harmony`
- **File mới:** `Modules/VisualStyle/app/Ai/Skills/ColorHarmonySkill.php`
- Dạy Agent sử dụng `visual_style.suggest_color_harmony` vs ngăn `color_palette`, chọn 1 trong 9 kiểu OKLCH, giữ tỷ lệ 70/20/10, WCAG ≥ 4.5, tôn trọng nền `recolorable = false` và hỏi lại khi màu mơ hồ.

### Task 4.2 — Tạo Skill `visual_style.layout_and_composition`
- **File mới:** `Modules/VisualStyle/app/Ai/Skills/LayoutAndCompositionSkill.php`
- Dạy Agent quy trình **Tư duy Bố cục 4 Bước** (đếm khối chữ `text_density` → chọn 1 `focal_role` → gom cụm Proximity & thứ bậc 1→2→3 `hierarchy` + `image_text_relation` → khóa khoảng thở & safe-zone), luật tiết chế khi ghép 5 ngăn qua `visual_style.search_ingredients`, và kỷ luật chọn ảnh tham chiếu.

### Task 4.3 — Nâng cấp `PrintAnd2dDesignSkill` & Refactor `VisualStyleArtDirectorPreset`
- **Files:**
  - `Modules/VisualStyle/app/Ai/Skills/PrintAnd2dDesignSkill.php`
  - `Modules/VisualStyle/app/Ai/Presets/VisualStyleArtDirectorPreset.php`
  - `Modules/VisualStyle/app/Register/RegisterAiStudio.php`
- Cập nhật `PrintAnd2dDesignSkill` khớp Prompt 5 khối; rút gọn System Prompt của `VisualStyleArtDirectorPreset` thành nhạc trưởng điều phối 6 Tool + 4 Skill; bổ sung test cấu trúc Agent/Skill/Dependencies.

---

## Kiểm thử nghiệm thu chung
- `php artisan test Modules/VisualStyle/tests`
- `npx eslint -c .eslintrc.cjs` (nếu có chỉnh file JS/Vue)
- `npm run build` (nếu có chỉnh frontend)
