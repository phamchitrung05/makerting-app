<?php

namespace Modules\TaskCenter\Contracts;

use Modules\TaskCenter\Models\SystemTaskRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng chuẩn để các module đăng ký định nghĩa tiến
 * trình nền của mình vào TaskCenter.
 * =====================================================================
 *
 * Mỗi module nghiệp vụ khai báo Adapter implement hợp đồng này (khuyến
 * nghị kế thừa BaseTaskRunAdapter) và đăng ký vào TaskRunAdapterRegistry
 * qua thư mục Register/ trong ServiceProvider::boot().
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - module()         : khóa module sở hữu (vd 'visualstyle', 'aiagentstudio').
 * - taskType()       : mã loại tác vụ duy nhất trong module (vd 'visual_style.analyze').
 * - label()          : nhãn tiếng Việt hiển thị của loại tác vụ.
 * - icon()           : tên icon Tabler hiển thị trên panel/dialog.
 * - category()       : phân nhóm 'ai', 'ai_learning' hoặc 'normal' để chia tab UI.
 * - cancellable()    : cho phép hủy tác vụ khi đang queued/running hay không.
 * - visibleInPanel() : có hiển thị trên panel tiến trình trong ngày hay không.
 * - detailRoute()    : route chi tiết động theo bản ghi SystemTaskRun (nullable).
 * - hasImageColumn() : có hiển thị cột ảnh bên trái trên dialog chi tiết không.
 * - formatTitle()    : chuẩn hóa công thức đặt tiêu đề cho từng lượt chạy.
 * - steps()          : danh sách các bước xử lý hiển thị trên Timeline Tree.
 * - imagePreview()   : dữ liệu ảnh hiển thị cột bên trái (chỉ nạp khi xem chi tiết).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : ngữ cảnh tạo task (array) hoặc bản ghi SystemTaskRun khi đọc chi tiết.
 * - OUTPUT: metadata hiển thị, quy tắc vận hành và cây bước xử lý chuẩn hóa.
 * =====================================================================
 */
interface TaskRunAdapterContract
{
    public const CATEGORY_AI = 'ai';
    public const CATEGORY_AI_LEARNING = 'ai_learning';
    public const CATEGORY_NORMAL = 'normal';

    /**
     * Khóa module sở hữu tác vụ (khớp cột system_task_runs.module).
     *
     * @return string vd 'visualstyle', 'aiagentstudio', 'videostudio'
     */
    public function module(): string;

    /**
     * Mã loại tác vụ (khớp cột system_task_runs.task_type).
     *
     * @return string vd 'visual_style.analyze', 'ai_agent.run'
     */
    public function taskType(): string;

    /**
     * Nhãn tiếng Việt của loại tác vụ hiển thị cho quản trị viên.
     *
     * @return string vd 'Giải mã DNA ảnh'
     */
    public function label(): string;

    /**
     * Tên icon Tabler đại diện cho tác vụ.
     *
     * @return string vd 'tabler-photo-spark'
     */
    public function icon(): string;

    /**
     * Phân loại tiến trình thuộc tab 'ai', 'ai_learning' hay 'normal'.
     *
     * @return string self::CATEGORY_AI | self::CATEGORY_AI_LEARNING | self::CATEGORY_NORMAL
     */
    public function category(): string;

    /**
     * Quy định loại tác vụ này có cho phép người dùng bấm Hủy khi đang chạy/chờ không.
     */
    public function cancellable(): bool;

    /**
     * Quy định loại tác vụ này có hiển thị trên bảng tiến trình nổi trong ngày không.
     */
    public function visibleInPanel(): bool;

    /**
     * Đường dẫn hoặc cấu hình route Vue Router để mở màn hình gốc của tác vụ.
     *
     * @param  SystemTaskRun|null  $task  Bản ghi thực tế (null khi chỉ lấy danh mục chung).
     * @return string|array<string, mixed>|null
     */
    public function detailRoute(?SystemTaskRun $task = null): string|array|null;

    /**
     * Quy định loại tác vụ này có hiển thị cột ảnh bên trái trên dialog chi tiết 3 cột hay không.
     */
    public function hasImageColumn(): bool;

    /**
     * Chuẩn hóa tiêu đề hiển thị (`system_task_runs.title`) theo ngữ cảnh đầu vào.
     *
     * @param  array<string, mixed>  $context  Ví dụ: ['subject' => 'Đà Nẵng'] hoặc ['name' => '...'].
     */
    public function formatTitle(array $context = []): string;

    /**
     * Xây dựng danh sách các bước xử lý (kèm nhánh con `children`) cho Timeline Tree.
     *
     * @return array<int, array<string, mixed>>
     */
    public function steps(SystemTaskRun $task): array;

    /**
     * Trả thông tin ảnh hiển thị cho cột bên trái trên dialog chi tiết (chỉ gọi ở API show).
     *
     * @return array<string, mixed>|null
     */
    public function imagePreview(SystemTaskRun $task): ?array;
}
