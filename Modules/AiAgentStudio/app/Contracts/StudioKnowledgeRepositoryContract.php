<?php

namespace Modules\AiAgentStudio\Contracts;

use Illuminate\Database\Eloquent\Collection;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng Repository Kho Tri thức chung `AiAgentStudio`
 * (`StudioKnowledgeRepositoryContract`).
 * =====================================================================
 *
 * Định nghĩa các phương thức đọc/ghi chuẩn hóa cho bảng
 * `ai_agent_knowledge_items` để mọi Tool trong `AiAgentStudio` và các
 * module cầu nối (như `OmniInbox`) tương tác qua DI Container thay vì
 * phụ thuộc trực tiếp class cụ thể.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - searchForDomains()    : tra cứu & xếp hạng tri thức (`qa`/`guideline`) khóa cứng theo domain.
 * - activeRulesForDomains(): lấy toàn bộ quy tắc hành vi (`rule`) đang duyệt trong domain.
 * - upsertKnowledge()     : tạo mới hoặc cập nhật mục tri thức (hỗ trợ tự ẩn danh PII).
 * - updateById()          : cập nhật mục tri thức theo ID.
 * - deleteOrDisableById() : tắt duyệt (`is_approved = false`) hoặc xóa cứng mục tri thức.
 * - listRecent()          : liệt kê danh sách tri thức gần đây cho Studio Lab / Admin UI.
 * - forSourceRef()        : lấy danh sách tri thức gắn với thực thể nguồn (`source_ref`).
 * - approve() / unapprove(): bật/tắt trạng thái duyệt tri thức.
 * - findById()            : tìm chi tiết 1 mục tri thức theo ID.
 * =====================================================================
 */
interface StudioKnowledgeRepositoryContract
{
    /**
     * CHỨC NĂNG: Tra cứu & chấm điểm tri thức đã duyệt theo danh sách domain được cấp.
     *
     * @param  array<int, string>  $domains
     * @param  array<int, string>  $types
     * @return list<array<string, mixed>>
     */
    public function searchForDomains(
        string $query,
        array $domains,
        array $types = ['qa', 'guideline'],
        int $limit = 5,
        ?int $channelScopeId = null,
        bool $incrementUsage = true,
    ): array;

    /**
     * CHỨC NĂNG: Lấy danh sách quy tắc hành vi (`rule`) đang hiệu lực theo domain.
     *
     * @param  array<int, string>  $domains
     * @return list<array<string, mixed>>
     */
    public function activeRulesForDomains(
        array $domains,
        ?int $channelScopeId = null,
        int $limit = 30,
    ): array;

    /**
     * CHỨC NĂNG: Lưu mới hoặc cập nhật mục tri thức (tự động ẩn danh PII khi `$anonymize = true`).
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $piiContext
     */
    public function upsertKnowledge(
        array $attributes,
        array $piiContext = [],
        bool $anonymize = true,
    ): AiAgentKnowledgeItem;

    /**
     * CHỨC NĂNG: Cập nhật một mục tri thức theo ID.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $piiContext
     */
    public function updateById(
        int $id,
        array $attributes,
        array $piiContext = [],
        bool $anonymize = true,
    ): ?AiAgentKnowledgeItem;

    /**
     * CHỨC NĂNG: Tắt duyệt (`is_approved = false`) hoặc xóa hẳn một mục tri thức theo ID.
     */
    public function deleteOrDisableById(int $id, bool $hardDelete = false): bool;

    /**
     * CHỨC NĂNG: Liệt kê các mục tri thức gần đây phục vụ tra cứu nhanh hoặc màn hình quản trị.
     *
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function listRecent(array $filters = [], int $limit = 20): array;

    /**
     * CHỨC NĂNG: Lấy toàn bộ mục tri thức liên kết với một đối tượng nguồn cụ thể.
     *
     * @return Collection<int, AiAgentKnowledgeItem>
     */
    public function forSourceRef(string $sourceModule, string $sourceRefType, int $sourceRefId): Collection;

    /**
     * CHỨC NĂNG: Phê duyệt mục tri thức để AI được phép tra cứu khi chạy.
     */
    public function approve(int $id, ?int $userId = null): ?AiAgentKnowledgeItem;

    /**
     * CHỨC NĂNG: Gỡ duyệt mục tri thức (tạm ngưng áp dụng).
     */
    public function unapprove(int $id): ?AiAgentKnowledgeItem;

    /**
     * CHỨC NĂNG: Tìm 1 mục tri thức theo ID.
     */
    public function findById(int $id): ?AiAgentKnowledgeItem;
}
