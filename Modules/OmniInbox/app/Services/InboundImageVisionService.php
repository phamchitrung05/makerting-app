<?php

namespace Modules\OmniInbox\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Modules\Core\Contracts\SafeRemoteFetcherContract;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Services\ModelResolver;
use Modules\Media\Models\MediaAsset;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Jobs\ArchiveInboundImageJob;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\Vision\VisionBulkAlbumFilter;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ đọc ảnh đính kèm trong hội thoại OmniInbox
 * bằng Model Vision qua `CoreAi` và cache mô tả vào `attachments_json`.
 * =====================================================================
 *
 * Thực hiện kiến trúc 2 chặng (Hướng 1):
 * - Chặng 1 (file này): Khi trong cửa sổ hội thoại có ảnh thật chưa từng
 *   được phân tích (ảnh mẫu khách gửi hoặc ảnh thiết kế nhân viên gửi; bỏ
 *   qua Sticker và Danh thiếp Zalo), tải ảnh an toàn qua `SafeRemoteFetcherContract`
 *   (hoặc đọc file local từ `MediaAsset`), gọi `CoreAiGatewayContract::executeStructured()`
 *   với `attachments` base64 và lưu `ai_vision_summary` trực tiếp vào
 *   `inbox_messages.attachments_json` để mỗi ảnh chỉ tốn chi phí Vision 1 lần.
 * - Chặng 2: `ConversationWindowMemory` đưa `ai_vision_summary` vào lịch sử
 *   hội thoại giúp Model AI Tư vấn (kể cả model chỉ có text như Claude) hiểu
 *   được nội dung hình ảnh để tư vấn/báo giá chính xác.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - enrichMessages(): quét cửa sổ tin nhắn, đọc tối đa N ảnh mới nhất chưa cache.
 * - analyzeSingleAttachment(): đọc Vision thủ công cho 1 ảnh chỉ định (kể cả ảnh từng bị bỏ qua album hoặc ép đọc lại).
 * - resolveVisionTarget(): chọn model Vision từ cài đặt OmniInbox hoặc CoreAi.
 * - loadImageBinary(): đọc ảnh từ MediaAsset local hoặc tải URL qua SSRF fetcher.
 * - describeImage(): gọi CoreAi Vision và làm sạch đoạn mô tả tiếng Việt.
 * - isAnalyzableImageAttachment(): phân biệt ảnh thật với sticker / danh thiếp.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `Collection<int, InboxMessage>` trong cửa sổ hội thoại.
 * - OUTPUT: Số lượng ảnh mới đã được phân tích & lưu cache `ai_vision_summary`.
 * =====================================================================
 */
class InboundImageVisionService
{
    private const MAX_IMAGE_BYTES = 8 * 1024 * 1024; // 8 MB

    private const MAX_SUMMARY_CHARS = 700;

    private const BULK_ALBUM_MIN_IMAGES = 5;

    private const BULK_ALBUM_GAP_SECONDS = 30;

    private const ALLOWED_MIMES = [
        'image/jpeg',
        'image/jpg',
        'image/png',
        'image/webp',
        'image/gif',
    ];

    protected readonly VisionBulkAlbumFilter $albumFilter;

