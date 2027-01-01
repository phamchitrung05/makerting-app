<?php

namespace Modules\AiWorkflow\Services\Nodes;

use Modules\AiWorkflow\Enums\WorkflowNodeType;
use Modules\AiWorkflow\Services\Engine\WorkflowStateInterpolator;
use Modules\AiWorkflow\Services\Nodes\Groups\AbstractAiNode;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\DTOs\WorkflowStepResultDto;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\Enums\AiModelTier;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ thực thi `AI Router Node` (`ai_router`).
 * =====================================================================
 *
 * Phân loại ý định tin nhắn của khách hàng sang đúng 1 nhánh (`handle`)
 * đã khai báo trên sơ đồ Canvas:
 * 1. Fast-path từ khóa PHP (`0 token`) khi chỉ có duy nhất 1 nhánh khớp từ khóa rõ ràng.
 * 2. Gọi `CoreAiGatewayContract::executeStructured()` siêu gọn trả JSON
 *    `{ branch, confidence, reason }` và ghi nhận `ai_execution_id` (`ai_runs.id`).
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(), type(), defaultData(), configSchema().
 * - allowedSourceHandles(), validateData(), execute(), classifyMessage().
 * - normalizeBranches(), matchUniqueKeywordBranch().
 * INPUT/OUTPUT CỦA CLASS (tổng thể): cấu hình/ngữ cảnh Workflow → metadata hoặc kết quả bước.
 */
class AiRouterNodeExecutor extends AbstractAiNode
{
    /** INPUT: Các dịch vụ phụ thuộc và tùy chọn. OUTPUT: Đối tượng sẵn sàng thực thi. */
    public function __construct(
        private readonly CoreAiGatewayContract $aiGateway,
        private readonly WorkflowStateInterpolator $interpolator,
    ) {}

    /** INPUT: Không có. OUTPUT: Mã node ổn định lưu trong graph_json. */
    public function type(): string
    {
        return WorkflowNodeType::AiRouter->value;
    }

    /** INPUT: Không có. OUTPUT: Cấu hình mặc định để tạo node mới. */
    public function defaultData(): array
    {
        return [
            'branches'                 => [],
            'enable_keyword_fast_path' => true,
        ];
    }

    /** INPUT: Không có. OUTPUT: Schema cấu hình node cho Canvas. */
    public function configSchema(): array
    {
        return [
            ['key' => 'branches', 'type' => 'branches_list', 'label' => 'Danh sách nhánh phân loại', 'required' => true],
            ['key' => 'enable_keyword_fast_path', 'type' => 'boolean', 'label' => 'Ưu tiên bắt từ khóa nhanh (0 token)'],
            ['key' => 'instruction', 'type' => 'textarea', 'label' => 'Hướng dẫn phân loại bổ sung'],
        ];
    }

    /** INPUT: Cấu hình node. OUTPUT: Các nhánh và cổng fallback tùy chỉnh giống execute(). */
    public function allowedSourceHandles(array $data = []): array
    {
        $handles = [trim((string) ($data['fallback_handle'] ?? '')) ?: 'fallback'];
        if (is_array($data['branches'] ?? null)) {
            foreach ($data['branches'] as $branch) {
                $key = is_array($branch) ? trim((string) ($branch['key'] ?? '')) : '';
                if ($key !== '') {
                    $handles[] = $key;
                }
            }
        }

        return array_values(array_unique($handles));
    }

    /** INPUT: Cấu hình và cờ kiểm định chặt. OUTPUT: Danh sách lỗi cấu hình. */
    public function validateData(array $data, bool $strict): array
    {
        if (! $strict) {
            return [];
        }

        $branches = $data['branches'] ?? [];
        if (! is_array($branches) || $branches === []) {
            return [['code' => 'missing_router_branches', 'message' => 'Node phân loại cần khai báo ít nhất 1 nhánh (`branches`).']];
        }

        $errors = [];
        foreach ($branches as $idx => $branch) {
            $bKey = is_array($branch) ? trim((string) ($branch['key'] ?? '')) : '';
            if ($bKey === '') {
                $errors[] = ['code' => 'invalid_router_branch', 'message' => 'Nhánh thứ ' . ($idx + 1) . ' thiếu mã `key`.'];
            }
        }

        return $errors;
    }

