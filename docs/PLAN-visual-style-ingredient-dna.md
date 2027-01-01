# Kế hoạch: DNA riêng cho từng ngăn chất liệu

- **Ngày lập:** 30/12/2026
- **Trạng thái:** Task 0.1 và 1.1–1.5 đã xong và lên VPS ngày 31/12/2026. Mốc 1.6 được chủ dự án tạm chấp nhận. Task 2.1–2.4, 3.1–3.3, 4.1 và phần test, tài liệu của 4.2 đã xong ngày 01/01/2027, chưa lên VPS. Còn lại: sao lưu, đưa lên VPS và giải mã lại ảnh cũ (có phí, hỏi trước)
- **Module:** `Modules/VisualStyle`
- **Nối tiếp:** `PLAN-visual-style-ingredients.md`, `PLAN-visual-style-semantic-ingredients-and-taste-loop.md`
- **Quy chuẩn:** `AGENTS.md`, `docs/architecture/`

## 1. Vì sao làm

Mọi ngăn đang dùng chung khuôn 8 nhóm DNA của Visual Style. Hệ quả đã thấy:

1. **AI bị loãng.** Ảnh chữ #5 được giải mã đúng loại chữ và cảm xúc, nhưng sót ánh sáng tỏa, hình mái cổng ẩn trong chữ, đốm lửa và ngôi sao, vì AI phải điền cả ống kính, ánh sáng, minh họa.
2. **Ngăn Bố cục & Khung mất kiểu khung.** `frame_style`, `corner_style` nằm trong nhóm `environment`, còn khi tự ghép, ngăn này chỉ lấy `composition`.
3. **Khó đổi màu chủ đạo.** Màu gộp chung ngăn với chất liệu nền và không được ghép riêng.

## 2. Quyết định đã chốt

| # | Quyết định |
| :--- | :--- |
| Q1 | Mỗi ngăn rời có DNA riêng. `full_design` (Mẫu khách đã chốt) giữ 8 nhóm. |
| Q2 | Có **cầu nối** đổi DNA riêng sang 8 nhóm ngay lúc lưu kết quả giải mã. |
| Q3 | Tách "Chất liệu Nền & Màu" thành **Chất liệu nền** và **Bảng màu**. |
| Q4 | Thứ tự ưu tiên màu: khách yêu cầu → bảng màu đã chọn → màu gốc của chất liệu → màu của Style. |
| Q5 | Làm Kiểu chữ trước, thử với AI thật đạt rồi mới làm các ngăn còn lại. |

**Sáu ngăn sau khi xong**

| Ngăn | Mã | Ghép vào nhóm |
| :--- | :--- | :--- |
| Mẫu khách đã chốt | `full_design` | Cả 8 nhóm |
| Kiểu chữ | `typography` | `typography` |
| Bố cục & Khung | `layout_frame` | `composition` + `environment.{frame_style, corner_style, layout_split}` |
| Chất liệu nền | `background_texture` (giữ mã, đổi nhãn) | `environment` trừ 3 trường khung + các trường bề mặt của `camera` |
| Bảng màu | `color_palette` (mới) | `color_mood` |
| Họa tiết trang trí | `decoration_motif` | `decoration`; `illustration` chỉ khi người dùng chọn mượn thêm nét vẽ |

## 3. Thiết kế chung

```
Ảnh đã cắt ─► Agent giải mã theo ngăn ─► ingredient_dna_json  (DNA riêng, hiện trên giao diện)
                                             │
                                             └─ cầu nối ─► raw_dna_json (8 nhóm)
                                                             └─► tìm kiếm, chấm điểm, ghép, tạo Style: đọc như hiện tại
```

