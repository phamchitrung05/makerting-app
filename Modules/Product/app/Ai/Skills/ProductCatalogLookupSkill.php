<?php

namespace Modules\Product\Ai\Skills;

use Modules\Core\Contracts\HasSkillDependenciesContract;
use Modules\Core\Contracts\StudioSkillContract;
use Modules\Core\DTOs\SkillDependencySetDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Skill `product.catalog_lookup` — Quy trình tra cứu,
 * đối chiếu biến thể, đọc mốc giá và xác minh điều kiện bán sản phẩm
 * qua nguồn dữ liệu `product` (`studio.query_data`).
 * =====================================================================
 *
 * Đăng ký vào `AiAgentStudio` qua `Modules\Product\Register\RegisterAiStudio`.
 * Khai báo tường minh phụ thuộc bắt buộc (`studio.query_data` + resource
 * `product` quyền `query`) để `SkillReadinessResolver` tự cảnh báo nếu
 * Agent gắn skill nhưng quên mở nguồn dữ liệu `product`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - code()         : trả mã 'product.catalog_lookup'.
 * - module()       : trả slug module 'product'.
 * - name()         : trả tên hiển thị tiếng Việt.
 * - description()  : trả mô tả ngắn chức năng skill.
 * - instructions() : trả hướng dẫn Markdown quy trình 5 bước tra cứu.
 * - files()        : nạp tài liệu tham chiếu `references/query-matching-guide.md`.
 * - dependencies() : khai báo Tool `studio.query_data` + Resource `product`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Không.
 * - OUTPUT: Metadata, Markdown instructions, reference files và Dependency DTO.
 * =====================================================================
 */
class ProductCatalogLookupSkill implements StudioSkillContract, HasSkillDependenciesContract
{
    public const CODE = 'product.catalog_lookup';

    /** Danh sách tài liệu tham chiếu phụ trợ theo thứ tự cố định. */
    private const RESOURCE_FILES = [
        'references/query-matching-guide.md',
    ];

    /**
     * CHỨC NĂNG: Trả về mã định danh duy nhất của skill tra cứu sản phẩm.
     * INPUT: không. OUTPUT: string ('product.catalog_lookup').
     */
    public function code(): string
    {
        return self::CODE;
    }

    /**
     * CHỨC NĂNG: Trả về tên module sở hữu skill.
     * INPUT: không. OUTPUT: string ('product').
     */
    public function module(): string
    {
        return 'product';
    }

    /**
     * CHỨC NĂNG: Trả về tên hiển thị tiếng Việt của skill.
     * INPUT: không. OUTPUT: string.
     */
    public function name(): string
    {
        return 'Tra cứu & Khớp Sản phẩm Chuẩn xác';
    }

    /**
     * CHỨC NĂNG: Trả về mô tả ngắn gọn về mục đích của skill.
     * INPUT: không. OUTPUT: string.
     */
    public function description(): string
    {
        return 'Hướng dẫn tách từ khóa tra cứu `product`, khớp đúng sản phẩm cha & biến thể (kích thước, dung tích, miệng ly, chất liệu), đọc `price_tiers`/MOQ/`consultation_notes` và chống bịa giá.';
    }

