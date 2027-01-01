# PLAN (Update Late): Nâng cấp Tư duy Sắp xếp Bố cục Bên trong, Khóa Tỷ lệ Tổng quát & Đa Ảnh Cắt cho Agent

- **Ngày ghi chú:** 2027-01-02 (chốt cuối phiên để tiếp tục triển khai ngày mai)
- **Module liên quan:** `Modules/VisualStyle` (chính), `Modules/Media` (Mục 5 — tùy chọn mở rộng `media.generate_image`)
- **Tài liệu liên quan:**
  - `docs/PLAN-visual-style-layout-skills-tools.md` *(4 giai đoạn đã hoàn tất & deploy VPS)*
  - `docs/guides/visual-style-architecture-flow.html` *(sơ đồ trực quan 3 tab)*

---

## A. Đã hoàn tất & đã deploy lên VPS (`malibuprint.cloud`)

1. **Commit `831b166` — Trọn bộ 4 giai đoạn nâng cấp VisualStyle (`107/107` tests tích hợp đạt trên `main`):**
   - **GĐ 1:** Sửa lỗi `VisualStyleMixLayerMerger::resolveBaseStyleSnapshot()` đọc đúng `VisualStyleVersion::dna_json`; bổ sung 4 trường tư duy bố cục (`focal_role`, `hierarchy`, `text_density`, `image_text_relation`) vào `config/dna_v2.php` và `config/ingredient_dna/layout_frame.php`.
   - **GĐ 2:** Tạo 2 Tool PHP 0-token (`visual_style.suggest_color_harmony` & `visual_style.search_ingredients`), đăng ký trong `RegisterAiStudio.php`, sửa `highlights()` đọc đúng trường companion (`camera.surface_texture`, `illustration.technique`, `ingredient_dna_json.fields.readability`).
   - **GĐ 3:** Nâng cấp `VisualExplorationPromptCompiler` + `VisualPromptSectionFormatter` biên dịch Prompt 5 khối cô đọng (~1.200–2.200 ký tự, tự quy đổi đúng `ratio` thập phân `0.70 → 70%`); nâng cấp `VisualExplorationReferenceImageCollector` (`collectWithRoles()`) & `VisualExplorationGenerationService` gắn vai trò 3 loại ảnh (`typography_style`, `layout_structure`, `style_texture`) và tự bỏ ảnh bố cục gốc khi lệch mạnh mật độ chữ.
   - **GĐ 4:** Tạo 2 Skill mới (`visual_style.color_harmony`, `visual_style.layout_and_composition`), nâng cấp `visual_style.print_2d_design` theo Prompt 5 khối, refactor `VisualStyleArtDirectorPreset` thành nhạc trưởng gọn 38 dòng gắn đủ **6 Tool + 4 Skill**.
2. **Commit `1271f63` — Sửa `VisualBriefColorReader` (`VERSION = 2`):**
   - Giữ nguyên cụm tên màu pha/sắc độ và mã HEX đúng sắc độ do LLM Fast tính thay vì ép về 27 mã cố định trong `brief_colors.php`; mở rộng regex `$shaded`.
   - Đã kiểm chứng live trên VPS: `"nền vàng kem ấm, chữ nâu đậm"` → `background: vàng kem ấm (#F6E3A1)`, `text: nâu đậm (#4A2C1A)` (`source: ai`, `fallback: false`).

---

## B. Các phát hiện thực tế từ buổi test thật (`#11` Kiểu chữ + `#25` Bố cục + `#31` Bảng màu)

1. **Vỏ khung đúng nhưng ruột rời rạc:**
   - DNA hiện tại của `layout_frame` (`#25`) mô tả cái **vỏ khung** rất kỹ (lặp giữa `zone_plan` và `frame_details`), nhưng hầu như **bỏ trống cách sắp xếp các đối tượng BÊN TRONG khung** (vị trí chi tiết, hướng xếp chữ ngang/dọc/cong, tỷ lệ % diện tích từng khối, chênh lệch cỡ chữ chính–phụ và cách liên kết giữa các khối).
   - Hệ quả: LLM vẽ đúng dáng vỏ tem niêm phong, nhưng tự đoán bừa vị trí/cỡ chữ bên trong, kẻ viền đóng hộp 3 lớp rời rạc và làm SĐT/thương hiệu to ngang chữ chính.
