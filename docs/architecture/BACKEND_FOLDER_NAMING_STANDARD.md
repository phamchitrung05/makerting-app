# QUY CHUẨN CẤU TRÚC THƯ MỤC & ĐẶT TÊN FILE BACKEND MODULES

- **Mã tài liệu:** `BACKEND-FOLDER-NAMING-STANDARD`
- **Ngày ban hành:** 09/12/2026
- **Phạm vi:** Root `app/` và toàn bộ `Modules/<ModuleName>/app/` (Laravel 12 + `nwidart/laravel-modules`)
- **Tài liệu liên quan:**
  - [ARCHITECTURE.md](ARCHITECTURE.md)
  - [VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md](VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md)
  - [FRONTEND_FOLDER_NAMING_STANDARD.md](FRONTEND_FOLDER_NAMING_STANDARD.md)
  - [PLAN-split-large-files.md](../refactor/PLAN-split-large-files.md)
  - [composer.json](../../composer.json)

---

## 1. Mục tiêu & Nguyên tắc nền tảng (Modular Monolith)

Hệ thống vận hành theo kiến trúc **Modular Monolith** với PSR-4 namespace `Modules\<ModuleName>\...` ánh xạ thẳng vào `Modules/<ModuleName>/app/`:

1. **Thư mục `app/` ở gốc project chỉ giữ khung tối thiểu của Laravel** ([Controller.php](../../app/Http/Controllers/Controller.php), [User.php](../../app/Models/User.php), [AppServiceProvider.php](../../app/Providers/AppServiceProvider.php)). Toàn bộ code nghiệp vụ đặt trong `Modules/<ModuleName>/app/`.
2. **Phân tầng 1 chiều & Registry Pattern:** Tầng trên gọi tầng dưới qua `Contracts/` hoặc `Services/`; tầng dưới **không** import trực tiếp tầng trên mà mở cổng `Registries/` để module nghiệp vụ tự khai báo trong `Register/` khi `boot()`.
3. **Không truyền Eloquent Model chéo module qua Service boundary:** Dữ liệu vào/ra giữa các module đóng gói qua `DTOs/` (`readonly class`) hoặc Shared Traits (`Traits/`).
4. **Mỗi thư mục giữ đúng 1 vai trò duy nhất** — tránh dồn hết logic stream, OAuth, parse webhook hay build JSON schema vào Controller hoặc 1 Service khổng lồ.

---

## 2. Chức năng từng thư mục & Quy tắc đặt tên file

### 2.1. Nhóm Cổng HTTP & Request / Response (`Http/`)

```text
Request HTTP
  → Http/Middleware/
  → Http/Requests/      (validate & kiểm quyền cổng vào)
  → Http/Controllers/   (điều phối mỏng, < 350 dòng)
  → Actions/ hoặc Services/
  → Http/Resources/ + BaseResponse::success(...)
```

| Thư mục | Chức năng duy nhất | Được phép chứa | Không được chứa | Quy tắc đặt tên file & class |
| :--- | :--- | :--- | :--- | :--- |
| **`Http/Controllers/`** | Điểm điều phối HTTP | Nhận `FormRequest`, gọi `Action` hoặc `Service`, trả `BaseResponse` / Stream. Giới hạn `< 350` dòng. | Logic nghiệp vụ dài, query lọc phức tạp, parse HTTP `Range` trực tiếp, gọi API ngoài | `<Domain>Controller.php` *(vd: `MediaAssetController.php`, `MediaUsageController.php`)* |
| **`Http/Requests/`** | Kiểm tra dữ liệu & quyền ở cổng HTTP | `authorize()`, `rules()`, `messages()`, chuẩn hóa input trước khi vào Controller | Ghi DB, dispatch job, gọi external API | `<HànhĐộng><Domain>Request.php` *(vd: `StoreVisualStyleRequest.php`, `SlugPreviewRequest.php`)* |
| **`Http/Resources/`** | Biến đổi Model/DTO sang JSON cho Frontend | `toArray(Request $request)` định dạng payload ổn định cho Vue/Pinia | Query phụ nặng gây N+1 hoặc mutate DB | `<Domain>Resource.php` *(vd: `VisualStyleResource.php`, `WritingProfileResource.php`)* |
| **`Http/Middleware/`** | Lọc request theo chiều ngang | Xác thực chữ ký webhook, kiểm tra trạng thái tài khoản/module | Nghiệp vụ đặc thù của 1 endpoint đơn lẻ | `<MụcĐích>Middleware.php` |
| **`Http/Responses/`** | Khuôn dạng JSON trả về toàn hệ thống | Chỉ đặt ở `Modules/Core` (`BaseResponse::success`, `error`, `dataTable`) | Nhân bản class response ở các module khác | `BaseResponse.php` (duy nhất ở `Core`) |
| **`Tables/`** | Khai báo schema bộ lọc động cho bảng danh sách (`CoreTableToolbar` / `TableSchemaRegistry`) | Implement `TableSchemaContract`, định nghĩa danh sách filter, toán tử và `applyFilters()` qua `TableFilterApplier` | Chứa logic CRUD hoặc ghi DB | `<Domain>TableSchemaProvider.php` *(vd: `OrderTableSchemaProvider.php`, `ProductTableSchemaProvider.php`)* |

