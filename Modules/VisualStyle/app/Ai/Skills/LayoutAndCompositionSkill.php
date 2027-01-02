<?php

namespace Modules\VisualStyle\Ai\Skills;

use Modules\Core\Contracts\HasSkillDependenciesContract;
use Modules\Core\Contracts\StudioSkillContract;
use Modules\Core\DTOs\SkillDependencySetDto;
use Modules\VisualStyle\Ai\Tools\ProposeVisualExplorationPackTool;
use Modules\VisualStyle\Ai\Tools\ResolveVisualStyleMixTool;
use Modules\VisualStyle\Ai\Tools\SearchVisualIngredientsTool;
use Modules\VisualStyle\Ai\Tools\SearchVisualStyleTool;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hướng dẫn bố cục 4 bước theo tải chữ, vận dụng 17 cấu trúc
 * ruột C01–C17, ghép 5 ngăn chất liệu và chọn đa ảnh tham chiếu cắt sạch.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - code(), module(), name(), description(): định danh và điều kiện nạp Skill.
 * - instructions(): tư duy bố cục 4 bước, quy tắc C01–C17, 3 luật thực chiến và ma trận ảnh.
 * - files(): trả tài liệu đính kèm `composition-patterns.md` (17 cấu trúc C01–C17).
 * - compositionPatternsReference(): bảng tra cứu thực hành C01–C17 và lưu ý bế tròn.
 * - dependencies(): khai báo công cụ tìm chất liệu và chốt bản phối.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Không có.
 * - OUTPUT: Metadata, hướng dẫn Markdown, file tham chiếu C01–C17 và phụ thuộc; không ghi dữ liệu.
 * =====================================================================
 */
class LayoutAndCompositionSkill implements StudioSkillContract, HasSkillDependenciesContract
{
    public const CODE = 'visual_style.layout_and_composition';

    /** CHỨC NĂNG: Định danh Skill. INPUT: Không. OUTPUT: Mã duy nhất. */
    public function code(): string
    {
        return self::CODE;
    }

    /** CHỨC NĂNG: Xác định module. INPUT: Không. OUTPUT: Mã module sở hữu. */
    public function module(): string
    {
        return 'visualstyle';
    }

    /** CHỨC NĂNG: Hiển thị Skill. INPUT: Không. OUTPUT: Tên tiếng Việt. */
    public function name(): string
    {
        return 'Tư duy Bố cục 4 Bước & Ghép 5 Ngăn Chất liệu';
    }

    /** CHỨC NĂNG: Chỉ dẫn lúc nạp Skill. INPUT: Không. OUTPUT: Mô tả cho LoadSkill. */
    public function description(): string
    {
        return 'Nạp khi cần sắp xếp nhiều dòng chữ/thông tin, chọn cấu trúc ruột C01–C17 theo tải chữ, ghép lẻ 5 ngăn typography, layout_frame, background_texture, color_palette, decoration_motif hoặc quyết định gửi đa ảnh tham chiếu. Hướng dẫn bố cục 4 bước, 3 luật thực chiến và tiết chế điểm nhấn.';
    }

