<?php

namespace Modules\AiAgentStudio\Ai\Train;

use Illuminate\Support\Str;
use Modules\AiAgentStudio\Contracts\StudioKnowledgeRepositoryContract;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\DTOs\NaturalTrainInputDto;
use Modules\AiAgentStudio\DTOs\NaturalTrainResultDto;
use Modules\AiAgentStudio\Enums\KnowledgeSourceType;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ thực thi nhóm lệnh `/` tường minh (`/help`, `/list`,
 * `/xoa`, `/qa`, `/guide`, `/rule`, `/sua`, `/test`) tách khỏi
 * `StudioNaturalTrainer` (`StudioTrainCommandExecutor`).
 * =====================================================================
 */
class StudioTrainCommandExecutor
{
    public function __construct(
        protected readonly StudioKnowledgeExtractor $extractor,
        protected readonly StudioKnowledgeRepositoryContract $knowledgeRepository,
        protected readonly AgentStudioRunner $agentRunner,
    ) {}

    /**
     * CHỨC NĂNG: Trả bảng hướng dẫn train tự nhiên và các lệnh `/` nâng cao.
     */
    public function handleHelp(): NaturalTrainResultDto
    {
        $reply = implode("\n", [
            '📘 HƯỚNG DẪN TRAIN AI TỰ NHIÊN & LỆNH NHANH:',
            '• @tag Bot / @tuvan / @thietke hoặc Reply tin của AI — Hỏi thử cách tư vấn, góp ý sửa câu trả lời (AI tự tóm tắt bản nháp)',
            '• /ok (hoặc /duyet) — Duyệt & áp dụng ngay bản nháp vừa dạy',
            '• /huy (hoặc /bo) — Hủy bản nháp đang chờ duyệt',
            '--- Lệnh nâng cao ---',
            '• /qa [@shop|@tuvan|@thietke] <nội dung> — Dạy nhanh cặp Hỏi–Đáp (đọc 10 tin trên)',
            '• /guide [@domain] <quy chuẩn> — Dạy mẹo / quy chuẩn kỹ thuật',
            '• /rule [@domain] <quy tắc> — Dạy nguyên tắc bắt buộc tiêm thẳng vào prompt AI',
            '• /sua #<id> <nội dung mới> — Sửa nhanh mục tri thức theo ID',
            '• /xoa #<id> — Tạm tắt mục tri thức theo ID (0 tốn LLM)',
            '• /list [domain|từ khóa] — Xem danh sách tri thức gần đây kèm #ID',
            '• /test [@tuvan|@thietke|@agent] <câu hỏi> — Test thử Agent sau mốc /reset',
            '• /reset — Xóa sạch ngữ cảnh phiên /test tiếp theo',
        ]);

        return new NaturalTrainResultDto(
            status: 'ok',
            intent: NaturalTrainResultDto::INTENT_COMMAND,
            reply: $reply,
            command: 'help',
        );
    }

    /**
     * CHỨC NĂNG: Tạm tắt mục tri thức theo ID (`/xoa #<id>` — 0 LLM).
     */
    public function handleDelete(StudioTrainCommandDto $cmd): NaturalTrainResultDto
    {
        if ($cmd->targetId === null || $cmd->targetId <= 0) {
            return new NaturalTrainResultDto(
                status: 'invalid',
                intent: NaturalTrainResultDto::INTENT_COMMAND,
                reply: 'Vui lòng nhập ID cần tắt, ví dụ: `/xoa #12`.',
                command: 'delete',
            );
        }

        $item = $this->knowledgeRepository->findById($cmd->targetId);
        if ($item === null) {
            return new NaturalTrainResultDto(
                status: 'not_found',
                intent: NaturalTrainResultDto::INTENT_COMMAND,
                reply: "Không tìm thấy mục tri thức #{$cmd->targetId}.",
                command: 'delete',
            );
        }

        $this->knowledgeRepository->deleteOrDisableById($cmd->targetId, hardDelete: false);

        return new NaturalTrainResultDto(
            status: 'ok',
            intent: NaturalTrainResultDto::INTENT_COMMAND,
            reply: "🗑️ Đã tạm tắt mục tri thức #{$cmd->targetId} ({$item->knowledge_domain} / {$item->knowledge_type}).",
            command: 'delete',
            itemId: $cmd->targetId,
        );
    }

