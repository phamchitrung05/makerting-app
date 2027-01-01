# VisualStyle — Giải mã ảnh và phối mẫu thiết kế

## Vai trò và phụ thuộc

`Modules/VisualStyle` thuộc tầng 2 (giải mã DNA và sản xuất sáng tạo).
Module tách phong cách khỏi nội dung của từng đơn. Nhân viên có thể phối lại chữ, khung, nền, họa tiết và màu, rồi chốt mẫu theo khách.

- `Core` cung cấp `PythonEngineClientContract` để đo ảnh. `Media` quản lý ảnh nguồn và ảnh tạo ra.
- `AiAgentStudio` chạy agent. `CoreAi` cung cấp cổng đọc ý màu, tạo ảnh và tạo vector. `TaskCenter` theo dõi tác vụ nền.
- `Identity` đăng ký quyền, `Settings` quản lý cấu hình Pinterest, `Taxonomy` quản lý danh mục và thẻ.

## Cây thư mục

```text
Modules/VisualStyle/
├── app/                         Chứa nghiệp vụ của module.
│   ├── Adapters/                Chuyển trạng thái tác vụ cho TaskCenter.
│   ├── Ai/                      Khai báo agent, kỹ năng, công cụ và thực thể truy vấn.
│   ├── Console/Commands/        Khai báo lệnh Artisan.
│   ├── Drivers/Pinterest/       Giao tiếp với Pinterest.
│   ├── DTOs/                    Đóng gói đầu vào và kết quả xử lý.
│   ├── Enums/                   Định nghĩa ngăn, vai trò, trạng thái và chiến lược phối.
│   ├── Http/                    Kiểm tra yêu cầu, điều phối và trả dữ liệu API.
│   ├── Jobs/                    Chạy giải mã, tạo ảnh và đồng bộ nền.
│   ├── Models/                  Ánh xạ bảng và quan hệ dữ liệu.
│   ├── Providers/               Nạp dịch vụ, lệnh và route.
│   ├── Register/                Đăng ký tích hợp với các module khác.
│   ├── Services/                Quản lý Style, ảnh tham chiếu, bản nháp và phiên bản.
│   │   ├── Benchmark/           Đánh giá kết quả trên bộ mẫu thử.
│   │   ├── Dna/                 Giải mã, chuẩn hóa và trình bày DNA.
│   │   ├── Embedding/           Lọc nội dung và lập chỉ mục vector.
│   │   ├── Exploration/         Lập bộ phương án, tạo ảnh, chốt và nhớ gu.
│   │   ├── Feedback/            Ghi nhận phản hồi về kết quả tìm kiếm.
│   │   ├── Governance/          Quản lý tự chọn Style và đề xuất biến thể.
│   │   ├── Imaging/             Cắt ảnh, đo tương phản và gán vai trò màu.
│   │   ├── Ingredients/         Nạp và quản lý chất liệu, bảng màu và Pin.
│   │   ├── Matching/            Đọc yêu cầu và xếp hạng Style, chất liệu.
│   │   └── Mixing/              Ghép DNA và áp ràng buộc của bản in.
│   ├── Settings/                Quản lý thiết lập tích hợp.
│   └── Support/                 Chuẩn bị dữ liệu cho công cụ AI.
├── config/                      Định nghĩa DNA chung và giới hạn vận hành.
│   └── ingredient_dna/          Định nghĩa DNA riêng theo ngăn.
├── database/                    Chứa migration, dữ liệu mẫu và thiết lập.
├── resources/                   Chứa bộ mẫu đánh giá và giao diện.
│   └── js/                      Chứa trang Vue, thành phần, store và dịch vụ API.
├── routes/                      Khai báo các đường dẫn HTTP.
└── tests/                       Kiểm tra nghiệp vụ và tích hợp.
```

## Dữ liệu chính

