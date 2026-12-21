<?php

namespace Modules\OmniInbox\Ai\Tools;

use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Stringable;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `omni_inbox.search_messages` cho phép Center Agent
 * tìm kiếm xuyên toàn bộ tin nhắn & mô tả ảnh AI Vision (`ai_vision_summary`)
 * trên tất cả các kênh OmniInbox (Zalo cá nhân, Zalo OA, Facebook Messenger).
 * =====================================================================
 *
 * Khắc phục điểm mù UTF-8 JSON escape (`\uXXXX`) của MySQL khi tìm từ khóa
 * tiếng Việt trong `attachments_json.ai_vision_summary`: lọc cứng bằng SQL
 * theo khoảng ngày (múi giờ hiển thị), kênh, loại tin, chiều gửi, loại trừ
 * phòng nội bộ (`is_training`, `is_executive_room`) rồi đối chiếu `keyword`
 * trực tiếp bằng `mb_stripos()` trên `content`, `ai_vision_summary`, `title`
 * đính kèm và tên khách hàng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / module() / label() / description() / requiredPermission(): metadata tool (quyền `omni_inbox.view`).
 * - toSdkTool(AgentExecutionContextContract): bọc JSON Schema cho Laravel AI SDK.
 * - execute(array, AgentExecutionContextContract): thực thi tìm kiếm an toàn và trả JSON UTF-8.
 * - parseDateBoundary() / messageMatchesKeyword() / mapMessage(): helper xử lý ngày, khớp từ khóa & ánh xạ dữ liệu.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `keyword`, `from_date`, `to_date`, `message_type`, `has_images`, `direction`, `channel_id`, `conversation_id`, `include_internal_rooms`, `limit`.
 * - OUTPUT: JSON `{ ok, count, total_scanned, truncated, timezone, filters, items[] }`.
 * =====================================================================
 */
class SearchInboxMessagesTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'omni_inbox.search_messages';

    private const DEFAULT_LIMIT = 15;

    private const MAX_LIMIT = 30;

    private const MAX_SCAN_DEFAULT = 800;

    private const MAX_SCAN_DATED = 2000;

    /**
     * CHỨC NĂNG: Trả mã định danh duy nhất của tool.
     * INPUT: không. OUTPUT: string ('omni_inbox.search_messages').
     */
    public function key(): string
    {
        return self::KEY;
    }

    /**
     * CHỨC NĂNG: Trả slug module sở hữu tool.
     * INPUT: không. OUTPUT: string ('omniinbox').
     */
    public function module(): string
    {
        return 'omniinbox';
    }

    /**
     * CHỨC NĂNG: Trả nhãn tiếng Việt hiển thị trên AI Agent Studio.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return 'Tìm tin nhắn & ảnh bill xuyên hộp thư';
    }

    /**
     * CHỨC NĂNG: Trả mô tả chức năng tool giúp LLM hiểu đúng phạm vi tra cứu.
     * INPUT: không. OUTPUT: string.
     */
    public function description(): string
    {
        return 'Tìm kiếm tin nhắn xuyên toàn bộ các kênh và cuộc hội thoại OmniInbox (Zalo cá nhân, Zalo OA, Facebook Messenger) theo từ khóa (khớp cả nội dung chữ, mô tả ảnh AI Vision `ai_vision_summary` như bill chuyển khoản/STK/số tiền, và tên khách), khoảng ngày (YYYY-MM-DD), loại tin (`image`, `text`, `file`), chiều (`inbound`/`outbound`), hoặc `has_images=true`. Mặc định loại trừ Phòng Train và Phòng Điều hành nội bộ.';
    }

    /**
     * CHỨC NĂNG: Yêu cầu quyền Spatie `omni_inbox.view` (guard `admin`) để bảo vệ dữ liệu đa kênh.
     * INPUT: không. OUTPUT: string ('omni_inbox.view').
     */
    public function requiredPermission(): ?string
    {
        return 'omni_inbox.view';
    }

    /** CHỨC NĂNG: Phân loại tool nghiệp vụ riêng module (`specific`). INPUT: không. OUTPUT: string. */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_SPECIFIC;
    }

    /** CHỨC NĂNG: Mức tác động chỉ đọc (`read`). INPUT: không. OUTPUT: string. */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_READ;
    }

    /**
     * CHỨC NĂNG: Tạo wrapper Tool tương thích Laravel AI SDK kèm JSON Schema nullable đầy đủ.
     * INPUT: AgentExecutionContextContract $context. OUTPUT: Tool.
     */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        return new class($owner, $context) implements Tool
        {
            public function __construct(
                protected SearchInboxMessagesTool $owner,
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
                    'keyword' => $schema->string()
                        ->nullable()
                        ->description('Từ khóa cần tìm trong nội dung tin nhắn, mô tả ảnh AI Vision (`ai_vision_summary`) hoặc tên khách hàng (vd: "chuyển", "BIDV", "1,370", "vui", "cọc"). Nên dùng từ khóa ngắn khi tên khách có thể gõ thiếu chữ.'),
                    'from_date' => $schema->string()
                        ->nullable()
                        ->description('Ngày bắt đầu lọc theo YYYY-MM-DD (giờ Việt Nam Asia/Ho_Chi_Minh). Để null nếu không giới hạn.'),
                    'to_date' => $schema->string()
                        ->nullable()
                        ->description('Ngày kết thúc lọc theo YYYY-MM-DD (giờ Việt Nam Asia/Ho_Chi_Minh). Để null nếu không giới hạn.'),
                    'message_type' => $schema->string()
                        ->nullable()
                        ->description('Loại tin nhắn: "text", "image", "file", "sticker", "audio", "video". Để null nếu lấy tất cả.'),
                    'has_images' => $schema->boolean()
                        ->nullable()
                        ->description('true nếu chỉ muốn lọc tin nhắn có đính kèm hình ảnh (kèm mô tả ảnh AI Vision).'),
                    'direction' => $schema->string()
                        ->nullable()
                        ->description('"inbound" (khách gửi) hoặc "outbound" (shop/AI gửi). Để null nếu lấy cả hai.'),
                    'channel_id' => $schema->integer()
                        ->min(0)
                        ->nullable()
                        ->description('ID kênh cần lọc (truyền 0 hoặc null để tìm xuyên tất cả các kênh).'),
                    'conversation_id' => $schema->integer()
                        ->min(0)
                        ->nullable()
                        ->description('ID cuộc hội thoại cần lọc (truyền 0 hoặc null để tìm xuyên tất cả hội thoại).'),
                    'include_internal_rooms' => $schema->boolean()
                        ->nullable()
                        ->description('true để bao gồm cả Phòng Train AI và Phòng Điều hành nội bộ (mặc định false).'),
                    'limit' => $schema->integer()
                        ->min(1)
                        ->max(30)
                        ->nullable()
                        ->description('Số tin nhắn tối đa trả về (1..30, mặc định 15).'),
                ];
            }
        };
    }

    /**
     * CHỨC NĂNG: Thực thi truy vấn xuyên toàn bộ tin nhắn đa kênh và trả về JSON sạch UTF-8.
     *
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, AgentExecutionContextContract $context): string
    {
        $tz = app(OmniInboxConfigService::class)->displayTimezone();
        $appTz = (string) config('app.timezone', 'UTC');

        $keyword = trim((string) ($args['keyword'] ?? ''));
        $fromDateRaw = trim((string) ($args['from_date'] ?? ''));
        $toDateRaw = trim((string) ($args['to_date'] ?? ''));
        $messageType = strtolower(trim((string) ($args['message_type'] ?? '')));
        $direction = strtolower(trim((string) ($args['direction'] ?? '')));
        $hasImages = $this->toBool($args['has_images'] ?? false);
        $includeInternal = $this->toBool($args['include_internal_rooms'] ?? false);
        $channelId = $this->positiveIntOrNull($args['channel_id'] ?? null);
        $conversationId = $this->positiveIntOrNull($args['conversation_id'] ?? null);
        $limit = max(1, min(self::MAX_LIMIT, (int) ($args['limit'] ?? self::DEFAULT_LIMIT)));

        $fromBound = $fromDateRaw !== '' ? $this->parseDateBoundary($fromDateRaw, $tz, $appTz, endOfDay: false) : null;
        $toBound = $toDateRaw !== '' ? $this->parseDateBoundary($toDateRaw, $tz, $appTz, endOfDay: true) : null;

        $query = InboxMessage::query()
            ->with([
                'conversation:id,inbox_channel_id,inbox_contact_id,thread_type,status,is_training,is_executive_room,needs_human_attention',
                'conversation.channel:id,name,platform',
                'conversation.contact:id,display_name,phone',
            ])
            ->whereHas('conversation', static function (Builder $convQuery) use ($channelId, $includeInternal): void {
                if (! $includeInternal) {
                    $convQuery->where('is_training', false)
                        ->where('is_executive_room', false);
                }
                if ($channelId !== null) {
                    $convQuery->where('inbox_channel_id', $channelId);
                }
            });

        if ($conversationId !== null) {
            $query->where('conversation_id', $conversationId);
        }

        if ($direction !== '' && in_array($direction, MessageDirection::values(), true)) {
            $query->where('direction', $direction);
        }

        if ($messageType !== '' && in_array($messageType, MessageType::values(), true)) {
            $query->where('message_type', $messageType);
        }

        if ($hasImages) {
            $query->where(static function (Builder $imgQuery): void {
                $imgQuery->where('message_type', MessageType::Image->value)
                    ->orWhere('attachments_json', 'like', '%"type":"image"%')
                    ->orWhere('attachments_json', 'like', '%"type": "image"%');
            });
        }

        if ($fromBound !== null) {
            $query->where(static function (Builder $dateQuery) use ($fromBound): void {
                $dateQuery->where('sent_at', '>=', $fromBound)
                    ->orWhere(static fn (Builder $sub) => $sub->whereNull('sent_at')->where('created_at', '>=', $fromBound));
            });
        }

        if ($toBound !== null) {
            $query->where(static function (Builder $dateQuery) use ($toBound): void {
                $dateQuery->where('sent_at', '<=', $toBound)
                    ->orWhere(static fn (Builder $sub) => $sub->whereNull('sent_at')->where('created_at', '<=', $toBound));
            });
        }

        $query->orderByDesc('sent_at')->orderByDesc('id');

        $maxScan = ($fromBound !== null || $toBound !== null)
            ? self::MAX_SCAN_DATED
            : self::MAX_SCAN_DEFAULT;

        $items = [];
        $scanned = 0;
        $truncated = false;

        if ($keyword === '') {
            $rows = $query->limit($limit)->get();
            $scanned = $rows->count();
            foreach ($rows as $row) {
                $items[] = $this->mapMessage($row, $tz);
            }
        } else {
            // Quét theo lô có trần để luôn khớp chính xác cả tiếng Việt UTF-8 trong JSON (`\uXXXX` trên MySQL).
            $rows = $query->limit($maxScan + 1)->get();
            if ($rows->count() > $maxScan) {
                $truncated = true;
                $rows = $rows->take($maxScan);
            }

            foreach ($rows as $row) {
                $scanned++;
                if (! $this->messageMatchesKeyword($row, $keyword)) {
                    continue;
                }

                $items[] = $this->mapMessage($row, $tz);
                if (count($items) >= $limit) {
                    break;
                }
            }
        }

        return $this->encodeJson([
            'ok'            => true,
            'count'         => count($items),
            'total_scanned' => $scanned,
            'truncated'     => $truncated,
            'timezone'      => $tz,
            'filters'       => array_filter([
                'keyword'                => $keyword !== '' ? $keyword : null,
                'from_date'              => $fromDateRaw !== '' ? $fromDateRaw : null,
                'to_date'                => $toDateRaw !== '' ? $toDateRaw : null,
                'message_type'           => $messageType !== '' ? $messageType : null,
                'has_images'             => $hasImages ? true : null,
                'direction'              => $direction !== '' ? $direction : null,
                'channel_id'             => $channelId,
                'conversation_id'        => $conversationId,
                'include_internal_rooms' => $includeInternal ? true : null,
            ], static fn (mixed $v): bool => $v !== null),
            'items'         => $items,
        ]);
    }

    /**
     * CHỨC NĂNG: Kiểm tra tin nhắn có khớp từ khóa trên nội dung chữ, mô tả ảnh AI Vision, tên file đính kèm hoặc tên khách hàng không.
     */
    protected function messageMatchesKeyword(InboxMessage $message, string $keyword): bool
    {
        $needle = mb_strtolower($keyword, 'UTF-8');
        $asciiNeedle = Str::lower(Str::ascii($keyword));
        $useAsciiFold = mb_strlen($asciiNeedle, 'UTF-8') >= 4;

        $haystacks = [
            (string) ($message->content ?? ''),
            (string) ($message->conversation?->contact?->display_name ?? ''),
        ];

        foreach ((array) ($message->attachments_json ?? []) as $att) {
            if (! is_array($att)) {
                continue;
            }
            if (! empty($att['ai_vision_summary'])) {
                $haystacks[] = (string) $att['ai_vision_summary'];
            }
            if (! empty($att['title'])) {
                $haystacks[] = (string) $att['title'];
            }
            if (! empty($att['filename'])) {
                $haystacks[] = (string) $att['filename'];
            }
        }

        foreach ($haystacks as $text) {
            $trimmed = trim($text);
            if ($trimmed === '') {
                continue;
            }
            if (mb_stripos($trimmed, $needle, 0, 'UTF-8') !== false) {
                return true;
            }
            if ($useAsciiFold && str_contains(Str::lower(Str::ascii($trimmed)), $asciiNeedle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * CHỨC NĂNG: Ánh xạ bản ghi `InboxMessage` sang cấu trúc JSON gọn gàng kèm mô tả ảnh AI Vision và giờ địa phương.
     *
     * @return array<string, mixed>
     */
    protected function mapMessage(InboxMessage $message, string $tz): array
    {
        $attachments = is_array($message->attachments_json) ? $message->attachments_json : [];
        $visionSummaries = [];
        $attachmentPreviews = [];
        $imageCount = 0;

        foreach ($attachments as $att) {
            if (! is_array($att)) {
                continue;
            }

            $type = strtolower((string) ($att['type'] ?? ''));
            if ($type === MessageType::Image->value || $type === 'gif') {
                $imageCount++;
            }

            $vision = trim((string) ($att['ai_vision_summary'] ?? ''));
            if ($vision !== '') {
                $visionSummaries[] = Str::limit($vision, 500, '...');
            }

            $preview = array_filter([
                'type'              => $type !== '' ? $type : null,
                'title'             => ! empty($att['title']) ? Str::limit((string) $att['title'], 120, '...') : null,
                'media_asset_id'    => isset($att['media_asset_id']) && is_numeric($att['media_asset_id']) ? (int) $att['media_asset_id'] : null,
                'has_vision'        => $vision !== '',
                'ai_vision_summary' => $vision !== '' ? Str::limit($vision, 500, '...') : null,
            ], static fn (mixed $v): bool => $v !== null);

            if ($preview !== []) {
                $attachmentPreviews[] = $preview;
            }
        }

        $timestamp = $message->sent_at ?? $message->created_at;
        $conv = $message->conversation;
        $content = trim((string) ($message->content ?? ''));

        return array_filter([
            'id'                   => (int) $message->id,
            'conversation_id'      => (int) $message->conversation_id,
            'channel_id'           => $conv?->inbox_channel_id ? (int) $conv->inbox_channel_id : null,
            'channel_name'         => $conv?->channel?->name,
            'platform'             => $conv?->channel?->platform,
            'thread_type'          => $conv?->thread_type,
            'customer_name'        => $conv?->contact?->display_name,
            'customer_phone'       => $conv?->contact?->phone,
            'direction'            => $message->direction,
            'sender_type'          => $message->sender_type,
            'message_type'         => $message->message_type,
            'content'              => $content !== '' ? Str::limit($content, 600, '...') : null,
            'image_count'          => $imageCount > 0 ? $imageCount : null,
            'attachment_count'     => count($attachments) > 0 ? count($attachments) : null,
            'vision_summaries'     => $visionSummaries !== [] ? $visionSummaries : null,
            'attachments'          => $attachmentPreviews !== [] ? $attachmentPreviews : null,
            'sent_at'              => $timestamp?->toIso8601String(),
            'sent_at_local'        => $timestamp?->copy()->timezone($tz)->format('d/m/Y H:i'),
        ], static fn (mixed $v): bool => $v !== null);
    }

    /**
     * CHỨC NĂNG: Chuyển ngày `YYYY-MM-DD` theo múi giờ hiển thị sang mốc Carbon thuộc múi giờ lưu trữ DB.
     */
    protected function parseDateBoundary(string $rawDate, string $displayTz, string $appTz, bool $endOfDay): ?Carbon
    {
        try {
            $parsed = Carbon::createFromFormat('Y-m-d', $rawDate, $displayTz);
            if ($parsed === false) {
                return null;
            }

            $boundary = $endOfDay ? $parsed->endOfDay() : $parsed->startOfDay();

            return $boundary->timezone($appTz);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * CHỨC NĂNG: Chuyển giá trị số nguyên dương, trả null nếu null/rỗng/<=0.
     */
    protected function positiveIntOrNull(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && ctype_digit(trim($value))) {
            $int = (int) trim($value);

            return $int > 0 ? $int : null;
        }

        return null;
    }

    /**
     * CHỨC NĂNG: Ép giá trị boolean linh hoạt từ JSON/string.
     */
    protected function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int) $value === 1;
        }

        return in_array(strtolower(trim((string) $value)), ['true', 'yes', 'on', '1'], true);
    }

    /**
     * CHỨC NĂNG: Mã hóa payload JSON UTF-8 an toàn không escape dấu `/` và tiếng Việt.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function encodeJson(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }
}
