<?php

namespace Modules\AiAgentStudio\Ai\Train;

use Illuminate\Support\Str;
use Modules\AiAgentStudio\Contracts\StudioKnowledgeRepositoryContract;
use Modules\AiAgentStudio\Contracts\StudioTrainerContract;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\DTOs\NaturalTrainInputDto;
use Modules\AiAgentStudio\DTOs\NaturalTrainResultDto;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Enums\KnowledgeSourceType;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ điều phối trung tâm Train AI bằng ngôn ngữ tự nhiên
 * và duyệt `/ok`, `/huy` trong `AiAgentStudio` (`StudioNaturalTrainer`).
 * =====================================================================
 *
 * Ủy quyền nhóm lệnh `/` tường minh (`/help`, `/list`, `/xoa`, `/qa`,
 * `/guide`, `/rule`, `/sua`, `/test`) sang `StudioTrainCommandExecutor`,
 * giữ class này gọn cho hội thoại tự nhiên đa Agent và luồng nháp `/ok`.
 * =====================================================================
 */
class StudioNaturalTrainer implements StudioTrainerContract
{
    public function __construct(
        protected readonly StudioKnowledgeExtractor $extractor,
        protected readonly StudioKnowledgeRepositoryContract $knowledgeRepository,
        protected readonly AgentStudioRunner $agentRunner,
        protected readonly StudioTrainCommandExecutor $commandExecutor,
    ) {}

    /**
     * CHỨC NĂNG: Điều phối thực thi trọn vẹn mọi lệnh `/` dùng chung hoặc tương tác tự nhiên.
     */
    public function handleCommand(
        StudioTrainCommandDto $cmd,
        NaturalTrainInputDto $input,
        bool $autoApproveExplicitWrite = true,
    ): NaturalTrainResultDto {
        return match ($cmd->command) {
            StudioTrainCommandDto::CMD_HELP          => $this->commandExecutor->handleHelp(),
            StudioTrainCommandDto::CMD_DELETE        => $this->commandExecutor->handleDelete($cmd),
            StudioTrainCommandDto::CMD_LIST          => $this->commandExecutor->handleList($cmd),
            StudioTrainCommandDto::CMD_QA            => $this->commandExecutor->handleKnowledgeCreate($cmd, $input, 'qa', $autoApproveExplicitWrite),
            StudioTrainCommandDto::CMD_GUIDE         => $this->commandExecutor->handleKnowledgeCreate($cmd, $input, 'guideline', $autoApproveExplicitWrite),
            StudioTrainCommandDto::CMD_RULE          => $this->commandExecutor->handleKnowledgeCreate($cmd, $input, 'rule', $autoApproveExplicitWrite),
            StudioTrainCommandDto::CMD_EDIT          => $this->commandExecutor->handleEdit($cmd, $input),
            StudioTrainCommandDto::CMD_TEST          => $this->commandExecutor->handleTest($cmd, $input),
            StudioTrainCommandDto::CMD_APPROVE_DRAFT => $this->approveDraft($cmd->targetId ?? (int) ($input->pendingDraftItemId ?? 0)),
            StudioTrainCommandDto::CMD_CANCEL_DRAFT  => $this->cancelDraft($cmd->targetId ?? (int) ($input->pendingDraftItemId ?? 0)),
            StudioTrainCommandDto::CMD_MENTION       => $this->handleNaturalTurn($input),
            default                                  => new NaturalTrainResultDto(
                status: 'ignored',
                intent: NaturalTrainResultDto::INTENT_COMMAND,
                reply: '',
                command: $cmd->command,
            ),
        };
    }