| Bảng | Vai trò | Cột đáng chú ý |
| --- | --- | --- |
| `visual_styles` | Hồ sơ Style và bản nháp | `design_type`, `dna_json`, `draft_dna_json`, `field_locks_json`, `active_version_number` |
| `visual_style_shots` | Biến thể góc chụp theo Style | `visual_style_id`, `code`, `composition_override_json`, `camera_override_json` |
| `visual_references` | Ảnh và chất liệu trong kho | `media_asset_id`, `ingredient_category`, `usage_scope`, `allow_image_gen_ref`, `crop_rect_json`, `revision`, `search_description`, `indexed_at` |
| `visual_style_references` | Liên kết ảnh với Style | `visual_reference_id`, `visual_style_id`, `role`, `allowed_traits_json`, `review_state` |
| `visual_reference_analyses` | Kết quả từng lần giải mã | `reference_revision`, `ingredient_category`, `ingredient_dna_json`, `raw_dna_json`, `content_exclusions_json`, `is_stale` |
| `visual_style_versions` | Bản đã phát hành | `visual_style_id`, `version_number`, `dna_json`, `subject_rules_json`, `source_reference_ids_json` |
| `visual_style_embeddings` | Chỉ mục tìm theo nghĩa | `entity_type`, `entity_id`, `profile_key`, `content_hash`, `vector_blob` |
| `visual_matches` | Kết quả tìm và phản hồi | `case_id`, `decision`, `candidates_json`, `feedback_reason` |
| `visual_style_mixes` | Công thức theo ca và lần sửa | `case_id`, `brief_version`, `dna_sources_json`, `overrides_json`, `print_profile_json`, `resolved_dna_json`, `locked_by_user` |
| `visual_style_agent_policies` | Điều kiện tự chọn | `agent_code`, `auto_select_enabled`, `min_top1_score`, `min_score_gap` |
| `visual_style_variant_proposals` | Đề xuất biến thể | `base_style_id`, `distinct_case_count`, `proposed_dna_diff_json`, `status` |
| `visual_pinterest_connections` | Kết nối Pinterest | `status`, `connected_by`, `last_synced_at` |
| `visual_pinterest_boards` | Ánh xạ bảng Pinterest vào kho | `connection_id`, `mapped_category`, `default_role`, `last_sync_cursor` |
| `visual_exploration_packs` | Bộ phương án của một ca | `case_id`, `customer_id`, `strategy`, `selected_variant_id`, `locked_case_mix_id` |
| `visual_exploration_variants` | Công thức và ảnh mỗi phương án | `pack_id`, `slot_code`, `branch_case_id`, `angle_key`, `visual_style_mix_id`, `media_asset_id` |
| `visual_customer_taste_profiles` | Gu đã chốt của từng khách | `customer_id`, `preferred_style_ids_json`, `preferred_ingredient_ids_json`, `preferred_palette_hex_json`, `selection_count` |

## DNA chung và DNA riêng

`config/config.php` khai báo tám nhóm V2 trong `dna_sections_v2`.

- `composition` mô tả bố cục. `camera` mô tả cách thể hiện, máy ảnh và bề mặt.
- `lighting` mô tả ánh sáng. `environment` mô tả nền và khung.
- `color_mood` mô tả bảng màu và sắc thái. `typography` mô tả chữ.
- `illustration` mô tả nét vẽ và tạo hình. `decoration` mô tả họa tiết.

`VisualStyleDnaAdapter` chuyển dữ liệu V1 năm nhóm sang V2.
`section_states` ghi trạng thái từng nhóm. `subject_rules` và `content_exclusions` nằm ngoài tám nhóm.

Kho có sáu ngăn. `full_design` dùng DNA chung. Năm ngăn còn lại có tệp riêng dưới `config/ingredient_dna/`.
`ingredient_dna_json` giữ đặc điểm riêng. `VisualIngredientDnaBridge::toCanonical()` đọc `maps_to` để tạo tám nhóm trong `raw_dna_json`.
Trường có `maps_to = null` chỉ nằm trong DNA riêng. Ví dụ, `frame_ratio` mô tả dáng khung mẫu, không đặt khổ in.