    /** CHỨC NĂNG: Hướng dẫn tổ chức bố cục. INPUT: Không. OUTPUT: Cẩm nang Markdown. */
    public function instructions(): string
    {
        return <<<'MARKDOWN'
# Tư duy Bố cục 4 Bước, 17 Cấu trúc Ruột (`C01–C17`) & Ghép 5 Ngăn Chất liệu

## 1. Tách bạch Khung vỏ và Cấu trúc sắp xếp ruột (`C01–C17`)
- Khổ in (`width_mm × height_mm`), tỷ lệ canvas hay dáng bế tròn/lục giác (`frame_style`, `frame_ratio`) chỉ là **khung vỏ chứa**. Bố cục ruột là cách sắp đặt đối tượng, gom cụm và dẫn mắt bên trong vỏ đó.
- Tra tài liệu đính kèm `composition-patterns.md` để chọn đúng 1 `primary_pattern` (`C01`–`C17`) khớp số cụm đối tượng và `text_density`. Chỉ thêm `secondary_pattern` cho cụm chữ/vùng con khi tách lớp rõ; không tự bịa thêm nội dung cho đủ cấu trúc.
- Đường bế tròn tự nó không phải bố cục: bên trong vỏ tròn phải phân biệt rõ `C03` (xếp tầng), `C05` (tỏa tia từ tâm), `C08` (1 câu ngắn trên cung đơn ôm hình) và `C09` (nhiều vành đồng tâm).
- Khi lập Bộ đa phương án (`3–4` mẫu) trên cùng tài nguyên, ưu tiên gán các mã `Cxx` khác hẳn hướng tổ chức không gian (vd `C02` chia hai vùng vs `C07` tam giác vs `C16` chồng lớp).

## 2. Quy trình tư duy bố cục 4 bước bắt buộc
### Bước 1 — Đếm tải chữ (`text_density`)
- Đọc đủ nội dung khách muốn in: `minimal` = 1–2 dòng ngắn; `moderate` = 3–4 khối thông tin; `dense` = nhiều dòng thành phần/địa chỉ/SĐT.
- Phân loại theo lượng chữ thật, không chỉ số khối: bốn dòng dài dày đặc vẫn có thể là `dense`.
- Tìm bằng `visual_style.search_ingredients` với `query_text`, `categories_json=["layout_frame"]` và đúng `text_density`; dùng `limit` để giới hạn ứng viên, `avoid_colors_json` khi có màu cấm.

### Bước 2 — Chọn duy nhất 1 vai chính (`focal_role`)
- Chọn một trong `product_name`, `brand`, `hero_artwork`, `slogan` chiếm trọng tâm lớn nhất theo mục tiêu khách.
- Cấm để mọi khối chữ/hình đều to ngang nhau; các vai còn lại phải hỗ trợ vai chính.

### Bước 3 — Gom cụm Proximity, thứ bậc 1–2–3, `primary_pattern` và quan hệ hình–chữ
- Gom nội dung liên quan thành 2–3 cụm rõ ràng: nhận diện/sản phẩm, mô tả, liên hệ; gần trong cụm và xa giữa các cụm.
- Ghi `hierarchy` từ lớn → trung → nhỏ (vd `product_name > hero_artwork > brand > hotline`), kèm `primary_pattern` (`C01`–`C17`) và `secondary_pattern` (nếu có).
- Chọn đúng một `image_text_relation`: `separate_zones` (vùng riêng), `framed_badge` (huy hiệu), `curved_around` (chữ ôm hình), `overlapping_frame` (chồng khung), `text_over_clean_area` (chữ trên vùng sạch).
- Với chữ dày, ưu tiên vùng riêng hoặc vùng nền sạch; không đặt thông tin nhỏ trên vân/hình rối.

### Bước 4 — Khóa khoảng thở (`negative_space`), `zone_plan` 4 ý và safe-zone bế/cắt
- Chừa khoảng trống quanh chữ chính để đọc nhanh từ xa; giảm họa tiết trước khi thu nhỏ chữ quan trọng.
- Giữ lề an toàn 2–3mm cho tem bế/nhãn cắt theo `print_profile`; không đặt chữ/logo vào vùng bế/cắt hoặc bleed.
- Ghi đủ `primary_pattern`, `focal_role`, `hierarchy`, `text_density`, `image_text_relation`, `negative_space` và kế hoạch chia vùng vào `LAYOUT MAP` để điều khiển thiết kế mới.

## 3. Ba nguyên tắc thực chiến bắt buộc (chống rạc bố cục)
1. **Chống "đóng hộp rời rạc":** Tránh kẻ nhiều lớp khung viền cứng bao kín từng khối riêng lẻ; ưu tiên nền màu phủ liền khối hoặc chi tiết tràn nhẹ qua ranh giới (`C16` / `overlapping_frame`) để nối các vùng thành một chỉnh thể thống nhất.
2. **Tỷ lệ cỡ chữ `chính : phụ : liên hệ ≈ 1 : 0.45 : 0.3`:** SĐT, địa chỉ, khối lượng hay câu khẩu hiệu chạy vành phải nhỏ gọn và mảnh hơn chữ chính ít nhất 2–3 lần để không tranh chấp với `focal_role`.
3. **Ăn khớp hình học Chữ–Khung & Keo kết dính từ Style gốc:** Không ép kiểu chữ béo rộng ngang (`heavy` / `custom_lettering`) nằm ngang trong khung dọc hẹp (phải đổi hướng xếp hoặc chọn chữ gọn hơn); luôn ưu tiên chọn 1 Visual Style gốc (`style_id`, vd `render_mode = mixed` cho tem thực phẩm/nông sản) làm keo kết dính nét vẽ trước khi ghép ngăn chất liệu lẻ.

## 4. Luật tiết chế khi ghép 5 ngăn qua `visual_style.search_ingredients`
- Năm ngăn: `typography`, `layout_frame`, `background_texture`, `color_palette`, `decoration_motif`; chỉ tìm ngăn cần dùng.
- Chỉ lấy `dna_source_token` (`"ref:{id}"`) tool trả về, đưa vào đúng `recommended_dna_section` trong `dna_sources_json` của `visual_style.resolve_mix`; không tự bịa ID hoặc dùng tên ngăn thay khóa DNA.
- Đối chiếu ánh xạ: typography → typography; layout_frame → composition; background_texture → environment; color_palette → color_mood; decoration_motif → decoration.
- Trong một thiết kế chỉ chọn **1–2 ngăn làm điểm nhấn**. Chữ vẽ cầu kỳ thì nền phải tĩnh; nền kraft/vân mạnh thì họa tiết phải thưa hoặc bỏ.
- Bảng màu tối đa 5 màu; khi cần giữ/phối màu thương hiệu, nạp `visual_style.color_harmony`. Kiểm tra `allow_image_gen` trước khi gửi ảnh tham chiếu.

## 5. Ma trận ảnh tham chiếu thông minh (`visual_reference_ids`)
| Nhu cầu | Quyết định |
| --- | --- |
| Học chất nét vẽ/vân nền (`style_texture`) | Gửi ảnh cắt sạch khi `allow_image_gen = true`; nói rõ chỉ học nét/vân, không sao chép đối tượng hay chữ cũ. |
| Học dáng chữ nghệ thuật (`typography_style`) | Gửi ảnh cắt sạch khi `allow_image_gen = true`; chỉ học phong cách chữ, thay toàn bộ nội dung bằng chữ khách đã chốt. |
| Học khung & cân bằng vùng (`layout_structure`) | Chỉ gửi khi mật độ chữ tương đồng; ưu tiên truyền qua `visual_reference_ids` để hệ thống tự cắt `crop_rect` và gắn vai trò. |
| Tải chữ thay đổi mạnh, ví dụ mẫu `minimal` nhưng brief mới có 4 dòng dài `dense` | **KHÔNG dùng ảnh mẫu bố cục gốc**; để `LAYOUT MAP` bằng chữ kiểm soát hoàn toàn bố cục mới. |
| `allow_image_gen = false` hoặc chưa xác minh quyền | Không gửi ảnh; chỉ dùng DNA được phép và mô tả bằng chữ. |
- Truyền tối đa 1–3 ID hợp lệ từ `allowed_reference_ids` vào `visual_reference_ids` của `media.generate_image`; không gửi mẫu bố cục gốc khi tải chữ lệch mạnh.
MARKDOWN;
    }

