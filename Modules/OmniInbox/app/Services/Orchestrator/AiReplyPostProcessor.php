<?php

namespace Modules\OmniInbox\Services\Orchestrator;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\Models\MediaAsset;
use Modules\OmniInbox\Ai\Tools\ReplyQuoteTool;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ConversationWorkChecklistService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ hậu xử lý đầu ra AI Agent (`parseAgentOutput`, trích
 * xuất ảnh mockup từ tool trace và trích xuất `reply_to_message_id` từ
 * tool `omni_inbox.reply_quote`) tách khỏi `ConversationAiOrchestrator`.
 * =====================================================================
 */
class AiReplyPostProcessor
{
    /** Số giờ coi ảnh bảng giá đã gửi là "vừa gửi"; quá số giờ này thì được gửi lại. */
    private const PRICE_LIST_DEDUP_HOURS = 48;
    /**
     * CHỨC NĂNG: Phân giải đầu ra JSON/text của AI Agent thành cấu trúc chuẩn cho Orchestrator.
     * Khi `$allowAiSilence = false`, vẫn giữ `reply_text` kể cả khi LLM tự trả `should_reply = false`.
     * INPUT: AgentRunResultDto $result, bool $analysisOnly, bool $allowAiSilence.
     * OUTPUT: array{should_reply: bool, silence_reason: string, reply_text: string, summary: string, stage_updates: array<string, bool>, next_actions: list<array{title: string, stage_key: string, category: string, priority: string}>, structured: bool, malformed_json_blocked: bool}.
     *
     * @return array{should_reply: bool, silence_reason: string, reply_text: string, summary: string, stage_updates: array<string, bool>, next_actions: list<array{title: string, stage_key: string, category: string, priority: string}>, structured: bool, malformed_json_blocked: bool}
     */
    public function parseAgentOutput(AgentRunResultDto $result, bool $analysisOnly, bool $allowAiSilence = true): array
    {
        $data = is_array($result->structuredData) && $result->structuredData !== []
            ? $result->structuredData
            : $this->tryDecodeJsonText($result->text);

        if (! is_array($data)) {
            if ($this->looksLikeStructuredPayload($result->text)) {
                return $this->recoverFromMalformedStructuredJson($result, $analysisOnly);
            }

            $plainReply = $analysisOnly ? '' : trim($result->text);

            return [
                'should_reply'           => ! $analysisOnly && $plainReply !== '',
                'silence_reason'         => $analysisOnly ? 'analysis_only' : '',
                'reply_text'             => $plainReply,
                'summary'                => $analysisOnly ? trim($result->text) : '',
                'stage_updates'          => [],
                'next_actions'           => [],
                'structured'             => false,
                'malformed_json_blocked' => false,
            ];
        }

        $shouldReply = $analysisOnly
            ? false
            : (! $allowAiSilence || ! array_key_exists('should_reply', $data) || (bool) $data['should_reply']);
        $silenceReason = trim((string) ($data['silence_reason'] ?? ''));

        $replyText = $shouldReply ? trim((string) ($data['reply_text'] ?? '')) : '';
        if (
            $shouldReply
            && $replyText === ''
            && ! array_key_exists('reply_text', $data)
            && ! $this->looksLikeStructuredPayload($result->text)
        ) {
            $replyText = trim($result->text);
        }

        if ($shouldReply && $replyText !== '' && $this->looksLikeStructuredPayload($replyText)) {
            $nested = $this->tryDecodeJsonText($replyText);
            if (is_array($nested) && isset($nested['reply_text']) && is_string($nested['reply_text'])) {
                $replyText = trim($nested['reply_text']);
            } else {
                $recovered = $this->extractJsonStringField($replyText, 'reply_text');
                $replyText = $recovered !== null ? trim($recovered) : '';
            }
        }

        if ($allowAiSilence && $replyText === '' && $shouldReply && array_key_exists('should_reply', $data) && $silenceReason !== '') {
            $shouldReply = false;
        }

        $summary = trim((string) ($data['summary'] ?? ''));

        $stageUpdates = [];
        if (is_array($data['stage_updates'] ?? null)) {
            foreach (ConversationWorkChecklistService::stageKeys() as $key) {
                if (array_key_exists($key, $data['stage_updates'])) {
                    $stageUpdates[$key] = (bool) $data['stage_updates'][$key];
                }
            }
        }

        $nextActions = [];
        $validStages = ConversationWorkChecklistService::stageKeys();
        if (is_array($data['next_actions'] ?? null)) {
            foreach ($data['next_actions'] as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $nextActions[] = [
                        'title'     => Str::limit(trim($item), 240, ''),
                        'stage_key' => ConversationWorkChecklistService::STAGE_CONSULT_CLOSE,
                        'category'  => 'sales',
                        'priority'  => 'normal',
                    ];
                    continue;
                }

                if (! is_array($item)) {
                    continue;
                }

                $title = trim((string) ($item['title'] ?? ''));
                if ($title === '') {
                    continue;
                }

                $stageKey = (string) ($item['stage_key'] ?? ConversationWorkChecklistService::STAGE_CONSULT_CLOSE);
                if (! in_array($stageKey, $validStages, true)) {
                    $stageKey = ConversationWorkChecklistService::STAGE_CONSULT_CLOSE;
                }

                $category = (string) ($item['category'] ?? 'sales');
                if (! in_array($category, ['sales', 'crm', 'ops'], true)) {
                    $category = 'sales';
                }

                $priority = (string) ($item['priority'] ?? 'normal');
                if (! in_array($priority, ['high', 'normal'], true)) {
                    $priority = 'normal';
                }

                $nextActions[] = [
                    'title'     => Str::limit($title, 240, ''),
                    'stage_key' => $stageKey,
                    'category'  => $category,
                    'priority'  => $priority,
                ];

                if (count($nextActions) >= 4) {
                    break;
                }
            }
        }