| Ngăn và tệp cấu hình | Nhóm hoặc trường được thay khi phối |
| --- | --- |
| Mẫu khách đã chốt (`full_design`) | Vai trò `overall` có thể học cả tám nhóm. Luồng nạp mẫu đã chốt đặt `allow_image_gen_ref = false`. |
| Kiểu chữ (`typography.php`) | Toàn bộ `typography`. |
| Bố cục & Khung (`layout_frame.php`) | Toàn bộ `composition`. Khung đi kèm ở `environment` gồm `frame_style`, `corner_style`, `layout_split`, `frame_details`. |
| Chất liệu nền (`background_texture.php`) | `environment` trừ bốn trường khung. Chọn nền có DNA riêng hợp lệ kéo theo `camera.surface_texture` và `camera.texture_intensity` nếu chưa chỉ định nguồn `camera`. Chỉ định trực tiếp `camera` còn cho phép `render_mode` và `detail_level`. |
| Bảng màu (`color_palette.php`) | `color_mood`. Bộ ghép giải quyết từng vai trò màu. |
| Họa tiết trang trí (`decoration_motif.php`) | `decoration`. Khi chỉ định nguồn `illustration`, DNA riêng chỉ thay `technique`, `stroke_width`, `stroke_variation`, `fill_style`, `detail_level`. |

Bảng mô tả nguồn đúng ngăn. `CONTRIBUTION_RULES` giới hạn trường khi có quy tắc cho cặp ngăn và nhóm.
Nếu thiếu quy tắc, `applyTraits()` ghép trực tiếp. Không dùng hàm này để kiểm tra quyền.
`VisualStyleMixLegacyIllustration` xử lý riêng họa tiết cũ chưa có DNA riêng và giữ `stylization`, `head_body_ratio` của Style.

### Thêm DNA cho một ngăn

1. Nếu thêm mã ngăn, cập nhật `VisualIngredientCategory`, nhãn, vai trò mặc định và nhóm học trong `VisualReferenceRole`.
2. Tạo `config/ingredient_dna/<mã_ngăn>.php`. Khai báo `schema_version`, `label`, `analysis_focus` và `fields`. Gán `type`, `maps_to` cho từng trường.
3. `VisualIngredientDnaSchemaService` nhận ngăn có `fields`. Với `analysis_mode = measured`, phải nối thêm luồng đo riêng trước khi gọi Vision.
4. Khai báo `CONTRIBUTION_RULES` và cập nhật `companionFields()` nếu có trường đi kèm. Kiểm tra cả lúc chốt ghép.
5. Nếu cần tự gợi ý, cập nhật `VisualIngredientMatcherService`, `VisualExplorationMatrixBuilder`, `VisualExplorationRanks` và `CustomerVisualTasteService`. Bổ sung lựa chọn trên giao diện.
6. Viết test cho dữ liệu đúng, trường bị loại, kết quả cũ, ảnh đổi ngăn hoặc đổi vùng cắt và nguồn đã thu hồi.

## Giải mã và phát hành

1. `POST /styles/analyze` xếp `AnalyzeVisualStyleJob`. Job dùng V2 khi phiên bản là `2.0` hoặc có loại thiết kế. Nhánh V1 vẫn còn.
2. Giải mã ảnh tham chiếu dùng `AnalyzeVisualReferenceJob`. `VisualStyleAnalyzerService` tách Bảng màu sang `VisualColorPaletteService::remeasure()` trước khi gọi Vision.
3. Với ảnh thường, `VisualStyleV2AnalyzerService` đo ảnh bằng Python và chuẩn bị vùng cắt. Agent `visual_style.dna_analyzer` đọc ảnh tổng thể. Agent `visual_style.ingredient_analyzer` đọc riêng chữ, khung, nền hoặc họa tiết qua `VisualDnaVisionRunner`.
4. Bảng màu từ ảnh hoặc chất liệu dùng `VisualColorPaletteMeasurer` và Python. Mã màu và liên kết Color Hunt được phân tích tại chỗ. Bước đo màu không gọi AI. Màu chiếm dưới 1% diện tích ảnh bị bỏ (`visualstyle.palette.min_area_ratio`).
5. `Services/Harmony/` tính 9 kiểu phối (`VisualColorHarmony`) theo OKLCH từ hai màu chính, bằng PHP. Kiểu đã chọn lưu ở `ingredient_dna_json.fields.harmony`, màu gốc ở `diagnostics_json.palette_source_colors`. Đo lại màu đưa bảng về màu gốc.
6. Nếu `revision` đổi trong lúc giải mã, hệ thống đánh dấu kết quả `is_stale`. Ảnh cũ còn hiệu lực vẫn dùng được qua DNA chung. Giải mã lại bằng Vision có phí.
7. `VisualStyleAggregationService` tổng hợp ảnh đã duyệt theo quyền học và khóa trường vào `draft_dna_json`. `VisualStyleVersionService` phát hành hoặc khôi phục phiên bản và cập nhật `visual_styles.dna_json`.

