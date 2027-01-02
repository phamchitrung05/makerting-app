# PLAN (Update Late · Bản Hợp Nhất v2): Nâng cấp Tư duy Sắp xếp Bố cục Bên trong (`C01–C17`), Khóa Tỷ lệ Tổng quát & Đa Ảnh Cắt cho Agent

- **Ngày cập nhật:** 2027-01-02 *(Đã hợp nhất tư duy 3 lớp & Thư viện 17 bố cục `C01–C17` từ `AIStudio-Visual-Composition-Plan` vào kiến trúc `VisualStyle` hiện có)*
- **Module liên quan:** `Modules/VisualStyle` (chính), `Modules/Media` (Task 5 — mở rộng `media.generate_image`), `Modules/Core` (Contract một chiều cho Task 5)
- **Tài liệu liên quan:**
  - `docs/PLAN-visual-style-layout-skills-tools.md` *(4 giai đoạn đã hoàn tất & deploy VPS)*
  - `docs/guides/visual-style-architecture-flow.html` *(sơ đồ trực quan 3 tab)*

---

## A. Đã hoàn tất & đã deploy lên VPS (`malibuprint.cloud`)

1. **Commit `831b166` — Trọn bộ 4 giai đoạn nâng cấp VisualStyle (`107/107` tests tích hợp đạt trên `main`):**
   - **GĐ 1:** Sửa lỗi `VisualStyleMixLayerMerger::resolveBaseStyleSnapshot()` đọc đúng `VisualStyleVersion::dna_json`; bổ sung 4 trường tư duy bố cục (`focal_role`, `hierarchy`, `text_density`, `image_text_relation`) vào `config/dna_v2.php` và `config/ingredient_dna/layout_frame.php`.
   - **GĐ 2:** Tạo 2 Tool PHP 0-token (`visual_style.suggest_color_harmony` & `visual_style.search_ingredients`), đăng ký trong `RegisterAiStudio.php`, sửa `highlights()` đọc đúng trường companion (`camera.surface_texture`, `illustration.technique`, `ingredient_dna_json.fields.readability`).
   - **GĐ 3:** Nâng cấp `VisualExplorationPromptCompiler` + `VisualPromptSectionFormatter` biên dịch Prompt 5 khối cô đọng (~1.200–2.200 ký tự, tự quy đổi đúng `ratio` thập phân `0.70 → 70%`); nâng cấp `VisualExplorationReferenceImageCollector` (`collectWithRoles()`) & `VisualExplorationGenerationService` gắn vai trò 3 loại ảnh (`typography_style`, `layout_structure`, `style_texture`) và tự bỏ ảnh bố cục gốc khi lệch mạnh mật độ chữ.
   - **GĐ 4:** Tạo 2 Skill mới (`visual_style.color_harmony`, `visual_style.layout_and_composition`), nâng cấp `visual_style.print_2d_design` theo Prompt 5 khối, refactor `VisualStyleArtDirectorPreset` thành nhạc trưởng gọn gắn đủ **6 Tool + 4 Skill**.
2. **Commit `1271f63` — Sửa `VisualBriefColorReader` (`VERSION = 2`):**
   - Giữ nguyên cụm tên màu pha/sắc độ và mã HEX đúng sắc độ do LLM Fast tính thay vì ép về 27 mã cố định trong `brief_colors.php`; mở rộng regex `$shaded`.
   - Đã kiểm chứng live trên VPS: `"nền vàng kem ấm, chữ nâu đậm"` → `background: vàng kem ấm (#F6E3A1)`, `text: nâu đậm (#4A2C1A)` (`source: ai`, `fallback: false`).

---

## B. Nguyên tắc Thiết kế Hợp nhất: Giữ trọn Khung Vỏ + Nâng cấp Tư duy Ruột (`C01–C17`)

Qua buổi test thật (`#11` Kiểu chữ + `#25` Bố cục + `#31` Bảng màu) và đối chiếu trực tiếp mã nguồn (`VisualIngredientDnaBridge`, `VisualPromptSectionFormatter`, `LayoutAndCompositionSkill`), hệ thống cần tách bạch rõ **3 lớp tư duy không gian** mà **KHÔNG bỏ bất kỳ chi tiết khung vỏ nào đang có**:

| Lớp | Phạm vi trách nhiệm | Trường dữ liệu trong hệ thống |
| :--- | :--- | :--- |
| **1. Hình học & Khung vỏ** *(Không gian chứa & cái vỏ)* | Khổ giấy thật, khóa tỷ lệ vật lý trên canvas AI, dáng đường bế & đường viền bao ngoài. | • `print_profile` (`width_mm`, `height_mm`) + khóa tỷ lệ trong `FORMAT & PRINT`<br>• **GIỮ NGUYÊN 100% VỎ (`environment.*`):** `frame_style`, `corner_style`, `layout_split`, `frame_details`, `frame_ratio` |
| **2. Đối tượng & Thứ bậc** *(Bày những món gì?)* | Tải chữ thực tế, duy nhất 1 vai chính, thứ tự mắt đọc và độ chênh cỡ chữ. | • `customer_brief` (`EXACT TEXT`), `text_density`, `focal_role`, `hierarchy`<br>• Tỷ lệ cỡ chữ chuẩn: `chính : phụ : liên hệ ≈ 1 : 0.45 : 0.3` |
| **3. Cấu trúc Sắp xếp Ruột** *(Xếp bên trong vỏ ra sao?)* | **Thư viện 17 bố cục `C01–C17`** (`primary_pattern` toàn mẫu + `secondary_pattern` cụm chữ con) + `zone_plan` 4 ý chi tiết + tương tác hình–chữ. | • **BỔ SUNG (`composition.*`):** `primary_pattern` (`C01..C17`), `secondary_pattern` (`C01..C17`)<br>• **GIỮ TƯƠNG THÍCH CŨ:** `layout_mode`<br>• **NÂNG CẤP:** `zone_plan` (`max_chars = 500`, cấm lặp mô tả vỏ), `image_text_relation`, `negative_space` |

### Điểm mù đã phát hiện cần xử lý đồng bộ
1. **Ruột rời rạc & trần cắt 650 ký tự:** `zone_plan` hiện mới giới hạn `300` ký tự và dễ lặp lại mô tả vỏ `frame_details`. Ngoài ra `VisualPromptSectionFormatter::buildLayoutMapBlock()` đặt `zone_plan` ở cuối cùng và cắt cứng cả khối `LAYOUT MAP` ở `650` ký tự → nếu nâng `zone_plan` lên `500` ký tự mà không nới trần `LAYOUT MAP` (`~1.000` ký tự), nửa sau `zone_plan` sẽ bị cắt cụt trước khi tới model tạo ảnh.
2. **Đường bế tròn bị đánh đồng với bố cục:** `layout_mode` hiện mới có 6 giá trị thô (lẫn `badge` = nhãn tròn). Cần bộ **17 cấu trúc `C01–C17`** để phân biệt rạch ròi: cùng trên 1 đường bế tròn vẫn phân biệt được `C03` (xếp tầng), `C05` (tỏa tia), `C08` (1 cung chữ đơn), `C09` (nhiều vòng đồng tâm).
3. **Tem dài/ngang bị kéo phình sai tỷ lệ:** Tem `35×120mm` (`1:3.4`) bị vẽ lùn (`1:1.9`) trong khung `9:16` (`1:1.78`) vì thiếu phép so `printRatio` vs `canvasRatio`.
4. **Luồng Agent (`media.generate_image`) chưa gửi được đa ảnh cắt `crop_rect` kèm vai trò** như luồng Exploration.
5. **Thiếu "keo kết dính" khi phối không chọn Style gốc** (`render_mode = mixed` + chống đóng hộp 3 lớp viền rời rạc).

---

## C. Danh sách 7 Task Triển khai (Theo đúng thứ tự Task 1 → Task 7)

### Task 1 `[Vận hành VPS]` — Kích hoạt Preset & Skill mới trên DB VPS *(làm đầu tiên, 1 phút)*
- **Hiện trạng VPS:** `syncAll(false)` đã tạo 2 Skill mới (`visual_style.color_harmony`, `visual_style.layout_and_composition`), nhưng `visual_style.print_2d_design` và `visual_style.art_director` trên VPS vẫn đang giữ bản V1 cũ.
- **Việc làm:**
  - Vào **AI Agent Studio** trên `malibuprint.cloud` bấm **"Khôi phục mặc định"** cho Skill `visual_style.print_2d_design` và Agent `visual_style.art_director` (giữ nguyên `ai_provider_id` / `ai_model_id` đang cấu hình), HOẶC chạy lệnh sync ghi đè riêng 2 bản ghi này có bảo toàn provider/model.

---