---

### 2.2. Nhóm Nghiệp vụ & Dữ liệu Cốt lõi

| Thư mục | Chức năng duy nhất | Được phép chứa | Không được chứa | Quy tắc đặt tên file & class |
| :--- | :--- | :--- | :--- | :--- |
| **`Models/`** | Ánh xạ bảng CSDL (Eloquent) | `$fillable`, `$casts`, relations, local `scope*()`, gắn Shared Traits (`HasSlug`, `HasTaxonomy`, `HasMediaAssets`) | Logic gọi HTTP ngoài, `DB::transaction` phức tạp, render UI/response | Danh từ số ít `PascalCase` *(vd: `VisualStyle.php`, `MediaAsset.php`, `WritingProfile.php`)* |
| **`Actions/`** | **1 hành động / use-case đơn lẻ** *(Single Action)* | Hàm `handle(...)` thực thi gọn 1 nghiệp vụ (thường bọc `DB::transaction`, `lockForUpdate` — vd đăng nhập, upload, giải mã) | Kho chứa nhiều method không liên quan hoặc helper đa năng | `<ĐộngTừ><ĐốiTượng>Action.php` *(vd: `LoginAction.php`, `UploadMediaAction.php`, `RunVisualStyleDnaLabAction.php`)* |
| **`Services/`** | **Nghiệp vụ tổng hợp, tái sử dụng hoặc điều phối nhiều bước** | Logic dùng chung nhiều nơi, đồng bộ DB đa bảng, tích hợp SDK/storage/AI. Giới hạn `< 450` dòng | Nhận trực tiếp HTTP `Request` hoặc trả `JsonResponse` | `<Domain><VaiTrò>Service.php` *(vd: `SlugService.php`, `DnaBlueprintService.php`, `MediaStreamResponder.php`)* |
| **`Services/<SubDomain>/`** | **Tách nhỏ Service lớn (`> 450` dòng)** | Các service chuyên biệt về Auth, Transfer, SchemaBuilder, Hydrator... để Service cha ủy quyền qua DI | Trộn lẫn với Controller hoặc Model | Đặt trong thư mục con theo domain *(vd: `Services/GoogleDrive/GoogleDriveAuthService.php`, `Services/Dna/DnaSchemaBuilder.php`)* |
| **`DTOs/`** | Gói dữ liệu bất biến truyền qua ranh giới Service / Module | `readonly class` hoặc DTO cấu trúc rõ ràng (`fromArray`, `toArray`) | Query DB hoặc side effect | `<TênDữLiệu>Dto.php` *(vd: `SlugResolveResultDto.php`, `AiStructuredRequestDto.php`)* |
| **`Enums/`** | Định nghĩa tập giá trị cố định (`BackedEnum`) | Case hằng số, `label()`, `color()`, `options()` | Query DB hoặc state động | `<Domain><ThuộcTính>.php` *(vd: `ContentType.php`, `ConversationStatus.php`)* |

---

### 2.3. Nhóm Kết nối Liên Module — Registry Pattern

