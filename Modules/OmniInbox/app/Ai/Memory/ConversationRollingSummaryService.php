<?php

namespace Modules\OmniInbox\Ai\Memory;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Jobs\UpdateRollingSummaryJob;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\OmniInboxConfigService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ Tóm tắt cuốn chiếu dài hạn (Rolling Summary)
 * (`ConversationRollingSummaryService`) cho cả hội thoại Khách hàng và Center Agent.
 * =====================================================================
 *
 * Cơ chế tiết kiệm token & không làm chậm phản hồi realtime:
 * - Hội thoại ngắn (< `recent_window + batch_size` tin chưa nén) không tốn LLM.
 * - Khi số tin nhắn sau mốc `summarized_until_message_id` đạt ngưỡng, đẩy
 *   `UpdateRollingSummaryJob` chạy ngầm bằng `analysis_ai_model_id`.
 * - Gộp `[Rolling Summary cũ]` + `[Lô tin vừa trôi ra ngoài cửa sổ tươi]` thành
 *   bản tóm tắt có cấu trúc (bảo toàn giá báo, quy cách in, file mẫu, thỏa thuận, trạng thái).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - shouldDispatchUpdate()     : kiểm tra hội thoại đã vượt ngưỡng để xếp hàng nén ngầm chưa.
 * - dispatchBackgroundUpdate() : gắn khóa cooldown 30s và đẩy `UpdateRollingSummaryJob`.
 * - refresh()                  : thực thi nén cuốn chiếu có khóa lock theo hội thoại (`force` cho nút bấm tay).
 * - resolveFloorMessageId()    : lấy mốc sàn (tôn trọng `/reset` ở Phòng Điều hành Center Agent).
 * - buildPromptMessages()      : dựng system/user prompt theo chế độ khách hàng hoặc quản trị.
 * - jsonSchema()               : định nghĩa schema JSON chặt cho `CoreAiGatewayContract::executeStructured()`.
 * - composeFallbackSummaryText(): dựng văn bản tóm tắt chuẩn từ `facts` nếu `summary_text` rỗng.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxConversation` / `int $conversationId` và cờ `bool $force`.
 * - OUTPUT: `bool` (khi kiểm tra/dispatch) hoặc mảng kết quả `{status, rolling_summary, ...}`.
 * =====================================================================
 */
class ConversationRollingSummaryService
{
    private const MAX_DELTA_MESSAGES_PER_RUN = 80;

    public function __construct(
        protected readonly CoreAiGatewayContract $aiGateway,
        protected readonly OmniInboxConfigService $config,
        protected readonly ConversationWindowMemory $windowMemory,
    ) {}

    /**
     * CHỨC NĂNG: Kiểm tra hội thoại có đủ điều kiện kích hoạt nén cuốn chiếu ngầm hay không.
     * INPUT: InboxConversation $conversation. OUTPUT: bool.
     */
    public function shouldDispatchUpdate(InboxConversation $conversation): bool
    {
        if (! $this->config->rollingSummaryEnabled() || $conversation->isTrainingRoom()) {
            return false;
        }

        $afterId = $this->resolveEffectiveBaseId($conversation);
        $uncompressedCount = InboxMessage::query()
            ->where('conversation_id', $conversation->id)
            ->when($afterId > 0, static fn ($q) => $q->where('id', '>', $afterId))
            ->count();

        $threshold = $this->config->rollingSummaryRecentWindow() + $this->config->rollingSummaryBatchSize();

        return $uncompressedCount >= $threshold;
    }

    /**
     * CHỨC NĂNG: Đẩy `UpdateRollingSummaryJob` chạy nền nếu vượt ngưỡng (có cooldown 30s chống đẩy trùng).
     * INPUT: InboxConversation $conversation. OUTPUT: bool (true nếu đã đẩy job).
     */
    public function dispatchBackgroundUpdate(InboxConversation $conversation): bool
    {
        if (! $this->shouldDispatchUpdate($conversation)) {
            return false;
        }

        $cooldownKey = "omni_inbox:rolling_summary_queued:{$conversation->id}";
        if (! Cache::add($cooldownKey, true, 30)) {
            return false;
        }

        UpdateRollingSummaryJob::dispatch((int) $conversation->id);

        return true;
    }

    /**
     * CHỨC NĂNG: Thực thi nén cuốn chiếu 1 lô tin nhắn cũ vào `rolling_summary_json` của hội thoại.
     * INPUT: int $conversationId, bool $force (true khi nhân viên bấm "Nén ngay" trên Live Chat).
     * OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function refresh(int $conversationId, bool $force = false): array
    {
        $lock = Cache::lock("omni_inbox:rolling_summary_lock:{$conversationId}", 60);
        if (! $lock->get()) {
            return ['status' => 'skipped_locked'];
        }

        try {
            /** @var ?InboxConversation $conversation */
            $conversation = InboxConversation::query()
                ->with(['channel', 'contact'])
                ->find($conversationId);

            if ($conversation === null) {
                return ['status' => 'skipped_not_found'];
            }
            if ($conversation->isTrainingRoom()) {
                return ['status' => 'skipped_training_room'];
            }
            if (! $force && ! $this->config->rollingSummaryEnabled()) {
                return ['status' => 'skipped_disabled'];
            }

            $floorId = $this->resolveFloorMessageId($conversation);
            $existing = $this->windowMemory->resolveActiveRollingSummary($conversation);
            $currentUntilId = (int) ($existing['summarized_until_message_id'] ?? 0);
            $afterId = max($floorId, $currentUntilId);

            /** @var Collection<int, int> $uncompressedIds */
            $uncompressedIds = InboxMessage::query()
                ->where('conversation_id', $conversation->id)
                ->when($afterId > 0, static fn ($q) => $q->where('id', '>', $afterId))
                ->orderBy('id')
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->values();

            $recentWindow = $this->config->rollingSummaryRecentWindow();
            $batchSize = $this->config->rollingSummaryBatchSize();
            $uncompressedCount = $uncompressedIds->count();
            if (! $force) {
                if ($uncompressedCount < ($recentWindow + $batchSize)) {
                    return ['status' => 'skipped_below_threshold', 'uncompressed_count' => $uncompressedCount, 'required_threshold' => $recentWindow + $batchSize];
                }
                $keepFresh = $recentWindow;
            } else {
                if ($uncompressedCount < 3) {
                    return ['status' => 'skipped_insufficient_messages', 'uncompressed_count' => $uncompressedCount];
                }
                $keepFresh = $uncompressedCount >= ($recentWindow + 5) ? $recentWindow : min(5, max(1, (int) floor($uncompressedCount / 3)));
            }

            $deltaCount = max(0, $uncompressedCount - $keepFresh);
            if ($deltaCount <= 0) {
                return ['status' => 'skipped_nothing_to_compress'];
            }

            $deltaIds = $uncompressedIds->slice(0, min($deltaCount, self::MAX_DELTA_MESSAGES_PER_RUN))->values();

            /** @var Collection<int, InboxMessage> $deltaMessages */
            $deltaMessages = InboxMessage::query()
                ->whereIn('id', $deltaIds->all())
                ->orderBy('id')
                ->get()
                ->values();

            if ($deltaMessages->isEmpty()) {
                return ['status' => 'skipped_empty_delta'];
            }

            $isExecutive = $conversation->isExecutiveRoom();
            $messagesPayload = $this->buildPromptMessages($conversation, $existing, $deltaMessages, $isExecutive);
            $response = $this->executeSummaryWithFallback($messagesPayload, $isExecutive);
            $data = is_array($response->data) ? $response->data : $this->decodeFallbackJson($response->text);

            $facts = $this->extractFacts($data, $isExecutive);
            $summaryText = trim((string) ($data['summary_text'] ?? ''));
            if ($summaryText === '') {
                $summaryText = $this->composeFallbackSummaryText($facts, $isExecutive);
            }
            if ($summaryText === '') {
                return ['status' => 'skipped_empty_model_output'];
            }

            $newUntilId = (int) $deltaMessages->last()->id;
            $previousCount = (int) ($existing['summarized_messages_count'] ?? 0);
            $previousVersion = (int) ($existing['version'] ?? 0);
            $firstSummarizedId = (int) ($existing['summarized_from_message_id'] ?? $deltaMessages->first()->id);

            $rollingPayload = [
                'summary_text'                => $summaryText,
                'facts'                       => $facts,
                'summarized_from_message_id'  => $firstSummarizedId,
                'summarized_until_message_id' => $newUntilId,
                'summarized_messages_count'   => $previousCount + $deltaMessages->count(),
                'version'                     => $previousVersion + 1,
                'updated_at'                  => now()->toIso8601String(),
                'provider_key'                => $response->providerKey,
                'remote_model_id'             => $response->remoteModelId,
            ];

            $conversation->forceFill(['rolling_summary_json' => $rollingPayload])->save();
            ConversationUpdated::dispatch($conversation->fresh(), null, 'rolling_summary_updated');

            return [
                'status'                      => 'updated',
                'compressed_delta_count'      => $deltaMessages->count(),
                'summarized_until_message_id' => $newUntilId,
                'rolling_summary'             => $rollingPayload,
            ];
        } finally {
            $lock->release();
            Cache::forget("omni_inbox:rolling_summary_queued:{$conversationId}");
        }
    }

    /**
     * CHỨC NĂNG: Trả mốc ID tối thiểu cần xét (tôn trọng `/reset` trên Phòng Điều hành Center Agent).
     * INPUT: InboxConversation $conversation. OUTPUT: int.
     */
    public function resolveFloorMessageId(InboxConversation $conversation): int
    {
        if (! $conversation->isExecutiveRoom()) {
            return 0;
        }

        return max(0, (int) data_get($conversation->context_json, 'executive_reset_after_message_id', 0));
    }

    /**
     * CHỨC NĂNG: Tính mốc ID đã được xử lý cao nhất (`max(floorId, summarized_until_message_id)`).
     * INPUT: InboxConversation $conversation. OUTPUT: int.
     */
    protected function resolveEffectiveBaseId(InboxConversation $conversation): int
    {
        $floorId = $this->resolveFloorMessageId($conversation);
        $existing = $this->windowMemory->resolveActiveRollingSummary($conversation);
        $untilId = (int) ($existing['summarized_until_message_id'] ?? 0);

        return max($floorId, $untilId);
    }

    /**
     * CHỨC NĂNG: Dựng cặp message `[system, user]` nén bản tóm tắt cũ + lô tin nhắn mới trôi ra khỏi cửa sổ.
     *
     * @param  ?array<string, mixed>  $existing
     * @param  Collection<int, InboxMessage>  $deltaMessages
     * @return list<array{role: string, content: string}>
     */
    protected function buildPromptMessages(
        InboxConversation $conversation,
        ?array $existing,
        Collection $deltaMessages,
        bool $isExecutive,
    ): array {
        $tz = $this->config->displayTimezone();
        $isGroup = ($conversation->thread_type ?? 'user') === 'group';
        $lookup = $deltaMessages->keyBy('id');

        $transcriptLines = [];
        foreach ($deltaMessages as $msg) {
            $transcriptLines[] = $this->windowMemory->formatTranscriptLine(
                m: $msg,
                isGroup: $isGroup,
                timezone: $tz,
                includeMessageIds: true,
                quotedLookup: $lookup,
            );
        }

        $system = $isExecutive
            ? 'Bạn là bộ nén trí nhớ dài hạn (Rolling Summary) cho Trợ lý Điều hành Trung tâm của Chủ shop. Hãy hợp nhất bản tóm tắt cũ (nếu có) với lô tin nhắn mới nhất thành 1 bản tóm tắt tiếng Việt cô đọng, chính xác 100% các con số, tên khách, mã đơn, quyết định và việc còn treo. Tuyệt đối không bịa dữ kiện.'
            : 'Bạn là bộ nén trí nhớ dài hạn (Rolling Summary) cho hệ thống CSKH xưởng in Malibu Print. Hãy hợp nhất bản tóm tắt cũ (nếu có) với lô tin nhắn mới nhất thành 1 bản hồ sơ ngữ cảnh tiếng Việt cô đọng, GIỮ NGUYÊN CHÍNH XÁC mọi mức giá đã báo, số lượng, dung tích/kích thước, màu in, loại nắp, SĐT/địa chỉ, file/ảnh khách đã duyệt và thỏa thuận cọc/giao hàng. Khi có thông tin mới cập nhật đè thông tin cũ (vd đổi số lượng/giá), ưu tiên giữ thông tin mới nhất. Tuyệt đối không tự bịa số liệu.';

        $contactName = trim((string) ($conversation->contact?->display_name ?? 'Khách hàng'));
        $channelName = trim((string) ($conversation->channel?->name ?? 'Kênh mặc định'));
        $previousText = trim((string) ($existing['summary_text'] ?? ''));

        $jsonTemplate = $isExecutive
            ? '{"summary_text":"- ...","facts":{"decisions_and_rules":"","key_numbers_checked":"","pending_followups":""}}'
            : '{"summary_text":"- ...","facts":{"customer_info":"","products_and_prices":"","design_and_files":"","agreements":"","current_status":""}}';

        $userParts = [
            "Hội thoại: {$contactName} | Kênh: {$channelName} | Múi giờ: {$tz}.",
            '',
            '=== BẢN TÓM TẮT CUỐN CHIẾU TRƯỚC ĐÓ ===',
            $previousText !== '' ? $previousText : '(Chưa có — đây là lần nén đầu tiên)',
            '',
            '=== LÔ TIN NHẮN MỚI CẦN GỘP VÀO TÓM TẮT (' . $deltaMessages->count() . ' tin) ===',
            implode("\n", $transcriptLines),
            '',
            'YÊU CẦU ĐẦU RA: Chỉ trả về DUY NHẤT 1 object JSON hợp lệ, KHÔNG thêm lời giải thích ngoài JSON, dùng ĐÚNG cấu trúc và tên khóa sau (mục nào chưa có dữ kiện thì để chuỗi rỗng ""):',
            $jsonTemplate,
            'Trong đó `summary_text` là bản tóm tắt tiếng Việt cô đọng 4–8 gạch đầu dòng giữ chính xác mọi con số/giá báo/quy cách/trạng thái.',
        ];

        return [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => implode("\n", $userParts)],
        ];
    }

    /**
     * CHỨC NĂNG: Trả JSON Schema chuẩn cho `CoreAiGatewayContract::executeStructured()`.
     * INPUT: bool $isExecutive. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    protected function jsonSchema(bool $isExecutive): array
    {
        if ($isExecutive) {
            return [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => ['summary_text', 'facts'],
                'properties'           => [
                    'summary_text' => [
                        'type'        => 'string',
                        'description' => 'Bản tóm tắt cuốn chiếu gọn 4–8 dòng bằng tiếng Việt về bối cảnh trao đổi với Chủ shop.',
                    ],
                    'facts' => [
                        'type'                 => 'object',
                        'additionalProperties' => false,
                        'required'             => ['decisions_and_rules', 'key_numbers_checked', 'pending_followups'],
                        'properties'           => [
                            'decisions_and_rules' => ['type' => ['string', 'null'], 'description' => 'Các quyết định, chỉ đạo hoặc thói quen Sếp đã dặn.'],
                            'key_numbers_checked' => ['type' => ['string', 'null'], 'description' => 'Các con số, tên khách, mã đơn quan trọng đã kiểm tra trước đó.'],
                            'pending_followups'   => ['type' => ['string', 'null'], 'description' => 'Đầu việc còn dang dở cần theo dõi tiếp.'],
                        ],
                    ],
                ],
            ];
        }

        return [
            'type'                 => 'object',
            'additionalProperties' => false,
            'required'             => ['summary_text', 'facts'],
            'properties'           => [
                'summary_text' => [
                    'type'        => 'string',
                    'description' => 'Bản tóm tắt cuốn chiếu cô đọng 4–8 gạch đầu dòng tiếng Việt, giữ chính xác giá, số lượng, quy cách và trạng thái chốt đơn.',
                ],
                'facts' => [
                    'type'                 => 'object',
                    'additionalProperties' => false,
                    'required'             => ['customer_info', 'products_and_prices', 'design_and_files', 'agreements', 'current_status'],
                    'properties'           => [
                        'customer_info'       => ['type' => ['string', 'null'], 'description' => 'Tên thật, SĐT, địa chỉ giao, tên quán/thương hiệu nếu có.'],
                        'products_and_prices' => ['type' => ['string', 'null'], 'description' => 'Sản phẩm, dung tích/kích thước, số lượng, màu in, nắp và mức giá đã báo chính xác.'],
                        'design_and_files'    => ['type' => ['string', 'null'], 'description' => 'File thiết kế/logo/ảnh mẫu khách đã gửi, đã duyệt hoặc yêu cầu chỉnh sửa.'],
                        'agreements'          => ['type' => ['string', 'null'], 'description' => 'Thỏa thuận cọc %, chiết khấu, phí ship, ngày hẹn giao hàng.'],
                        'current_status'      => ['type' => ['string', 'null'], 'description' => 'Trạng thái mới nhất & bước đang chờ (chờ CK, chờ file gốc, đã lên đơn...).'],
                    ],
                ],
            ],
        ];
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa mảng `facts` theo chế độ khách hàng hoặc điều hành.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    protected function extractFacts(array $data, bool $isExecutive): array
    {
        $rawFacts = is_array($data['facts'] ?? null) ? $data['facts'] : [];
        $keys = $isExecutive
            ? ['decisions_and_rules', 'key_numbers_checked', 'pending_followups']
            : ['customer_info', 'products_and_prices', 'design_and_files', 'agreements', 'current_status'];

        $normalized = [];
        foreach ($keys as $key) {
            $val = trim((string) ($rawFacts[$key] ?? ''));
            if ($val !== '') {
                $normalized[$key] = $val;
            }
        }

        return $normalized;
    }

    /**
     * CHỨC NĂNG: Dự phòng ghép `summary_text` từ các mục `facts` nếu model bỏ trống `summary_text`.
     *
     * @param  array<string, string>  $facts
     */
    protected function composeFallbackSummaryText(array $facts, bool $isExecutive): string
    {
        $labels = $isExecutive
            ? [
                'decisions_and_rules' => 'Quyết định & chỉ đạo',
                'key_numbers_checked' => 'Dữ liệu đã kiểm tra',
                'pending_followups'   => 'Việc cần theo dõi tiếp',
            ]
            : [
                'customer_info'       => 'Khách & giao nhận',
                'products_and_prices' => 'Sản phẩm & giá báo',
                'design_and_files'    => 'File & thiết kế',
                'agreements'          => 'Thỏa thuận & hẹn giao',
                'current_status'      => 'Trạng thái hiện tại',
            ];

        $lines = [];
        foreach ($labels as $key => $label) {
            if (! empty($facts[$key])) {
                $lines[] = "- {$label}: {$facts[$key]}";
            }
        }

        return implode("\n", $lines);
    }

    /**
     * CHỨC NĂNG: Gọi AI nén cuốn chiếu theo thứ tự dự phòng: Model Phân tích -> Model Tư vấn -> Mặc định CoreAi
     * để không bị gãy khi 1 nhà cung cấp tạm quá tải (`No provider capacity`).
     *
     * @param  list<array{role: string, content: string}>  $messagesPayload
     */
    protected function executeSummaryWithFallback(array $messagesPayload, bool $isExecutive): AiStructuredResponse
    {
        $candidates = [];
        $seen = [];
        foreach ([
            $this->config->resolveAiModelTarget(analysisOnly: true),
            $this->config->resolveAiModelTarget(analysisOnly: false),
            ['provider_key' => null, 'model_id' => null],
        ] as $target) {
            $sig = ($target['provider_key'] ?? '') . '|' . ($target['model_id'] ?? '');
            if (! isset($seen[$sig])) {
                $seen[$sig] = true;
                $candidates[] = $target;
            }
        }

        $schema = $this->jsonSchema($isExecutive);
        $options = [
            'temperature' => 0.15,
            'max_tokens'  => 1400,
            'timeout'     => max(25, min(90, $this->config->aiTimeoutSeconds())),
        ];
        $lastError = null;

        foreach ($candidates as $target) {
            try {
                return $this->aiGateway->executeStructured(new AiStructuredRequest(
                    messages: $messagesPayload,
                    schema: $schema,
                    options: $options,
                    providerKey: $target['provider_key'],
                    modelId: $target['model_id'],
                    module: 'omniinbox',
                    operation: 'inbox_rolling_summary',
                ));
            } catch (AiGatewayException $e) {
                $lastError = $e;
            }
        }

        throw $lastError;
    }

    /**
     * CHỨC NĂNG: Giải mã JSON dự phòng từ text thuần nếu Gateway trả text chưa decode.
     *
     * @return array<string, mixed>
     */
    protected function decodeFallbackJson(string $text): array
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return [];
        }
        $decoded = json_decode($trimmed, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        if (preg_match('/\{.*\}/s', $trimmed, $m) === 1 && is_array($decoded = json_decode($m[0], true))) {
            return $decoded;
        }

        return ['summary_text' => $trimmed];
    }
}