### Task 2 `[Code Local — Ưu tiên cao nhất]` — Giữ nguyên Khung Vỏ, Bổ sung 17 Bố cục Ruột (`C01–C17`) & Đảo trọng tâm `zone_plan`
- **Mục tiêu:** Mọi mẫu trong ngăn `Bố cục & Khung` (`layout_frame`) khi giải mã sẽ giữ trọn 4 trường vỏ (`frame_style`, `corner_style`, `layout_split`, `frame_details` + `frame_ratio`), đồng thời bóc sâu được **mã cấu trúc ruột `C01–C17`** và **`zone_plan` 4 ý chi tiết**, trả đủ ra cho cả Agent tham khảo (`SearchVisualIngredientsTool`) lẫn bộ phối (`VisualStyleMixResolverService`).
- **Files dự kiến:**
  - `Modules/VisualStyle/config/composition_patterns.php` *(MỚI — danh mục chuẩn 17 mã `C01–C17`: 5 nền tảng `C01–C05` + 12 hiện đại `C06–C17`, gồm nhãn Việt, điều kiện chọn, mô tả không gian tiếng Anh cho model ảnh, cách thích ứng khi chật chỗ)*
  - `Modules/VisualStyle/config/dna_v2.php` *(bổ sung `primary_pattern`, `secondary_pattern` vào `extended_fields.composition`; giữ nguyên `layout_mode` cũ)*
  - `Modules/VisualStyle/config/ingredient_dna/layout_frame.php`
  - `Modules/VisualStyle/app/Services/Dna/VisualIngredientDnaSchemaService.php` *(hỗ trợ `max_chars` theo từng trường text — đặt riêng `zone_plan` = `500` ký tự thay vì cắt cứng `300`)*
  - `Modules/VisualStyle/app/Ai/Tools/SearchVisualIngredientsTool.php` *(bổ sung `primary_pattern`, `secondary_pattern` và tóm tắt `frame_style`/`zone_plan` vào `highlights()` của `layout_frame` để Agent nhìn thấy ngay khi tìm mẫu)*
  - `Modules/VisualStyle/tests/Feature/VisualLayoutFrameAndMotifDnaTest.php`
- **Việc làm:**
  1. Tạo `config/composition_patterns.php` khai báo 17 cấu trúc:
     - **5 nền tảng:** `C01` Trung tâm · `C02` Chia hai vùng · `C03` Xếp tầng · `C04` Đường chéo · `C05` Tỏa tâm.
     - **12 hiện đại:** `C06` Theo trục lệch (Axial) · `C07` Tam giác · `C08` Theo vòng cung đơn (Circular) · `C09` Đồng tâm nhiều vòng (Dilatational) · `C10` Lưới mô-đun · `C11` Lưới phân cấp · `C12` Chữ L · `C13` Ôm chữ U · `C14` Đường cong S · `C15` So le (Zigzag) · `C16` Chồng lớp (Layered) · `C17` Cụm tự do (Freeform clusters).
  2. Viết lại `analysis_focus` và `hint` của `layout_frame.php` để **tách bạch vỏ và ruột**:
     - Nhóm `frame_*` chỉ tả dáng vỏ & đường viền bao ngoài.
     - `primary_pattern` (mã chính toàn mẫu) + `secondary_pattern` (tùy chọn cho cụm chữ/nhóm con) chỉ gán khi có đủ bằng chứng hình học; phân biệt rõ `C03` (tầng) vs `C05` (tia) vs `C08` (1 cung chữ) vs `C09` (nhiều vòng đồng tâm) — đường bế tròn tự nó không quyết định mã bố cục.
     - **`zone_plan` chỉ mô tả cách sắp xếp các đối tượng BÊN TRONG khung** (2–3 câu ngắn, tối đa `500` ký tự, không ghi màu sắc/tên font/chữ thật trên mẫu), bắt buộc đủ **4 ý**:
       1. **Tỷ lệ chiếm chỗ (%)** của hình chính và từng cụm chữ trong vùng chứa.
       2. **Vị trí & hướng xếp chữ** của từng vai (`brand`, `product_name`, `slogan`, `info`): ngang thẳng, xếp dọc từng chữ, uốn cong sát viền, hay chia cột.
       3. **Chênh lệch cỡ chữ tương đối** giữa vai chính – phụ – thông tin liên hệ (vd chữ chính gấp 2–3 lần chữ phụ/SĐT).
       4. **Cách liên kết khối & vị trí khoảng thở** (nền phủ liền không kẻ viền đóng hộp, chi tiết tràn nhẹ qua ranh giới `overlapping`, chữ ôm contour, căn trục bằng khoảng thở).

---