2. **Tem dài (`35×120mm`, tỷ lệ `1:3.4`) bị vẽ tròn và lùn (`1:1.9`) trong khung `9:16` (`1:1.78`):**
   - LLM tạo ảnh có phản xạ kéo phình vật thể cho gần kín bề ngang canvas `9:16` nếu không có chỉ dẫn giữ nguyên tỷ lệ vật lý & chừa lề trắng hai bên — cần giải quyết bằng **nguyên lý so tỷ lệ tổng quát**, không vá riêng 1 dáng tem.
3. **Ảnh tham chiếu `crop_rect` quyết định hồn nét chữ & hình khối:**
   - Test v1 (text-only) ra font tròn cơ bản, không giống `#11` (`Crush`).
   - Test v2 (đính ảnh cắt `crop_rect` của `#11` với vai trò `[typography_style]` + giữ `Title Case`) ra giống hệt chất chữ vẽ tay béo phồng + cụm chấm bong bóng của `#11`, không rò rỉ chữ cũ.
   - Tuy nhiên luồng Agent (`media.generate_image`) hiện mới nhận **1 `reference_media_id` ảnh gốc chưa cắt**, chưa gửi được đồng thời 2 ảnh cắt có vai trò (vd `#11` chữ + `#25` bố cục) như luồng Exploration.
4. **Thiếu "keo kết dính" khi phối không chọn Style gốc:**
   - So sánh với mẫu thương mại *Honey BEE*: bỏ trống `style_id` làm LLM tự bịa nét cartoon viền đen cứng (lạc quẻ với chữ mềm không viền). Cần có Style gốc (`render_mode = mixed` — 2D phẳng + ảnh sản phẩm tả thực) và/hoặc chi tiết tràn viền (`overlapping`) để tạo độ liền mạch thương mại.

---

## C. Danh sách công việc triển khai tiếp (theo thứ tự ưu tiên)

### Task 1 — Kích hoạt Preset & Skill mới trên DB VPS *(làm đầu tiên, 1 phút)*
- **Hiện trạng VPS:** `syncAll(false)` đã tạo 2 Skill mới (`visual_style.color_harmony`, `visual_style.layout_and_composition`), nhưng `visual_style.print_2d_design` và `visual_style.art_director` vẫn đang giữ cấu hình V1 cũ (chỉ có `studio.query_data`, `media.generate_image` và `visual_style.landscape_photography`).
- **Việc làm:**
  - Vào **AI Agent Studio** trên `malibuprint.cloud` bấm **"Khôi phục mặc định"** cho Skill `visual_style.print_2d_design` và Agent `visual_style.art_director` (kiểm tra lại `ai_provider_id` / `ai_model_id`), HOẶC chạy script sync ghi đè riêng 2 bản ghi này mà bảo toàn nguyên provider/model AI đang cài.

---

### Task 2 — Đảo trọng tâm `layout_frame.php` vào **Tư duy Sắp xếp Đối tượng Bên trong Khung** *(ưu tiên cao nhất)*
- **Mục tiêu:** Bố cục là tư duy tổ chức các đối tượng **bên trong** khung, không phải mô tả lặp lại cái vỏ bên ngoài. Áp dụng tổng quát cho mọi loại khung (tem tròn, vuông, chữ nhật, tem niêm phong 1 đầu/2 đầu, nhãn chai, hộp, menu).
- **Files dự kiến:**
  - `Modules/VisualStyle/config/ingredient_dna/layout_frame.php`
  - `Modules/VisualStyle/app/Services/Dna/VisualIngredientDnaSchemaService.php` *(hỗ trợ `max_chars` theo từng trường text — tăng riêng `zone_plan` lên `500` ký tự thay vì cắt cứng `300`)*
  - `Modules/VisualStyle/tests/Feature/VisualLayoutFrameAndMotifDnaTest.php`
