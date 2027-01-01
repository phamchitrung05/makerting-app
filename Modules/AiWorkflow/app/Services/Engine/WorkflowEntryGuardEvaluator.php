<?php

namespace Modules\AiWorkflow\Services\Engine;

use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Services\AiWorkflowVersionService;
use Modules\AiWorkflow\Services\Intent\TechnicalNoiseFilter;
use Modules\AiWorkflow\Services\Intent\WorkflowIntentClassifierService;
use Modules\Core\Contracts\WorkflowNodeRegistryContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;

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
 *     2. Bộ lọc kỹ thuật chặn tin rỗng/emoji và câu xã giao đứng độc lập (`0 token`).
 *     3. Khớp từ khóa đường tắt -> mở phiên ngay; câu ngắn không tín hiệu -> từ chối.
 *     4. Mặc định đọc ý định bằng AI theo mục tiêu Workflow; tôn trọng cờ tắt tường minh.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - evaluate(): điểm vào đánh giá tín hiệu mở phiên `AiWorkflowRun` mới.
 * - evaluateConfirmedOrderTurn(): nhánh đánh giá riêng khi hội thoại đã có đơn xác nhận.
 * - matchAdditionalOrderPhrase(): dò cụm từ đặt thêm đơn theo ranh giới từ (loại trừ phủ định).
 * - resolveTriggerConfig() / resolveBuyingKeywords() / noiseDecision(): hỗ trợ lọc nhanh.
 * - classifyWithLlm(): gọi LLM structured phân loại câu mơ hồ hoặc phân biệt đơn mới vs hỏi đơn cũ.
 * - __construct(), normalizeText(), decision(): nhận phụ thuộc, chuẩn hóa và đóng gói kết quả.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Workflow, phiên bản, sự kiện → quyết định mở phiên và lý do.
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

    /** INPUT: Registry, phiên bản, gateway tùy chọn và bộ lọc. OUTPUT: Bộ đánh giá cổng vào. */
    public function __construct(
        private readonly WorkflowNodeRegistryContract $nodeRegistry,
        private readonly AiWorkflowVersionService $versionService,
        private readonly ?CoreAiGatewayContract $aiGateway = null,
        private readonly TechnicalNoiseFilter $noiseFilter = new TechnicalNoiseFilter(),
    ) {}

    /**
     * CHỨC NĂNG: Đánh giá một tin nhắn đầu vào có đủ tín hiệu mở phiên `AiWorkflowRun` mới hay không.
     * INPUT: Workflow, phiên bản ghim, sự kiện. OUTPUT: Quyết định; SIDE EFFECT: có thể gọi AI.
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

        if (($noise = $this->noiseDecision($rawMessage)) !== null) {
            return $noise;
        }

        $normalized = $this->normalizeText($rawMessage);
        $keywords = $this->resolveBuyingKeywords($triggerData);

        foreach ($keywords as $keyword) {
            if ($keyword !== '' && str_contains($normalized, $keyword)) {
                return $this->decision(true, 'keyword_fast_path', "Khớp từ khóa tín hiệu `{$keyword}`.", $keyword);
            }
        }

        $words = preg_split('/\s+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($words) <= 3 && preg_match('/\d/', $normalized) !== 1) {
            return $this->decision(false, 'short_no_signal_fast_path', 'Câu quá ngắn và chưa có tín hiệu sản phẩm/báo giá.');
        }

        $aiFallbackEnabled = array_key_exists('ai_entry_fallback', $triggerData) ? (bool) $triggerData['ai_entry_fallback'] : true;
        if ($aiFallbackEnabled) {
            return $this->classifyWithLlm(
                $workflow, $rawMessage, (string) ($triggerData['entry_instruction'] ?? ''),
                conversationHistoryCompact: (string) ($input->payload['conversation_history_compact'] ?? ''),
            );
        }

        return $this->decision(false, 'no_buying_signal', 'Chưa phát hiện tín hiệu mua hàng/đặt dịch vụ rõ ràng, nhường Agent kênh tự do.');
    }

    /**
     * CHỨC NĂNG: Trích cấu hình node Trigger từ snapshot phiên bản đang ghim (kèm fallback `trigger_config_json`).
     * INPUT: Workflow và phiên bản. OUTPUT: Mảng cấu hình; SIDE EFFECT: đọc snapshot DB.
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
     * INPUT: Cấu hình Trigger. OUTPUT: Từ khóa đã chuẩn hóa.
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

    /** INPUT: Tin gốc. OUTPUT: Quyết định từ chối 0 token hoặc null nếu cần xét tiếp. */
    private function noiseDecision(string $message): ?array
    {
        $mode = match ($this->noiseFilter->isStandaloneGreetingOrFaq($message)) {
            'empty_or_emoji' => 'empty_message',
            'greeting_or_smalltalk' => 'greeting_or_smalltalk_fast_path',
            'short_noise' => 'short_no_signal_fast_path',
            default => null,
        };

        return $mode === null ? null : $this->decision(false, $mode, 'Tin trống hoặc xã giao độc lập, chưa cần mở quy trình.');
    }

    /**
     * CHỨC NĂNG: Đánh giá tin nhắn khi hội thoại ĐÃ có đơn xác nhận (chặn mở lại phiên khi khách chỉ hỏi đơn cũ).
     * INPUT: Workflow, cấu hình, sự kiện, tin gốc. OUTPUT: Quyết định; SIDE EFFECT: có thể gọi AI.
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
        if (($noise = $this->noiseDecision($rawMessage)) !== null) {
            return $noise;
        }

        $matchedAdditionalPhrase = $this->matchAdditionalOrderPhrase($rawMessage);
        if ($matchedAdditionalPhrase !== null) {
            return $this->decision(true, 'additional_order_phrase', "Khách nói rõ muốn đặt thêm đơn mới (`{$matchedAdditionalPhrase}`).", $matchedAdditionalPhrase);
        }

        $normalized = $this->normalizeText($rawMessage);
        $words = preg_split('/\s+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($words) <= 3 && preg_match('/\d/', $normalized) !== 1) {
            return $this->decision(false, 'short_no_signal_fast_path', 'Câu quá ngắn và chưa có tín hiệu đặt thêm đơn mới.');
        }

        $aiFallbackEnabled = array_key_exists('ai_entry_fallback', $triggerData) ? (bool) $triggerData['ai_entry_fallback'] : true;
        if ($aiFallbackEnabled) {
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
     * INPUT: Tin gốc. OUTPUT: Cụm đặt thêm đơn hoặc null.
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
     * INPUT: Workflow, tin, hướng dẫn, cờ đơn cũ và lịch sử. OUTPUT: Quyết định; SIDE EFFECT: gọi CoreAi.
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
        return (new WorkflowIntentClassifierService($this->aiGateway, $this->noiseFilter))->classifyEntryIntent(
            $workflow, $message, [
                'entry_instruction' => $instruction,
                'has_confirmed_order' => $hasConfirmedOrder,
                'conversation_history_compact' => $conversationHistoryCompact,
            ],
        ) + ['matched_keyword' => null];
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa chuỗi tiếng Việt về chữ thường, loại dấu câu dư thừa để so khớp ổn định.
     * INPUT: Văn bản. OUTPUT: Chuỗi đã chuẩn hóa bởi bộ lọc dùng chung.
     */
    private function normalizeText(string $text): string
    {
        return $this->noiseFilter->normalize($text);
    }

    /**
     * INPUT: Cờ cho phép, mode, lý do, từ khóa khớp. OUTPUT: Kết quả cổng vào ổn định.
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