- **Lưu cả hai dạng.** `ingredient_dna_json` là bản gốc; `raw_dna_json` do cầu nối sinh ra. Nơi đang đọc `raw_dna_json` không phải đổi cách đọc.
- **Chất liệu chưa giải mã lại vẫn dùng được:** `ingredient_dna_json` rỗng thì dùng `raw_dna_json` như trước.
- **Cầu nối quyết định cả thứ không mang theo.** Màu nền của ảnh chữ không được đi vào `color_mood` của thiết kế.
- **Một agent mới** `visual_style.ingredient_analyzer` cho 5 ngăn rời. Hướng dẫn chung ngắn; phần riêng của ngăn và schema gửi theo từng lần gọi. Agent `visual_style.dna_analyzer` giữ cho ảnh thiết kế hoàn chỉnh.
- **Không thêm logic vào file sắp chạm 450 dòng:** `VisualStyleV2AnalyzerService` (440), `VisualIngredientAutoDescribeService` (444), `VisualIngredientScorer` (447), `VisualBriefSignalParser` (449), `VisualStyleEmbeddingTextBuilder` (435), `VisualExplorationMatrixBuilder` (420). Tạo class mới rồi gọi sang.

## 4. Danh sách task

Model: **N** = Neon (mặc định), **C** = Carbon (khó), **Cl** = Claude tự làm.

| Task | Nội dung | Model | Cần xong trước |
| :--- | :--- | :---: | :--- |
| **0.1** | Sửa lỗi màu cũ lọt vào prompt khi khách đổi màu | Cl | – |
| **1.1** | Khung DNA theo ngăn + danh mục DNA Kiểu chữ | N | – |
| **1.2** | Cột lưu DNA riêng + agent giải mã theo ngăn | N | 1.1 |
| **1.3** | Cầu nối + luật nhóm nào thuộc ngăn nào khi ghép | C | 1.1, 1.2 |
| **1.4** | Mô tả, thẻ và tìm kiếm dùng DNA riêng | N | 1.2, 1.3 |
| **1.5** | Giao diện xem DNA riêng của chất liệu | N | 1.2 |
| **1.6** | **Mốc duyệt:** đưa lên VPS, giải mã thật ảnh chữ | Cl + chủ dự án | 1.1–1.5 |
| **2.1** | Thêm ngăn Bảng màu, đổi nhãn Chất liệu nền | N | 1.6 |
| **2.2** | Tạo bảng màu từ ảnh, từ chất liệu có sẵn, từ mã màu nhập tay | N | 2.1 |
| **2.3** | Bộ ghép màu theo vai trò và cảnh báo khó đọc | C | 0.1, 2.1 |
| **2.4** | Phối nhiều mẫu, gu khách và ô "Mượn bảng màu" | N | 2.1, 2.3 |
| **3.1** | DNA riêng Chất liệu nền, gồm "đổi màu được không" | N | 1.6, 2.3 |
| **3.2** | DNA riêng Bố cục & Khung | N | 1.6 |
| **3.3** | DNA riêng Họa tiết trang trí | N | 1.6 |
| **4.1** | Lệnh giải mã lại hàng loạt có giới hạn chi phí | N | 3.1–3.3 |
| **4.2** | Test tổng hợp, tài liệu, đưa lên VPS | Cl | Tất cả |

Chạy song song được: 0.1 với 1.1; 1.4 với 1.5; 3.2 với 3.3. Các task cùng sửa một file (chủ yếu là file danh mục DNA và cầu nối) phải gộp lần lượt.

---

### Giai đoạn 0 — Sửa lỗi có sẵn

#### 0.1 Màu cũ lọt vào prompt
Đã chạy thử và xác nhận: khách yêu cầu `#1E88E5`, prompt vẫn có `color roles role: background; hex: #841A17`.

- **Nguyên nhân:** `VisualStyleMixLayerMerger::applyCustomerOverrides()` thay `palette_hex` và `background_color` nhưng giữ `color_roles` cũ. `VisualStyleMixGuard::enforcePrintProfile()` ở mức in 1 màu cũng giữ `color_roles`, và chỉ rút `palette_hex` khi có trên 2 màu.
- **Sửa:** khi khách đổi màu, bỏ các vai trò mang mã màu cũ. Khi in 1 màu, bảng màu còn đúng 1 màu mực và bỏ `color_roles`.
- **Đạt khi:** prompt cuối không còn mã màu cũ trong cả hai trường hợp; không đổi màu thì `color_roles` giữ nguyên.