## Phối một mẫu

1. **Style.** `VisualStyleMixResolverService` lấy DNA nền qua `VisualStyleMixLayerMerger` và chuẩn hóa V2.
2. **Chất liệu.** `dna_sources` chỉ định nguồn cho từng nhóm, ví dụ `{"composition":"ref:12"}`. Ảnh thu hồi bị loại. Ảnh có `allow_image_gen_ref = false` có thể góp DNA nhưng không được đính kèm khi tạo ảnh.
3. **Yêu cầu khách.** Áp lời dặn và `overrides`. `VisualStyleMixGuard` áp giới hạn mực và khổ in. Dịch vụ kiểm tra độ tương phản và cảnh báo khi cần soát chữ. In một màu tắt chuyển sắc.
4. Bộ phối tạo `prompt_payload`. Khi lưu, hệ thống phân biệt công thức theo `case_id`, `brief_version`. Sửa chi tiết nhỏ trên cùng ca có thể dùng lại bố cục đã chốt.

> Điểm cần kiểm tra khi phối phiên bản cũ. `resolveBaseStyleSnapshot()` đọc `dna_snapshot_json`, trong khi migration và luồng phát hành dùng `dna_json`. Nếu không có giá trị đó, bộ phối giữ DNA hiện tại của Style.

### Màu và họa tiết

- `VisualBriefColorReader` đọc màu muốn dùng (`roles`), màu cần tránh (`avoid`) và câu hỏi (`questions`). Khi tắt AI hoặc gặp lỗi đọc, hệ thống dùng từ khóa. `VisualBriefSignalParser` ưu tiên `overrides.color_intent` do nhân viên gửi.
- Năm vai trò là nền (`background`), chữ (`text`), chủ đạo (`primary`), phụ (`secondary`) và nhấn (`accent`). `VisualStyleMixColorLayer` ghép màu nền từ `environment`, rồi bảng màu, ý khách và cuối cùng là `overrides.color_mood`.
- `VisualBackgroundMaterialRule` giữ màu nền đo được khi DNA riêng còn hiệu lực và `recolorable = false`. Khi mượn bảng màu, nếu độ tương phản của chữ dưới 4,5, bộ phối chọn màu tương phản nhất trong bảng cho chữ. Yêu cầu đổi nền rõ ràng vẫn được áp dụng kèm cảnh báo `background_material_recolored`.
- Khi chốt ghép, `VisualExplorationHybridMaterial` căn lại bề mặt và màu nền. Nếu phải giữ lại màu nền, dịch vụ kiểm tra lại giới hạn mực.
- `VisualStyleMixMotifFilter` gộp `excluded_motifs` từ Style, chất liệu và yêu cầu khách. Khi khách yêu cầu bỏ nhân vật, bộ lọc thêm cả linh vật vào danh sách cấm. Bộ lọc loại họa tiết cấm khỏi `motif_groups`, `allowed_motifs` và `required_motifs`. Nếu lọc hết, bộ lọc bỏ cả mật độ, tỷ lệ, vị trí và cách lặp.

## Phối nhiều mẫu, chốt và nhớ gu