    /**
     * CHỨC NĂNG: Liệt kê 8 mục tri thức gần đây theo domain / từ khóa (`/list` — 0 LLM).
     */
    public function handleList(StudioTrainCommandDto $cmd): NaturalTrainResultDto
    {
        $filters = [];
        if ($cmd->domainHint !== null) {
            $filters['domains'] = [$cmd->domainHint];
        }
        if ($cmd->body !== '') {
            $filters['search'] = $cmd->body;
        }

        $items = $this->knowledgeRepository->listRecent($filters, 8);
        if ($items === []) {
            return new NaturalTrainResultDto(
                status: 'ok',
                intent: NaturalTrainResultDto::INTENT_COMMAND,
                reply: '📭 Chưa có mục tri thức nào khớp điều kiện.',
                command: 'list',
                items: [],
            );
        }

        $lines = ['📚 Danh sách tri thức gần đây:'];
        foreach ($items as $row) {
            $flag = ! empty($row['is_approved']) ? '✅' : '⏳';
            $title = Str::limit((string) $row['title_or_question'], 70, '...');
            $lines[] = "{$flag} #{$row['id']} [{$row['knowledge_domain']} · {$row['knowledge_type']}] {$title}";
        }

        return new NaturalTrainResultDto(
            status: 'ok',
            intent: NaturalTrainResultDto::INTENT_COMMAND,
            reply: implode("\n", $lines),
            command: 'list',
            items: $items,
        );
    }

    /**
     * CHỨC NĂNG: Lưu tri thức tường minh qua lệnh `/qa`, `/guide`, `/rule`.
     */
    public function handleKnowledgeCreate(
        StudioTrainCommandDto $cmd,
        NaturalTrainInputDto $input,
        string $knowledgeType,
        bool $autoApprove,
    ): NaturalTrainResultDto {
        if ($cmd->body === '') {
            return new NaturalTrainResultDto(
                status: 'invalid',
                intent: NaturalTrainResultDto::INTENT_COMMAND,
                reply: "Vui lòng nhập nội dung sau lệnh `/{$cmd->rawCommand}`, ví dụ: `/{$cmd->rawCommand} @shop <nội dung>`.",
                command: $knowledgeType,
            );
        }

        $domain = $cmd->domainHint ?? $input->defaultDomain;
        $extracted = $this->extractor->extractKnowledge(
            type: $knowledgeType,
            instruction: $cmd->body,
            transcript: $input->transcript,
            providerKey: $input->providerKey,
            modelId: $input->modelId,
        );

        $item = $this->knowledgeRepository->upsertKnowledge([
            'knowledge_domain'  => $domain,
            'knowledge_type'    => $knowledgeType,
            'source_type'       => KnowledgeSourceType::OwnerTraining->value,
            'channel_scope_id'  => $input->channelScopeId,
            'category'          => $extracted['category'],
            'title_or_question' => $extracted['title_or_question'],
            'condition_text'    => $extracted['condition_text'],
            'content_or_answer' => $extracted['content_or_answer'],
            'tags_json'         => $extracted['tags'],
            'source_module'     => $input->sourceModule,
            'source_ref_type'   => $input->sourceRefType,
            'source_ref_id'     => $input->sourceRefId,
            'is_approved'       => $autoApprove,
        ], anonymize: true);

        $statusText = $item->is_approved ? 'Đã duyệt & áp dụng ngay' : 'Đang chờ duyệt trên Web Studio';

        return new NaturalTrainResultDto(
            status: 'ok',
            intent: NaturalTrainResultDto::INTENT_COMMAND,
            reply: "✅ Đã lưu #{$item->id} [{$item->knowledge_domain} · {$item->knowledge_type}] ({$statusText}):\n"
                . "• {$item->title_or_question}\n"
                . "→ {$item->content_or_answer}",
            command: $knowledgeType,
            itemId: (int) $item->id,
        );
    }

