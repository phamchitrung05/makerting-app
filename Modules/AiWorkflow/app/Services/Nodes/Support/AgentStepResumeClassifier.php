<?php

namespace Modules\AiWorkflow\Services\Nodes\Support;

use Modules\AiWorkflow\Services\Engine\WorkflowRunStateManager;
use Modules\AiWorkflow\Services\Intent\TechnicalNoiseFilter;
use Modules\AiWorkflow\Services\Nodes\AiRouterNodeExecutor;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\Enums\AiModelTier;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ phân loại phản hồi khi `AgentStep` (`wait_for_reply`)
 * tiếp tục chạy (`AgentStepResumeClassifier`).
 * =====================================================================
 *
 * - Khóa ngữ cảnh chữ "Ok / Chốt" theo `confirmation_context` (vd duyệt mẫu vs duyệt giá).
 * - Phát hiện khách đổi thông số cốt lõi trong `watched_slots` ngay ở bước chờ duyệt
 *   chỉ trong 1 lượt gọi LLM structured (kèm fast-path 0 token khi khách chỉ xác nhận ngắn).
 * - Trả về gói `statePatch` chuẩn để cập nhật `slots`, tăng `brief_version`,
 *   vô hiệu hóa các biến phụ thuộc (`invalidate_state_keys`) và rẽ cổng `slot_changed`.
 * CÁC HÀM/METHOD TRONG FILE: __construct(), classify(), classifyCombinedWithSlotCheck(),
 * mayContainSlotChange(), buildEffectiveInstruction(), normalizeStringList(), valuesDiffer().
 * INPUT/OUTPUT CỦA CLASS (tổng thể): phản hồi, cấu hình, state → nhánh và state patch.
 * =====================================================================
 */
class AgentStepResumeClassifier
{
    /** INPUT: Router, gateway và bộ lọc kỹ thuật. OUTPUT: Bộ phân loại phản hồi. */
    public function __construct(
        private readonly AiRouterNodeExecutor $routerExecutor,
        private readonly ?CoreAiGatewayContract $aiGateway = null,
        private readonly TechnicalNoiseFilter $noiseFilter = new TechnicalNoiseFilter(),
    ) {}