| Thư mục | Chức năng duy nhất | Thuộc nhóm module nào | Quy tắc đặt tên file & class |
| :--- | :--- | :--- | :--- |
| **`Contracts/`** | Interface trừu tượng giữa các module | Module cung cấp dịch vụ (`Core`, `CoreAi`, `Media`, `Settings`, `TaskCenter`...) | `<TênDịchVụ>Contract.php` *(vd: `SlugServiceContract.php`, `MediaUsageContract.php`)* |
| **`Registries/`** | **Cổng tiếp nhận đăng ký** (in-memory registry) | **Module hạ tầng** (`Core`, `Identity`, `Settings`, `Media`, `TaskCenter`, `AiAgentStudio`...) | `<ĐốiTượng>Registry.php` *(vd: `SlugRegistry.php`, `SettingsRegistry.php`, `PermissionRegistry.php`)* |
| **`Register/`** | **Khai báo tự đăng ký** vào Registry tầng dưới | **Module nghiệp vụ** (`VisualStyle`, `WritingStyle`, `OmniInbox`, `Customer`...) | `Register<TênModuleHạTầng>.php` *(vd: `RegisterCore.php`, `RegisterTaskCenter.php`, `RegisterAiStudio.php`, `RegisterMedia.php`)* |
| **`Providers/`** | Nạp module vào Laravel (`register` & `boot`) | Tất cả 18 module | `<ModuleName>ServiceProvider.php`, `RouteServiceProvider.php`, `EventServiceProvider.php` |
| **`Traits/`** | Hành vi model dùng lại đa hình | `Core`, `CoreAi`, `Media`, `Seo`, `Taxonomy` | `Has<TínhNăng>.php` *(vd: `HasSlug.php`, `HasTaxonomy.php`, `HasThumbnail.php`, `HasSeoMeta.php`)* |
| **`Settings/`** | Class cấu hình Spatie Settings của từng module | Các module có cài đặt riêng (`Settings`, `CoreAi`, `Media`, `OmniInbox`, `Seo`) | `<NhómCàiĐặt>Settings.php` *(vd: `GeneralSettings.php`, `CoreAiSettings.php`, `OmniInboxSettings.php`)* |

---

### 2.4. Nhóm Bất đồng bộ, Sự kiện & Tích hợp Ngoài

| Thư mục | Chức năng duy nhất | Được phép chứa | Quy tắc đặt tên file & class |
| :--- | :--- | :--- | :--- |
| **`Jobs/`** | Tác vụ nền chạy qua Queue (`default`, `ai-agent`, `ai-media`, `video-render`, `social-publish`) | Logic `handle()`, cập nhật `TaskCenter` tracker, xử lý `failed(Throwable)` | `<ĐộngTừ><ĐốiTượng>Job.php` *(vd: `AnalyzeVisualStyleJob.php`, `SendOutboundMessageJob.php`)* |
| **`Events/` & `Listeners/`** | Giao tiếp sự kiện nội bộ & Broadcast WebSocket | Event payload gọn (ID/DTO, dùng `ShouldBroadcast` nếu realtime) và Listener xử lý tách rời luồng chính | `<ĐốiTượng><TrạngThái>.php` & `<HànhĐộng>Listener.php` |
| **`Drivers/`** | Kết nối tới **API / nền tảng bên ngoài** theo một hợp đồng chung | Giao tiếp HTTP/SDK tới nhà cung cấp AI hoặc kênh chat (`OpenAiDriver`, `ZaloOaDriver`). Giới hạn `< 450` dòng | `<TênNềnTảng>Driver.php`; tách client/parser con vào `Drivers/<NềnTảng>/` *(vd: `Drivers/Zalo/ZaloOaOAuthClient.php`)* |
| **`Adapters/`** | Chuyển đổi dữ liệu giữa module nghiệp vụ và hạ tầng chung | Chuyển đổi tiến trình/step/preview cho `TaskCenter` (kế thừa `BaseTaskRunAdapter`) | `<Module><NgữCảnh>TaskCenterAdapter.php` *(vd: `VisualStyleAnalyzeTaskCenterAdapter.php`)* |
| **`Console/`** | Lệnh Artisan CLI phục vụ vận hành / cron / đồng bộ | `Command` định nghĩa `$signature` và gọi xuống `Service` | `<ĐộngTừ><ĐốiTượng>Command.php` *(vd: `SyncSettingsCommand.php`)* |

---

### 2.5. Nhóm Hệ sinh thái AI Agent & Tiện ích Phụ trợ