    /** INPUT: Node, state, sự kiện và ngữ cảnh. OUTPUT: DTO kết quả; SIDE EFFECT: thực thi bước Workflow. */
    public function execute(
        array $node,
        array $state,
        WorkflowDispatchInputDto $input,
        array $context = [],
    ): WorkflowStepResultDto {
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
        $branches = $this->normalizeBranches($data['branches'] ?? []);
        $defaultHandle = trim((string) ($data['fallback_handle'] ?? 'fallback')) ?: 'fallback';

        $vars = $this->interpolator->buildContextVariables($state, $input->messageText, $input->payload);
        $message = trim((string) ($vars['message'] ?? ''));

        if ($branches === []) {
            return WorkflowStepResultDto::succeeded(
                nextHandle: $defaultHandle,
                statePatch: ['last_route' => $defaultHandle],
                output: ['branch' => $defaultHandle, 'mode' => 'empty_branches'],
            );
        }

        try {
            $classified = $this->classifyMessage(
                message: $message,
                branches: $branches,
                defaultHandle: $defaultHandle,
                instruction: isset($data['instruction']) ? (string) $data['instruction'] : null,
                enableKeywordFastPath: (bool) ($data['enable_keyword_fast_path'] ?? true),
                providerKey: isset($data['provider_key']) && $data['provider_key'] !== '' ? (string) $data['provider_key'] : null,
                modelId: isset($data['model_id']) && $data['model_id'] !== '' ? (string) $data['model_id'] : null,
                stateSummary: is_array($state['slots'] ?? null) ? $state['slots'] : [],
            );

            return WorkflowStepResultDto::succeeded(
                nextHandle: $classified['branch'],
                statePatch: ['last_route' => $classified['branch']],
                output: $classified,
                aiExecutionId: $classified['ai_run_id'],
            );
        } catch (Throwable $e) {
            if ($this->shouldPropagateTransientAiError($e, $input)) {
                throw $e;
            }

            $wiredHandles = is_array($context['wired_handles'] ?? null) ? $context['wired_handles'] : [];
            if (in_array($defaultHandle, $wiredHandles, true)) {
                return WorkflowStepResultDto::succeeded(
                    nextHandle: $defaultHandle,
                    statePatch: ['last_route' => $defaultHandle],
                    output: [
                        'branch' => $defaultHandle,
                        'mode'   => 'fallback_on_error',
                        'error'  => $e->getMessage(),
                    ],
                );
            }

            return WorkflowStepResultDto::failed('Lỗi phân loại ý định AI Router: ' . $e->getMessage());
        }
    }