### Task 3 `[Code Local]` — Dịch `C01–C17` sang Prompt, Nới trần `LAYOUT MAP` & Khóa Tỷ lệ Hình học Tổng quát
- **Mục tiêu:** Đảm bảo dữ liệu bố cục ruột mới (`C01–C17` + `zone_plan` 500 ký tự) đi **nguyên vẹn** sang model tạo ảnh và giữ đúng tỷ lệ hình học cho mọi khổ in siêu dọc/siêu ngang (không vá riêng 1 dáng tem).
- **Files dự kiến:**
  - `Modules/VisualStyle/app/Services/Exploration/VisualPromptSectionFormatter.php`
  - `Modules/VisualStyle/app/Services/Exploration/VisualExplorationPromptCompiler.php`
  - `Modules/VisualStyle/tests/Feature/VisualExplorationPromptAndRefRoleTest.php`
- **Việc làm:**
  1. Trong `VisualPromptSectionFormatter::buildLayoutMapBlock()`:
     - Tra `config('visualstyle.composition_patterns')` để dịch mã `primary_pattern` / `secondary_pattern` (vd `C12`, `C16`) sang **chỉ dẫn không gian tiếng Anh sắc nét** cho model vẽ ảnh.
     - Nới trần riêng cho khối `LAYOUT MAP` (từ `650` lên `~1.000` ký tự) để sau khi in các trường đầu vẫn giữ trọn `zone_plan` 500 ký tự mà không bị cắt `...`.
  2. Trong `VisualExplorationPromptCompiler::compile()`:
     - Tính `printRatio = width_mm / height_mm` và `canvasRatio` từ `aspectRatio` (vd `9:16` → `0.5625`).
     - Khi `max(printRatio / canvasRatio, canvasRatio / printRatio) > 1.25`: tự động chèn 1 chỉ dẫn tổng quát **ngay trong khối `FORMAT & PRINT`** (ưu tiên cao nhất & không tốn ngân sách `LAYOUT MAP`) yêu cầu giữ đúng tỷ lệ vật lý `W:H` ở trung tâm canvas, chừa lề trắng hai cạnh tương ứng (trái/phải nếu siêu dọc, trên/dưới nếu siêu ngang), cấm kéo dãn hay nén bóp cho đầy khung.
  3. Viết test kiểm chứng cho 3 trường hợp: khớp tỷ lệ (không chèn), siêu dọc (`35×120mm` trong `9:16`), siêu ngang (`200×30mm` trong `16:9`) và test `LAYOUT MAP` không cắt cụt `zone_plan` 500 ký tự.

---

### Task 4 `[Code Local]` — Nâng cấp `LayoutAndCompositionSkill` (Đính kèm Từ điển `C01–C17` trong `files()` + 3 Luật thực chiến)
- **Mục tiêu:** Trang bị cho Agent Thiết kế tư duy bố cục bài bản dựa trên **17 cấu trúc `C01–C17`** ngay trong Skill hiện có (không tạo Skill thứ hai gây trùng lặp).
- **Files dự kiến:**
  - `Modules/VisualStyle/app/Ai/Skills/LayoutAndCompositionSkill.php`
  - `Modules/VisualStyle/tests/Feature/VisualStyleAgentStructureTest.php`
- **Việc làm:**
  1. Đính kèm bảng tra cứu thực hành **17 cấu trúc `C01–C17`** (`composition-patterns.md` — tình huống chọn, quy tắc dựng, lỗi cần tránh & cách thích ứng khi dài chữ/thiếu chỗ) vào phương thức `files()` có sẵn của `StudioSkillContract`.
  2. Bổ sung vào `instructions()` quy tắc vận dụng `C01–C17`:
     - Chọn đúng 1 `primary_pattern` phù hợp số cụm đối tượng & tải chữ (chỉ thêm `secondary_pattern` khi tách nhóm rõ; không tự thêm nội dung cho đủ cấu trúc); khi lập Bộ đa phương án (`3–4` mẫu) trên cùng tài nguyên, ưu tiên chọn các mã `Cxx` khác hẳn hướng sắp xếp (VD: `C02` vs `C07` vs `C16`).
  3. Bổ sung 3 nguyên tắc thực chiến đúc rút từ test thật:
     - **Chống "đóng hộp rời rạc":** Tránh kẻ nhiều lớp viền cứng bao kín từng khối; ưu tiên nền màu phủ liền khối hoặc chi tiết tràn viền nhẹ (`C16` / `overlapping`) nối các vùng thành 1 thể thống nhất.
     - **Chênh lệch tỷ lệ cỡ chữ `chính : phụ : liên hệ ≈ 1 : 0.45 : 0.3`:** SĐT, địa chỉ, khẩu hiệu chạy vành phải nhỏ gọn và mảnh hơn chữ chính ít nhất 2–3 lần để không tranh vai `focal_role`.
     - **Ăn khớp hình học Chữ–Khung & Vai trò Style gốc:** Không ép chữ béo rộng ngang (`heavy/custom_lettering`) nằm ngang trong khung dọc hẹp (phải đổi hướng xếp hoặc đổi kiểu chữ gọn hơn); luôn ưu tiên có **1 Visual Style gốc (`style_id`)** (vd `render_mode = mixed` cho thực phẩm/nông sản) làm keo kết dính nét minh họa.

