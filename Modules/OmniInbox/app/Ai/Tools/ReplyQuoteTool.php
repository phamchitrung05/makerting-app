<?php

namespace Modules\OmniInbox\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\OmniInbox\Models\InboxMessage;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `omni_inbox.reply_quote` cho phép AI Agent chỉ định
 * tin nhắn gốc (`message_id`) cần trích dẫn (Reply Quote) khi gửi câu trả lời
 * trên Zalo / Messenger / Live Chat.
 * =====================================================================
 *
 * Khi `ReplyQuoteRule` được kích hoạt, lịch sử chat trong prompt sẽ gắn nhãn
 * `[#id]` cho từng tin nhắn. Khi AI cần trả lời trích dẫn đúng một tin nhắn
 * cụ thể (ví dụ khách hỏi nhiều ý hoặc trong nhóm nhiều người), AI gọi tool
 * này kèm `message_id` (và `bubble_index` nếu tách nhiều bong bóng).
 *
 * `ConversationAiOrchestrator` đọc kết quả tool từ `toolTraces` để gán
 * `reply_to_message_id` vào tin nhắn outbound / bản nháp AI, từ đó
 * `SendOutboundMessageJob` & Driver gửi Quote thật lên nền tảng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / module() / label() / description() / requiredPermission(): metadata tool.
 * - toSdkTool(AgentExecutionContextContract $context): bọc tool theo SDK `Laravel\Ai`.
 * - execute(array $args, AgentExecutionContextContract $context): kiểm tra tính hợp lệ
 *   của tin nhắn mục tiêu trong đúng cuộc hội thoại và trả JSON cho orchestrator.
 * - encodeJson(array $payload): mã hóa JSON UTF-8 an toàn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `message_id` (int), `bubble_index` (int, 1..3), `reason` (?string), context.
 * - OUTPUT: JSON `{ok, conversation_id, reply_to_message_id, bubble_index, quoted_preview}`.
 * =====================================================================
 */
class ReplyQuoteTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'omni_inbox.reply_quote';

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'omniinbox';
    }

    public function label(): string
    {
        return 'Trích dẫn tin nhắn khi trả lời (Reply Quote)';
    }

    public function description(): string
    {
        return 'Chọn một tin nhắn cụ thể (`message_id` từ nhãn `[#id]` trong lịch sử chat) để gắn thao tác Reply Quote (trả lời trích dẫn) vào câu trả lời sắp gửi cho khách hàng.';
    }

    public function requiredPermission(): ?string
    {
        return null;
    }

    /** CHỨC NĂNG: Phân loại tool nghiệp vụ riêng module (`specific`). INPUT: không. OUTPUT: string. */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_SPECIFIC;
    }

    /** CHỨC NĂNG: Mức tác động ghi dữ liệu nội bộ (`write`). INPUT: không. OUTPUT: string. */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_WRITE;
    }

    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $self = $this;

        return new class($self, $context) implements Tool
        {
            public function __construct(
                private readonly ReplyQuoteTool $tool,
                private readonly AgentExecutionContextContract $context,
            ) {}

            public function description(): Stringable|string
            {
                return $this->tool->description();
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'message_id' => $schema->integer()
                        ->min(1)
                        ->required()
                        ->description('ID số nguyên của tin nhắn cần trích dẫn (lấy chính xác từ nhãn `[#id]` trong lịch sử hội thoại, ví dụ `#262` -> truyền `262`).'),
                    'bubble_index' => $schema->integer()
                        ->min(1)
                        ->max(3)
                        ->description('Thứ tự bong bóng tin nhắn (1, 2 hoặc 3) sẽ gắn trích dẫn này khi câu trả lời được tách đoạn bằng dòng trống. Mặc định là 1 (bong bóng đầu tiên).'),
                    'reason' => $schema->string()
                        ->max(200)
                        ->description('Lý do ngắn gọn tại sao cần trích dẫn tin nhắn này (tùy chọn).'),
                    'inbox_conversation_id' => $schema->integer()
                        ->description('ID cuộc hội thoại OmniInbox (tùy chọn, mặc định lấy từ ngữ cảnh phiên chạy).'),
                ];
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->tool->execute($request->all(), $this->context);
            }
        };
    }

    /**
     * CHỨC NĂNG: Xác thực `message_id` thuộc đúng hội thoại hiện tại và đăng ký đích Reply Quote.
     * INPUT: array<string, mixed> $args, AgentExecutionContextContract $context. OUTPUT: string JSON.
     *
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, AgentExecutionContextContract $context): string
    {
        if ((bool) $context->variable('analysis_only', false)) {
            return $this->encodeJson([
                'ok'      => false,
                'error'   => 'analysis_only',
                'message' => 'Đang ở chế độ phân tích ngầm (analysis_only), không cần gọi Reply Quote.',
            ]);
        }

        $convId = (int) ($args['inbox_conversation_id'] ?? $context->variable('inbox_conversation_id') ?? 0);
        if ($convId <= 0) {
            return $this->encodeJson([
                'ok'      => false,
                'error'   => 'missing_conversation_id',
                'message' => 'Không xác định được ID cuộc hội thoại OmniInbox.',
            ]);
        }

        $messageId = isset($args['message_id']) && is_numeric($args['message_id'])
            ? (int) $args['message_id']
            : 0;
        if ($messageId <= 0) {
            return $this->encodeJson([
                'ok'      => false,
                'error'   => 'invalid_message_id',
                'message' => 'Tham số `message_id` phải là số nguyên dương lấy từ `[#id]` trong lịch sử chat.',
            ]);
        }

        /** @var ?InboxMessage $target */
        $target = InboxMessage::query()
            ->where('conversation_id', $convId)
            ->find($messageId);

        if ($target === null) {
            return $this->encodeJson([
                'ok'      => false,
                'error'   => 'message_not_found',
                'message' => "Không tìm thấy tin nhắn #{$messageId} trong hội thoại #{$convId}. Chỉ được chọn ID từ lịch sử chat hiện tại.",
            ]);
        }

        $payload = is_array($target->platform_payload_json) ? $target->platform_payload_json : [];
        $rawMsgType = strtolower(trim((string) ($payload['raw_msg_type'] ?? data_get($payload, 'quote_meta.msgType', ''))));
        if ($rawMsgType === 'group.poll') {
            return $this->encodeJson([
                'ok'      => false,
                'error'   => 'unsupported_message_type',
                'message' => 'Nền tảng không hỗ trợ trích dẫn trực tiếp tin nhắn bình chọn (poll). Hãy trả lời trực tiếp bằng văn bản.',
            ]);
        }

        $bubbleIndex = isset($args['bubble_index']) && is_numeric($args['bubble_index'])
            ? max(1, min(3, (int) $args['bubble_index']))
            : 1;

        $preview = trim((string) ($target->content ?? ''));
        if ($preview === '') {
            $preview = "[{$target->message_type}]";
        }
        $preview = Str::limit($preview, 120);

        return $this->encodeJson([
            'ok'                  => true,
            'conversation_id'     => $convId,
            'reply_to_message_id' => (int) $target->id,
            'external_message_id' => $target->external_message_id,
            'bubble_index'        => $bubbleIndex,
            'quoted_preview'      => $preview,
            'message'             => "Đã gắn trích dẫn (Reply Quote) vào tin nhắn #{$target->id} cho bong bóng số {$bubbleIndex}. Hãy viết câu trả lời tự nhiên trong `reply_text` (không cần chép lại nội dung tin gốc).",
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function encodeJson(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }
}