    /**
     * CHỨC NĂNG: Phân tích ý định tự nhiên của lượt nhắn và điều phối thực thi.
     */
    public function handleNaturalTurn(NaturalTrainInputDto $input): NaturalTrainResultDto
    {
        $targetAgent = AiAgent::query()->where('code', $input->targetAgentCode)->first();
        $pendingDraft = $this->resolvePendingDraft($input->pendingDraftItemId);
        $searchDomains = $this->resolveSearchDomains($targetAgent, $input->defaultDomain);

        $relatedKnowledge = $this->knowledgeRepository->searchForDomains(
            query: $input->message,
            domains: $searchDomains,
            types: ['qa', 'guideline', 'rule'],
            limit: 5,
            channelScopeId: $input->channelScopeId,
            incrementUsage: false,
        );

        $analysis = $this->extractor->analyzeNaturalMessage($input, $pendingDraft, $relatedKnowledge);

        return match ($analysis['intent']) {
            NaturalTrainResultDto::INTENT_SIMULATE => $this->runSimulateTurn($input, $analysis['simulated_customer_question']),
            NaturalTrainResultDto::INTENT_TEACH    => $this->saveOrRefineDraft($input, $targetAgent, $pendingDraft, $analysis),
            default                                => new NaturalTrainResultDto(
                status: 'ok',
                intent: NaturalTrainResultDto::INTENT_EXPLAIN,
                reply: "🤖 [Trainer]\n{$analysis['explanation_reply']}",
                command: 'mention',
                agentCode: $input->targetAgentCode,
            ),
        };
    }

    /**
     * CHỨC NĂNG: Duyệt bản nháp tri thức đang chờ (`is_approved = true`).
     */
    public function approveDraft(int $itemId): NaturalTrainResultDto
    {
        if ($itemId <= 0) {
            return new NaturalTrainResultDto(
                status: 'invalid',
                intent: NaturalTrainResultDto::INTENT_APPROVE,
                reply: 'Hiện chưa có bản nháp tri thức nào đang chờ duyệt. Anh/chị có thể @tag hoặc trả lời tin nhắn của em để dạy trước rồi gõ `/ok` ạ.',
                command: 'ok',
            );
        }

        $item = $this->knowledgeRepository->findById($itemId);
        if ($item === null) {
            return new NaturalTrainResultDto(
                status: 'not_found',
                intent: NaturalTrainResultDto::INTENT_APPROVE,
                reply: "Không tìm thấy bản nháp tri thức #{$itemId} để duyệt.",
                command: 'ok',
                shouldClearPendingDraft: true,
            );
        }

        if ((bool) $item->is_approved) {
            return new NaturalTrainResultDto(
                status: 'ok',
                intent: NaturalTrainResultDto::INTENT_APPROVE,
                reply: "ℹ️ Mục #{$item->id} [{$item->knowledge_domain} · {$item->knowledge_type}] đã được duyệt trước đó rồi ạ.",
                command: 'ok',
                itemId: (int) $item->id,
                approvedItemId: (int) $item->id,
                shouldClearPendingDraft: true,
            );
        }

        $this->knowledgeRepository->approve((int) $item->id);

        return new NaturalTrainResultDto(
            status: 'ok',
            intent: NaturalTrainResultDto::INTENT_APPROVE,
            reply: "✅ Đã duyệt & áp dụng ngay #{$item->id} [{$item->knowledge_domain} · {$item->knowledge_type}]:\n"
                . "• {$item->title_or_question}\n"
                . "→ {$item->content_or_answer}",
            command: 'ok',
            itemId: (int) $item->id,
            approvedItemId: (int) $item->id,
            shouldClearPendingDraft: true,
        );
    }

    /**
     * CHỨC NĂNG: Hủy bản nháp chưa duyệt (xóa hẳn khỏi DB để tránh rác Kho Tri thức).
     */
    public function cancelDraft(int $itemId): NaturalTrainResultDto
    {
        if ($itemId <= 0) {
            return new NaturalTrainResultDto(
                status: 'invalid',
                intent: NaturalTrainResultDto::INTENT_CANCEL,
                reply: 'Hiện chưa có bản nháp tri thức nào đang chờ hủy.',
                command: 'cancel',
            );
        }

        $item = $this->knowledgeRepository->findById($itemId);
        if ($item === null) {
            return new NaturalTrainResultDto(
                status: 'not_found',
                intent: NaturalTrainResultDto::INTENT_CANCEL,
                reply: "Bản nháp #{$itemId} không còn tồn tại (đã được dọn khỏi hàng chờ).",
                command: 'cancel',
                shouldClearPendingDraft: true,
            );
        }

        if ((bool) $item->is_approved) {
            return new NaturalTrainResultDto(
                status: 'invalid',
                intent: NaturalTrainResultDto::INTENT_CANCEL,
                reply: "ℹ️ Mục #{$item->id} đã được duyệt chính thức trước đó; nếu muốn tắt áp dụng hãy dùng `/xoa #{$item->id}`.",
                command: 'cancel',
                shouldClearPendingDraft: true,
            );
        }

        $this->knowledgeRepository->deleteOrDisableById((int) $item->id, hardDelete: true);

        return new NaturalTrainResultDto(
            status: 'ok',
            intent: NaturalTrainResultDto::INTENT_CANCEL,
            reply: "🗑️ Đã hủy bản nháp #{$item->id} (chưa đưa vào Kho Tri thức).",
            command: 'cancel',
            shouldClearPendingDraft: true,
        );
    }