    /**
     * CHỨC NĂNG: Phân loại tin nhắn khách trả lời cho `AgentStep` đang neo chờ.
     * INPUT: Tin khách, cấu hình, state và cổng nối. OUTPUT: Nhánh/state patch; SIDE EFFECT: có thể gọi AI.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $state
     * @param  list<string>  $wiredHandles
     * @return array{
     *     is_slot_changed: bool,
     *     branch: string,
     *     mode: string,
     *     confidence: float,
     *     reason: string,
     *     ai_run_id: ?string,
     *     changed_slots: array<string, mixed>,
     *     revision_note: string,
     *     state_patch: array<string, mixed>,
     * }
     */
    public function classify(
        string $message,
        array $data,
        array $state,
        array $wiredHandles,
    ): array {
        $rawRoutes = is_array($data['response_routes'] ?? null) ? $data['response_routes'] : [];
        $branches = $this->routerExecutor->normalizeBranches($rawRoutes);
        $defaultHandle = trim((string) ($data['default_response_handle'] ?? 'next')) ?: 'next';
        $watchedSlots = $this->normalizeStringList($data['watched_slots'] ?? []);
        $invalidateKeys = $this->normalizeStringList($data['invalidate_state_keys'] ?? []);
        $confirmationContext = trim((string) ($data['confirmation_context'] ?? ''));

        $effectiveInstruction = $this->buildEffectiveInstruction(
            isset($data['response_router_instruction']) ? (string) $data['response_router_instruction'] : null,
            $confirmationContext,
        );

        $currentSlots = is_array($state['slots'] ?? null) ? $state['slots'] : [];
        $shouldInspectSlotChanges = $watchedSlots !== []
            && (in_array('slot_changed', $wiredHandles, true) || $invalidateKeys !== [])
            && $this->aiGateway !== null
            && $this->mayContainSlotChange($message);

        if ($shouldInspectSlotChanges) {
            $combined = $this->classifyCombinedWithSlotCheck(
                message: $message,
                branches: $branches,
                defaultHandle: $defaultHandle,
                watchedSlots: $watchedSlots,
                currentSlots: $currentSlots,
                instruction: $effectiveInstruction,
                slotChangeInstruction: isset($data['slot_change_instruction']) ? (string) $data['slot_change_instruction'] : null,
                providerKey: isset($data['provider_key']) && $data['provider_key'] !== '' ? (string) $data['provider_key'] : null,
                modelId: isset($data['model_id']) && $data['model_id'] !== '' ? (string) $data['model_id'] : null,
            );

            if ($combined['is_slot_changed']) {
                $changedSlots = $combined['changed_slots'];
                $slotsMeta = [];
                foreach (array_keys($changedSlots) as $slotKey) {
                    $slotsMeta[$slotKey] = [
                        'status' => WorkflowRunStateManager::SLOT_STATUS_CONFIRMED,
                        'source' => 'customer_revision',
                    ];
                }

                $statePatch = [
                    WorkflowRunStateManager::KEY_SLOTS                 => $changedSlots,
                    WorkflowRunStateManager::KEY_SLOTS_META            => $slotsMeta,
                    WorkflowRunStateManager::PATCH_BUMP_BRIEF_VERSION  => true,
                    WorkflowRunStateManager::PATCH_CONSUME_ATTACHMENTS => true,
                    'last_slot_change'                                 => [
                        'changed_keys'  => array_keys($changedSlots),
                        'revision_note' => $combined['revision_note'],
                        'message'       => $message,
                    ],
                ];

                if ($invalidateKeys !== []) {
                    $statePatch[WorkflowRunStateManager::PATCH_UNSET_KEYS] = $invalidateKeys;
                }

                $targetBranch = in_array('slot_changed', $wiredHandles, true)
                    ? 'slot_changed'
                    : $combined['branch'];

                return [
                    'is_slot_changed' => true,
                    'branch'          => $targetBranch,
                    'mode'            => $combined['mode'],
                    'confidence'      => $combined['confidence'],
                    'reason'          => $combined['reason'],
                    'ai_run_id'       => $combined['ai_run_id'],
                    'changed_slots'   => $changedSlots,
                    'revision_note'   => $combined['revision_note'],
                    'state_patch'     => $statePatch,
                ];
            }

            // Đã gọi LLM 1 lượt rồi -> dùng luôn branch vừa phân loại (không gọi thừa lượt 2).
            return [
                'is_slot_changed' => false,
                'branch'          => $combined['branch'],
                'mode'            => $combined['mode'],
                'confidence'      => $combined['confidence'],
                'reason'          => $combined['reason'],
                'ai_run_id'       => $combined['ai_run_id'],
                'changed_slots'   => [],
                'revision_note'   => '',
                'state_patch'     => ['last_response_route' => $combined['branch']],
            ];
        }

        if ($branches === []) {
            return [
                'is_slot_changed' => false,
                'branch'          => $defaultHandle,
                'mode'            => 'advance_next',
                'confidence'      => 1.0,
                'reason'          => 'Không khai báo response_routes, đi tiếp cổng mặc định.',
                'ai_run_id'       => null,
                'changed_slots'   => [],
                'revision_note'   => '',
                'state_patch'     => ['last_customer_reply' => $message],
            ];
        }

        $classified = $this->routerExecutor->classifyMessage(
            message: $message,
            branches: $branches,
            defaultHandle: $defaultHandle,
            instruction: $effectiveInstruction,
            enableKeywordFastPath: (bool) ($data['enable_keyword_fast_path'] ?? true),
            providerKey: isset($data['provider_key']) && $data['provider_key'] !== '' ? (string) $data['provider_key'] : null,
            modelId: isset($data['model_id']) && $data['model_id'] !== '' ? (string) $data['model_id'] : null,
            stateSummary: $currentSlots,
        );

        return [
            'is_slot_changed' => false,
            'branch'          => $classified['branch'],
            'mode'            => $classified['mode'],
            'confidence'      => $classified['confidence'],
            'reason'          => $classified['reason'],
            'ai_run_id'       => $classified['ai_run_id'],
            'changed_slots'   => [],
            'revision_note'   => '',
            'state_patch'     => ['last_response_route' => $classified['branch']],
        ];
    }