1. `VisualExplorationPackService` tìm tối đa ba Style và hai ứng viên mỗi ngăn. Nếu yêu cầu mâu thuẫn, phải làm rõ trước khi lập bộ.
2. `color_palette_reference_id` cố định bảng màu cho cả bộ. Bảng phải dùng chung, chưa thu hồi và có phân tích màu còn hiệu lực. Nếu không chọn bảng và khách đã nêu màu cần dùng, `VisualExplorationPaletteService` bỏ bảng tự chọn và bảng trong gu cũ. Nếu khách chỉ nêu màu cần tránh, `VisualPaletteAvoidRule` loại bảng trùng nền, chủ đạo, chữ hoặc mảng màu từ 10% trở lên; trùng màu nhỏ thì bỏ riêng màu đó và xếp bảng sau bảng sạch. Bảng đã chọn kiểu phối chỉ bị loại khi trùng một trong hai màu chính. Khi phối, bảng trong kho chỉ góp hai màu chính, nền, chữ và màu nhấn đầu tiên khách không tránh.
3. `VisualExplorationRanks` xếp hướng phối. Khi đủ nguồn, bộ bốn ưu tiên “Đổi bảng màu” trước “Đổi họa tiết nhấn”. Có thể so bảng thứ hai với bảng đầu, hoặc so một bảng với màu Style.
4. `VisualExplorationMatrixBuilder` bỏ công thức trùng theo Style và nguồn. Từ năm phương án trở lên, bộ ghép có thể thêm công thức cũ. Mỗi phương án có `branch_case_id` riêng. Lập công thức chưa tạo ảnh.
5. Khi yêu cầu tạo ảnh, `GenerateVisualExplorationVariantJob` chạy một lần cho mỗi phương án được chọn. `VisualExplorationGenerationService` gọi `CoreAiGatewayContract`.
6. `VisualExplorationSelectionService` nhận `hybrid_sections` để mượn từng nhóm trong cùng bộ. Khung đi theo bố cục. Dịch vụ khóa công thức vào `case_id` gốc. Ảnh cũ chưa thể hiện phần vừa ghép.
7. Khi có `customer_id` và lựa chọn thay đổi, `CustomerVisualTasteService` tính lại gu theo loại ấn phẩm. Điểm cộng chất liệu tối đa mặc định 0,15 và giảm một nửa sau 90 ngày. Yêu cầu đổi phong cách mới sẽ bỏ qua gu cũ.

## API

Tiền tố `/api/v1/admin/visual-style`. Các route trong bảng dùng `auth:sanctum`.
Quyền viết tắt `view`, `create`, `manage` có tiền tố `visual.style.`. Quyền Pinterest sau chữ “hoặc” là tên đầy đủ.