    /** @inheritDoc */
    public function extractKnowledge(
        string $type,
        string $instruction,
        array $transcript = [],
        ?string $providerKey = null,
        ?string $modelId = null,
    ): array {
        return $this->extractor->extractKnowledge($type, $instruction, $transcript, $providerKey, $modelId);
    }

    /** @inheritDoc */
    public function rewriteExisting(
        AiAgentKnowledgeItem $item,
        string $editInstruction,
        ?string $providerKey = null,
        ?string $modelId = null,
    ): array {
        return $this->extractor->rewriteExisting($item, $editInstruction, $providerKey, $modelId);
    }

    protected function runSimulateTurn(NaturalTrainInputDto $input, string $question): NaturalTrainResultDto
    {
        $lines = [
            "## PHIÊN HỎI THỬ AGENT ({$input->targetAgentCode}) TRONG PHÒNG TRAIN",
            '- Chú ý: Đây là lượt hỏi thử từ Chủ shop/Nhân viên (`is_training_room = true`). Hãy trả lời đúng giọng điệu tư vấn thực tế dựa trên Kho Tri thức hiện có; tuyệt đối không ghi CRM hay báo nhân viên.',
        ];

        if ($input->aiPersonaName !== null && $input->aiPersonaName !== '') {
            $lines[] = "- Tên xưng hô của bạn trên kênh này: {$input->aiPersonaName}.";
        }

        if ($input->transcript !== []) {
            $lines[] = "\nNgữ cảnh trao đổi gần đây (sau mốc reset nếu có):";
            foreach ($input->transcript as $entry) {
                $text = trim((string) ($entry['text'] ?? ''));
                if ($text !== '') {
                    $lines[] = "- [{$entry['role']}]: {$text}";
                }
            }
        }

        $lines[] = "\nCâu hỏi cần bạn trả lời thử cho khách: {$question}";

        try {
            $result = $this->agentRunner->runSync(new AgentRunInputDto(
                agentCodeOrId: $input->targetAgentCode,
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
                operation: 'studio_natural_train_simulate',
            ));

            $answer = trim((string) ($result->structuredData['reply_text'] ?? $result->text));
            if ($answer === '') {
                $answer = '(Agent không trả về nội dung văn bản.)';
            }

            $attachments = StudioToolAttachmentExtractor::extract($result->toolTraces);

            return new NaturalTrainResultDto(
                status: 'ok',
                intent: NaturalTrainResultDto::INTENT_SIMULATE,
                reply: "🧪 [Thử trả lời · @{$result->agentCode}]\n{$answer}\n\n💡 Nếu muốn chỉnh lại câu trả lời này, anh/chị hãy Reply trực tiếp tin này để góp ý.",
                command: 'mention',
                agentCode: $result->agentCode,
                attachments: $attachments,
            );
        } catch (Throwable $e) {
            return new NaturalTrainResultDto(
                status: 'error',
                intent: NaturalTrainResultDto::INTENT_SIMULATE,
                reply: "❌ Không chạy thử được Agent `{$input->targetAgentCode}`: " . Str::limit($e->getMessage(), 200),
                command: 'mention',
                agentCode: $input->targetAgentCode,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $analysis
     */
    protected function saveOrRefineDraft(
        NaturalTrainInputDto $input,
        ?AiAgent $targetAgent,
        ?AiAgentKnowledgeItem $pendingDraft,
        array $analysis,
    ): NaturalTrainResultDto {
        $type = (string) ($analysis['knowledge_type'] ?? 'qa');
        $domain = $this->resolveTargetDomain(
            candidate: $analysis['knowledge_domain'] ?? null,
            agent: $targetAgent,
            fallback: $input->defaultDomain,
        );

        if (! empty($analysis['refines_pending_draft']) && $pendingDraft !== null) {
            $rewritten = $this->extractor->rewriteExisting(
                item: $pendingDraft,
                editInstruction: $input->message,
                providerKey: $input->providerKey,
                modelId: $input->modelId,
            );

            $updated = $this->knowledgeRepository->updateById(
                id: (int) $pendingDraft->id,
                attributes: [
                    'knowledge_domain'  => $analysis['knowledge_domain'] ?? $pendingDraft->knowledge_domain,
                    'knowledge_type'    => $analysis['knowledge_type'] ?? $pendingDraft->knowledge_type,
                    'title_or_question' => $rewritten['title_or_question'],
                    'condition_text'    => $rewritten['condition_text'],
                    'content_or_answer' => $rewritten['content_or_answer'],
                    'is_approved'       => false,
                ],
                anonymize: true,
            ) ?? $pendingDraft;

            return new NaturalTrainResultDto(
                status: 'ok',
                intent: NaturalTrainResultDto::INTENT_TEACH,
                reply: $this->formatDraftPreviewReply($updated, isRefinement: true),
                command: 'mention',
                agentCode: $input->targetAgentCode,
                itemId: (int) $updated->id,
                draftItemId: (int) $updated->id,
            );
        }

        $extracted = $this->extractor->extractKnowledge(
            type: $type,
            instruction: $input->message,
            transcript: $input->transcript,
            providerKey: $input->providerKey,
            modelId: $input->modelId,
        );

        $item = $this->knowledgeRepository->upsertKnowledge([
            'knowledge_domain'  => $domain,
            'knowledge_type'    => $type,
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
            'is_approved'       => false,
        ], anonymize: true);

        return new NaturalTrainResultDto(
            status: 'ok',
            intent: NaturalTrainResultDto::INTENT_TEACH,
            reply: $this->formatDraftPreviewReply($item, isRefinement: false),
            command: 'mention',
            agentCode: $input->targetAgentCode,
            itemId: (int) $item->id,
            draftItemId: (int) $item->id,
        );
    }

    protected function resolvePendingDraft(?int $itemId): ?AiAgentKnowledgeItem
    {
        if ($itemId === null || $itemId <= 0) {
            return null;
        }

        $item = $this->knowledgeRepository->findById($itemId);

        return ($item !== null && ! (bool) $item->is_approved) ? $item : null;
    }

    /**
     * @return list<string>
     */
    protected function resolveSearchDomains(?AiAgent $agent, string $defaultDomain): array
    {
        $domains = $agent?->allowedKnowledgeDomains() ?? [];
        if ($domains === []) {
            $domains = [$defaultDomain, KnowledgeDomain::ChungToanShop->value];
        }

        return array_values(array_unique(array_filter($domains)));
    }

    protected function resolveTargetDomain(?string $candidate, ?AiAgent $agent, string $fallback): string
    {
        if ($candidate !== null && in_array($candidate, KnowledgeDomain::values(), true)) {
            return $candidate;
        }

        foreach (($agent?->allowedKnowledgeDomains() ?? []) as $d) {
            if ($d !== KnowledgeDomain::ChungToanShop->value) {
                return $d;
            }
        }

        return in_array($fallback, KnowledgeDomain::values(), true)
            ? $fallback
            : KnowledgeDomain::ChungToanShop->value;
    }

    protected function formatDraftPreviewReply(AiAgentKnowledgeItem $item, bool $isRefinement): string
    {
        $typeLabel = match ($item->knowledge_type) {
            'rule'      => 'Quy tắc bắt buộc (Rule)',
            'guideline' => 'Quy chuẩn (Guideline)',
            default     => 'Cặp Hỏi–Đáp (QA)',
        };
        $header = $isRefinement
            ? "✏️ Em vừa cập nhật bản nháp **{$typeLabel}**"
            : "📝 Em vừa ghi nhận bản nháp **{$typeLabel}**";

        $lines = [
            "{$header} *(chờ duyệt #{$item->id} · {$item->knowledge_domain})*:",
            "• Tình huống / Câu hỏi: {$item->title_or_question}",
        ];
        if (! empty($item->condition_text)) {
            $lines[] = "• Điều kiện: {$item->condition_text}";
        }
        $lines[] = "• Nội dung chuẩn: {$item->content_or_answer}";
        $lines[] = '';
        $lines[] = '👉 Nếu đồng ý duyệt áp dụng luôn, anh/chị nhắn `/ok`; muốn chỉnh thêm cứ trả lời tiếp, hoặc nhắn `/huy` để bỏ ạ.';

        return implode("\n", $lines);
    }
}
