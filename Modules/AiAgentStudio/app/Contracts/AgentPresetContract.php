<?php

namespace Modules\AiAgentStudio\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng khai báo một Agent hệ thống mẫu (Preset).
 * =====================================================================
 *
 * Các module Tầng 4 (`WritingStyle`, `Blog`, `YoutubeIntelligence`...)
 * cài đặt contract này và đăng ký vào `AgentPresetRegistry` lúc `boot()`.
 * `AgentPresetSyncService` đọc registry để tổng hợp vào bảng `ai_agents`
 * (`is_system = true`) mà không ghi đè các tinh chỉnh Admin đã lưu trên UI.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - code()        : mã duy nhất của Agent (vd `writing.sandbox_composer`).
 * - moduleScope() : phạm vi module (vd `writing_style`, `blog`).
 * - definition()  : mảng cấu hình chuẩn để tạo/khôi phục bản ghi `ai_agents`.
 * =====================================================================
 */
interface AgentPresetContract
{
    /** INPUT: không. OUTPUT: string mã Agent duy nhất (<= 80 ký tự). */
    public function code(): string;

    /** INPUT: không. OUTPUT: string phạm vi module (AiAgent::SCOPE_*). */
    public function moduleScope(): string;

    /**
     * CHỨC NĂNG: Trả định nghĩa mặc định cho bản ghi `ai_agents`.
     * INPUT: không.
     * OUTPUT: array{
     *   name: string,
     *   description?: ?string,
     *   system_prompt: string,
     *   temperature?: float,
     *   max_steps?: int,
     *   max_tokens?: int,
     *   enabled_tools_json?: list<string>,
     *   enabled_skills_json?: list<string>,
     *   output_schema_json?: ?array<string, mixed>,
     *   is_active?: bool
     * }.
     */
    public function definition(): array;
}