### Giai đoạn 1 — Khung chung và Kiểu chữ

#### 1.1 Khung DNA theo ngăn + danh mục Kiểu chữ
- **Mới:** `config/ingredient_dna/typography.php` (mỗi ngăn một file, tự nạp vào `visualstyle.ingredient_dna.<ngăn>`; 4 ngăn sau thêm `color_palette.php`, `background_texture.php`, `layout_frame.php`, `decoration_motif.php`); `Services/Dna/VisualIngredientDnaSchemaService.php` với `catalog(category)`, `schema(category)`, `normalize(category, raw)`, `supports(category)`.
- **Dễ thêm trường về sau:** mỗi trường khai báo tại một chỗ gồm nhãn, giá trị, gợi ý cho AI và `maps_to` (trường nhận trong 8 nhóm). Schema, chuẩn hóa, cầu nối và giao diện đều đọc từ đây. Có test báo lỗi khi một trường quên khai báo `maps_to`.
- **Kiểu trường:** chọn 1, chọn nhiều, danh sách chữ, chữ tự do, mã màu, có/không. Giá trị ngoài danh sách bị loại, không làm hỏng cả kết quả.
- **DNA Kiểu chữ:**

| Trường | Ý nghĩa |
| :--- | :--- |
| `font_group`, `weight`, `letter_shape`, `case_style`, `letter_spacing`, `stroke_contrast`, `stroke_style` | Loại chữ và cấu trúc nét (dùng lại giá trị của `dna_v2.php`) |
| `decorative_strokes` | Nét trang trí nằm trong thân chữ |
| `pictorial_elements` | **Hình ẩn trong chữ**: gọi đúng tên vật, vị trí, chữ nào tạo thành |
| `attached_ornaments` | **Chi tiết đi kèm** không thuộc nét chữ: ngôi sao, đốm lửa, khói |
| `effect_types`, `effect_color`, `effect_intensity` | **Hiệu ứng**: tỏa sáng, bóng đổ, viền, chuyển màu, nổi khối, vân bề mặt |
| `line_arrangement`, `path_style`, `size_hierarchy` | Xếp dòng, **lồng nhau**, đường chữ, chữ nào to hơn |
| `diacritic_style`, `readability`, `lettering_mood` | Dấu tiếng Việt, độ dễ đọc, cảm xúc |

- Kèm: `style_summary`, `style_constraints`, `tag_suggestions`, `confidence`, `content_exclusions`.
- **Đạt khi:** schema chỉ chứa trường của Kiểu chữ, không có ống kính hay minh họa; dữ liệu sai kiểu, thiếu hoặc rỗng không gây lỗi.

#### 1.2 Lưu trữ và agent giải mã theo ngăn
- **Migration mới:** `visual_reference_analyses` thêm `ingredient_category` và `ingredient_dna_json`, cho phép rỗng, có `down()`.
- **Mới:** `Ai/Presets/VisualIngredientAnalyzerPreset.php` (đăng ký trong `RegisterAiStudio`); `Services/Dna/VisualIngredientDnaAnalyzerService.php`.
- **Sửa:** `VisualStyleV2AnalyzerService` chuyển ngăn đã có danh mục riêng sang service mới. Ngăn chưa có vẫn chạy cách cũ.
- **Hướng dẫn AI cho Kiểu chữ:**
  - Hiệu ứng khác màu sắc: kiểm tra riêng ánh sáng tỏa, bóng, viền; màu chữ trên nền không phải hiệu ứng.
  - Gọi tên vật thể mà nét chữ tạo thành, không ghi chung chung "đường cong trang trí".
  - Chữ dòng này lấn sang dòng kia thì là "lồng nhau", không phải "xếp chồng".
  - Chép đúng nguyên văn chữ trên ảnh vào `content_exclusions.sample_text`, không chép vào nơi khác.