    /**
     * CHỨC NĂNG: Cập nhật tri thức sẵn có theo ID (`/sua #<id> <mới>`).
     */
    public function handleEdit(StudioTrainCommandDto $cmd, NaturalTrainInputDto $input): NaturalTrainResultDto
    {
        if ($cmd->targetId === null || $cmd->targetId <= 0 || $cmd->body === '') {
            return new NaturalTrainResultDto(
                status: 'invalid',
                intent: NaturalTrainResultDto::INTENT_COMMAND,
                reply: 'Cú pháp đúng: `/sua #<id> <nội dung cần sửa>`.',
                command: 'edit',
            );
        }

        $existing = $this->knowledgeRepository->findById($cmd->targetId);
        if ($existing === null) {
            return new NaturalTrainResultDto(
                status: 'not_found',
                intent: NaturalTrainResultDto::INTENT_COMMAND,
                reply: "Không tìm thấy mục tri thức #{$cmd->targetId} để cập nhật.",
                command: 'edit',
            );
        }

        $rewritten = $this->extractor->rewriteExisting($existing, $cmd->body, $input->providerKey, $input->modelId);
        $updated = $this->knowledgeRepository->updateById($cmd->targetId, $rewritten, anonymize: true) ?? $existing;

        return new NaturalTrainResultDto(
            status: 'ok',
            intent: NaturalTrainResultDto::INTENT_COMMAND,
            reply: "✏️ Đã cập nhật #{$updated->id} [{$updated->knowledge_domain} · {$updated->knowledge_type}]:\n"
                . "• {$updated->title_or_question}\n"
                . "→ {$updated->content_or_answer}",
            command: 'edit',
            itemId: (int) $updated->id,
        );
    }

    /**
     * CHỨC NĂNG: Chạy thử Agent theo lệnh `/test [@agent] <câu hỏi>` trong sandbox Phòng Train.
     */
    public function handleTest(StudioTrainCommandDto $cmd, NaturalTrainInputDto $input): NaturalTrainResultDto
    {
        if ($cmd->body === '') {
            return new NaturalTrainResultDto(
                status: 'invalid',
                intent: NaturalTrainResultDto::INTENT_COMMAND,
                reply: 'Vui lòng nhập câu hỏi cần test, ví dụ: `/test @tuvan Giá in 500 hộp giấy bao nhiêu?`.',
                command: 'test',
            );
        }

        $agentCode = $cmd->agentHint ?: $input->targetAgentCode;
        $lines = [
            "## PHIÊN TEST AGENT ({$agentCode}) TRONG PHÒNG TRAIN",
            '- Chú ý: Đây là phiên chạy thử trong Phòng Train (`is_training_room = true`). Tuyệt đối không ghi CRM hay báo nhân viên.',
        ];

        if ($input->aiPersonaName !== null && $input->aiPersonaName !== '') {
            $lines[] = "- Tên xưng hô của bạn trên kênh này: {$input->aiPersonaName}.";
        }

        if ($input->transcript !== []) {
            $lines[] = "\nLịch sử phiên test hiện tại (sau mốc reset):";
            foreach ($input->transcript as $entry) {
                $text = trim((string) ($entry['text'] ?? ''));
                if ($text === '') {
                    continue;
                }
                $lines[] = "- [{$entry['role']}]: {$text}";
            }
        }
        $lines[] = "\nCâu hỏi đang test: {$cmd->body}";

        try {
            $result = $this->agentRunner->runSync(new AgentRunInputDto(
                agentCodeOrId: $agentCode,
                prompt: implode("\n", $lines),
                context: new AgentExecutionContext(
                    userId: $input->userId,
                    channelGroupId: $input->channelGroupId,
                    variables: array_merge($input->contextVariables, [
                        'is_training_room'      => true,
                        'allow_knowledge_write' => false,
                    ]),
                ),
                timeout: $input->timeoutSeconds,
                operation: 'training_room_test',
            ));

            $answer = trim((string) ($result->structuredData['reply_text'] ?? $result->text));
            if ($answer === '') {
                $answer = '(Agent không trả về nội dung văn bản.)';
            }

            $attachments = StudioToolAttachmentExtractor::extract($result->toolTraces);

            return new NaturalTrainResultDto(
                status: 'ok',
                intent: NaturalTrainResultDto::INTENT_COMMAND,
                reply: "🧪 [TEST @{$result->agentCode}]\n{$answer}",
                command: 'test',
                agentCode: $result->agentCode,
                attachments: $attachments,
            );
        } catch (Throwable $e) {
            return new NaturalTrainResultDto(
                status: 'error',
                intent: NaturalTrainResultDto::INTENT_COMMAND,
                reply: "❌ Không chạy test được Agent `{$agentCode}`: " . Str::limit($e->getMessage(), 200),
                command: 'test',
                agentCode: $agentCode,
            );
        }
    }
}