    /** CHỨC NĂNG: Đính kèm bảng tra cứu 17 cấu trúc ruột C01–C17. INPUT: Không. OUTPUT: Map tên file => nội dung Markdown. */
    public function files(): array
    {
        return [
            'composition-patterns.md' => $this->compositionPatternsReference(),
        ];
    }

    /** CHỨC NĂNG: Cung cấp cẩm nang thực hành 17 cấu trúc C01–C17 và lưu ý bế tròn. INPUT: Không. OUTPUT: Chuỗi Markdown. */
    private function compositionPatternsReference(): string
    {
        return <<<'MARKDOWN'
# Từ điển Thực hành 17 Cấu trúc Sắp xếp Ruột (`C01–C17`)

> **Lưu ý quan trọng về Đường bế tròn / Khung vỏ:**
> Dáng đường bế tròn, bầu dục hay lục giác thuộc lớp **Vỏ khung** (`frame_style`, `frame_ratio`), KHÔNG tự động quyết định mã bố cục ruột. Cùng trên một tem tròn phải phân biệt rõ:
> - `C03` (Xếp tầng): các dòng chữ và hình xếp thành tầng ngang từ trên xuống giữa lòng tròn.
> - `C05` (Tỏa tâm): họa tiết hoặc tia sáng thực sự phóng ra từ một tâm chung.
> - `C08` (Theo vòng cung đơn): đúng 1 tiêu đề ngắn uốn theo một cung đơn ôm sát đường viền hình trung tâm.
> - `C09` (Đồng tâm nhiều vòng): từ 2 vành thông tin/họa tiết trở lên nằm trên các bán kính đồng tâm quanh biểu tượng giữa.

## Nhóm A — 5 Cấu trúc Nền tảng (`C01–C05`)
- **`C01` · Trung tâm (`Central focal`):**
  - *Khi chọn:* `minimal` / `moderate`; 1 chủ thể hoặc tên món lớn neo giữa tâm, thông tin phụ gọn cân hai bên/trên–dưới.
  - *Quy tắc dựng:* Dành 45–55% diện tích vùng giữa cho cụm tâm điểm; giữ khoảng thở đều quanh tâm.
  - *Thích ứng & tránh lỗi:* Chữ dài thì ngắt 2 dòng gọn ở tâm và thu nhỏ nhóm phụ; tránh dàn đều mọi cụm to bằng nhau.
- **`C02` · Chia hai vùng (`Split two-zone`):**
  - *Khi chọn:* `moderate` / `dense`; cần tách hẳn vùng minh họa/sản phẩm và vùng thông tin (trái–phải cho tem ngang, trên–dưới cho tem dọc).
  - *Quy tắc dựng:* Chia tỷ lệ bất đối xứng `55/45` hoặc `60/40` ưu tiên vùng chứa `focal_role`; nối hai vùng bằng nền liền hoặc 1 chi tiết giao nhẹ.
  - *Thích ứng & tránh lỗi:* Chữ nhiều thì nới vùng chữ lên 60%; tránh đóng 2 khung viền dày tách rời cứng nhắc.
- **`C03` · Xếp tầng (`Stacked tiers`):**
  - *Khi chọn:* `moderate` / `dense` trên khung dọc hoặc nhãn lọ; 3–4 tầng thông tin đọc tuần tự từ trên xuống (`brand → product_name → hero_artwork → info`).
  - *Quy tắc dựng:* Phân tầng bằng chênh lệch cỡ chữ `1 : 0.45 : 0.3` và khoảng trắng giữa tầng thay vì kẻ quá nhiều vạch ngăn.
  - *Thích ứng & tránh lỗi:* Co chiều cao tầng phụ khi chữ dài; tránh dùng chữ béo rộng ngang làm nghẹt chiều ngang khung dọc.
- **`C04` · Đường chéo (`Diagonal flow`):**
  - *Khi chọn:* `minimal` / `moderate`; tem đồ uống, ăn vặt trẻ trung cần động năng nối góc trên–trái với dưới–phải (hoặc ngược lại).
  - *Quy tắc dựng:* Đặt 2 điểm neo chính trên trục chéo; SĐT và thông tin nhỏ vẫn phải đặt ngang thẳng dễ đọc.
  - *Thích ứng & tránh lỗi:* Giảm góc nghiêng khi khung hẹp; cấm xoay nghiêng cả đoạn địa chỉ/thành phần dài.
- **`C05` · Tỏa tâm (`Radial rays`):**
  - *Khi chọn:* `minimal` / `moderate`; chủ thể/tên món ở tâm có tia sáng, lá hoặc họa tiết bung tỏa ra ngoài tăng cảm giác tươi mới.
  - *Quy tắc dựng:* Tia tỏa làm nền dẫn mắt về tâm, vùng đặt chữ chính ở tâm phải có nền sạch độ tương phản cao.
  - *Thích ứng & tránh lỗi:* Giãn thưa tia khi chữ dài; không xoay chữ tỏa tròn nhiều hướng gây khó đọc.

## Nhóm B — 12 Cấu trúc Hiện đại (`C06–C17`)
- **`C06` · Theo trục lệch (`Off-center axial`):**
  - *Khi chọn:* `moderate` / `dense`; bao bì tối giản/hiện đại có trục dọc lệch trái (1/3 khung) neo logo một bên, tên món và mô tả bám bên kia trục.
  - *Quy tắc dựng:* Mọi dòng chữ bám thẳng một mép trục dọc sạch sẽ; chừa khoảng thở rộng ở biên đối diện.
  - *Thích ứng & tránh lỗi:* Dịch trục sang 25% chiều rộng khi tên sản phẩm dài.
- **`C07` · Tam giác (`Triangular anchor`):**
  - *Khi chọn:* `minimal` / `moderate`; có đúng 3 cụm thông tin (1 đỉnh chính ở trên/giữa và 2 cụm phụ cân hai góc đáy như khối lượng + SĐT).
  - *Quy tắc dựng:* Đỉnh tam giác giữ `focal_role` lớn nhất, hai góc đáy nhỏ gọn ngang vai (`~0.3×` chữ chính).
  - *Thích ứng & tránh lỗi:* Không cố nhồi cụm thứ 4–5 phá vỡ thế chân kiềng.
- **`C08` · Theo vòng cung đơn (`Single arc`):**
  - *Khi chọn:* `minimal` / `moderate`; 1 dòng tên thương hiệu hoặc khẩu hiệu ngắn (2–5 từ) uốn cong ôm sát đỉnh hoặc đáy hình minh họa chính.
  - *Quy tắc dựng:* Chỉ uốn cong 1 dòng ngắn; tên sản phẩm chính và SĐT còn lại đặt ngang thẳng để đọc nhanh.
  - *Thích ứng & tránh lỗi:* Mở rộng bán kính cung khi chữ hơi dài; cấm uốn cong câu dài nhiều dấu tiếng Việt phức tạp.
- **`C09` · Đồng tâm nhiều vòng (`Concentric rings`):**
  - *Khi chọn:* `moderate`; con dấu/huy hiệu cổ điển, đặc sản truyền thống có biểu tượng ở tâm và các dải chữ/hoa văn chạy quanh nhiều bán kính.
  - *Quy tắc dựng:* Giữ khoảng hở rõ giữa các vành bán kính; cỡ chữ vành ngoài đồng đều, không chạm sát mép bế.
  - *Thích ứng & tránh lỗi:* Bỏ bớt hoa văn ngăn cách vành khi chữ dài để chữ không dính nhau.
- **`C10` · Lưới mô-đun (`Modular grid`):**
  - *Khi chọn:* `dense`; menu, bảng vị, nhãn thông tin nhiều chỉ số ngang vai lặp lại theo ô đều đặn.
  - *Quy tắc dựng:* Giữ đồng nhất vị trí hình – tên – giá/thông số trong mọi ô; phân tách ô bằng khoảng trắng sạch thay vì lưới viền dày.
  - *Thích ứng & tránh lỗi:* Giảm số cột, tăng chiều cao hàng khi tên món dài.
- **`C11` · Lưới phân cấp (`Hierarchical grid`):**
  - *Khi chọn:* `moderate` / `dense`; tem nông sản/hộp quà có 1 ô lớn (`2×2`) cho sản phẩm chủ đạo + các ô nhỏ xếp gọn thông số xuất xứ, trọng lượng, liên hệ.
  - *Quy tắc dựng:* Ô chính chiếm 55–65% diện tích; các ô phụ căn thẳng biên với ô chính tạo khối gọn gàng.
  - *Thích ứng & tránh lỗi:* Gộp hai ô nhỏ thành một dải ngang khi địa chỉ dài.
- **`C12` · Chữ L (`L-shaped frame`):**
  - *Khi chọn:* `moderate`; chữ/thương hiệu bám dọc một cạnh bên và dải chân tạo khung chữ L, nhường khoảng mở lớn bên trong cho ảnh/minh họa sản phẩm.
  - *Quy tắc dựng:* Cạnh đứng chứa thương hiệu hoặc điểm nhấn ngắn, dải đáy chứa tên món/liên hệ; vùng hình mở thoáng không bị chữ đè.
  - *Thích ứng & tránh lỗi:* Nới chiều cao dải đáy khi chữ nhiều; kiểm tra kỹ hướng đọc ở cạnh dọc.
- **`C13` · Ôm chữ U (`U-shaped cradle`):**
  - *Khi chọn:* `minimal` / `moderate`; họa tiết hoa lá/nông sản ôm nhẹ trái – đáy – phải như chiếc nôi chữ U, để trống vùng trên–giữa sáng thoáng cho tiêu đề.
  - *Quy tắc dựng:* Họa tiết dày ở đáy và thu mảnh dần khi lên hai cạnh bên; vùng chữ trên–giữa sạch hoàn toàn.
  - *Thích ứng & tránh lỗi:* Hạ thấp hai nhánh chữ U khi tiêu đề và mô tả cần nhiều dòng.
- **`C14` · Đường cong S (`S-curve flow`):**
  - *Khi chọn:* `moderate`; tem chai cao, hộp trà/mật ong thanh lịch có từ 3 điểm neo so le dẫn mắt mềm mại theo nhịp chữ S.
  - *Quy tắc dựng:* Xen kẽ cụm chữ và nhánh minh họa dọc đường dẫn chữ S; giữ từng dòng chữ nằm ngang dễ đọc.
  - *Thích ứng & tránh lỗi:* Giảm độ uốn khi khung quá hẹp để không làm chữ dạt sát mép cắt.
- **`C15` · So le (`Zigzag alternating`):**
  - *Khi chọn:* `moderate` / `dense`; menu ngắn hoặc tờ giới thiệu 2–3 điểm nổi bật đổi vế hình–chữ qua từng hàng.
  - *Quy tắc dựng:* Giữ khoảng cách hàng rõ ràng và trục căn lề nhất quán ở mỗi vế.
  - *Thích ứng & tránh lỗi:* Thu gọn hình phụ khi đoạn mô tả của hàng đó dài.
- **`C16` · Chồng lớp (`Layered depth`):**
  - *Khi chọn:* `minimal` / `moderate`; thiết kế thương mại hiện đại kết nối lớp nền, chữ lớn đậm và một phần quả/lá/sản phẩm tiền cảnh giao nhẹ qua ranh giới vùng.
  - *Quy tắc dựng:* Chỉ cho tiền cảnh chạm nhẹ góc/mép khung hoặc chân chữ trang trí; **tuyệt đối không che khuất dấu tiếng Việt hay số điện thoại**.
  - *Thích ứng & tránh lỗi:* Giảm mức chồng lớp ngay khi chuyển sang `dense` nhiều chữ nhỏ.
- **`C17` · Cụm tự do (`Freeform clusters`):**
  - *Khi chọn:* `minimal` / `moderate`; sticker trẻ trung, đồ ăn vặt thủ công có cụm tên món + hình chính làm mỏ neo và 2–3 cụm tag/nhãn nhỏ vệ tinh xung quanh.
  - *Quy tắc dựng:* Cụm chính phải áp đảo kích thước (`≥ 50%`), các cụm vệ tinh nhỏ có khoảng thở rộng tách biệt, không rơi vãi sát mép bế.
  - *Thích ứng & tránh lỗi:* Gom cụm vệ tinh về một dải chân gọn khi khách bổ sung thêm dòng liên hệ dài.
MARKDOWN;
    }

    /** CHỨC NĂNG: Khai báo phụ thuộc. INPUT: Không. OUTPUT: Bộ công cụ cần và tùy chọn. */
    public function dependencies(): SkillDependencySetDto
    {
        return new SkillDependencySetDto(
            requiredTools: [
                SearchVisualIngredientsTool::KEY,
                ResolveVisualStyleMixTool::KEY,
            ],
            optionalTools: [
                SearchVisualStyleTool::KEY,
                ProposeVisualExplorationPackTool::KEY,
            ],
        );
    }
}