- **Đổi ngăn sau khi đã giải mã:** kết quả của ngăn cũ không dùng được nữa, thẻ hiện "Cần giải mã lại".
- **Đạt khi:** mỗi ngăn gọi đúng agent và schema; AI trả rỗng thì báo lỗi rõ và giữ kết quả cũ; `design_type` của chất liệu rời là rỗng, không còn "Ảnh sản phẩm".

#### 1.3 Cầu nối và luật ghép
- **Mới:** `Services/Dna/VisualIngredientDnaBridge.php`
  - `toCanonical(category, ingredientDna)`: đổi sang 8 nhóm theo `maps_to` trong config.
  - `ownedFields(category)`: trường nào thuộc ngăn nào, theo bảng ở mục 2.
- **Sửa `config/dna_v2.php`:** thêm `pictorial_elements`, `attached_ornaments` vào nhóm `typography` để Style cũng học được. Ba trường hiệu ứng ghép thành câu trong `letter_effects`.
- **Sửa `VisualStyleMixLayerMerger::applyDesignatedDnaSources()`:**
  - Chất liệu chỉ đóng góp trường thuộc ngăn của nó. Thay luật riêng đang viết cứng cho `background_texture`.
  - Trường thuộc ngăn mà chất liệu không có thì **bỏ giá trị của Style nền**, tránh lẫn hai kiểu chữ.
  - Chọn một ảnh khung thì tự lấy cả 3 trường khung trong `environment`; ảnh nền không được ghi đè 3 trường này, dù chọn theo thứ tự nào.
  - Ảnh `full_design` vẫn lấy nguyên nhóm.
- **Đạt khi:** ghép chữ nền đỏ vào Style nền xanh thì nền vẫn xanh; ghép khung + nền không mất kiểu viền; công thức đã chốt trước đây không đổi khi mở lại.

#### 1.4 Mô tả, thẻ và tìm kiếm
- **Mới:** `Services/Ingredients/VisualIngredientDescriptionBuilder.php`, tách phần dựng câu khỏi `VisualIngredientAutoDescribeService`.
- **Mô tả:** ưu tiên hình ẩn, hiệu ứng, cảm xúc; vượt 600 ký tự thì bỏ nguyên ý cuối, không cắt giữa ý.
- **Tìm kiếm:** văn bản tạo vector và điểm từ khóa lấy cả các trường mới. Đổi nội dung thì vector tự làm mới.
- **Giữ nguyên:** mô tả và thẻ do người dùng tự sửa không bị ghi đè.
- **Đạt khi:** tìm "chữ có mái cổng, tỏa sáng" ra đúng mẫu; mô tả không cụt; không lộ chữ mẫu.

#### 1.5 Giao diện xem DNA riêng
- **Mới:** `components/dialogs/VisualIngredientDnaDialog.vue` dùng `AppDialogLayout`, mở từ thẻ trong kho.
- Hiện ảnh đã cắt, các mục DNA nhãn tiếng Việt, độ tin cậy, thời gian, nút giải mã lại. Mục rỗng thì ẩn.
- API trả danh mục nhãn và `ingredient_dna`; giao diện không tự chép danh sách trường.
- Bản này chỉ xem. Sửa tay từng mục để sau khi biết AI hay sai ở đâu.
- **Đạt khi:** chất liệu cũ chưa có DNA riêng vẫn mở được và gợi ý giải mã lại.

#### 1.6 Mốc duyệt
Đưa lên VPS (sao lưu trước, có migration). Chủ dự án giải mã lại ảnh #5 và 3–5 ảnh chữ khác kiểu: thư pháp, chữ tròn dễ thương, không chân hiện đại, chữ có bóng/viền.