        return [
            'should_reply'           => $shouldReply,
            'silence_reason'         => $silenceReason,
            'reply_text'             => ($analysisOnly || ! $shouldReply) ? '' : $replyText,
            'summary'                => $summary,
            'stage_updates'          => $stageUpdates,
            'next_actions'           => $nextActions,
            'structured'             => true,
            'malformed_json_blocked' => false,
        ];
    }

    /**
     * CHỨC NĂNG: Nhận diện văn bản mang dấu hiệu payload JSON Structured Output nội bộ.
     */
    public function looksLikeStructuredPayload(string $text): bool
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return false;
        }

        if (str_starts_with($trimmed, '{') || preg_match('/^```(?:json)?\s*\{/i', $trimmed) === 1) {
            return true;
        }

        if (preg_match('/```(?:json)?\s*\{/i', $trimmed) === 1) {
            return true;
        }

        return preg_match('/"(?:reply_text|next_actions|stage_updates)"\s*:/u', $trimmed) === 1;
    }

    /**
     * CHỨC NĂNG: Phục hồi an toàn `reply_text` và `summary` khi LLM/proxy trả JSON lỗi cú pháp hoặc cụt đuôi.
     *
     * @return array{should_reply: bool, silence_reason: string, reply_text: string, summary: string, stage_updates: array<string, bool>, next_actions: list<array{title: string, stage_key: string, category: string, priority: string}>, structured: bool, malformed_json_blocked: bool}
     */
    public function recoverFromMalformedStructuredJson(AgentRunResultDto $result, bool $analysisOnly): array
    {
        $raw = trim($result->text);
        $recoveredReply = $this->extractJsonStringField($raw, 'reply_text');
        $recoveredSummary = $this->extractJsonStringField($raw, 'summary');

        if (($recoveredReply === null || trim($recoveredReply) === '') && preg_match('/^(.*?)\s*```(?:json)?\s*\{/si', $raw, $leadMatch) === 1) {
            $leadingProse = trim((string) ($leadMatch[1] ?? ''));
            if ($leadingProse !== '' && ! $this->looksLikeStructuredPayload($leadingProse)) {
                $recoveredReply = $leadingProse;
            }
        }

        $cleanReply = $analysisOnly ? '' : trim((string) ($recoveredReply ?? ''));
        $cleanSummary = trim((string) ($recoveredSummary ?? ''));

        Log::warning('OmniInbox: detected malformed structured JSON output from LLM', [
            'execution_id'      => $result->executionId,
            'ai_run_id'         => $result->aiRunId,
            'agent_code'        => $result->agentCode,
            'analysis_only'     => $analysisOnly,
            'recovered_reply'   => $cleanReply !== '',
            'recovered_summary' => $cleanSummary !== '',
            'raw_length'        => mb_strlen($raw),
        ]);

        return [
            'should_reply'           => $cleanReply !== '',
            'silence_reason'         => trim((string) ($this->extractJsonStringField($raw, 'silence_reason') ?? '')),
            'reply_text'             => $cleanReply,
            'summary'                => $cleanSummary,
            'stage_updates'          => [],
            'next_actions'           => [],
            'structured'             => false,
            'malformed_json_blocked' => $cleanReply === '',
        ];
    }

    /**
     * CHỨC NĂNG: Trích xuất và giải mã an toàn giá trị chuỗi của 1 khóa JSON bị cắt cụt phía sau.
     */
    public function extractJsonStringField(string $text, string $fieldKey): ?string
    {
        $pattern = '/"' . preg_quote($fieldKey, '/') . '"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/su';
        if (preg_match($pattern, $text, $match) !== 1) {
            return null;
        }

        $decoded = json_decode('"' . $match[1] . '"', true);

        return is_string($decoded) ? $decoded : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function tryDecodeJsonText(string $text): ?array
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $trimmed, $m) === 1) {
            $trimmed = trim($m[1]);
        }

        if (! str_starts_with($trimmed, '{')) {
            return null;
        }

        $decoded = json_decode($trimmed, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  list<array<string, mixed>>  $toolTraces
     * @return list<array<string, mixed>>
     */
    public function extractGeneratedAttachments(array $toolTraces): array
    {
        $attachments = [];
        $seenAssetIds = [];
        $autoAttachTools = ['media.generate_image', 'media.attach_library_image', 'order.render_quote_image'];
        foreach ($toolTraces as $trace) {
            $toolKey = (string) ($trace['tool_key'] ?? '');
            if (! in_array($toolKey, $autoAttachTools, true) || ($trace['status'] ?? '') !== 'ok') {
                continue;
            }

            $rawPreview = (string) ($trace['result_preview'] ?? '');
            $decoded = is_array($trace['result_data'] ?? null)
                ? $trace['result_data']
                : json_decode($rawPreview, true);

            if (is_array($decoded) && array_key_exists('ok', $decoded) && $decoded['ok'] === false) {
                continue;
            }

            // Hỗ trợ 1 lượt gọi tool trả nhiều ảnh (vd `media.attach_library_image` gửi nhiều ảnh bảng giá cùng lúc).
            if (is_array($decoded['attachments'] ?? null) && $decoded['attachments'] !== []) {
                foreach ($decoded['attachments'] as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $itemAssetId = isset($item['media_asset_id']) ? (int) $item['media_asset_id'] : null;
                    $itemUrl = isset($item['url']) ? trim((string) $item['url']) : '';
                    if ($itemAssetId) {
                        if (isset($seenAssetIds[$itemAssetId])) {
                            continue;
                        }
                        $seenAssetIds[$itemAssetId] = true;
                        if (class_exists(MediaAsset::class)) {
                            $asset = MediaAsset::query()->find($itemAssetId);
                            if ($asset !== null) {
                                $dto = MediaItemDto::fromModel($asset);
                                $attachments[] = [
                                    'type'           => $dto->kind === MediaAsset::KIND_IMAGE ? 'image' : 'file',
                                    'media_asset_id' => $dto->id,
                                    'url'            => $dto->url,
                                    'name'           => $dto->title,
                                    'folder'         => $dto->folder,
                                    'mime'           => $dto->mime,
                                    'source_tool'    => $toolKey,
                                ];
                                continue;
                            }
                        }
                    }
                    if ($itemUrl !== '') {
                        $attachments[] = [
                            'type'        => (string) ($item['type'] ?? 'image'),
                            'url'         => $itemUrl,
                            'name'        => isset($item['name']) ? (string) $item['name'] : null,
                            'folder'      => isset($item['folder']) ? (string) $item['folder'] : null,
                            'source_tool' => $toolKey,
                        ];
                    }
                }
                continue;
            }

            $mediaAssetId = is_array($decoded) && isset($decoded['media_asset_id'])
                ? (int) $decoded['media_asset_id']
                : null;
            if ($mediaAssetId === null && preg_match('/"media_asset_id"\s*:\s*(\d+)/', $rawPreview, $m)) {
                $mediaAssetId = (int) $m[1];
            }

            $url = is_array($decoded) && isset($decoded['url']) ? trim((string) $decoded['url']) : '';

            if ($mediaAssetId) {
                if (isset($seenAssetIds[$mediaAssetId])) {
                    continue;
                }
                $seenAssetIds[$mediaAssetId] = true;

                if (class_exists(MediaAsset::class)) {
                    $asset = MediaAsset::query()->find($mediaAssetId);
                    if ($asset !== null) {
                        $dto = MediaItemDto::fromModel($asset);
                        $attachments[] = [
                            'type'           => $dto->kind === MediaAsset::KIND_IMAGE ? 'image' : 'file',
                            'media_asset_id' => $dto->id,
                            'url'            => $dto->url,
                            'name'           => $dto->title,
                            'folder'         => $dto->folder,
                            'mime'           => $dto->mime,
                            'source_tool'    => $toolKey,
                        ];
                        continue;
                    }
                }
            }

            if ($url !== '') {
                $attachments[] = [
                    'type'        => 'image',
                    'url'         => $url,
                    'source_tool' => $toolKey,
                ];
            }
        }

        return $attachments;
    }

    /**
     * CHỨC NĂNG: Chốt chặn cứng chống gửi lặp Ảnh Báo Giá / Bảng Giá (`media.attach_library_image`)
     * trong cùng 1 hội thoại — kể cả khi AI hoặc Chủ shop/Nhân viên đã gửi ảnh báo giá trước đó.
     * Cho phép gửi lại khi tin nhắn mới nhất của khách yêu cầu gửi lại rõ ràng, HOẶC khi
     * Chủ shop/Nhân viên vừa nhắn chỉ thị yêu cầu gửi/gửi lại bảng giá trong lượt hiện tại.
     * Không bao giờ chặn Ảnh Đơn Đặt Hàng (`order.render_quote_image`) hay ảnh mockup (`media.generate_image`).
     *
     * @param  list<array<string, mixed>>  $attachments
     * @param  array<string, mixed>  $windowBundle
     * @return list<array<string, mixed>>
     */
    public function filterDuplicatePriceListAttachments(
        array $attachments,
        InboxConversation $conversation,
        array $windowBundle = [],
    ): array {
        if ($attachments === []) {
            return [];
        }

        if ($this->latestTurnRequestsPriceListResend($windowBundle)) {
            return $attachments;
        }

        $priorState = $this->inspectPriorPriceListHistory((int) $conversation->id);
        if ($priorState['sent_asset_ids'] === [] && $priorState['untracked_groups'] === []) {
            return $attachments;
        }

        $filtered = [];
        foreach ($attachments as $att) {
            if (! is_array($att)) {
                continue;
            }

            if (! $this->isPriceListLibraryAttachment($att)) {
                $filtered[] = $att;
                continue;
            }

            // 1. Đúng ảnh này đã gửi rồi -> chặn.
            $assetId = isset($att['media_asset_id']) && is_numeric($att['media_asset_id'])
                ? (int) $att['media_asset_id']
                : null;
            if ($assetId !== null && in_array($assetId, $priorState['sent_asset_ids'], true)) {
                continue;
            }

            // 2. Chủ shop / nhân viên đã tự gửi bảng giá cùng nhóm sản phẩm -> chặn.
            if (in_array($this->priceListGroup($att), $priorState['untracked_groups'], true)) {
                continue;
            }

            $filtered[] = $att;
        }

        return $filtered;
    }

    /**
     * @param  array<string, mixed>  $att
     */
    private function isPriceListLibraryAttachment(array $att): bool
    {
        $sourceTool = strtolower(trim((string) ($att['source_tool'] ?? '')));
        if (in_array($sourceTool, ['order.render_quote_image', 'media.generate_image'], true)) {
            return false;
        }

        $folder = Str::ascii(mb_strtolower(trim((string) ($att['folder'] ?? '')), 'UTF-8'));
        if ($folder !== '' && str_contains($folder, 'don dat hang')) {
            return false;
        }

        if ($folder !== '' && (str_contains($folder, 'bao gia') || str_contains($folder, 'bang gia'))) {
            return true;
        }

        $name = Str::ascii(mb_strtolower(trim((string) ($att['title'] ?? ($att['name'] ?? ''))), 'UTF-8'));
        if ($name !== '' && (str_contains($name, 'phieu bao gia') || str_contains($name, 'don dat hang'))) {
            return false;
        }

        return $name !== '' && str_contains($name, 'bang gia');
    }

    /**
     * - `sent_asset_ids`: ID ảnh lấy từ thư viện bảng giá đã gửi -> so khớp chính xác từng ảnh.
     * - `untracked_groups`: nhóm sản phẩm của ảnh bảng giá không rõ ID thư viện
     *   (vd chủ shop tự gửi từ Zalo) -> so khớp theo nhóm sản phẩm.
     *
     * @return array{sent_asset_ids: list<int>, untracked_groups: list<string>}
     */
    private function inspectPriorPriceListHistory(int $conversationId): array
    {
        $sentAssetIds = [];
        $untrackedGroups = [];
        $cutoff = now()->subHours(self::PRICE_LIST_DEDUP_HOURS);

        $outboundMsgs = InboxMessage::query()
            ->where('conversation_id', $conversationId)
            ->where('direction', MessageDirection::Outbound->value)
            ->whereNotNull('attachments_json')
            ->where(static function ($q) use ($cutoff): void {
                $q->whereNull('sent_at')->orWhere('sent_at', '>=', $cutoff);
            })
            ->where(static function ($q): void {
                $q->whereNull('delivery_status')
                    ->orWhere('delivery_status', '!=', MessageDeliveryStatus::Failed->value);
            })
            ->orderByDesc('id')
            ->limit(40)
            ->get(['id', 'attachments_json']);

        foreach ($outboundMsgs as $msg) {
            $atts = is_array($msg->attachments_json) ? $msg->attachments_json : [];
            foreach ($atts as $att) {
                if (! is_array($att)) {
                    continue;
                }

                // Không bao giờ tính Ảnh Đơn Đặt Hàng (`order.render_quote_image`) hay ảnh mockup là Ảnh Báo Giá thư viện.
                $sourceTool = strtolower(trim((string) ($att['source_tool'] ?? '')));
                $folder = Str::ascii(mb_strtolower(trim((string) ($att['folder'] ?? '')), 'UTF-8'));
                if (
                    in_array($sourceTool, ['order.render_quote_image', 'media.generate_image'], true)
                    || ($folder !== '' && str_contains($folder, 'don dat hang'))
                ) {
                    continue;
                }

                $isPriceList = $this->isPriceListLibraryAttachment($att);
                if (! $isPriceList) {
                    $vision = Str::ascii(mb_strtolower(trim((string) ($att['ai_vision_summary'] ?? '')), 'UTF-8'));
                    $isPriceList = $vision !== ''
                        && preg_match('/\b(phieu bao gia|don dat hang|ma #?odr-|#odr-)\b/', $vision) !== 1
                        && preg_match('/\b(bang gia|combo 500|combo 1\.?000|gia in decal)\b/', $vision) === 1;
                }
                if (! $isPriceList) {
                    continue;
                }

                $assetId = isset($att['media_asset_id']) && is_numeric($att['media_asset_id'])
                    ? (int) $att['media_asset_id']
                    : 0;
                $isFromLibrary = $sourceTool === 'media.attach_library_image'
                    || str_contains($folder, 'bao gia')
                    || str_contains($folder, 'bang gia');

                if ($assetId > 0) {
                    $sentAssetIds[] = $assetId;
                }
                if ($assetId <= 0 || ! $isFromLibrary) {
                    $untrackedGroups[] = $this->priceListGroup($att);
                }
            }
        }

        return [
            'sent_asset_ids'   => array_values(array_unique($sentAssetIds)),
            'untracked_groups' => array_values(array_unique($untrackedGroups)),
        ];
    }

    /**
     * CHỨC NĂNG: Nhận diện nhóm sản phẩm của ảnh bảng giá qua tên, thư mục và mô tả Vision.
     *
     * @param  array<string, mixed>  $att
     */
    private function priceListGroup(array $att): string
    {
        $text = Str::ascii(mb_strtolower(implode(' ', [
            (string) ($att['title'] ?? ''),
            (string) ($att['name'] ?? ''),
            (string) ($att['folder'] ?? ''),
            (string) ($att['ai_vision_summary'] ?? ''),
        ]), 'UTF-8'));

        return match (true) {
            preg_match('/\b(name\s*card|card\s*visit|danh thiep|the tich diem)\b/', $text) === 1    => 'name_card',
            preg_match('/\b(tem|decal|sticker|nhan dan|combo 500|combo 1\.?000)\b/', $text) === 1 => 'tem_nhan',
            default                                                                              => 'khac',
        };
    }

    /**
     * @param  array<string, mixed>  $windowBundle
     */
    private function latestTurnRequestsPriceListResend(array $windowBundle): bool
    {
        $all = $windowBundle['all'] ?? null;
        if (! is_iterable($all)) {
            return false;
        }

        $recentInboundTexts = [];
        $recentStaffTexts = [];
        $seenCustomerInbound = false;
        $messages = $all instanceof \Illuminate\Support\Collection ? $all->reverse() : array_reverse((array) $all);

        foreach ($messages as $msg) {
            if (! $msg instanceof InboxMessage) {
                continue;
            }

            $senderType = (string) ($msg->sender_type ?? '');
            if (in_array($senderType, [MessageSenderType::AiAuto->value, MessageSenderType::System->value], true)) {
                break;
            }

            if ($msg->direction === MessageDirection::Outbound->value) {
                // Nếu đã gặp tin khách nhắn mới hơn ở dưới -> dừng tại mốc nhân viên cũ trước đó.
                if ($seenCustomerInbound) {
                    break;
                }

                if ($senderType === MessageSenderType::Staff->value) {
                    $staffText = trim((string) ($msg->content ?? ''));
                    if ($staffText !== '') {
                        $recentStaffTexts[] = $staffText;
                    }
                    continue;
                }

                break;
            }

            $seenCustomerInbound = true;
            $text = trim((string) ($msg->content ?? ''));
            if ($text !== '') {
                $recentInboundTexts[] = $text;
            }
        }

        // Ưu tiên lệnh trực tiếp của Chủ shop / Nhân viên ở lượt hiện tại (vd "@Hoa gửi bảng giá combo tem nhãn", "@Hoa gửi lại ảnh báo giá")
        if ($recentStaffTexts !== []) {
            $staffCombined = Str::ascii(mb_strtolower(implode(' ', $recentStaffTexts), 'UTF-8'));
            if (preg_match(
                '/(gui|cho\s+(?:khach|minh|em|anh|chi)|dua|xem).{0,30}(bang\s*gia|anh\s*bao\s*gia|bao\s*gia|combo\s*tem)|(bang\s*gia|anh\s*bao\s*gia).{0,30}(gui|lai|combo|a3|tem)/i',
                $staffCombined
            ) === 1) {
                return true;
            }
        }

        if ($recentInboundTexts === []) {
            return false;
        }

        $combined = Str::ascii(mb_strtolower(implode(' ', $recentInboundTexts), 'UTF-8'));

        return preg_match(
            '/(gui\s+lai|xem\s+lai|cho\s+(?:minh|em|anh|chi|toi)\s+lai|xin\s+lai|khong\s+thay\s+anh|ko\s+thay\s+anh|k\s+thay\s+anh|chua\s+thay\s+anh|bi\s+troi|troi\s+mat).{0,30}(bang\s*gia|anh\s*bao\s*gia|bao\s*gia|anh\s*gia|hinh\s*gia|anh)?|(bang\s*gia|anh\s*bao\s*gia|bao\s*gia).{0,25}(gui\s+lai|xem\s+lai|lan\s+nua|lai\s+giup)/i',
            $combined
        ) === 1;
    }

    /**
     * @param  list<array<string, mixed>>  $toolTraces
     * @return array<int, int>
     */
    public function extractReplyQuotes(array $toolTraces, int $conversationId): array
    {
        $rawQuotes = [];
        foreach ($toolTraces as $trace) {
            if (($trace['tool_key'] ?? '') !== ReplyQuoteTool::KEY || ($trace['status'] ?? '') !== 'ok') {
                continue;
            }

            $rawPreview = (string) ($trace['result_preview'] ?? '');
            $decoded = is_array($trace['result_data'] ?? null)
                ? $trace['result_data']
                : json_decode($rawPreview, true);

            if (is_array($decoded) && array_key_exists('ok', $decoded) && ! $decoded['ok']) {
                continue;
            }

            $replyToId = is_array($decoded) && isset($decoded['reply_to_message_id']) && is_numeric($decoded['reply_to_message_id'])
                ? (int) $decoded['reply_to_message_id']
                : null;
            if ($replyToId === null && preg_match('/"reply_to_message_id"\s*:\s*(\d+)/', $rawPreview, $m)) {
                $replyToId = (int) $m[1];
            }
            if ($replyToId === null || $replyToId <= 0) {
                continue;
            }

            $bubbleIndex = is_array($decoded) && isset($decoded['bubble_index']) && is_numeric($decoded['bubble_index'])
                ? max(1, min(3, (int) $decoded['bubble_index']))
                : 1;
            if (! is_array($decoded) && preg_match('/"bubble_index"\s*:\s*(\d+)/', $rawPreview, $bm)) {
                $bubbleIndex = max(1, min(3, (int) $bm[1]));
            }

            $rawQuotes[$bubbleIndex - 1] = $replyToId;
        }

        if ($rawQuotes === []) {
            return [];
        }

        $validIds = InboxMessage::query()
            ->where('conversation_id', $conversationId)
            ->whereIn('id', array_values(array_unique($rawQuotes)))
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $validMap = array_flip($validIds);
        $verified = [];
        foreach ($rawQuotes as $bubbleIdx => $msgId) {
            if (isset($validMap[$msgId])) {
                $verified[$bubbleIdx] = $msgId;
            }
        }

        return $verified;
    }
}