| Thư mục | Chức năng duy nhất | Phạm vi áp dụng | Quy tắc đặt tên file & class |
| :--- | :--- | :--- | :--- |
| **`Ai/Presets/`** | Định nghĩa mẫu AI Agent riêng của module | Các module có Agent nghiệp vụ (`VisualStyle`, `WritingStyle`, `OmniInbox`) | `<VaiTrò>Preset.php` *(vd: `VisualStyleArtDirectorPreset.php`, `SalesConsultantPreset.php`)* |
| **`Ai/Skills/`** | Kiến thức / hướng dẫn chuyên môn gắn cho Agent | Các module có Agent nghiệp vụ | `<ChuyênMôn>Skill.php` *(vd: `VietnameseVoiceCraftSkill.php`, `SalesConsultationSkill.php`)* |
| **`Ai/Rules/`** | Quy tắc & chỉ dẫn hành vi động (Policy/Rule Instructions) tiêm vào prompt theo ngữ cảnh | Các module có Agent tương tác (`OmniInbox`...) | `<MụcĐích>Rule.php` *(implement `AgentRuleContract`, vd: `SalesPolicyRule.php`, `GroupChatBehaviorRule.php`, `ReplyQuoteRule.php`)* và `AgentRuleAssembler.php` |
| **`Ai/Entities/`** | Khai báo nguồn dữ liệu chỉ đọc (whitelist fields, filters, includes, sorts) cho Universal Data Query Tool (`studio.query_data`) | Các module cung cấp dữ liệu tra cứu cho AI (`Product`, `Order`, `Customer`, `Media`, `VisualStyle`, `WritingStyle`...) | `<Domain>QueryEntity.php` *(implement `QueryableEntityContract`, vd: `ProductQueryEntity.php`, `OrderQueryEntity.php`, `CustomerQueryEntity.php`)* |
| **`Ai/Reports/`** | Khai báo chỉ số tổng hợp điều hành (KPI/metrics) cho `ExecutiveSummaryTool` (`studio.executive_summary`) | Các module nghiệp vụ thương mại & vận hành (`Customer`, `Inventory`, `Order`, `CustomerStock`, `Shipping`, `Payment`...) | `<Domain>ReportMetricProvider.php` *(implement `ReportMetricProviderContract`, vd: `OrderReportMetricProvider.php`, `PaymentReportMetricProvider.php`)* |
| **`Ai/Dispatch/`** | Khai báo Handler tiếp nhận chỉ thị điều phối từ Center Agent qua cổng thống nhất `studio.delegate_agent` | Các module có Agent tương tác khách nằm trong `config/delegatable_agents.php` (`OmniInbox`...) | `<VaiTrò>DispatchHandler.php` *(implement `AgentDispatchHandlerContract`, vd: `SalesConsultantDispatchHandler.php`)* |
| **`Ai/Tools/`** | Công cụ (Function Calling) để AI Agent thực hiện hành động/ghi dữ liệu hoặc tra cứu chuyên biệt | Các module cung cấp tool cho AI (`AiAgentStudio`, `Media`, `OmniInbox`...) | `<HànhĐộng><ĐốiTượng>Tool.php` *(vd: `QuerySystemDataTool.php`, `DelegateToAgentTool.php`, `GenerateDirectAiImageTool.php`, `ReplyQuoteTool.php`)* |
| **`Agents/` & `Tools/`** | Bộ máy lõi thực thi Agent động & wrapper phân quyền SDK | Chỉ đặt trong **`Modules/AiAgentStudio`** | `DynamicStudioAgent.php`, `AuthorizedSdkToolWrapper.php` |
| **`Support/`** | Helper thuần nội bộ cho Service/Model cùng module | Không chứa side effect DB/HTTP chéo module | `<Domain><Loại>Helper.php` *(vd: `MediaMetadataHelper.php`)* |
| **`Exceptions/`** | Ngoại lệ nghiệp vụ có ngữ nghĩa rõ ràng (`Core`, `CoreAi`) | Exception tùy biến kèm mã lỗi/status code | `<LýDo>Exception.php` |

---

## 3. Phân định 4 ranh giới bắt buộc

### 3.1. Ranh giới `Controllers/` vs `Actions/` vs `Services/`
- **`Http/Controllers/`**: Chỉ làm 3 việc: (1) nhận `FormRequest` đã validate, (2) gọi `Action` hoặc `Service`, (3) trả `BaseResponse` / stream. Nếu một Controller có cả CRUD chính lẫn nhóm endpoint phụ (vd slots/usages đa hình) hoặc hàm xử lý dài > 100 dòng, tách bớt Controller phụ hoặc đẩy logic xuống `Services/`.
- **`Actions/`**: Dùng cho **1 ca sử dụng rời rạc** có điểm bắt đầu và kết thúc rõ (`UploadMediaAction`, `CreateOrderAction`).
- **`Services/`**: Dùng cho **tập hợp năng lực liên kết nhau** hoặc **trừu tượng hóa hạ tầng** (`SlugService`, `GoogleDriveStorageService`, `DnaBlueprintService`).