**Đạt khi:** ảnh #5 có đủ hình mái cổng, ánh sáng tỏa, đốm lửa hoặc ngôi sao, xếp dòng lồng nhau; các ảnh khác không bị "bịa" hình ẩn hay hiệu ứng. Chưa đạt thì chỉnh hướng dẫn rồi thử lại, chưa làm giai đoạn 2.

### Giai đoạn 2 — Bảng màu

#### 2.1 Thêm ngăn
- `VisualIngredientCategory` thêm `ColorPalette = 'color_palette'`, vai trò `ColorOnly` (đã có sẵn). Nhãn `BackgroundTexture` thành "Chất liệu nền".
- Cập nhật nơi liệt kê ngăn: danh mục và bộ đếm trong `stores/visualIngredient.js`, trang Khám phá, `DesignIngredientQueryBuilder`, đoán ngăn theo tên board Pinterest, lệnh đồng bộ vector.
- Dữ liệu cũ giữ mã `background_texture`, không cần chuyển.
- **Đạt khi:** không còn nơi nào hiện "Chất liệu Nền & Màu"; lọc và đếm đúng 6 ngăn.

#### 2.2 Ba cách tạo bảng màu
- **Mới:** `Services/Ingredients/VisualColorPaletteService.php`, request, route, `components/dialogs/VisualColorPaletteDialog.vue`.
  1. **Từ ảnh tải lên:** Python đo màu, hệ thống gán vai trò.
  2. **"Lấy bảng màu" từ chất liệu có sẵn:** tạo chất liệu mới dùng chung ảnh và vùng cắt. Không bị luật chống trùng ảnh chặn, nhưng cùng một nguồn thì không tạo hai bảng màu giống hệt.
  3. **Nhập mã màu:** màu thương hiệu, hoặc bảng màu kiểu Color Hunt. Dán danh sách mã màu hay liên kết bảng màu Color Hunt (đọc mã màu ngay trong liên kết, không tải trang; cần thử với liên kết thật). Không cần ảnh, thẻ hiện các ô màu.
- **Gợi ý vai trò khi chỉ có mã màu:** sáng nhất làm nền, tương phản nhất với nền làm chữ, tươi nhất làm chủ đạo, còn lại là phụ/nhấn. Màu đo từ ảnh thì xét thêm diện tích: mảng lớn được ưu tiên làm chủ đạo, màu dưới 4% diện tích không làm chữ. Người dùng đổi vai trò bằng cách bấm vào ô màu.
- **DNA Bảng màu:** vai trò (chủ đạo, phụ, nhấn, nền, chữ), tỷ lệ, tương phản, nóng/lạnh, độ tươi, cảm xúc. Người dùng sửa được vai trò trước khi lưu.
- **Không gọi AI** ở cả 3 cách: nóng/lạnh, độ tươi, tương phản tính từ mã màu; cảm xúc do người dùng chọn.
- **Đạt khi:** mã màu sai định dạng bị từ chối; chất liệu không có ảnh không làm hỏng kho, hộp chọn và nút "Tương tự"; nguồn bị thu hồi thì không lấy được màu.