    /**
     * CHỨC NĂNG: Gọi 1 lượt LLM structured tầng Fast để vừa phát hiện đổi thông số `watched_slots`
     * vừa phân nhánh `response_routes` có khóa `confirmation_context`.
     * INPUT: Tin, các nhánh, watched_slots và model. OUTPUT: Thay đổi slot/nhánh; EXCEPTION: lỗi gateway được ném lại.
     *
     * @param  list<array{key: string, label: string, description: string, keywords: list<string>}>  $branches
     * @param  list<string>  $watchedSlots
     * @param  array<string, mixed>  $currentSlots
     * @return array{is_slot_changed: bool, branch: string, mode: string, confidence: float, reason: string, ai_run_id: ?string, changed_slots: array<string, mixed>, revision_note: string}
     */
    private function classifyCombinedWithSlotCheck(
        string $message,
        array $branches,
        string $defaultHandle,
        array $watchedSlots,
        array $currentSlots,
        ?string $instruction,
        ?string $slotChangeInstruction,
        ?string $providerKey,
        ?string $modelId,
    ): array {
        $allowedKeys = array_values(array_unique(array_merge(
            array_column($branches, 'key'),
            [$defaultHandle],
        )));

        $branchLines = [];
        foreach ($branches as $b) {
            $desc = $b['description'] !== '' ? $b['description'] : $b['label'];
            $branchLines[] = "- `{$b['key']}` ({$b['label']}): {$desc}";
        }
        $branchLines[] = "- `{$defaultHandle}`: Mặc định nếu không khớp nhánh cụ thể nào ở trên.";

        $slotProps = [];
        foreach ($watchedSlots as $slotKey) {
            $slotProps[$slotKey] = ['type' => ['string', 'number', 'null']];
        }

        $systemParts = [
            'Bạn là bộ phân tích phản hồi khách hàng ở bước chờ xác nhận trong quy trình bán hàng.',
            'Nhiệm vụ 1: Kiểm tra khách có đang THAY ĐỔI một trong các thông số theo dõi sau hay không: `' . implode('`, `', $watchedSlots) . '`.',
            'Nhận cả thông số định lượng (số lượng, kích thước, chất liệu) và thẩm mỹ/cảm xúc/thiết kế (tông màu, phong cách, bố cục, nội dung chữ) nếu nằm trong watched_slots. Không cần có từ đổi/sửa: "500 cái thôi em", "Cho nền trầm ấm hơn" vẫn có thể là yêu cầu chỉnh thông số.',
            'Nếu có thay đổi -> đặt `has_slot_change = true` và điền GIÁ TRỊ MỚI vào `updated_slots` (chỉ điền các khóa thực sự đổi, khóa không đổi để `null`).',
            'Nhiệm vụ 2: Nếu khách KHÔNG đổi thông số -> chọn ĐÚNG 1 nhánh `branch` từ danh sách:',
            implode("\n", $branchLines),
        ];

        if ($instruction !== null && trim($instruction) !== '') {
            $systemParts[] = trim($instruction);
        }
        if ($slotChangeInstruction !== null && trim($slotChangeInstruction) !== '') {
            $systemParts[] = 'Hướng dẫn bắt đổi thông số: ' . trim($slotChangeInstruction);
        }

        $userParts = [
            "Thông số hiện tại của đơn:\n" . json_encode($currentSlots, JSON_UNESCAPED_UNICODE),
            "Tin nhắn mới của khách:\n\"\"\"\n{$message}\n\"\"\"",
        ];

        $schema = [
            'type'       => 'object',
            'properties' => [
                'has_slot_change' => ['type' => 'boolean'],
                'updated_slots'   => [
                    'type'                 => 'object',
                    'properties'           => $slotProps,
                    'required'             => array_keys($slotProps),
                    'additionalProperties' => false,
                ],
                'revision_note'   => ['type' => 'string'],
                'branch'          => ['type' => 'string', 'enum' => $allowedKeys],
                'confidence'      => ['type' => 'number'],
                'reason'          => ['type' => 'string'],
            ],
            'required'             => ['has_slot_change', 'updated_slots', 'revision_note', 'branch', 'confidence', 'reason'],
            'additionalProperties' => false,
        ];

        $response = $this->aiGateway->executeStructured(new AiStructuredRequest(
            messages: [
                ['role' => 'system', 'content' => implode("\n\n", $systemParts)],
                ['role' => 'user', 'content' => implode("\n\n", $userParts)],
            ],
            schema: $schema,
            options: ['temperature' => 0.1, 'max_tokens' => 320],
            providerKey: $providerKey,
            modelId: $modelId,
            module: 'aiworkflow',
            operation: 'workflow.agent_step_resume',
            tier: AiModelTier::Fast,
        ));

        $aiRunId = method_exists($this->aiGateway, 'lastRun') ? $this->aiGateway->lastRun()?->id : null;
        $parsed = is_array($response->data) ? $response->data : (json_decode($response->text, true) ?: []);

        $rawBranch = trim((string) ($parsed['branch'] ?? ''));
        $chosenBranch = in_array($rawBranch, $allowedKeys, true) ? $rawBranch : $defaultHandle;

        $changedSlots = [];
        $rawUpdated = is_array($parsed['updated_slots'] ?? null) ? $parsed['updated_slots'] : [];
        foreach ($watchedSlots as $slotKey) {
            if (! array_key_exists($slotKey, $rawUpdated)) {
                continue;
            }
            $newVal = $rawUpdated[$slotKey];
            if ($newVal === null || (is_string($newVal) && trim($newVal) === '')) {
                continue;
            }
            $oldVal = $currentSlots[$slotKey] ?? null;
            if ($this->valuesDiffer($oldVal, $newVal)) {
                $changedSlots[$slotKey] = is_string($newVal) ? trim($newVal) : $newVal;
            }
        }

        $hasChange = (bool) ($parsed['has_slot_change'] ?? false) && $changedSlots !== [];

        return [
            'is_slot_changed' => $hasChange,
            'branch'          => $chosenBranch,
            'mode'            => $hasChange ? 'llm_slot_changed' : 'llm_structured',
            'confidence'      => isset($parsed['confidence']) ? (float) $parsed['confidence'] : 0.85,
            'reason'          => trim((string) ($parsed['reason'] ?? '')),
            'ai_run_id'       => $aiRunId,
            'changed_slots'   => $changedSlots,
            'revision_note'   => trim((string) ($parsed['revision_note'] ?? '')),
        ];
    }