### 3.2. Ranh giới `Drivers/` vs `Adapters/`
- **`Drivers/`**: Nói chuyện với **hệ thống bên thứ 3** bên ngoài ứng dụng (`OpenAI`, `Gemini`, `Facebook Graph API`, `Zalo OA`).
- **`Adapters/`**: Nói chuyện giữa **module nghiệp vụ và module hạ tầng nội bộ** (chủ yếu chuyển ngữ cảnh task run sang định dạng hiển thị của `TaskCenter`).

### 3.3. Ranh giới `Registries/` vs `Register/`
- **`Registries/`** đặt ở **module nhận đăng ký** (tầng dưới).
- **`Register/`** đặt ở **module đi đăng ký** (tầng trên) và chỉ được kích hoạt trong `ServiceProvider::boot()` của chính module tầng trên đó.

### 3.4. Quy tắc tách File lớn (`> 450` dòng cho Service/Driver, `> 350` dòng cho Controller)
- Không tách bằng cách tạo các trait nội bộ rối rắm chỉ để cắt dòng.
- Phải tách thành **class có trách nhiệm đơn lẻ** (Auth client, Webhook parser, Transfer service, Schema builder, Hydrator/Validator, Stream responder), đặt trong thư mục con đúng domain (`Services/GoogleDrive/`, `Services/Dna/`, `Drivers/Zalo/`) và giữ nguyên **public method signature** của class mặt tiền (Facade/Manager) để mọi caller và PHPUnit test hiện tại không bị phá vỡ.

---

## 4. Áp dụng chuẩn cho Phase 5 (Tách Backend PHP)

```text
Modules/Media/app/
├── Http/Controllers/
│   ├── MediaAssetController.php              [Rút gọn: CRUD, stats, folders, share]
│   └── MediaUsageController.php              [Mới: 4 endpoint đa hình slots/usages/attach/detach]
└── Services/
    ├── MediaStreamResponder.php              [Mới: stream file, HTTP Range 206, cache headers]
    ├── GoogleDriveStorageService.php         [Facade giữ nguyên public methods]
    └── GoogleDrive/
        ├── GoogleDriveAuthService.php        [Mới: JWT Service Account & OAuth2 Token]
        └── GoogleDriveTransferService.php    [Mới: upload multipart/resumable & folder lookup]

Modules/OmniInbox/app/Drivers/
├── ZaloOaDriver.php                          [Facade điều phối giữ nguyên interface]
└── Zalo/
    ├── ZaloOaOAuthClient.php                 [Mới: PKCE OAuth redirect, exchange, refreshToken]
    └── ZaloOaWebhookParser.php               [Mới: xác thực chữ ký & bóc attachment webhook]

Modules/WritingStyle/app/Services/
├── DnaBlueprintService.php                   [Facade giữ nguyên public methods]
└── Dna/
    ├── DnaSchemaBuilder.php                  [Mới: build JSON Schema & Field Guide]
    └── DnaValidatorHydrator.php              [Mới: hydrate, normalize & validate field]
```

---

## 5. Checklist kiểm tra trước khi hoàn thành mỗi task Backend

- [ ] Controller `< 350` dòng, không chứa query phức tạp hay xử lý HTTP `Range` / parse payload dài; đầu vào đi qua `Http/Requests/`.
- [ ] Service/Driver `< 450` dòng; nếu tách nhỏ thì đặt class con vào `Services/<SubDomain>/` hoặc `Drivers/<Platform>/`.
- [ ] Mọi đăng ký quyền, slug, settings, task adapter, AI tool từ module trên xuống tầng dưới đều đi qua `Register/*` trong `ServiceProvider::boot()`.
- [ ] Giao tiếp dữ liệu giữa các module dùng `DTOs/` hoặc `Contracts/`, không rò rỉ Eloquent Model tầng trên xuống tầng dưới.
- [ ] Đủ block comment tiếng Việt cho class và mọi method theo [VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md](VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md#71-phạm-vi-áp-dụng-backend-php).
- [ ] Chạy xanh toàn bộ PHPUnit test của module chạm tới (`php artisan test Modules/<ModuleName>/tests`).