| HTTP | Đường dẫn sau tiền tố | Quyền | Tác dụng |
| --- | --- | --- | --- |
| GET | `/styles`, `/styles/{visual_style}` | view | Danh sách và chi tiết Style |
| POST | `/styles` | create | Tạo Style |
| PUT/PATCH | `/styles/{visual_style}` | create | Sửa Style |
| DELETE | `/styles/{visual_style}` | manage | Xóa Style |
| GET | `/styles/options` | view | Lấy tùy chọn và cấu trúc DNA |
| POST | `/styles/analyze` | create | Xếp hàng giải mã ảnh Style |
| GET | `/styles/analyses/{taskRun}` | view | Xem kết quả giải mã |
| POST | `/styles/{visual_style}/dna-lab` | create | Chạy Phòng thử DNA |
| GET | `/styles/dna-lab/{taskRun}` | view | Xem kết quả Phòng thử DNA |
| GET | `/visual-references` | view | Liệt kê ảnh tham chiếu |
| POST | `/visual-references` | create | Thêm ảnh tham chiếu |
| PATCH | `/visual-references/{reference}/crop` | create | Đổi vùng cắt |
| GET | `/visual-references/{reference}/duplicates` | view | Kiểm tra ảnh trùng |
| POST | `/visual-references/{reference}/analyze` | create | Giải mã ảnh hoặc đo lại bảng màu |
| PATCH | `/visual-references/{reference}/permissions` | manage | Sửa quyền dùng ảnh |
| POST | `/visual-references/{reference}/revoke` | manage | Thu hồi ảnh |
| GET | `/styles/{visual_style}/references` | view | Xem ảnh của Style |
| POST | `/styles/{visual_style}/references` | create | Gắn ảnh vào Style |
| DELETE | `/styles/{visual_style}/references/{reference}` | create | Gỡ ảnh khỏi Style |
| PATCH | `/styles/{visual_style}/locks` | create | Cập nhật khóa trường và loại thiết kế |
| POST | `/styles/{visual_style}/aggregate` | create | Tổng hợp nháp và xem thay đổi |
| POST | `/styles/{visual_style}/publish` | manage | Phát hành phiên bản |
| GET | `/styles/{visual_style}/versions` | view | Xem lịch sử |
| POST | `/styles/{visual_style}/rollback/{version}` | manage | Khôi phục phiên bản |
| POST | `/styles/match` | view | Tìm Style theo chữ, ảnh hoặc cả hai |
| POST | `/styles/color-intent/read` | view | Đọc ý màu của khách (30 lượt/phút) |
| POST | `/styles/mix/resolve` | view | Phối DNA theo yêu cầu và giới hạn in |
| GET | `/styles/mixes/{caseId}` | view | Xem bản phối theo ca |
| POST | `/styles/mixes/{mix}/lock` | create | Khóa bản phối |
| GET | `/explorations`, `/explorations/{pack}` | view | Xem danh sách hoặc chi tiết bộ phương án |
| POST | `/explorations/plan` | view | Lập công thức, có thể chọn `color_palette_reference_id` |
| POST | `/explorations/{pack}/generate` | create | Tạo ảnh có phí, có thể chọn `variant_ids` (202) |
| POST | `/explorations/{pack}/select` | create | Chốt mẫu, có thể ghép qua `hybrid_sections` |
| GET | `/customers/{customerId}/taste-profile` | view | Xem gu theo loại ấn phẩm |
| GET | `/ingredients` | view | Lọc kho chất liệu |
| POST | `/ingredients/batch` | create | Nạp một lô ảnh |
| POST | `/ingredients/approved-order` | create | Nạp mẫu khách đã chốt |
| POST | `/ingredients/batch-analyze` | create | Xếp hàng giải mã từ 1 đến 20 ảnh theo `reference_ids` (202) |
| POST | `/ingredients/discover/search`, `/ingredients/discover/similar` | view | Tìm theo chủ đề hoặc tìm ảnh tương tự |
| POST | `/ingredients/discover/import` | create | Nhập ảnh đã chọn |
| POST | `/ingredients/palettes/preview` | create | Xem trước màu từ mã, liên kết, ảnh hoặc chất liệu |
| POST | `/ingredients/palettes/harmonies` | create | Gợi ý 9 kiểu phối từ hai màu chính, không ghi dữ liệu |
| POST | `/ingredients/palettes` | create | Lưu bảng màu |
| PUT | `/ingredients/{reference}/palette` | create | Sửa bảng màu |
| PATCH | `/ingredients/{reference}` | create | Sửa thông tin chất liệu |
| POST | `/ingredients/{reference}/draft-style` | create | Tạo Style nháp từ chất liệu |
| GET | `/pinterest/status`, `/pinterest/boards` | view hoặc settings.pinterest.view | Xem kết nối hoặc danh sách bảng Pinterest |
| GET | `/pinterest/authorize-url` | manage hoặc settings.pinterest.manage | Lấy đường dẫn cấp quyền |
| POST | `/pinterest/test`, `/pinterest/disconnect` | manage hoặc settings.pinterest.manage | Thử kết nối hoặc ngắt kết nối |
| POST | `/pinterest/boards/refresh` | create hoặc settings.pinterest.manage | Làm mới danh sách bảng |
| PATCH | `/pinterest/boards/{board}` | create | Ánh xạ bảng vào ngăn |
| GET | `/pinterest/boards/{board}/pins` | view | Xem Pin trong bảng |
| POST | `/pinterest/boards/{board}/sync` | create | Đồng bộ Pin về kho |
| GET | `/visual-matches`, `/visual-matches/metrics` | view | Xem lịch sử tìm kiếm hoặc chỉ số phản hồi |
| POST | `/visual-matches/{visualMatch}/feedback` | create | Gửi phản hồi |
| GET | `/agent-policies` | view | Xem chính sách tự chọn |
| PUT | `/agent-policies/{agentCode}` | manage | Cập nhật chính sách theo agent |
| GET | `/variant-proposals` | view | Xem đề xuất biến thể |
| POST | `/variant-proposals/scan` | manage | Quét đề xuất |
| POST | `/variant-proposals/{proposal}/approve`, `/variant-proposals/{proposal}/reject` | manage | Duyệt hoặc từ chối đề xuất |

Hai route GET ngoài nhóm xác thực trên dùng đường dẫn đầy đủ.

- `/api/v1/admin/visual-style/pinterest/callback` nhận kết quả cấp quyền Pinterest.
- `/api/v1/visual-style/reference-crops/{reference}/{revision}` trả ảnh đã cắt qua URL ký, giới hạn 60 lượt/phút.