- **Việc làm:**
  1. Viết lại `analysis_focus` và `hint` của `zone_plan` trong `layout_frame.php` để **tách bạch ruột và vỏ**:
     - Nhóm `frame_*` (`frame_style`, `corner_style`, `layout_split`, `frame_details`) chỉ tả dáng vỏ & đường viền bao ngoài.
     - **`zone_plan` chỉ mô tả cách sắp xếp các đối tượng BÊN TRONG khung** (2–3 câu ngắn, tối đa ~500 ký tự, không ghi màu sắc/tên font/chữ thật trên mẫu), bắt buộc đủ 4 ý:
       1. **Tỷ lệ chiếm chỗ (%)** của hình chính và từng cụm chữ trong vùng chứa.
       2. **Vị trí & hướng xếp chữ** của từng vai (`brand`, `product_name`, `slogan`, `info`): ngang thẳng, xếp dọc từng chữ, uốn cong mảnh sát viền, hay chia cột.
       3. **Chênh lệch cỡ chữ tương đối** giữa vai chính – phụ – thông tin liên hệ (vd chữ chính gấp 2–3 lần chữ phụ/SĐT).
       4. **Cách liên kết khối & vị trí khoảng thở** (nền phủ liền không kẻ viền đóng hộp, chi tiết phụ tràn nhẹ qua ranh giới `overlapping`, chữ ôm contour, căn thẳng trục bằng khoảng thở).
  2. Sau khi deploy, chạy **Giải mã lại `#25`** trên VPS để đối chiếu trực tiếp chất lượng `zone_plan` mới.

---

### Task 3 — Khóa Tỷ lệ Hình học Tổng quát (`Print Profile` ↔ `Canvas Aspect Ratio`)
- **Mục tiêu:** Không viết rule vá riêng cho tem niêm phong; xử lý tổng quát cho mọi thiết kế có tỷ lệ vật lý lệch xa khung ảnh AI (cả siêu dọc `35×120mm` lẫn siêu ngang `200×30mm`).
- **Files dự kiến:**
  - `Modules/VisualStyle/app/Services/Exploration/VisualPromptSectionFormatter.php`
  - `Modules/VisualStyle/app/Services/Exploration/VisualExplorationPromptCompiler.php`
  - `Modules/VisualStyle/tests/Feature/VisualExplorationPromptAndRefRoleTest.php`
- **Việc làm:**
  - Tính `printRatio = width_mm / height_mm` và `canvasRatio` từ `aspectRatio` (vd `9:16` → `0.5625`).
  - Khi `max(printRatio / canvasRatio, canvasRatio / printRatio) > 1.25`: tự động chèn 1 chỉ dẫn tổng quát trong `LAYOUT MAP` yêu cầu giữ đúng tỷ lệ vật lý `W:H` ở trung tâm canvas, chừa nền trắng phần dư ở hai cạnh (trái/phải nếu siêu dọc, trên/dưới nếu siêu ngang), tuyệt đối không kéo dãn hay nén bóp thiết kế cho đầy khung.
  - Viết test kiểm chứng cho cả 3 trường hợp: khớp tỷ lệ (không chèn), siêu dọc (`35×120` trong `9:16`), siêu ngang (`200×30` trong `16:9`).

---

### Task 4 — Tinh chỉnh `LayoutAndCompositionSkill` (chống đóng hộp rời rạc & cân xứng chữ)
- **File:** `Modules/VisualStyle/app/Ai/Skills/LayoutAndCompositionSkill.php` (+ kiểm tra test `VisualStyleAgentStructureTest.php`)
- **Việc làm:** Bổ sung ngắn gọn 3 nguyên tắc đúc rút từ test thật:
  1. **Chống "đóng hộp rời rạc":** Tránh kẻ nhiều lớp viền cứng bao kín từng khối; ưu tiên nền màu phủ liền khối hoặc chi tiết tràn viền nhẹ (`overlapping`) để nối các vùng thành 1 thể thống nhất.
  2. **Chênh lệch tỷ lệ cỡ chữ `chính : phụ : liên hệ ≈ 1 : 0.45 : 0.3`:** SĐT, địa chỉ, khẩu hiệu chạy vành phải nhỏ gọn và mảnh hơn chữ chính ít nhất 2–3 lần để không tranh vai `focal_role`.
  3. **Ăn khớp hình học giữa Kiểu chữ & Khung + Vai trò Style gốc:** Không ép chữ béo rộng ngang (`heavy/custom_lettering`) nằm ngang trong khung dọc hẹp mà phải đổi hướng xếp hoặc đổi kiểu chữ gọn hơn; luôn ưu tiên có **1 Visual Style gốc (`style_id`)** (vd `render_mode = mixed` cho thực phẩm/nông sản) để giữ phong cách minh họa đồng bộ với chữ.

