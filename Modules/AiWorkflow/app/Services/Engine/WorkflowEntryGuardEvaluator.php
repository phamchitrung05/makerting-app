<?php

namespace Modules\AiWorkflow\Services\Engine;

use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Services\AiWorkflowVersionService;
use Modules\Core\Contracts\WorkflowNodeRegistryContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ đánh giá Cổng lọc tín hiệu vào quy trình
 * (`WorkflowEntryGuardEvaluator` — Ưu tiên `0 token` fast-path).
 * =====================================================================
 *
 * Chỉ kiểm tra khi hội thoại CHƯA có `AiWorkflowRun` đang hoạt động:
 * - Nếu Trigger cấu hình `entry_mode = 'always'` -> luôn cho mở phiên.
 * - Nếu Trigger cấu hình `entry_mode = 'buying_signal'`:
 *   1. Khách gửi ảnh/tệp mẫu (`allow_attachment_entry = true`) -> mở phiên ngay (`0 token`).
 *   2. Khớp từ khóa sản phẩm / báo giá / đặt in -> mở phiên ngay (`0 token`).
 *   3. Câu chào xã giao / câu ngắn không tín hiệu ("Alo", "Shop ơi", "Mở tới mấy giờ") -> từ chối mở Run (`0 token`) để nhường Agent kênh trả lời tự do.
 *   4. Câu dài mơ hồ -> nếu bật `ai_entry_fallback`, gọi LLM structured siêu gọn phân loại; nếu tắt -> nhường Agent kênh tự do.
 * =====================================================================
 */
class WorkflowEntryGuardEvaluator
{
    public const ENTRY_MODE_ALWAYS = 'always';

    public const ENTRY_MODE_BUYING_SIGNAL = 'buying_signal';

    /** @var list<string> */
    private const DEFAULT_BUYING_KEYWORDS = [
        'báo giá', 'bao gia', 'giá', 'bao nhiêu', 'bao nhieu',
        'đặt in', 'dat in', 'đặt hàng', 'dat hang', 'đặt làm', 'dat lam', 'mua',
        'in tem', 'tem nhãn', 'tem nhan', 'decal', 'sticker',
        'in ly', 'ly nhựa', 'ly nhua', 'ly pp', 'ly pet', 'cốc nhựa',
        'menu', 'thực đơn', 'tờ rơi', 'namecard', 'hộp giấy', 'túi giấy',
        'thiết kế', 'thiet ke', 'mockup', 'lên mẫu', 'len mau', 'làm mẫu', 'gửi mẫu',
        'số lượng', 'so luong', 'kích thước', 'kich thuoc', 'chất liệu', 'chat lieu',
        'tư vấn in', 'tu van in', 'in ấn', 'in an', 'khiếu nại', 'in lỗi',
    ];

    /** @var list<string> */
    private const SMALLTALK_EXACT_PHRASES = [
        'alo', 'alo em', 'alo shop', 'alo ad', 'alo ban', 'alo bạn',
        'shop oi', 'shop ơi', 'em oi', 'em ơi', 'ad oi', 'ad ơi', 'ban oi', 'bạn ơi',
        'hi', 'hi shop', 'hi em', 'hello', 'hello shop', 'chao shop', 'chào shop',
        'chao em', 'chào em', 'xin chao', 'xin chào', 'chao ban', 'chào bạn', 'chao ad', 'chào ad',
        'da', 'dạ', 'vang', 'vâng', 'ok', 'oke', 'okay', 'cam on', 'cảm ơn', 'thanks', 'tks', 'thank you',
        'co ai khong', 'có ai không', 'co do khong', 'có đó không', 'shop con mo khong', 'shop còn mở không',
    ];

    /** @var list<string> */
    private const GENERAL_INFO_PATTERNS = [
        'mấy giờ mở', 'may gio mo', 'mấy giờ đóng', 'may gio dong',
        'mở cửa tới', 'mo cua toi', 'giờ làm việc', 'gio lam viec',
        'địa chỉ shop', 'dia chi shop', 'shop ở đâu', 'shop o dau', 'địa chỉ ở đâu', 'dia chi o dau',
        'số điện thoại shop', 'hotline',
    ];

    public function __construct(
        private readonly WorkflowNodeRegistryContract $nodeRegistry,
        private readonly AiWorkflowVersionService $versionService,
        private readonly ?CoreAiGatewayContract $aiGateway = null,
    ) {}