---

### Task 5 `[Code Local]` — Nâng cấp `media.generate_image` hỗ trợ Đa Ảnh Tham chiếu Đã cắt `crop_rect` & Vai trò
- **Mục tiêu:** Đưa sức mạnh ảnh tham chiếu của luồng Agent (`media.generate_image`) ngang bằng luồng Exploration — gửi được cùng lúc 1–3 ảnh cắt sạch theo vai trò (vd `#11` `[typography_style]` + `#25` `[layout_structure]`).
- **Ràng buộc kiến trúc (tuân thủ `AGENTS.md` §4):** `Modules/Media` ở tầng dưới không gọi ngược model của `Modules/VisualStyle`; dùng **Contract / Registry** ở `Core` hoặc `Media` để `VisualStyle` đăng ký resolver chuẩn hóa ảnh cắt theo `visual_reference_ids` (tái dùng `VisualExplorationReferenceImageCollector` / `VisualReferenceImageProcessor`, kiểm `allow_image_gen_ref = true`, chặn `revoked`, tự gắn dòng chỉ dẫn `Image 1 [typography_style]...`, `Image 2 [layout_structure]...` vào prompt).
- **Files dự kiến:**
  - Contract nhẹ ở `Modules/Core` hoặc `Modules/Media` + đăng ký ở `Modules/VisualStyle/app/Register/RegisterMedia.php`
  - `Modules/Media/app/Ai/Tools/GenerateDirectAiImageTool.php` *(giữ nguyên tương thích ngược `reference_media_id` cũ và tương thích `WorkflowCallableToolContract` form động của `AiWorkflow`)*
  - `Modules/VisualStyle/app/Ai/Presets/VisualStyleArtDirectorPreset.php` & `Modules/VisualStyle/app/Ai/Skills/PrintAnd2dDesignSkill.php` *(hướng dẫn truyền `visual_reference_ids`)*
  - Feature test đầy đủ trên cả `Media` và `VisualStyle` (+ kiểm tra `WorkflowCallableToolMetadataTest`).

---

### Task 6 `[Code Local]` — Tinh chỉnh `VisualBriefColorReader` (Không suy màu tránh từ tên vật thể/hoa quả)
- **File:** `Modules/VisualStyle/app/Services/Matching/VisualBriefColorReader.php` (+ test `VisualColorReaderTest`)
- **Vấn đề thực tế:** Cụm `"không vẽ ớt hay chanh"` bị LLM Fast tự suy ra `avoid: đỏ ớt (#DC2626), xanh chanh (#84CC16)` vì câu cấm hiện tại chỉ ghi *"Không suy màu từ tên sản phẩm hay thương hiệu"*.
- **Việc làm:** Cập nhật 1 câu trong `SYSTEM` thành *"Không suy màu chọn hay màu tránh từ tên sản phẩm, vật thể, hoa quả hay thương hiệu"* — chỉ đưa vào `avoid` khi khách nhắc rõ tên màu hoặc mã màu; tăng `VERSION = 3` để tự động xả cache cũ.

---

### Task 7 `[Vận hành VPS]` — Chuẩn hóa dữ liệu Kho Mẫu thật & Nghiệm thu trên VPS
- Sau khi deploy code Task 2–6 lên VPS (và hoàn tất đồng bộ Skill/Agent của Task 1):
  1. Chạy **Giải mã lại `#25`** để đối chiếu trực tiếp kết quả DNA mới (đủ Vỏ khung `frame_*` + mã ruột `C01–C17` + `zone_plan` 4 ý).
  2. Cắt sạch mẫu tem thương mại chuẩn (*Honey BEE* — bỏ `14cm/5cm/4P STORE/Zalo`) để nạp:
     - 1 hồ sơ **Visual Style gốc** nhóm `print_label` với `render_mode = mixed` *(khung/chữ 2D sắc nét + ảnh sản phẩm tả thực sáng trong)*.
     - 1 mẫu ngăn **`Bố cục & Khung` (`layout_frame`)** khuôn 2 đầu lục giác – dải nối trơn – tròn lớn *(giải mã theo bộ DNA mới)*.
  3. Chạy lại ca test thực tế **Rừng Xanh — Mật Ong** qua Agent `visual_style.art_director` để nghiệm thu chất lượng ảnh cuối.