    /**
     * INPUT: Tin khách. OUTPUT: Chỉ bỏ qua kiểm tra slot cho tin trống hoặc xác nhận thuần túy theo whitelist.
     */
    private function mayContainSlotChange(string $message): bool
    {
        return ! $this->noiseFilter->isPureShortConfirmation($message) && trim($message) !== '';
    }

    /**
     * CHỨC NĂNG: Tiêm `confirmation_context` vào chỉ dẫn phân nhánh để khóa chặt ngữ cảnh chữ "Ok / Chốt".
     * INPUT: Chỉ dẫn và ngữ cảnh xác nhận. OUTPUT: Prompt bổ sung hoặc null.
     */
    private function buildEffectiveInstruction(?string $baseInstruction, string $confirmationContext): ?string
    {
        $parts = [];
        if ($confirmationContext !== '') {
            $parts[] = "NGỮ CẢNH ĐANG CHỜ KHÁCH XÁC NHẬN: {$confirmationContext}. "
                . 'Nếu khách trả lời ngắn gọn kiểu "ok", "chốt", "duyệt", "được em", chỉ hiểu là đồng ý ĐÚNG với ngữ cảnh này.';
        }
        if ($baseInstruction !== null && trim($baseInstruction) !== '') {
            $parts[] = trim($baseInstruction);
        }

        return $parts !== [] ? implode("\n", $parts) : null;
    }

    /**
     * INPUT: Danh sách hoặc chuỗi phân cách. OUTPUT: Các khóa không rỗng, không trùng.
     * @return list<string>
     */
    private function normalizeStringList(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = preg_split('/[,;\n]+/u', $raw) ?: [];
        }
        if (! is_array($raw)) {
            return [];
        }

        $clean = [];
        foreach ($raw as $item) {
            $val = trim((string) $item);
            if ($val !== '') {
                $clean[] = $val;
            }
        }

        return array_values(array_unique($clean));
    }

    /** INPUT: Giá trị cũ/mới. OUTPUT: Có khác biệt sau chuẩn hóa số và chữ thường. */
    private function valuesDiffer(mixed $old, mixed $new): bool
    {
        if ($old === null) {
            return true;
        }
        if (is_numeric($old) && is_numeric($new)) {
            return (float) $old !== (float) $new;
        }
        if (is_string($old) && is_string($new)) {
            return mb_strtolower(trim($old), 'UTF-8') !== mb_strtolower(trim($new), 'UTF-8');
        }

        return $old !== $new;
    }
}