---

### Task 5 — Nâng cấp `media.generate_image` hỗ trợ Đa Ảnh Tham chiếu Đã cắt `crop_rect` & Vai trò
- **Mục tiêu:** Đưa sức mạnh ảnh tham chiếu của luồng Agent (`media.generate_image`) ngang bằng luồng Exploration — gửi được cùng lúc 1–3 ảnh cắt sạch theo vai trò (vd `#11` `[typography_style]` + `#25` `[layout_structure]`).
- **Ràng buộc kiến trúc (tuân thủ `AGENTS.md` §4):** `Modules/Media` ở tầng dưới không gọi ngược model của `Modules/VisualStyle`; dùng **Contract / Registry** ở `Core` hoặc `Media` để `VisualStyle` đăng ký resolver chuẩn hóa ảnh cắt theo `visual_reference_ids` (tái dùng `VisualExplorationReferenceImageCollector` / `VisualReferenceImageProcessor`, kiểm `allow_image_gen_ref = true`, chặn `revoked`, tự gắn dòng chỉ dẫn `Image 1 [...]`, `Image 2 [...]`).
- **Files dự kiến:**
  - Contract nhẹ ở `Modules/Core` hoặc `Modules/Media` + đăng ký ở `Modules/VisualStyle/app/Register/RegisterMedia.php`
  - `Modules/Media/app/Ai/Tools/GenerateDirectAiImageTool.php` *(giữ nguyên tương thích ngược cho `reference_media_id` cũ)*
  - Cập nhật `VisualStyleArtDirectorPreset.php` & `PrintAnd2dDesignSkill.php` hướng dẫn truyền `visual_reference_ids`
  - Feature test đầy đủ trên cả `Media` và `VisualStyle`.

---

### Task 6 — Tinh chỉnh nhỏ tùy chọn cho `VisualBriefColorReader`
- **File:** `Modules/VisualStyle/app/Services/Matching/VisualBriefColorReader.php`
- **Vấn đề quan sát trên live VPS:** Cụm `"không vẽ ớt hay chanh"` khiến LLM Fast tự suy `avoid: đỏ ớt (#DC2626), xanh chanh (#84CC16)`.
- **Quyết định cần chốt ngày mai:** Nếu muốn bộ đọc màu **chỉ đưa vào `avoid` khi khách nhắc tên màu/mã màu rõ ràng** (không tự suy màu từ tên vật thể/hoa quả như ớt, chanh), chỉnh lại 1 câu trong `SYSTEM` (*"Không suy màu chọn hay màu tránh từ tên sản phẩm, vật thể, hoa quả hay thương hiệu"*) và tăng `VERSION = 3`.

---

### Task 7 — Chuẩn hóa dữ liệu Kho Mẫu thật trên VPS *(vận hành)*
- Cắt sạch mẫu tem thương mại chuẩn (như *Honey BEE* — bỏ `14cm/5cm/4P STORE/Zalo`) để nạp:
  1. 1 hồ sơ **Visual Style gốc** nhóm `print_label` với `render_mode = mixed` *(khung/chữ 2D sắc nét + ảnh sản phẩm tả thực sáng trong)*.
  2. 1 mẫu ngăn **`Bố cục & Khung` (`layout_frame`)** khuôn 2 đầu lục giác – dải nối trơn – tròn lớn *(giải mã sau khi hoàn tất Task 2 để có `zone_plan` chuẩn tư duy bố trí bên trong)*.
- Chạy lại ca test thực tế **Rừng Xanh — Mật Ong** qua Agent `visual_style.art_director` sau khi xong Task 1–5 để nghiệm thu chất lượng ảnh cuối.
