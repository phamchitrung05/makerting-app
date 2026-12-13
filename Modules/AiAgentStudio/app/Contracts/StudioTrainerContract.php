<?php

namespace Modules\AiAgentStudio\Contracts;

use Modules\AiAgentStudio\Ai\Train\StudioTrainCommandDto;
use Modules\AiAgentStudio\DTOs\NaturalTrainInputDto;
use Modules\AiAgentStudio\DTOs\NaturalTrainResultDto;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng dịch vụ Train AI dùng chung toàn hệ thống
 * qua `AiAgentStudio` (`StudioTrainerContract`).
 * =====================================================================
 */
interface StudioTrainerContract
{
    /**
     * CHỨC NĂNG: Điều phối thực thi trọn vẹn mọi lệnh `/` dùng chung (`/help`, `/list`,
     * `/xoa`, `/qa`, `/guide`, `/rule`, `/sua`, `/test`, `/ok`, `/huy`) hoặc tương tác tự nhiên (`@tag` / Reply).
     */
    public function handleCommand(
        StudioTrainCommandDto $cmd,
        NaturalTrainInputDto $input,
        bool $autoApproveExplicitWrite = true,
    ): NaturalTrainResultDto;

    /**
     * CHỨC NĂNG: Phân tích ý định tự nhiên (hỏi thử / dạy hoặc sửa nháp / giải thích)
     * và điều phối tới đúng Agent mục tiêu hoặc Kho Tri thức chung.
     */
    public function handleNaturalTurn(NaturalTrainInputDto $input): NaturalTrainResultDto;

    /**
     * CHỨC NĂNG: Duyệt bản nháp tri thức đang chờ (`is_approved = true`).
     */
    public function approveDraft(int $itemId): NaturalTrainResultDto;

    /**
     * CHỨC NĂNG: Hủy bản nháp tri thức chưa duyệt (xóa hẳn khỏi Kho nếu chưa duyệt).
     */
    public function cancelDraft(int $itemId): NaturalTrainResultDto;

    /**
     * CHỨC NĂNG: Chắt lọc câu dạy thành cấu trúc tri thức chuẩn.
     *
     * @param  list<array{role: string, text: string}>  $transcript
     * @return array{title_or_question: string, condition_text: ?string, content_or_answer: string, category: ?string, tags: list<string>}
     */
    public function extractKnowledge(
        string $type,
        string $instruction,
        array $transcript = [],
        ?string $providerKey = null,
        ?string $modelId = null,
    ): array;

    /**
     * CHỨC NĂNG: Viết lại một mục tri thức sẵn có theo góp ý mới.
     *
     * @return array{title_or_question: string, condition_text: ?string, content_or_answer: string}
     */
    public function rewriteExisting(
        AiAgentKnowledgeItem $item,
        string $editInstruction,
        ?string $providerKey = null,
        ?string $modelId = null,
    ): array;
}
