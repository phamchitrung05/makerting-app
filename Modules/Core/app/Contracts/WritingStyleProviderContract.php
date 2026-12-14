<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract đọc danh mục & biên dịch khối prompt Văn phong
 * (`WritingStyleProviderContract`) cho các module Tầng 2 (`AiAgentStudio`).
 * =====================================================================
 *
 * Bảo đảm kiến trúc phụ thuộc 1 chiều (Tầng 2 chỉ phụ thuộc vào `Modules\Core`,
 * KHÔNG import trực tiếp Model/Service từ Tầng 4 `Modules\WritingStyle`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - listUsableProfiles(): liệt kê các Writing Profile khả dụng (`active`/`analyzed`) phục vụ UI chọn.
 * - profileExistsAndUsable(int $id): kiểm tra ID hồ sơ có tồn tại & đang khả dụng không.
 * - renderPromptSection(int $profileId): biên dịch khối văn phong + câu neo giọng để tiêm vào Agent.
 *
 * INPUT/OUTPUT CỦA INTERFACE (tổng thể):
 * - INPUT : ID hồ sơ văn phong (int).
 * - OUTPUT: danh sách metadata, bool hợp lệ hoặc chuỗi Markdown văn phong.
 * =====================================================================
 */
interface WritingStyleProviderContract
{
    /**
     * CHỨC NĂNG: Trả danh sách hồ sơ văn phong khả dụng cho dropdown cấu hình Agent.
     * INPUT: không.
     * OUTPUT: list<array{id: int, name: string, content_type: string, content_type_label: string}>.
     *
     * @return list<array{id: int, name: string, content_type: string, content_type_label: string}>
     */
    public function listUsableProfiles(): array;

    /**
     * CHỨC NĂNG: Kiểm tra hồ sơ văn phong theo ID có tồn tại và đang khả dụng hay không.
     * INPUT: int $id. OUTPUT: bool.
     */
    public function profileExistsAndUsable(int $id): bool;

    /**
     * CHỨC NĂNG: Biên dịch khối Markdown văn phong chuẩn từ Writing Profile để tiêm vào Agent instructions.
     * INPUT: int $profileId. OUTPUT: ?string (`null` nếu hồ sơ không tồn tại hoặc không khả dụng).
     */
    public function renderPromptSection(int $profileId): ?string;
}
