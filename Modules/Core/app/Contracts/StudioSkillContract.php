<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng khai báo một Skill bổ sung kiến thức cho AI Agent.
 * =====================================================================
 *
 * Đặt tại `Modules/Core` (Tầng 0) để mọi module nghiệp vụ (Tầng 2 & Tầng 4)
 * đăng ký được Skill dùng chung vào `AiAgentStudio` (Tầng 3) mà không tạo
 * phụ thuộc vòng lặp hay phụ thuộc ngược.
 *
 * Theo cơ chế `HasSkills` của `laravel/ai`, Agent chỉ nhận tóm tắt
 * (`code` + `description`) trước và tự gọi `LoadSkill` để nạp trọn bộ
 * `instructions` khi gặp tác vụ phù hợp, tiết kiệm token và dùng chung
 * cho nhiều Agent khác nhau.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - code()         : mã định danh duy nhất (vd `visual_style.landscape_photography`).
 * - module()       : slug module sở hữu (vd `visualstyle`).
 * - name()         : tên hiển thị tiếng Việt trên giao diện Studio UI.
 * - description()  : mô tả ngắn gọn để Agent quyết định lúc nào cần nạp Skill.
 * - instructions() : nội dung kiến thức chuyên môn (Markdown).
 * - files()        : tài liệu phụ đính kèm tùy chọn (`['file.md' => 'nội dung']`).
 * =====================================================================
 */
interface StudioSkillContract
{
    /** INPUT: không. OUTPUT: string mã Skill duy nhất (chỉ gồm a-z, 0-9, ., _, -). */
    public function code(): string;

    /** INPUT: không. OUTPUT: string slug module sở hữu Skill. */
    public function module(): string;

    /** INPUT: không. OUTPUT: string tên hiển thị tiếng Việt cho Studio UI. */
    public function name(): string;

    /** INPUT: không. OUTPUT: string mô tả ngắn gọn khi nào Agent nên nạp Skill này. */
    public function description(): string;

    /** INPUT: không. OUTPUT: string nội dung hướng dẫn/kiến thức chi tiết (Markdown). */
    public function instructions(): string;

    /**
     * INPUT: không. OUTPUT: array<string, string> tài liệu bổ trợ đính kèm theo Skill.
     */
    public function files(): array;
}