## Lệnh, cấu hình và chi phí

Chạy lệnh với tiền tố `php artisan`.

| Lệnh | Tác dụng |
| --- | --- |
| `visual-style:backfill-v2` | Chuyển dữ liệu Style cũ sang V2. |
| `visual-style:benchmark` | So sánh các chế độ. Có `--modes=A,B,C`, `--json`, `--no-seed` và `--no-embed`. Mặc định có nạp dữ liệu thử. |
| `visual-style:sync-ingredient-vectors` | Đồng bộ vector. Lọc bằng `--category=typography`. Thêm `--force` để xử lý cả mẫu đã lập chỉ mục. |
| `visual-style:color-intent-eval` | Đánh giá cách đọc màu. Giới hạn bằng `--limit=N`. Thêm `--live` để dùng bộ đọc có AI. |

**Giải mã lại hàng loạt.** `php artisan visual-style:reanalyze-ingredients` chỉ đếm ảnh cần giải mã lại theo ngăn, không gọi AI. Có `--category=<ngăn>` và `--dry-run`.
Chỉ thêm `--run --limit=N` sau khi hỏi và được chủ dự án đồng ý. Mỗi ảnh có một lần thử AI. N tối đa 100 (`VISUAL_STYLE_REANALYZE_MAX_BATCH`). Luật chọn ảnh nằm ở `VisualIngredientReanalysisService`.
Bỏ qua ảnh có DNA riêng còn hiệu lực, ảnh đang chờ hoặc đang giải mã. Không áp dụng cho Bảng màu và Mẫu khách đã chốt.

| Biến trong `config/config.php` | Mặc định hoặc tác dụng |
| --- | --- |
| `VISUAL_STYLE_QUEUE` | Hàng đợi giải mã `ai-agent`. |
| `VISUAL_STYLE_IMAGE_QUEUE`, `VISUAL_STYLE_IMAGE_CONCURRENCY` | Hàng đợi tạo ảnh `ai-media`, mặc định hai tác vụ song song. |
| `VISUAL_STYLE_MAX_VARIANTS` | Tối đa bảy phương án. Giao diện cho chọn 3, 4 hoặc 6. |
| `VISUAL_STYLE_COLOR_INTENT_ENABLED`, `VISUAL_STYLE_COLOR_INTENT_CACHE_MINUTES` | Bật đọc ý màu bằng AI, lưu kết quả thành công 1.440 phút. |
| `VISUAL_STYLE_COLOR_INTENT_PROVIDER`, `VISUAL_STYLE_COLOR_INTENT_MODEL` | Chọn nhà cung cấp và mô hình đọc màu. |
| `VISUAL_STYLE_EMBEDDING_ENABLED`, `VISUAL_STYLE_EMBEDDING_MODEL` | Bật tìm theo nghĩa và chọn mô hình vector. |

**Chi phí AI.** Giải mã Vision, Phòng thử DNA (`visual_style.art_director`) và mỗi lần tạo hoặc tạo lại ảnh đều có thể tính phí.
Đọc ý màu khi chưa có kết quả lưu và tạo vector cho dữ liệu hoặc truy vấn cũng có thể tính phí.
Ghép DNA và chốt công thức không tự tạo ảnh. Đo bảng màu bằng Python không tính phí Vision. Với bảng dùng chung, hệ thống xếp hàng đồng bộ vector sau khi lưu.

## Giao diện

| Route | Tab hoặc chức năng |
| --- | --- |
| `/admin/visual-style/list` | Thư viện Visual Styles · Phối nhiều mẫu & chốt gu · Playground Tìm & Phối Style (0đ) · Vận hành & Tự chọn |
| `/admin/visual-style/create` | Tạo hồ sơ thủ công hoặc giải mã ảnh. |
| `/admin/visual-style/edit/:id` | Hồ sơ & 8 DNA · Ảnh tham chiếu & Crop · Tổng hợp Diff & Duyệt · Lịch sử & Rollback |
| `/admin/visual-style/ingredients` | Kho Chất liệu đã lưu · Pinterest của tôi · Tìm & Khám phá mới |
