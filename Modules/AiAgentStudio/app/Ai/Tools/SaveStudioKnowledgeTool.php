<?php

namespace Modules\AiAgentStudio\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\AiAgentStudio\Contracts\StudioKnowledgeRepositoryContract;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Enums\KnowledgeSourceType;
use Modules\AiAgentStudio\Enums\KnowledgeType;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `studio.save_knowledge` cho phép AI Training Agent
 * ghi/cập nhật tri thức vào Kho Tri thức chung (`ai_agent_knowledge_items`).
 * =====================================================================
 *
 * Bảo vệ tuyệt đối luồng chat khách hàng: Tool này chỉ cho phép ghi khi
 * ngữ cảnh chạy truyền tường minh `$context->variable('allow_knowledge_write', false) === true`
 * (ví dụ: Phòng Training Chủ Shop hoặc Admin AI Studio Lab). Nếu bị gọi nhầm
 * trong lúc tư vấn khách hàng trực tiếp, tool từ chối cứng ngay ở tầng PHP.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / module() / label() / description() / requiredPermission(): metadata tool.
 * - toSdkTool(AgentExecutionContextContract $context): bọc Tool chuẩn Laravel AI SDK.
 * - execute(array $args, ?AgentExecutionContextContract $context): kiểm tra khóa ghi & lưu DB.
 * - resolveTargetDomain(): xác định và kiểm tra domain ghi hợp lệ theo quyền Agent.
 * - resolveRepository(): lấy `StudioKnowledgeRepositoryContract` từ Container.
 * - encodeJson(): mã hóa JSON UTF-8 an toàn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `$args` (`knowledge_domain`, `knowledge_type`, `title_or_question`, `content_or_answer`, ...)
 *           + `$context` phải có `allow_knowledge_write === true`.
 * - OUTPUT: JSON `{ok: true, item: {...}}` hoặc `{ok: false, blocked: true, error: ...}`.
 * =====================================================================
 */
class SaveStudioKnowledgeTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'studio.save_knowledge';

    public function __construct(
        protected readonly ?StudioKnowledgeRepositoryContract $repository = null,
    ) {}

    /**
     * CHỨC NĂNG: Trả về mã định danh duy nhất của tool.
     * INPUT: không. OUTPUT: string ('studio.save_knowledge').
     */
    public function key(): string
    {
        return self::KEY;
    }

    /**
     * CHỨC NĂNG: Trả về tên module sở hữu tool.
     * INPUT: không. OUTPUT: string ('aiagentstudio').
     */
    public function module(): string
    {
        return 'aiagentstudio';
    }

    /**
     * CHỨC NĂNG: Trả về nhãn hiển thị tiếng Việt trong Studio.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return 'Lưu Kho Tri thức Studio';
    }

    /**
     * CHỨC NĂNG: Trả về mô tả chức năng tool cho AI Training / Admin Studio.
     * INPUT: không. OUTPUT: string.
     */
    public function description(): string
    {
        return 'Lưu mới hoặc cập nhật mục tri thức (QA, Guideline hoặc Rule) vào Kho Tri thức chung. Chỉ hoạt động trong ngữ cảnh Admin/Phòng Training được bật quyền ghi.';
    }

    /**
     * CHỨC NĂNG: Trả về quyền Studio mặc định của tool.
     * INPUT: không. OUTPUT: ?string.
     */
    public function requiredPermission(): ?string
    {
        return 'agent.manage';
    }

    /** CHỨC NĂNG: Phân loại tool dùng chung (`generic`). INPUT: không. OUTPUT: string. */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_GENERIC;
    }

    /** CHỨC NĂNG: Mức tác động ghi dữ liệu nội bộ (`write`). INPUT: không. OUTPUT: string. */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_WRITE;
    }

    /**
     * CHỨC NĂNG: Bọc Tool tương thích Laravel AI SDK kèm `AgentExecutionContextContract`.
     * INPUT: AgentExecutionContextContract $context. OUTPUT: Tool.
     */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        return new class($owner, $context) implements Tool
        {
            public function __construct(
                protected SaveStudioKnowledgeTool $owner,
                protected AgentExecutionContextContract $context,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->execute($request->all(), $this->context);
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'knowledge_domain' => $schema->string()
                        ->description('Nhóm tri thức: "chung_toan_shop", "chuyen_mon_tu_van", "chuyen_mon_thiet_ke" hoặc "noi_bo_quan_ly".'),
                    'knowledge_type' => $schema->string()
                        ->required()
                        ->description('Dạng tri thức: "qa" (Hỏi-Đáp), "guideline" (Hướng dẫn dài) hoặc "rule" (Quy tắc hành vi).'),
                    'title_or_question' => $schema->string()
                        ->required()
                        ->description('Tiêu đề quy tắc/tài liệu hoặc câu hỏi mẫu.'),
                    'content_or_answer' => $schema->string()
                        ->required()
                        ->description('Nội dung tri thức chuẩn, câu trả lời mẫu hoặc quy tắc AI cần tuân theo.'),
                    'condition_text' => $schema->string()
                        ->description('Điều kiện áp dụng (tùy chọn, dùng cho rule/guideline theo ngữ cảnh).'),
                    'category' => $schema->string()
                        ->description('Phân mục gợi ý (vd: Bao gia, In an, Thiet ke, Noi bo).'),
                    'tags' => $schema->string()
                        ->description('Danh sách từ khóa cách nhau bởi dấu phẩy (vd: tem vo, bao gia, gia cong).'),
                    'id' => $schema->integer()
                        ->min(1)
                        ->description('ID mục tri thức có sẵn nếu muốn cập nhật đè bản ghi cũ.'),
                ];
            }
        };
    }

    /**
     * CHỨC NĂNG: Kiểm tra khóa ghi ngữ cảnh (`allow_knowledge_write === true`) và lưu mục tri thức.
     * INPUT: array<string, mixed> $args, ?AgentExecutionContextContract $context.
     * OUTPUT: string (JSON).
     *
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, ?AgentExecutionContextContract $context = null): string
    {
        // Chặn tuyệt đối khi không ở trong ngữ cảnh được phép ghi Kho Tri thức.
        if ($context === null || $context->variable('allow_knowledge_write', false) !== true) {
            return $this->encodeJson([
                'ok'      => false,
                'blocked' => true,
                'error'   => 'Thao tác ghi Kho Tri thức bị chặn trong ngữ cảnh hội thoại khách hàng (thiếu cờ allow_knowledge_write = true).',
            ]);
        }

        $title = trim((string) ($args['title_or_question'] ?? ''));
        $content = trim((string) ($args['content_or_answer'] ?? ''));
        $type = KnowledgeType::tryFrom(strtolower(trim((string) ($args['knowledge_type'] ?? ''))));

        if ($title === '' || $content === '' || $type === null) {
            return $this->encodeJson([
                'ok'    => false,
                'error' => 'Thiếu hoặc sai dữ liệu bắt buộc: knowledge_type (qa/guideline/rule), title_or_question, content_or_answer.',
            ]);
        }

        $domainResult = $this->resolveTargetDomain($args['knowledge_domain'] ?? null, $context);
        if ($domainResult['error'] !== null) {
            return $this->encodeJson([
                'ok'      => false,
                'blocked' => true,
                'error'   => $domainResult['error'],
            ]);
        }

        $sourceTypeRaw = (string) ($args['source_type'] ?? $context->variable('knowledge_source_type', KnowledgeSourceType::StudioLab->value));
        $sourceType = KnowledgeSourceType::tryFrom($sourceTypeRaw) ?? KnowledgeSourceType::StudioLab;

        $piiContext = $context->variable('pii_context', []);
        if (! is_array($piiContext)) {
            $piiContext = [];
        }

        $channelScopeRaw = $args['channel_scope_id'] ?? $context->variable('inbox_channel_id');
        $channelScopeId = is_numeric($channelScopeRaw) && (int) $channelScopeRaw > 0
            ? (int) $channelScopeRaw
            : null;

        $isApproved = array_key_exists('is_approved', $args)
            ? (bool) $args['is_approved']
            : (bool) $context->variable('auto_approve_knowledge_write', true);

        $item = $this->resolveRepository()->upsertKnowledge([
            'id'                => ! empty($args['id']) ? (int) $args['id'] : null,
            'knowledge_domain'  => $domainResult['domain'],
            'knowledge_type'    => $type->value,
            'source_type'       => $sourceType->value,
            'category'          => $args['category'] ?? null,
            'title_or_question' => $title,
            'condition_text'    => $args['condition_text'] ?? null,
            'content_or_answer' => $content,
            'tags'              => $args['tags'] ?? [],
            'source_module'     => $context->variable('knowledge_source_module', 'aiagentstudio'),
            'source_ref_type'   => $context->variable('knowledge_source_ref_type'),
            'source_ref_id'     => $context->variable('knowledge_source_ref_id'),
            'channel_scope_id'  => $channelScopeId,
            'is_approved'       => $isApproved,
            'approved_by'       => $isApproved ? $context->userId() : null,
            'created_by'        => $context->userId(),
        ], $piiContext, anonymize: true);

        return $this->encodeJson([
            'ok'   => true,
            'item' => [
                'id'                => (int) $item->id,
                'knowledge_domain'  => (string) $item->knowledge_domain,
                'knowledge_type'    => (string) $item->knowledge_type,
                'title_or_question' => (string) $item->title_or_question,
                'content_or_answer' => (string) $item->content_or_answer,
                'is_approved'       => (bool) $item->is_approved,
            ],
        ]);
    }

    /**
     * CHỨC NĂNG: Xác định và kiểm tra quyền ghi vào `knowledge_domain` mục tiêu.
     *
     * @return array{domain: string, error: ?string}
     */
    protected function resolveTargetDomain(mixed $rawDomain, AgentExecutionContextContract $context): array
    {
        $requested = trim((string) ($rawDomain ?? ''));
        $allowedRaw = $context->variable('allowed_knowledge_domains');
        $allowAny = (bool) $context->variable('allow_any_knowledge_domain', false);

        $allowed = [];
        if (is_array($allowedRaw)) {
            $valid = KnowledgeDomain::values();
            foreach ($allowedRaw as $d) {
                $val = trim((string) $d);
                if ($val !== '' && in_array($val, $valid, true)) {
                    $allowed[] = $val;
                }
            }
            $allowed = array_values(array_unique($allowed));
        }

        if ($requested === '') {
            $fallback = $allowed[0] ?? KnowledgeDomain::ChungToanShop->value;

            return ['domain' => $fallback, 'error' => null];
        }

        $parsed = KnowledgeDomain::tryFrom($requested);
        if ($parsed === null) {
            return [
                'domain' => KnowledgeDomain::ChungToanShop->value,
                'error'  => "Nhóm tri thức '{$requested}' không hợp lệ.",
            ];
        }

        if (! $allowAny && $allowed !== [] && ! in_array($parsed->value, $allowed, true)) {
            return [
                'domain' => $parsed->value,
                'error'  => "Agent hiện tại không có quyền ghi vào nhóm tri thức '{$parsed->value}'.",
            ];
        }

        return ['domain' => $parsed->value, 'error' => null];
    }

    /**
     * CHỨC NĂNG: Lazy resolve `StudioKnowledgeRepositoryContract` từ Service Container.
     * INPUT: không. OUTPUT: StudioKnowledgeRepositoryContract.
     */
    protected function resolveRepository(): StudioKnowledgeRepositoryContract
    {
        return $this->repository ?? app(StudioKnowledgeRepositoryContract::class);
    }

    /**
     * CHỨC NĂNG: Mã hóa payload JSON UTF-8 an toàn.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function encodeJson(array $payload): string
    {
        return (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