#### 2.3 Bộ ghép màu
- **Mở rộng** `Services/Mixing/VisualColorRoleResolver.php` (tạo ở task 0.1), là nơi duy nhất quyết định màu cuối cùng theo Q4.
- Đổi theo **vai trò**, không thay từng mã màu.
- Khách chỉ nêu 1 màu, ví dụ "đổi sang xanh": đó là màu chủ đạo; màu còn lại lấy từ bảng màu đã chọn. Khách nói "nền xanh": đó là màu nền.
- Kiểm tra tương phản chữ/nền: dưới 4,5:1 thì **cảnh báo**, không tự đổi màu của khách.
- Nhận tên màu có dấu đầy đủ hơn, hiểu vai trò ("nền trắng chữ đỏ"), phủ định ("bỏ màu vàng") và hỏi lại khi mơ hồ ("xanh").
- Chất liệu nền chỉ đóng góp **màu nền**; màu chữ và các màu còn lại vẫn theo bảng màu hoặc Style.
- Đọc câu của khách: **một cuộc gọi LLM qua `CoreAi`** (`Services/Matching/VisualBriefColorReader.php`), không tạo agent. Chỉ chạy khi nhân viên rời ô yêu cầu, bấm "Đọc lại" hoặc gửi form; AI lỗi thì dò từ khóa (`VisualColorPhraseParser`, danh mục `config/brief_colors.php`) và báo nhân viên.
- Kết quả hiện ở ô "Hệ thống hiểu" để nhân viên sửa, rồi gửi vào `overrides.color_intent`, dùng chung cho mọi phương án. Gửi rỗng nghĩa là đã xác nhận khách không yêu cầu màu; không gửi thì máy chủ tự dò từ khóa.
- Agent Art Director tự điền `color_intent`, không gọi thêm LLM.
- Khi đổi màu, tính lại nóng/lạnh và bỏ mô tả tông màu cũ của Style.
- Áp giới hạn số màu in sau cùng.
- **Đạt khi:** có test cho từng bậc ưu tiên và cho trường hợp thiếu vai trò; prompt không còn hai bộ màu mâu thuẫn.

#### 2.4 Phối nhiều mẫu và gu khách
- Thêm nhóm `color_mood` ↔ `color_palette` vào `VisualIngredientMatcherService`, `VisualExplorationMatrixBuilder`, `CustomerVisualTasteService`, form phối (ô "Mượn Bảng màu") và hộp chốt mẫu.
- Khách đã yêu cầu màu cụ thể thì các phương án **không** thử bảng màu khác.
- Chất liệu nền cũ có sẵn màu không bị xem là bảng màu.
- **Đạt khi:** phương án có thể chỉ khác nhau ở màu; ghép "mẫu B, màu mẫu A" đúng; gói phương án và hồ sơ gu cũ vẫn mở được.

### Giai đoạn 3 — Ba ngăn còn lại

Mỗi task thêm danh mục, hướng dẫn AI, luật cầu nối và test cho một ngăn. Không sửa khung chung.

#### 3.1 Chất liệu nền
- **DNA:** loại bề mặt, độ nhám, hoa văn chìm, chuyển màu, sáng/tối, lặp liền mạch, vùng trống đặt chữ, `recolorable`.
- **`recolorable = không`** (gỗ, kraft): giữ màu nền gốc, chỉ đổi màu chữ và họa tiết. Khách yêu cầu rõ màu nền thì vẫn theo khách, kèm cảnh báo.
- **Đạt khi:** nền kraft + bảng màu xanh cho nền kraft, chữ xanh.

#### 3.2 Bố cục & Khung
- **DNA:** kiểu khung, góc, viền, chia vùng, vị trí tiêu đề/hình/thông tin, khoảng trống, đối xứng, tỷ lệ khung.
- **Đạt khi:** kiểu khung, góc và chia vùng đi trọn vào thiết kế; kích thước in của khách không bị ảnh mẫu ghi đè.

#### 3.3 Họa tiết trang trí
- **DNA:** chủ đề, kỹ thuật vẽ, độ dày nét, cách tô, mật độ, cách lặp, vị trí nên đặt.
- `decoration` lấy chủ đề, mật độ, vị trí; `illustration` lấy kỹ thuật và nét.
- **Đạt khi:** họa tiết khách cấm không quay lại; Style có nhân vật minh họa không bị họa tiết hoa lá đổi kiểu vẽ khi người dùng chỉ mượn `decoration`.

### Giai đoạn 4 — Hoàn thiện

#### 4.1 Giải mã lại hàng loạt
- Lệnh `visual-style:reanalyze-ingredients` có `--category`, `--limit`, `--dry-run`. Mặc định chỉ liệt kê số ảnh, không gọi AI.
- Chạy qua Job, bỏ qua ảnh đã có DNA riêng còn hiệu lực. **Hỏi chủ dự án trước khi chạy thật** vì tốn phí AI.

