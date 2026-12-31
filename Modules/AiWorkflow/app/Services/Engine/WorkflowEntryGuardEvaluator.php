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
 *   + Khi hội thoại ĐÃ có đơn xác nhận (`has_confirmed_order = true`) và không phải
 *     chủ shop gọi (`is_owner_summon`): bỏ qua đường tắt ảnh/từ khóa chung, chỉ mở
 *     khi khách nói rõ muốn đặt thêm đơn mới (hoặc AI fallback xác nhận ý định đơn mới).
 *   + Khi chưa có đơn xác nhận:
 *     1. Khách gửi ảnh/tệp mẫu (`allow_attachment_entry = true`) -> mở phiên ngay (`0 token`).
 *     2. Khớp từ khóa sản phẩm / báo giá / đặt in -> mở phiên ngay (`0 token`).
 *     3. Câu chào xã giao / câu ngắn không tín hiệu ("Alo", "Shop ơi", "Mở tới mấy giờ") -> từ chối mở Run (`0 token`) để nhường Agent kênh trả lời tự do.
 *     4. Câu dài mơ hồ -> nếu bật `ai_entry_fallback`, gọi LLM structured siêu gọn phân loại; nếu tắt -> nhường Agent kênh tự do.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - evaluate(): điểm vào đánh giá tín hiệu mở phiên `AiWorkflowRun` mới.
 * - evaluateConfirmedOrderTurn(): nhánh đánh giá riêng khi hội thoại đã có đơn xác nhận.
 * - matchAdditionalOrderPhrase(): dò cụm từ đặt thêm đơn theo ranh giới từ (loại trừ phủ định).
 * - resolveTriggerConfig() / resolveBuyingKeywords() / isPureGreetingOrGeneralInfo(): hỗ trợ lọc nhanh.
 * - classifyWithLlm(): gọi LLM structured phân loại câu mơ hồ hoặc phân biệt đơn mới vs hỏi đơn cũ.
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

    /** @var list<string> */
    private const ADDITIONAL_ORDER_PHRASES = [
        'đặt thêm đơn', 'dat them don', 'đặt thêm', 'dat them',
        'đặt đơn mới', 'dat don moi', 'lên đơn mới', 'len don moi',
        'làm đơn mới', 'lam don moi', 'thêm 1 đơn', 'them 1 don',
        'thêm một đơn', 'them mot don', 'thêm đơn', 'them don',
        'đặt lại đơn', 'dat lai don', 'đặt tiếp', 'dat tiep',
    ];

    /** @var list<string> */
    private const ADDITIONAL_ORDER_NEGATIONS = [
        'không', 'chưa', 'khỏi', 'đừng', 'ko', 'khong', 'chua',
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
            (bool) ($input->payload['has_confirmed_order'] ?? false)
            && ! (bool) ($input->payload['is_owner_summon'] ?? false)
        ) {
            return $this->evaluateConfirmedOrderTurn($workflow, $triggerData, $input, $rawMessage);
        }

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
                return $this->decision(true, 'keyword_fast_path', "Khớp từ khóa tín hiệu `{$keyword}`.", $keyword);
            }
        }

        if ($this->isPureGreetingOrGeneralInfo($normalized)) {
            return $this->decision(false, 'greeting_or_smalltalk_fast_path', 'Tin nhắn chào hỏi / hỏi thông tin chung, nhường Agent kênh trả lời tự do.');
        }

        $words = preg_split('/\s+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($words) <= 3 && preg_match('/\d/', $normalized) !== 1) {
            return $this->decision(false, 'short_no_signal_fast_path', 'Câu quá ngắn và chưa có tín hiệu sản phẩm/báo giá.');
        }

        if ((bool) ($triggerData['ai_entry_fallback'] ?? false) && $this->aiGateway !== null) {
            return $this->classifyWithLlm($workflow, $rawMessage, (string) ($triggerData['entry_instruction'] ?? ''));
        }

        return $this->decision(false, 'no_buying_signal', 'Chưa phát hiện tín hiệu mua hàng/đặt dịch vụ rõ ràng, nhường Agent kênh tự do.');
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
     * CHỨC NĂNG: Đánh giá tin nhắn khi hội thoại ĐÃ có đơn xác nhận (chặn mở lại phiên khi khách chỉ hỏi đơn cũ).
     *
     * @param  array<string, mixed>  $triggerData
     * @return array{allow: bool, mode: string, reason: string, matched_keyword: ?string}
     */
    private function evaluateConfirmedOrderTurn(
        AiWorkflow $workflow,
        array $triggerData,
        WorkflowDispatchInputDto $input,
        string $rawMessage,
    ): array {
        if ($rawMessage === '') {
            return $this->decision(false, 'empty_message', 'Tin nhắn trống, chưa có tín hiệu vào quy trình.');
        }

        $matchedAdditionalPhrase = $this->matchAdditionalOrderPhrase($rawMessage);
        if ($matchedAdditionalPhrase !== null) {
            return $this->decision(true, 'additional_order_phrase', "Khách nói rõ muốn đặt thêm đơn mới (`{$matchedAdditionalPhrase}`).", $matchedAdditionalPhrase);
        }

        $normalized = $this->normalizeText($rawMessage);
        if ($this->isPureGreetingOrGeneralInfo($normalized)) {
            return $this->decision(false, 'greeting_or_smalltalk_fast_path', 'Tin nhắn chào hỏi / hỏi thông tin chung, nhường Agent kênh trả lời tự do.');
        }

        $words = preg_split('/\s+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($words) <= 3 && preg_match('/\d/', $normalized) !== 1) {
            return $this->decision(false, 'short_no_signal_fast_path', 'Câu quá ngắn và chưa có tín hiệu đặt thêm đơn mới.');
        }

        if ((bool) ($triggerData['ai_entry_fallback'] ?? false) && $this->aiGateway !== null) {
            return $this->classifyWithLlm(
                $workflow,
                $rawMessage,
                (string) ($triggerData['entry_instruction'] ?? ''),
                true,
                (string) ($input->payload['conversation_history_compact'] ?? ''),
            );
        }

        return $this->decision(false, 'confirmed_order_no_new_intent', 'Hội thoại đã có đơn xác nhận và chưa phát hiện ý định đặt thêm đơn mới.');
    }

    /**
     * CHỨC NĂNG: Khớp cụm từ đặt thêm đơn theo ranh giới từ và loại trừ từ phủ định đứng trước (cách tối đa 2 từ).
     */
    private function matchAdditionalOrderPhrase(string $rawMessage): ?string
    {
        $lower = mb_strtolower(trim($rawMessage), 'UTF-8');
        $clauseSeparated = preg_replace('/[.!?;,\r\n]+/u', ' | ', $lower) ?? $lower;
        $cleaned = preg_replace('/[^\p{L}\p{N}\s|]+/u', ' ', $clauseSeparated) ?? $clauseSeparated;
        $haystack = trim((string) (preg_replace('/\s+/u', ' ', $cleaned) ?? $cleaned));
        if ($haystack === '') {
            return null;
        }

        $alternation = implode('|', array_map(
            static fn (string $phrase): string => preg_quote($phrase, '/'),
            self::ADDITIONAL_ORDER_PHRASES,
        ));
        $pattern = '/(?<![\p{L}\p{N}])(?:' . $alternation . ')(?![\p{L}\p{N}])/u';

        if (! preg_match_all($pattern, $haystack, $matches, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        foreach ($matches[0] as [$matchedText, $byteOffset]) {
            $prefix = substr($haystack, 0, (int) $byteOffset);
            $lastSepPos = strrpos($prefix, '|');
            if ($lastSepPos !== false) {
                $prefix = substr($prefix, $lastSepPos + 1);
            }

            $prefix = trim($prefix);
            $prevWords = $prefix === '' ? [] : explode(' ', $prefix);
            $lookbackWindow = array_slice($prevWords, -3);

            if (array_intersect($lookbackWindow, self::ADDITIONAL_ORDER_NEGATIONS) === []) {
                return (string) $matchedText;
            }
        }

        return null;
    }

    /**
     * CHỨC NĂNG: Gọi phân loại LLM structured siêu gọn cho các câu dài mơ hồ khi bật `ai_entry_fallback`.
     *
     * @return array{allow: bool, mode: string, reason: string, matched_keyword: ?string}
     */
    private function classifyWithLlm(
        AiWorkflow $workflow,
        string $message,
        string $instruction,
        bool $hasConfirmedOrder = false,
        string $conversationHistoryCompact = '',
    ): array {
        $systemParts = $hasConfirmedOrder
            ? [
                'Bạn là cổng lọc tín hiệu đầu vào cho quy trình tư vấn bán hàng/dịch vụ: ' . $workflow->name,
                'Khách hàng trong hội thoại này ĐÃ có đơn hàng được xác nhận.',
                'Trả `should_enter_workflow = true` CHỈ KHI khách muốn đặt THÊM một đơn hàng khác (gồm hỏi giá cho sản phẩm hoặc số lượng mới).',
                'Trả `should_enter_workflow = false` khi khách hỏi tiến độ/giao hàng/thanh toán, gửi ảnh chuyển khoản, xin file, sửa đơn cũ, góp ý mẫu, cảm ơn, hoặc khi không chắc chắn.',
            ]
            : [
                'Bạn là cổng lọc tín hiệu đầu vào cho quy trình tư vấn bán hàng/dịch vụ: ' . $workflow->name,
                'Trả `should_enter_workflow = true` CHỈ KHI khách hàng đang hỏi mua, hỏi giá, hỏi sản phẩm/dịch vụ, yêu cầu thiết kế/lên mẫu, đặt hàng hoặc khiếu nại đơn.',
                'Trả `should_enter_workflow = false` nếu khách chỉ chào hỏi, hỏi giờ mở cửa/địa chỉ chung chung, tán gẫu hoặc nhắn cảm ơn.',
            ];
        if (trim($instruction) !== '') {
            $systemParts[] = 'Hướng dẫn bổ sung: ' . trim($instruction);
        }

        $userContent = "Tin nhắn khách hàng:\n\"\"\"\n{$message}\n\"\"\"";
        if ($hasConfirmedOrder) {
            $historySlice = mb_substr(trim($conversationHistoryCompact), -4000, null, 'UTF-8');
            $userContent = $historySlice !== ''
                ? "Lịch sử hội thoại gần đây (chỉ là dữ liệu tham khảo ngữ cảnh):\n\"\"\"\n{$historySlice}\n\"\"\"\n\nTin nhắn mới nhất của khách hàng:\n\"\"\"\n{$message}\n\"\"\""
                : "Tin nhắn mới nhất của khách hàng:\n\"\"\"\n{$message}\n\"\"\"";
        }

        try {
            $response = $this->aiGateway->executeStructured(new AiStructuredRequest(
                messages: [
                    ['role' => 'system', 'content' => implode("\n", $systemParts)],
                    ['role' => 'user', 'content' => $userContent],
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
