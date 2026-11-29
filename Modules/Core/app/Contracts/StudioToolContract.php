<?php

namespace Modules\Core\Contracts;

use Laravel\Ai\Contracts\Tool;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng khai báo một Tool để đăng ký vào AI Agent Studio.
 * =====================================================================
 *
 * Đặt tại `Modules/Core` (Tầng 0) để giữ chiều phụ thuộc một chiều:
 * `Media` (Tầng 2) và các module Tầng 4 chỉ `implements StudioToolContract`
 * mà không cần import bất kỳ class nào của `Modules/AiAgentStudio` (Tầng 3).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key()                : mã định danh duy nhất (vd `visual_style.generate_image`).
 * - module()             : slug module sở hữu (vd `media`, `visualstyle`).
 * - label()              : tên hiển thị tiếng Việt trên giao diện chọn Tool.
 * - description()        : mô tả công dụng Tool cho Admin và LLM.
 * - requiredPermission() : tên quyền Spatie bắt buộc (null = không khóa quyền).
 * - toSdkTool()          : tạo instance `Laravel\Ai\Contracts\Tool` gắn ngữ cảnh chạy.
 * =====================================================================
 */
interface StudioToolContract
{
    /** INPUT: không. OUTPUT: string mã Tool duy nhất (vd 'media.search'). */
    public function key(): string;

    /** INPUT: không. OUTPUT: string slug module sở hữu Tool. */
    public function module(): string;

    /** INPUT: không. OUTPUT: string nhãn hiển thị tiếng Việt. */
    public function label(): string;

    /** INPUT: không. OUTPUT: string mô tả chức năng Tool. */
    public function description(): string;

    /** INPUT: không. OUTPUT: ?string tên permission Spatie cần có để chạy Tool. */
    public function requiredPermission(): ?string;

    /**
     * CHỨC NĂNG: Dựng instance Tool tương thích `laravel/ai` theo ngữ cảnh chạy.
     * INPUT: AgentExecutionContextContract $context.
     * OUTPUT: \Laravel\Ai\Contracts\Tool.
     */
    public function toSdkTool(AgentExecutionContextContract $context): Tool;
}