    /**
     * Phân loại một tin nhắn vào danh sách nhánh (dùng chung cho `ai_router` và `agent_step` khi resume).
     *
     * @param  list<array{key: string, label: string, description: string, keywords: list<string>}>  $branches
     * @param  array<string, mixed>  $stateSummary
     * @return array{branch: string, mode: string, confidence: float, reason: string, ai_run_id: ?string}
     * INPUT: Tin nhắn, nhánh và tùy chọn AI. OUTPUT: Nhánh và mã lượt AI; SIDE EFFECT: có thể gọi gateway tầng Fast.
     */
    public function classifyMessage(
        string $message,
        array $branches,
        string $defaultHandle = 'fallback',
        ?string $instruction = null,
        bool $enableKeywordFastPath = true,
        ?string $providerKey = null,
        ?string $modelId = null,
        array $stateSummary = [],
    ): array {
        if ($message === '') {
            return [
                'branch'     => $defaultHandle,
                'mode'       => 'empty_message',
                'confidence' => 1.0,
                'reason'     => 'Tin nhắn trống, chuyển sang nhánh mặc định.',
                'ai_run_id'  => null,
            ];
        }

        if ($enableKeywordFastPath) {
            $keywordMatched = $this->matchUniqueKeywordBranch($message, $branches);
            if ($keywordMatched !== null) {
                return [
                    'branch'     => $keywordMatched['branch'],
                    'mode'       => 'keyword_fast_path',
                    'confidence' => 1.0,
                    'reason'     => "Khớp từ khóa rõ ràng `{$keywordMatched['keyword']}`.",
                    'ai_run_id'  => null,
                ];
            }
        }

        $allowedKeys = array_values(array_unique(array_merge(
            array_column($branches, 'key'),
            [$defaultHandle],
        )));

        $branchLines = [];
        foreach ($branches as $b) {
            $desc = $b['description'] !== '' ? $b['description'] : $b['label'];
            $branchLines[] = "- `{$b['key']}` ({$b['label']}): {$desc}";
        }
        $branchLines[] = "- `{$defaultHandle}`: Dùng khi tin nhắn không khớp rõ ràng với bất kỳ nhánh nào ở trên.";

        $systemParts = [
            'Bạn là bộ phân loại ý định tin nhắn chính xác cho quy trình tự động.',
            'Hãy chọn ĐÚNG 1 mã `branch` phù hợp nhất từ danh sách sau:',
            implode("\n", $branchLines),
        ];
        if ($instruction !== null && trim($instruction) !== '') {
            $systemParts[] = 'Hướng dẫn bổ sung: ' . trim($instruction);
        }

        $userParts = ["Tin nhắn khách hàng:\n\"\"\"\n{$message}\n\"\"\""];
        if ($stateSummary !== []) {
            $userParts[] = 'Thông tin đã biết: ' . json_encode($stateSummary, JSON_UNESCAPED_UNICODE);
        }

        $schema = [
            'type'       => 'object',
            'properties' => [
                'branch'     => ['type' => 'string', 'enum' => $allowedKeys],
                'confidence' => ['type' => 'number'],
                'reason'     => ['type' => 'string'],
            ],
            'required'             => ['branch', 'confidence', 'reason'],
            'additionalProperties' => false,
        ];

        $response = $this->aiGateway->executeStructured(new AiStructuredRequest(
            messages: [
                ['role' => 'system', 'content' => implode("\n\n", $systemParts)],
                ['role' => 'user', 'content' => implode("\n\n", $userParts)],
            ],
            schema: $schema,
            options: ['temperature' => 0.1, 'max_tokens' => 250],
            providerKey: $providerKey,
            modelId: $modelId,
            module: 'aiworkflow',
            operation: 'workflow.ai_router',
            tier: AiModelTier::Fast,
        ));

        $aiRunId = $this->resolveGatewayLastRunId($this->aiGateway);
        $parsed = is_array($response->data) ? $response->data : (json_decode($response->text, true) ?: []);
        $rawBranch = trim((string) ($parsed['branch'] ?? ''));
        $chosen = in_array($rawBranch, $allowedKeys, true) ? $rawBranch : $defaultHandle;

        return [
            'branch'     => $chosen,
            'mode'       => 'llm_structured',
            'confidence' => isset($parsed['confidence']) ? (float) $parsed['confidence'] : 0.8,
            'reason'     => trim((string) ($parsed['reason'] ?? '')),
            'ai_run_id'  => $aiRunId,
        ];
    }

    /**
     * @return list<array{key: string, label: string, description: string, keywords: list<string>}>
     * INPUT: Nhánh thô. OUTPUT: Nhánh có khóa, nhãn và từ khóa chuẩn hóa.
     */
    public function normalizeBranches(mixed $rawBranches): array
    {
        if (! is_array($rawBranches)) {
            return [];
        }

        $normalized = [];
        foreach ($rawBranches as $branch) {
            if (! is_array($branch)) {
                continue;
            }
            $key = trim((string) ($branch['key'] ?? ''));
            if ($key === '') {
                continue;
            }

            $rawKeywords = $branch['keywords'] ?? [];
            if (is_string($rawKeywords)) {
                $rawKeywords = array_map('trim', explode(',', $rawKeywords));
            }
            $keywords = is_array($rawKeywords)
                ? array_values(array_filter(array_map(static fn ($k): string => mb_strtolower(trim((string) $k)), $rawKeywords)))
                : [];

            $normalized[] = [
                'key'         => $key,
                'label'       => trim((string) ($branch['label'] ?? $key)),
                'description' => trim((string) ($branch['description'] ?? '')),
                'keywords'    => $keywords,
            ];
        }

        return $normalized;
    }

    /**
     * Chỉ bắt fast-path khi ĐÚNG 1 nhánh khớp từ khóa (nếu từ 2 nhánh trở lên cùng khớp -> để LLM phân xử).
     *
     * @param  list<array{key: string, label: string, description: string, keywords: list<string>}>  $branches
     * @return array{branch: string, keyword: string}|null
     * INPUT: Tin nhắn và nhánh. OUTPUT: Nhánh khớp duy nhất hoặc null.
     */
    private function matchUniqueKeywordBranch(string $message, array $branches): ?array
    {
        $lower = mb_strtolower($message);
        $matched = [];

        foreach ($branches as $branch) {
            foreach ($branch['keywords'] as $kw) {
                if ($kw !== '' && str_contains($lower, $kw)) {
                    $matched[$branch['key']] = $kw;
                    break;
                }
            }
        }

        if (count($matched) === 1) {
            $branchKey = (string) array_key_first($matched);

            return ['branch' => $branchKey, 'keyword' => $matched[$branchKey]];
        }

        return null;
    }
}