#### 4.2 Kết thúc
- Test từ đầu đến cuối: giải mã 5 ngăn → phối → chốt → sửa màu lần sau.
- Cập nhật `docs/guides/visual-styles-guide.html`, `docs/modules/10-visual-style.md`, `docs/BAN-GIAO.md`.
- Chạy thêm test `OmniInbox`, `AiAgentStudio`, `Settings` vì các module này có dùng `VisualStyle`.
- Chạy toàn bộ test module, ESLint, build, sao lưu và đưa lên VPS.

### Giai đoạn 5 — Hai màu chính và 9 kiểu phối màu

Chủ dự án duyệt ngày 01/01/2027. Không gọi AI, không migration. Màu chính 1 và 2 dùng vai trò `primary` và `secondary`; nền và chữ dùng `background`, `text`; 4 màu còn lại là `accent`.

#### 5.1 Lọc màu rác và quy tắc màu khách tránh
- Bỏ màu chiếm dưới 1% diện tích khi đo bảng màu từ ảnh (`visualstyle.palette.min_area_ratio`).
- Khách tránh màu trùng nền, chủ đạo, chữ hoặc màu chiếm từ 10% trở lên (`visualstyle.palette.avoid_area_ratio`): bỏ cả bảng. Trùng màu phụ trợ nhỏ: giữ bảng, bỏ riêng màu đó, xếp sau bảng không dính.
- Bảng đã chọn kiểu phối: chỉ bỏ cả bảng khi trùng một trong hai màu chính.

#### 5.2 Bộ tính vòng màu
- Tính theo OKLCH bằng PHP, không gọi Python. Chọn hai màu chính theo độ rực và diện tích.
- 9 kiểu: liền kề, đơn sắc, bộ ba, đối lập, đối lập lệch, đối lập lệch kép, hình vuông, phức hợp, sắc độ.
- Nhận diện kiểu gần nhất từ góc lệch hai màu chính, lọc màu quá giống nhau, chữ trên nền đạt tương phản từ 4,5.

#### 5.3 API và lưu kiểu phối
- API trả "Màu gốc" và 9 kiểu cho một bảng. Lưu kiểu đã chọn cùng bảng màu gốc để quay lại được.

#### 5.4 Giao diện
- Ô chọn kiểu phối có ô màu nhỏ, đổi được hai màu chính, khung xem thử đổi theo ngay.

#### 5.5 Phối mẫu
- Khi lấy bảng màu từ kho chỉ dùng hai màu chính, nền, chữ và 1 màu nhấn đầu tiên không bị khách tránh.

**Để đợt sau:** nút "Nhờ AI chọn" và skill vòng màu cho Art Director.

## 5. Rủi ro

| Rủi ro | Cách giảm |
| :--- | :--- |
| AI "bịa" hình ẩn khi chữ đơn giản | Hướng dẫn để trống khi không thấy rõ; ảnh chữ đơn giản nằm trong bộ thử ở 1.6 |
| Đổi luật ghép làm khác các thiết kế cũ | Công thức đã chốt giữ nguyên bản đã lưu; test so sánh trước và sau |
| Model ảnh không vẽ được đúng hình ẩn dù DNA đúng | Chưa kiểm chứng. Thử tạo ảnh thật sau 1.6 rồi mới kết luận |
| Màu đo từ ảnh lệch do ánh sáng hoặc nén ảnh | Cho sửa vai trò và mã màu trước khi lưu |
| Chi phí giải mã lại | Không bắt buộc; lệnh hàng loạt mặc định chỉ xem trước |

## 6. Ngoài phạm vi

- Đổi phần Pinterest (đang tạm dừng, kế hoạch riêng).
- Sửa tay từng mục DNA của chất liệu.
- Tự nhận biết ảnh nên vào ngăn nào.
