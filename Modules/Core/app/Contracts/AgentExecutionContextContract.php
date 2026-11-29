<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng ngữ cảnh chạy AI Agent chia sẻ từ Tầng 0 (Core).
 * =====================================================================
 *
 * Đặt tại `Modules/Core` để mọi module Tầng 2 (`Media`) và Tầng 4
 * (`VisualStyle`, `WritingStyle`...) nhận được thông tin `userId`,
 * `channelGroupId`, `conversationId` và `variables` khi thực thi Tool
 * mà không phải phụ thuộc ngược lên `Modules/AiAgentStudio` (Tầng 3).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - userId()         : ID nhân sự kích hoạt Agent (dùng kiểm tra quyền).
 * - channelGroupId() : ID nhóm kênh hạch toán chi phí AI.
 * - conversationId() : ID hội thoại hiện tại (nếu có).
 * - variables()      : mảng biến ngữ cảnh bổ sung của module gọi.
 * - variable()       : đọc 1 biến theo key kèm giá trị mặc định.
 * - toArray()        : serialize sạch để truyền qua Queue Job.
 * =====================================================================
 */
interface AgentExecutionContextContract
{
    /** INPUT: không. OUTPUT: ?int user_id người khởi chạy. */
    public function userId(): ?int;

    /** INPUT: không. OUTPUT: ?int channel_group_id hạch toán chi phí. */
    public function channelGroupId(): ?int;

    /** INPUT: không. OUTPUT: ?string conversation_id đang nối tiếp. */
    public function conversationId(): ?string;

    /**
     * INPUT: không. OUTPUT: array<string, mixed> biến ngữ cảnh runtime.
     */
    public function variables(): array;

    /**
     * INPUT: string $key, mixed $default. OUTPUT: mixed giá trị biến.
     */
    public function variable(string $key, mixed $default = null): mixed;

    /**
     * INPUT: không. OUTPUT: array<string, mixed> biểu diễn tuần tự hóa được.
     */
    public function toArray(): array;
}