    /**
     * CHỨC NĂNG: Đánh giá một tin nhắn đầu vào có đủ tín hiệu mở phiên `AiWorkflowRun` mới hay không.
     *
     * @return array{allow: bool, mode: string, reason: string, matched_keyword: ?string}
     */
    public function evaluate(
        AiWorkflow $workflow,
        int $pinnedVersion,
        WorkflowDispatchInputDto $input,
    ): array {
        if ($input->triggerType !== WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE) {
            return $this->decision(true, 'non_inbox_trigger', 'Trigger không phải tin nhắn Inbox.');
        }

        if ((bool) ($input->payload['bypass_entry_guard'] ?? false)) {
            return $this->decision(true, 'bypassed', 'Bỏ qua Entry Guard theo cờ payload.');
        }

        if (is_array($input->payload['initial_slots'] ?? null) && $input->payload['initial_slots'] !== []) {
            return $this->decision(true, 'initial_slots_seeded', 'Phiên đã truyền sẵn thông số khởi tạo.');
        }

        $triggerData = $this->resolveTriggerConfig($workflow, $pinnedVersion);
        $entryMode = strtolower(trim((string) ($triggerData['entry_mode'] ?? self::ENTRY_MODE_ALWAYS)));

        if ($entryMode !== self::ENTRY_MODE_BUYING_SIGNAL) {
            return $this->decision(true, 'always', 'Chế độ kích hoạt mọi tin nhắn.');
        }

        $allowAttachmentEntry = array_key_exists('allow_attachment_entry', $triggerData)
            ? (bool) $triggerData['allow_attachment_entry']
            : true;
        $rawMessage = trim((string) ($input->messageText ?? ''));

        if (
            $allowAttachmentEntry
            && ((bool) ($input->payload['has_customer_attachments'] ?? false) || str_contains($rawMessage, '[Ảnh khách gửi:'))
        ) {
            return $this->decision(true, 'attachment_fast_path', 'Khách gửi ảnh/tệp mẫu đính kèm.');
        }

        if ($rawMessage === '') {
            return $this->decision(false, 'empty_message', 'Tin nhắn trống, chưa có tín hiệu vào quy trình.');
        }

        $normalized = $this->normalizeText($rawMessage);
        $keywords = $this->resolveBuyingKeywords($triggerData);

        foreach ($keywords as $keyword) {
            if ($keyword !== '' && str_contains($normalized, $keyword)) {
                return $this->decision(
                    true,
                    'keyword_fast_path',
                    "Khớp từ khóa tín hiệu `{$keyword}`.",
                    $keyword,
                );
            }
        }

        if ($this->isPureGreetingOrGeneralInfo($normalized)) {
            return $this->decision(
                false,
                'greeting_or_smalltalk_fast_path',
                'Tin nhắn chào hỏi / hỏi thông tin chung, nhường Agent kênh trả lời tự do.',
            );
        }

        $words = preg_split('/\s+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $hasDigits = preg_match('/\d/', $normalized) === 1;
        if (count($words) <= 3 && ! $hasDigits) {
            return $this->decision(
                false,
                'short_no_signal_fast_path',
                'Câu quá ngắn và chưa có tín hiệu sản phẩm/báo giá.',
            );
        }

        if ((bool) ($triggerData['ai_entry_fallback'] ?? false) && $this->aiGateway !== null) {
            return $this->classifyWithLlm($workflow, $rawMessage, (string) ($triggerData['entry_instruction'] ?? ''));
        }

        return $this->decision(
            false,
            'no_buying_signal',
            'Chưa phát hiện tín hiệu mua hàng/đặt dịch vụ rõ ràng, nhường Agent kênh tự do.',
        );
    }

    /**
     * CHỨC NĂNG: Trích cấu hình node Trigger từ snapshot phiên bản đang ghim (kèm fallback `trigger_config_json`).
     *
     * @return array<string, mixed>
     */
    private function resolveTriggerConfig(AiWorkflow $workflow, int $pinnedVersion): array
    {
        $graph = null;
        if ($pinnedVersion > 0) {
            $ver = $this->versionService->findVersion((int) $workflow->id, $pinnedVersion);
            if ($ver !== null && is_array($ver->graph_json)) {
                $graph = $ver->graph_json;
            }
        }
        if ($graph === null && is_array($workflow->graph_json)) {
            $graph = $workflow->graph_json;
        }

        $baseConfig = is_array($workflow->trigger_config_json) ? $workflow->trigger_config_json : [];
        foreach (is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [] as $node) {
            if (! is_array($node)) {
                continue;
            }
            $nodeType = (string) ($node['type'] ?? '');
            if ($nodeType !== '' && $this->nodeRegistry->isTriggerType($nodeType)) {
                $nodeData = is_array($node['data'] ?? null) ? $node['data'] : [];

                return array_merge($baseConfig, $nodeData);
            }
        }

        return $baseConfig;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa danh sách từ khóa tín hiệu (ưu tiên cấu hình trên node, fallback bộ từ khóa mặc định).
     *
     * @param  array<string, mixed>  $triggerData
     * @return list<string>
     */
    private function resolveBuyingKeywords(array $triggerData): array
    {
        $configured = $triggerData['buying_keywords'] ?? [];
        if (is_string($configured)) {
            $configured = preg_split('/[,;\n]+/u', $configured) ?: [];
        }

        $clean = [];
        if (is_array($configured)) {
            foreach ($configured as $kw) {
                $norm = $this->normalizeText((string) $kw);
                if ($norm !== '') {
                    $clean[] = $norm;
                }
            }
        }

        if ($clean !== []) {
            return array_values(array_unique($clean));
        }

        return array_map(fn (string $kw): string => $this->normalizeText($kw), self::DEFAULT_BUYING_KEYWORDS);
    }

    /**
     * CHỨC NĂNG: Nhận diện `0 token` câu chào xã giao hoặc câu hỏi thông tin chung không cần mở phiên quy trình.
     */
    private function isPureGreetingOrGeneralInfo(string $normalized): bool
    {
        if (in_array($normalized, self::SMALLTALK_EXACT_PHRASES, true)) {
            return true;
        }

        foreach (self::GENERAL_INFO_PATTERNS as $pattern) {
            if (str_contains($normalized, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * CHỨC NĂNG: Gọi phân loại LLM structured siêu gọn cho các câu dài mơ hồ khi bật `ai_entry_fallback`.
     *
     * @return array{allow: bool, mode: string, reason: string, matched_keyword: ?string}
     */
    private function classifyWithLlm(AiWorkflow $workflow, string $message, string $instruction): array
    {
        $systemParts = [
            'Bạn là cổng lọc tín hiệu đầu vào cho quy trình tư vấn bán hàng/dịch vụ: ' . $workflow->name,
            'Trả `should_enter_workflow = true` CHỈ KHI khách hàng đang hỏi mua, hỏi giá, hỏi sản phẩm/dịch vụ, yêu cầu thiết kế/lên mẫu, đặt hàng hoặc khiếu nại đơn.',
            'Trả `should_enter_workflow = false` nếu khách chỉ chào hỏi, hỏi giờ mở cửa/địa chỉ chung chung, tán gẫu hoặc nhắn cảm ơn.',
        ];
        if (trim($instruction) !== '') {
            $systemParts[] = 'Hướng dẫn bổ sung: ' . trim($instruction);
        }

        try {
            $response = $this->aiGateway->executeStructured(new AiStructuredRequest(
                messages: [
                    ['role' => 'system', 'content' => implode("\n", $systemParts)],
                    ['role' => 'user', 'content' => "Tin nhắn khách hàng:\n\"\"\"\n{$message}\n\"\"\""],
                ],
                schema: [
                    'type'       => 'object',
                    'properties' => [
                        'should_enter_workflow' => ['type' => 'boolean'],
                        'reason'                => ['type' => 'string'],
                    ],
                    'required'             => ['should_enter_workflow', 'reason'],
                    'additionalProperties' => false,
                ],
                options: ['temperature' => 0.1, 'max_tokens' => 120],
                module: 'aiworkflow',
                operation: 'workflow.entry_guard',
            ));

            $parsed = is_array($response->data) ? $response->data : (json_decode($response->text, true) ?: []);
            $allow = (bool) ($parsed['should_enter_workflow'] ?? false);
            $reason = trim((string) ($parsed['reason'] ?? '')) ?: ($allow ? 'LLM xác nhận có tín hiệu vào quy trình.' : 'LLM xác nhận chưa cần mở quy trình.');

            return $this->decision($allow, 'llm_structured', $reason);
        } catch (Throwable) {
            return $this->decision(false, 'llm_error_fail_safe', 'Lỗi phân loại cổng vào, chuyển an toàn sang Agent kênh tự do.');
        }
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa chuỗi tiếng Việt về chữ thường, loại dấu câu dư thừa để so khớp ổn định.
     */
    private function normalizeText(string $text): string
    {
        $lower = mb_strtolower(trim($text), 'UTF-8');
        $clean = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $lower) ?? $lower;

        return trim((string) (preg_replace('/\s+/u', ' ', $clean) ?? $clean));
    }

    /**
     * @return array{allow: bool, mode: string, reason: string, matched_keyword: ?string}
     */
    private function decision(bool $allow, string $mode, string $reason, ?string $matchedKeyword = null): array
    {
        return [
            'allow'           => $allow,
            'mode'            => $mode,
            'reason'          => $reason,
            'matched_keyword' => $matchedKeyword,
        ];
    }
}