    public function __construct(
        protected readonly CoreAiGatewayContract $gateway,
        protected readonly ModelResolver $modelResolver,
        protected readonly OmniInboxConfigService $config,
        protected readonly SafeRemoteFetcherContract $fetcher,
        ?VisionBulkAlbumFilter $albumFilter = null,
    ) {
        $this->albumFilter = $albumFilter ?? new VisionBulkAlbumFilter();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Phân tích các ảnh thật chưa có `ai_vision_summary` trong cửa sổ
     * tin nhắn (ưu tiên tin mới nhất trước) và lưu cache vào `attachments_json`.
     * =====================================================================
     *
     * INPUT:
     * - Collection<int, InboxMessage> $messages : tập tin nhắn trong cửa sổ ngữ cảnh.
     * - int $maxImagesPerTurn                 : giới hạn số ảnh gọi Vision tối đa mỗi lượt (mặc định 3).
     *
     * OUTPUT:
     * - int : số ảnh mới được phân tích và lưu cache thành công.
     *
     * @param  Collection<int, InboxMessage>  $messages
     */
    public function enrichMessages(Collection $messages, ?int $maxImagesPerTurn = null): int
    {
        $limit = $maxImagesPerTurn ?? $this->config->visionMaxImagesPerTurn();
        if ($messages->isEmpty() || $limit <= 0) {
            return 0;
        }

        // Đánh dấu bỏ qua các ảnh dư trong chùm album mẫu outbound (>= ngưỡng cấu hình trong khoảng giây)
        // để giữ lại tối đa 1 ảnh đại diện và tránh đốt Vision suốt nhiều lượt chat tiếp theo.
        $this->markBulkOutboundAlbumSkips($messages);

        // Bước 1: Thu thập các đính kèm ảnh thật chưa có mô tả (ưu tiên tin mới nhất trước).
        $candidates = [];
        foreach ($messages->reverse() as $message) {
            if (! $message instanceof InboxMessage) {
                continue;
            }

            $attachments = is_array($message->attachments_json) ? $message->attachments_json : [];
            if ($attachments === []) {
                continue;
            }

            foreach ($attachments as $index => $att) {
                if (! is_array($att)) {
                    continue;
                }
                if (! $this->isAnalyzableImageAttachment($message, $att)) {
                    continue;
                }
                if (trim((string) ($att['ai_vision_summary'] ?? '')) !== '' || trim((string) ($att['ai_vision_skipped'] ?? '')) !== '') {
                    continue;
                }

                $candidates[] = [
                    'message' => $message,
                    'index'   => $index,
                ];

                if (count($candidates) >= $limit) {
                    break 2;
                }
            }
        }

        if ($candidates === []) {
            return 0;
        }

        // Bước 2: Kiểm tra có model Vision khả dụng trước khi tải ảnh về.
        $target = $this->resolveVisionTarget();
        if ($target === null) {
            return 0;
        }

        $analyzedCount = 0;

        foreach ($candidates as $candidate) {
            /** @var InboxMessage $message */
            $message = $candidate['message'];
            $index = $candidate['index'];

            try {
                if ($this->analyzeAndPersistAttachment($message, $index, $target) !== null) {
                    $analyzedCount++;
                }
            } catch (Throwable $e) {
                Log::warning('OmniInbox: đọc ảnh Vision thất bại, bỏ qua best-effort', [
                    'message_id'      => $message->id,
                    'conversation_id' => $message->conversation_id,
                    'attachment_idx'  => $index,
                    'error'           => $e->getMessage(),
                ]);
            }
        }

        return $analyzedCount;
    }

    /**
     * CHỨC NĂNG: Đọc AI Vision cho đúng 1 ảnh đính kèm theo chỉ mục `attachments_json[$attachmentIndex]`.
     * Hỗ trợ đọc bù ảnh chưa đọc, ảnh từng bị bỏ qua (`ai_vision_skipped = bulk_album`), hoặc ép đọc lại khi `$force = true`.
     * INPUT: InboxMessage $message, int $attachmentIndex, bool $force.
     * OUTPUT: array{ok: bool, code?: string, message?: string, already_analyzed?: bool, message_model?: InboxMessage, attachment?: array<string, mixed>}.
     *
     * @return array<string, mixed>
     */
    public function analyzeSingleAttachment(InboxMessage $message, int $attachmentIndex, bool $force = false): array
    {
        $attachments = is_array($message->attachments_json) ? $message->attachments_json : [];
        $att = $attachments[$attachmentIndex] ?? null;

        if (! is_array($att) || ! $this->isAnalyzableImageAttachment($message, $att)) {
            return [
                'ok'      => false,
                'code'    => 'invalid_attachment',
                'message' => 'Đính kèm này không phải hình ảnh hợp lệ để AI Vision đọc.',
            ];
        }

        if (! $force && trim((string) ($att['ai_vision_summary'] ?? '')) !== '') {
            return [
                'ok'               => true,
                'already_analyzed' => true,
                'message_model'    => $message->loadMissing('senderUser'),
                'attachment'       => $att,
            ];
        }

        $target = $this->resolveVisionTarget();
        if ($target === null) {
            return [
                'ok'      => false,
                'code'    => 'vision_model_unavailable',
                'message' => 'Chưa có model AI hỗ trợ Vision khả dụng. Vui lòng kiểm tra cài đặt OmniInbox hoặc AI Providers.',
            ];
        }

        try {
            $binaryInfo = $this->loadImageBinary($att);
            if ($binaryInfo === null) {
                return [
                    'ok'      => false,
                    'code'    => 'image_load_failed',
                    'message' => 'Không tải được dữ liệu hình ảnh để gửi AI đọc (URL hết hạn hoặc không hợp lệ).',
                ];
            }

            $updatedAtt = $this->analyzeAndPersistAttachment($message, $attachmentIndex, $target, $binaryInfo);
            if ($updatedAtt === null) {
                return [
                    'ok'      => false,
                    'code'    => 'vision_empty_response',
                    'message' => 'Model AI Vision không trả về mô tả hợp lệ cho hình ảnh này.',
                ];
            }

            return [
                'ok'               => true,
                'already_analyzed' => false,
                'message_model'    => $message->fresh('senderUser') ?? $message,
                'attachment'       => $updatedAtt,
            ];
        } catch (Throwable $e) {
            Log::warning('OmniInbox: đọc ảnh Vision thủ công thất bại', [
                'message_id'      => $message->id,
                'conversation_id' => $message->conversation_id,
                'attachment_idx'  => $attachmentIndex,
                'error'           => $e->getMessage(),
            ]);

            return [
                'ok'      => false,
                'code'    => 'vision_execution_failed',
                'message' => 'Gọi AI Vision thất bại: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * CHỨC NĂNG: Tải binary (nếu chưa có), gọi `describeImage()`, xóa cờ `ai_vision_skipped` và lưu `ai_vision_*` vào `attachments_json`.
     *
     * @param  array{provider_key: string, model_id: string}  $target
     * @param  array{mime: string, binary: string}|null  $prefetchedBinary
     * @return array<string, mixed>|null
     */
    protected function analyzeAndPersistAttachment(
        InboxMessage $message,
        int $index,
        array $target,
        ?array $prefetchedBinary = null,
    ): ?array {
        $attachments = is_array($message->attachments_json) ? $message->attachments_json : [];
        $att = $attachments[$index] ?? null;
        if (! is_array($att)) {
            return null;
        }

        $binaryInfo = $prefetchedBinary ?? $this->loadImageBinary($att);
        if ($binaryInfo === null) {
            return null;
        }

        $isInbound = $message->direction === MessageDirection::Inbound->value;
        $alreadySaved = ! empty($att['media_asset_id']) && is_numeric($att['media_asset_id']);
        $archiveRules = ($isInbound && ! $alreadySaved && $this->config->mediaArchiveEnabled())
            ? $this->config->mediaArchiveRules()
            : [];

        $visionResult = $this->describeImage(
            message: $message,
            mime: $binaryInfo['mime'],
            binary: $binaryInfo['binary'],
            providerKey: $target['provider_key'],
            modelId: $target['model_id'],
            archiveRules: $archiveRules,
        );

        if ($visionResult === null || $visionResult['summary'] === '') {
            return null;
        }

        unset($attachments[$index]['ai_vision_skipped']);
        $attachments[$index]['ai_vision_summary'] = $visionResult['summary'];
        $attachments[$index]['ai_vision_model'] = $visionResult['model_id'];
        $attachments[$index]['ai_vision_at'] = now()->toIso8601String();

        $matchedRule = null;
        $ruleIndex = $visionResult['save_rule_index'] ?? null;
        if ($ruleIndex !== null && $ruleIndex >= 1 && $archiveRules !== []) {
            foreach ($archiveRules as $rule) {
                if ((int) $rule['index'] === $ruleIndex) {
                    $matchedRule = $rule;
                    break;
                }
            }
        }

        if ($matchedRule !== null) {
            $attachments[$index]['ai_vision_archive_rule'] = $matchedRule['index'];
        }

        $message->forceFill(['attachments_json' => $attachments])->save();

        if ($matchedRule !== null) {
            $remoteUrl = $this->extractRemoteImageUrl($att);
            if ($remoteUrl !== null) {
                ArchiveInboundImageJob::dispatch(
                    conversationId: (int) $message->conversation_id,
                    messageId: (int) $message->id,
                    url: $remoteUrl,
                    folder: $matchedRule['folder'],
                    visibility: $matchedRule['visibility'],
                    ruleIndex: $matchedRule['index'],
                )->afterCommit();
            }
        }

        return $attachments[$index];
    }

    /**
     * CHỨC NĂNG: Phát hiện chùm album ảnh outbound (>= 5 ảnh liên tiếp trong 30s) từ shop/nhân viên,
     * giữ lại tối đa 1 ảnh đại diện để phân tích và gắn cờ `ai_vision_skipped = 'bulk_album'` cho phần dư.
     *
     * @param  Collection<int, InboxMessage>  $messages
     */
    protected function markBulkOutboundAlbumSkips(Collection $messages): void
    {
        $this->albumFilter->markBulkOutboundAlbumSkips(
            $messages,
            $this->config->visionBulkAlbumMinImages(),
            $this->config->visionBulkAlbumGapSeconds(),
        );
    }

    /**
     * CHỨC NĂNG: Xác định cặp `(provider_key, model_id)` cho bước Vision.
     * Ưu tiên `omni_inbox.vision_ai_model_id`; nếu để trống hoặc không khả dụng
     * thì để `ModelResolver` tự chọn model rẻ nhất có `CAP_VISION` trong `CoreAi`.
     *
     * @return array{provider_key: string, model_id: string}|null
     */
    protected function resolveVisionTarget(): ?array
    {
        $configured = $this->config->resolveVisionAiModelTarget();
        if (! empty($configured['provider_key']) && ! empty($configured['model_id'])) {
            return [
                'provider_key' => (string) $configured['provider_key'],
                'model_id'     => (string) $configured['model_id'],
            ];
        }

        try {
            $resolved = $this->modelResolver->resolve(AiModel::CAP_VISION);

            return [
                'provider_key' => (string) $resolved->provider->key,
                'model_id'     => (string) $resolved->model->remote_model_id,
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * CHỨC NĂNG: Kiểm tra 1 phần tử trong `attachments_json` có phải ảnh thật cần đọc Vision không.
     * Bỏ qua Sticker, Danh thiếp Zalo và tệp không phải ảnh.
     *
     * @param  array<string, mixed>  $att
     */
    protected function isAnalyzableImageAttachment(InboxMessage $message, array $att): bool
    {
        return $this->albumFilter->isAnalyzableImageAttachment($message, $att);
    }

    /** @param  array<string, mixed>  $att */
    protected function extractRemoteImageUrl(array $att): ?string
    {
        return $this->albumFilter->extractRemoteImageUrl($att);
    }

    /**
     * CHỨC NĂNG: Đọc dữ liệu nhị phân ảnh và MIME chuẩn từ `MediaAsset` nội bộ hoặc tải từ URL qua SSRF guard.
     *
     * @param  array<string, mixed>  $att
     * @return array{mime: string, binary: string}|null
     */
    protected function loadImageBinary(array $att): ?array
    {
        // Ưu tiên đọc từ file nội bộ MediaAsset nếu đã lưu vào thư viện.
        if (! empty($att['media_asset_id']) && is_numeric($att['media_asset_id']) && class_exists(MediaAsset::class)) {
            $asset = MediaAsset::query()->find((int) $att['media_asset_id']);
            $media = $asset?->getFirstMedia(MediaAsset::COLLECTION_LIBRARY);
            if ($media !== null) {
                $path = $media->getPath();
                if (is_string($path) && $path !== '' && is_readable($path)) {
                    $size = @filesize($path);
                    if ($size !== false && $size > 0 && $size <= self::MAX_IMAGE_BYTES) {
                        $binary = @file_get_contents($path);
                        if (is_string($binary) && $binary !== '') {
                            $mime = $this->normalizeImageMime((string) ($media->mime_type ?? ''), $binary);
                            if ($mime !== null) {
                                return ['mime' => $mime, 'binary' => $binary];
                            }
                        }
                    }
                }
            }
        }

        $url = $this->extractRemoteImageUrl($att);
        if ($url === null) {
            return null;
        }

        $result = $this->fetcher->fetch($url, [
            'timeout'  => 12,
            'maxBytes' => self::MAX_IMAGE_BYTES,
        ]);

        if (! $result->isSuccess() || $result->body === '') {
            return null;
        }

        $mime = $this->normalizeImageMime((string) ($result->contentType ?? ''), $result->body);
        if ($mime === null) {
            return null;
        }

        return [
            'mime'   => $mime,
            'binary' => $result->body,
        ];
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa MIME ảnh từ Content-Type header hoặc nhận diện magic bytes bằng `finfo`.
     */
    protected function normalizeImageMime(string $declaredContentType, string $binary): ?string
    {
        $clean = strtolower(trim(explode(';', $declaredContentType)[0] ?? ''));
        if ($clean === 'image/jpg') {
            $clean = 'image/jpeg';
        }
        if (in_array($clean, self::ALLOWED_MIMES, true)) {
            return $clean;
        }

        if (function_exists('finfo_open')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $detected = strtolower(trim((string) @finfo_buffer($finfo, $binary)));
                @finfo_close($finfo);
                if ($detected === 'image/jpg') {
                    $detected = 'image/jpeg';
                }
                if (in_array($detected, self::ALLOWED_MIMES, true)) {
                    return $detected;
                }
            }
        }

        return null;
    }

    /**
     * CHỨC NĂNG: Gọi `CoreAiGatewayContract::executeStructured()` với attachment base64 để mô tả ảnh
     * (và phân loại `[SAVE_RULE: N]` nếu có danh mục tự lưu đang bật).
     *
     * @param  list<array{index: int, description: string, folder: string, visibility: string}>  $archiveRules
     * @return array{summary: string, model_id: string, save_rule_index: ?int}|null
     */
    protected function describeImage(
        InboxMessage $message,
        string $mime,
        string $binary,
        string $providerKey,
        string $modelId,
        array $archiveRules = [],
    ): ?array {
        $isInbound = $message->direction === MessageDirection::Inbound->value;
        $senderContext = $isInbound
            ? 'Khách hàng gửi hình ảnh này trong khung chat tư vấn.'
            : 'Nhân viên/Shop gửi hình ảnh thiết kế hoặc mẫu sản phẩm này cho khách.';

        $caption = trim((string) ($message->content ?? ''));
        $userPrompt = $senderContext;
        if ($caption !== '') {
            $userPrompt .= "\nTin nhắn đi kèm: \"{$caption}\"";
        }
        $userPrompt .= "\nHãy mô tả ngắn gọn, chính xác nội dung hình ảnh để nhân viên tư vấn bán hàng/in ấn nắm đúng thông tin.";

        $systemLines = [
            'Bạn là trợ lý thị giác (Vision) hỗ trợ nhân viên tư vấn bán hàng và in ấn.',
            'Mô tả ngắn gọn, khách quan bằng tiếng Việt (tối đa 2–4 câu, không dùng markdown hay gạch đầu dòng dài):',
            '- Loại ảnh/sản phẩm thấy trong ảnh (vd: logo, danh thiếp/namecard, tem nhãn decal, túi giấy, hộp giấy, menu, tờ rơi, bảng hiệu, ảnh chụp sản phẩm mẫu, hóa đơn/chuyển khoản, ảnh chụp màn hình...).',
            '- Chữ/tên thương hiệu/thông số/kích thước/số lượng/giá hiển thị rõ trong ảnh (nếu có).',
            '- Màu sắc chủ đạo, bố cục, chất liệu hoặc ghi chú chỉnh sửa dễ nhận thấy (nếu có).',
            '- Tuyệt đối KHÔNG bịa chi tiết không xuất hiện trong ảnh.',
        ];

        $hasRules = $archiveRules !== [];
        if ($hasRules) {
            $systemLines[] = '';
            $systemLines[] = 'PHÂN LOẠI LƯU TRỮ TỰ ĐỘNG (BẮT BUỘC):';
            $systemLines[] = 'Kiểm tra ảnh có khớp danh mục nào dưới đây không (chỉ chọn 1 số phù hợp nhất, nếu không khớp chọn 0):';
            foreach ($archiveRules as $rule) {
                $systemLines[] = $rule['index'] . '. ' . $rule['description'];
            }
            $systemLines[] = 'Ở dòng cuối cùng của câu trả lời, BẮT BUỘC ghi đúng định dạng: [SAVE_RULE: <số>] (ví dụ [SAVE_RULE: 1] hoặc [SAVE_RULE: 0]).';
        }

        $systemPrompt = implode("\n", $systemLines);

        $response = $this->gateway->executeStructured(new AiStructuredRequest(
            messages: [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
            ],
            schema: null,
            attachments: [
                [
                    'mime' => $mime,
                    'data' => base64_encode($binary),
                ],
            ],
            options: [
                'temperature' => 0.2,
                'max_tokens'  => $hasRules ? 420 : 350,
                'timeout'     => 25,
            ],
            providerKey: $providerKey,
            modelId: $modelId,
            module: 'omniinbox',
            operation: 'inbox_image_vision',
        ));

        [$rawSummary, $saveRuleIndex] = $this->extractSaveRuleTag($response->text);
        $summary = $this->cleanSummary($rawSummary);
        if ($summary === '') {
            return null;
        }

        return [
            'summary'         => $summary,
            'model_id'        => ! empty($response->remoteModelId) ? (string) $response->remoteModelId : $modelId,
            'save_rule_index' => $saveRuleIndex,
        ];
    }

    /**
     * CHỨC NĂNG: Tách thẻ `[SAVE_RULE: N]` khỏi phản hồi Vision và loại bỏ toàn bộ thẻ kỹ thuật khỏi mô tả.
     *
     * @return array{0: string, 1: ?int}
     */
    protected function extractSaveRuleTag(string $raw): array
    {
        $ruleIndex = null;
        if (preg_match_all('/\[\s*SAVE_RULE\s*:\s*(\d+)\s*\]/i', $raw, $matches) && ! empty($matches[1])) {
            $last = end($matches[1]);
            $ruleIndex = is_numeric($last) ? (int) $last : null;
        }

        $cleaned = preg_replace('/\[\s*SAVE_RULE\s*:\s*\d+\s*\]/i', '', $raw) ?? $raw;

        return [$cleaned, $ruleIndex];
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa chuỗi mô tả ngắn gọn trên 1 dòng, cắt giới hạn độ dài an toàn cho prompt.
     */
    protected function cleanSummary(string $raw): string
    {
        $text = trim($raw);
        if ($text === '') {
            return '';
        }

        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        $text = trim($text, " \t\n\r\0\x0B\"'");

        if (mb_strlen($text, 'UTF-8') > self::MAX_SUMMARY_CHARS) {
            $text = rtrim(mb_substr($text, 0, self::MAX_SUMMARY_CHARS - 1, 'UTF-8')) . '…';
        }

        return $text;
    }
}
