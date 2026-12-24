<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng tùy chọn khai báo đầy đủ metadata giao diện
 * Canvas, cổng nối động, hành vi tạm dừng và tự kiểm định cấu hình cho
 * một `WorkflowNodeExecutorContract`.
 * =====================================================================
 *
 * Đặt tại `Modules/Core` (Tầng 0) theo chuẩn cặp hợp đồng mở rộng
 * (`StudioToolContract` + `HasToolMetadataContract`), giúp các module
 * nghiệp vụ Tầng 4 (`Order`, `OmniInbox`, `Blog`, `VideoStudio`,
 * `SocialPublisher`...) tự cắm thêm Node mới theo cơ chế Plug-and-Play
 * mà không phải sửa `WorkflowNodeType`, `WorkflowGraphValidator` hay
 * `AiWorkflowCatalogController`.
 * =====================================================================
 */
interface HasWorkflowNodeDefinitionContract
{
    public const CATEGORY_TRIGGER = 'trigger';

    public const CATEGORY_AI = 'ai';

    public const CATEGORY_LOGIC = 'logic';

    public const CATEGORY_ACTION = 'action';

    public const CATEGORY_FLOW = 'flow';

    public const CATEGORY_HANDOFF = 'handoff';

    /**
     * Nhóm phân loại trên thanh kéo thả Palette của Canvas.
     */
    public function category(): string;

    /**
     * Mô tả ngắn chức năng của Node hiển thị trên Palette & Tooltip.
     */
    public function description(): string;

    /**
     * Tên icon Tabler (ví dụ: `'tabler-bolt'`, `'tabler-git-branch'`).
     */
    public function icon(): string;

    /**
     * Màu chủ đề Vuetify (`'primary'`, `'success'`, `'warning'`, `'info'`, `'secondary'`, `'error'`).
     */
    public function color(): string;

    /**
     * Xác định Node có dừng chờ phản hồi/phê duyệt với cấu hình `$data` hiện tại không
     * (dùng để `WorkflowGraphValidator` phát hiện vòng lặp kín không điểm dừng).
     *
     * @param  array<string, mixed>  $data
     */
    public function pausesExecution(array $data = []): bool;

    /**
     * Danh sách cổng đầu ra (`sourceHandle`) hợp lệ của Node (gồm cả nhánh tĩnh và nhánh động trong `$data`).
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    public function allowedSourceHandles(array $data = []): array;

    /**
     * Dữ liệu `data` mặc định khi người dùng kéo thả Node mới vào Canvas.
     *
     * @return array<string, mixed>
     */
    public function defaultData(): array;

    /**
     * Schema khai báo các trường cấu hình để Inspector Drawer trên Frontend
     * tự động render form cho các Node mở rộng từ module khác.
     *
     * @return list<array<string, mixed>>
     */
    public function configSchema(): array;

    /**
     * Kiểm định dữ liệu cấu hình `data` của riêng Node này.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{code: string, message: string}>
     */
    public function validateData(array $data, bool $strict): array;
}