    /**
     * CHỨC NĂNG: Trả về tài liệu hướng dẫn Markdown tiêm vào context của AI Agent.
     * INPUT: không. OUTPUT: string.
     */
    public function instructions(): string
    {
        return <<<'MARKDOWN'
# Kỹ năng Tra cứu & Khớp Sản phẩm Chuẩn xác (Product Catalog Lookup)

Áp dụng **BẮT BUỘC** mỗi khi khách hàng hoặc chủ shop hỏi giá, hỏi quy cách, chốt đơn, nhắc tên/kích thước/số lượng sản phẩm, hoặc cần xác định đúng mã SKU & biến thể trong kho.

## 1. Cách gọi `studio.query_data` chuẩn xác (Không ném nguyên câu dài)
- **KHÔNG** truyền nguyên câu hội thoại dài (vd: `"anh này chốt 500 tem 6cm tròn"`) vào `keyword`.
- Luôn rút gọn về **1–2 từ khóa lõi** (nhóm hàng, mã SKU hoặc thông số chính: `"combo 500"`, `"decal"`, `"LYPP 650"`, `"ly giấy"`, `"nắp 95"`, `"voucher"`).
- **BẮT BUỘC** truyền kèm:
  - `entity`: `"product"`
  - `includes`: `["variants"]` (để lấy đầy đủ biến thể, SKU và `price_tiers` của từng biến thể)
  - `fields`: `["id", "name", "sku", "price", "price_tiers", "unit", "min_order_qty", "short_description", "description", "consultation_notes", "specifications", "has_variants"]`
  - `limit`: `10` (tăng lên `15–20` nếu duyệt cả nhóm hàng).

## 2. Chiến lược Fallback 2 lượt (Không vội kết luận "không có hàng")
- **Lượt 1 (hẹp):** tìm bằng mã SKU / nhóm cụ thể nhất (vd: `"combo 500"`, `"LYPP 650"`, `"THE-C300"`, `"DC-A3"`).
- **Lượt 2 (nới rộng):** nếu lượt 1 trả về rỗng hoặc chưa thấy đúng biến thể, gọi lại với từ khóa gốc ngắn hơn (`"tem"`, `"decal"`, `"ly"`, `"nắp"`, `"thẻ"`) và tự duyệt toàn bộ danh sách `variants` trả về.
- Khi cần bảng tiền tố SKU chuẩn (`LYG`, `LYP`, `LYPP`, `NAP`, `CB`, `DC`, `THE`), quy đổi `oz ↔ ml` và quy tắc chọn Combo vs Decal theo tờ: gọi `LoadSkill` với `name: "product.catalog_lookup"` và `path: "references/query-matching-guide.md"`.

## 3. Quy tắc Khớp Đúng Sản phẩm Cha & Biến thể
Khớp tuần tự theo **4 tầng ưu tiên** (phải khớp đồng thời các thông số khách nêu):
1. **Nhóm hàng & hình thức bán:** phân biệt rõ **Combo trọn gói** (`CB-TEM-500` / `CB-TEM-1000` cho tem tròn/vuông đúng 500 hoặc 1000 cái) với **Decal tính theo tờ A3** (`DC-A3` cho số lượng lẻ hoặc hình dáng/kích thước khác); phân biệt **Ly giấy** (`LYG`) – **Ly PET** (`LYP`) – **Ly PP** (`LYPP`) – **Nắp ly** (`NAP`).
2. **Số lượng / Combo:** khách báo `"500 tem"` → khớp `CB-TEM-500` (KHÔNG khớp nhầm sang `CB-TEM-1000`).
3. **Kích thước / Dung tích:** quy đổi linh hoạt cách khách gọi (`"6cm tròn"` ↔ `6x6cm`, `"12oz"` ↔ `~360ml`, `"16oz"` ↔ `~500ml`, `"24oz"` ↔ `700ml`).
4. **Thuộc tính phân biệt:** đường kính miệng (`M80`/`M90`/`M93`/`M95`/`M106`/`M117`/`M120`), độ dày (`thường`/`dày`/`đáy bầu`/`mờ`), hãng (`UKP`/`Đông Phương`), **màu in & chất liệu tem/decal**:
   - **Màu in tem (`In màu` vs `Trắng đen`):**
     - **In màu (mặc định):** Khi khách gọi chung `"tem"`, `"tem màu"`, `"tem in màu"`, `"tem logo"`, hoặc đã gửi ảnh mẫu có màu → hiểu là **in màu** (áp dụng cho cả `CB-TEM-500`, `CB-TEM-1000` và `DC-A3`), **KHÔNG cần hỏi lại** màu in.
     - **Trắng đen (`in đen`, `trắng đen`, tem phụ/tem mã vạch/tem thành phần):** chỉ hỏi làm rõ khi ngữ cảnh thật sự mơ hồ (khách không gửi mẫu và có khả năng làm tem phụ trắng đen). Nếu khách chốt in trắng đen mà DB không có bảng giá riêng khác giá in màu → tuân thủ nguyên tắc không bịa giá (báo đúng bảng giá nếu giống, hoặc nhờ nhân viên xác nhận nếu giá khác).
   - **Chất liệu tem (đọc từ tên & hậu tố SKU biến thể):**
     - **`-NHUA` (Decal nhựa sữa chống nước):** mặc định cho **tem in màu**, tem dán ly/chai đồ lạnh, đồ ăn, mỹ phẩm khi khách không chỉ định chất liệu khác.
     - **`-TRONG` (Decal nhựa trong suốt):** chọn khi khách yêu cầu `"decal trong"`, `"tem trong suốt"`.
     - **`-GIAY` (Decal giấy):** chọn khi khách yêu cầu `"decal giấy"`, dán hộp khô/bao bì khô không tiếp xúc nước.
   - **Tránh nhầm sản phẩm đặc thù:** **`TEM GIỎ QUÀ`** (`5×20cm`, `7×35cm`) **CHỈ** dùng khi khách nêu rõ tem giỏ quà hoặc đúng kích thước `5x20` / `7x35`; tuyệt đối không chọn nhầm cho tem nhãn/tem logo thông thường.
- **Tuyệt đối không** mặc định lấy biến thể `is_default = true` nếu khách đã nêu kích thước/chất liệu khác.

## 4. Đọc Giá, Bậc giá (`price_tiers`), MOQ & Ghi chú Tư vấn
- **Kiểm tra `price` vs `price_tiers`:** nếu biến thể có `price_tiers` (hoặc `price = 0`), đơn giá nằm ở bậc `min_qty <= số_lượng <= max_qty` (`max_qty = null` nghĩa là từ `min_qty` trở lên).
- **Kiểm tra `unit` và `min_order_qty` (MOQ):** báo rõ đơn vị tính (`cái`, `tờ`, hay trọn gói `combo 500/1000 tem`) và số lượng đặt tối thiểu (vd: ly thường từ 1.000 cái, thẻ giấy từ 100 cái).
- **Đọc kỹ `consultation_notes` và `description`:** tuân thủ tuyệt đối lưu ý nghiệp vụ của chủ shop (vd: sản phẩm không bán lẻ, lưu ý nắp đi kèm, không ép màng được với ly PET, quy định chờ nhân viên làm giá).
- **Chống bịa giá tuyệt đối:** nếu kích thước/số lượng khách hỏi không có trong danh sách biến thể hoặc vượt ngoài `price_tiers`, **KHÔNG tự tính/nội suy giá** — trả lời lịch sự rằng shop sẽ kiểm tra và báo giá chính xác sau (và gọi `omni_inbox.escalate_to_staff` nếu đang có tool này).

## 4.5. Tính số con/tờ & Báo giá Tem tính theo tờ A3 (`imposition.calculate_and_quote`)
- Khi khách đặt **tem nhãn tính theo tờ A3 (`DC-A3`)** (số lượng lẻ không thuộc combo 500/1000 tem tròn/vuông, kích thước đặc thù, hoặc **đơn nhiều mẫu/nhiều vị cùng kích thước khác số lượng** như đơn Cơm Nắm) và Agent có tool `imposition.calculate_and_quote`:
  1. **Gọi NGAY `imposition.calculate_and_quote`** với `shape`, `width_mm`, `height_mm`, `material` (`NHUA`/`GIAY`/`TRONG`...) và `quantity` (1 mẫu) hoặc `items_json` (nhiều mẫu — hệ thống mặc định tách riêng số tờ từng mẫu `ceil(SL_i / N)` và cộng tổng số tờ để áp đúng bậc giá sỉ `DC-A3`).
  2. **KHÔNG tự nhẩm số con/tờ** bằng đầu để tránh lệch giữa báo giá và file in thực tế.
  3. Trình bày ngắn gọn cho khách: số con/tờ tối ưu, bảng chia tờ từng mẫu (nếu nhiều vị), tổng số tờ, đơn giá/tờ và tổng thành tiền.
  4. Khi khách chốt đơn → lấy thẳng `draft_order_hint` (`product_id`, `product_variant_id`, `quantity = total_sheets`) để gọi tiếp `order.upsert_draft_from_chat` và `order.render_quote_image`.

## 5. Xử lý khi Kết quả còn Mơ hồ
- Nếu sau khi đối chiếu vẫn còn **≥ 2 sản phẩm/biến thể sát nhau** (vd: *PP 650ml thường vs dày*, *hãng UKP vs Đông Phương*, *Decal nhựa chống nước vs Decal giấy*), hỏi khách đúng **1 câu làm rõ ngắn gọn** kèm tên & giá chênh lệch để khách chốt nhanh, không tự chọn thay khách.
MARKDOWN;
    }

    /**
     * CHỨC NĂNG: Đọc các tài liệu Markdown phụ trợ của Skill thành map `path => content`.
     * INPUT: không. OUTPUT: array<string, string>. SIDE EFFECT: đọc file nội bộ module.
     */
    public function files(): array
    {
        $baseDir = dirname(__DIR__, 3) . '/resources/ai/skills/product_catalog_lookup';
        $files = [];

        foreach (self::RESOURCE_FILES as $relativePath) {
            $fullPath = $baseDir . '/' . $relativePath;
            if (! is_file($fullPath)) {
                continue;
            }

            $content = file_get_contents($fullPath);
            if ($content !== false) {
                $files[$relativePath] = $content;
            }
        }

        return $files;
    }

    /**
     * CHỨC NĂNG: Khai báo phụ thuộc bắt buộc Tool `studio.query_data` và Resource `product`.
     * INPUT: không. OUTPUT: SkillDependencySetDto.
     */
    public function dependencies(): SkillDependencySetDto
    {
        return new SkillDependencySetDto(
            requiredTools: [
                'studio.query_data',
            ],
            resources: [
                ['resource' => 'product', 'operation' => 'query', 'required' => true],
            ],
        );
    }
}
