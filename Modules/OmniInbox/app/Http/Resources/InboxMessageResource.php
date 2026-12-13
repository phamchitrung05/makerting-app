<?php

namespace Modules\OmniInbox\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: API Resource tuần tự hóa từng tin nhắn trong hội thoại (`InboxMessage`).
 * =====================================================================
 *
 * Trả đầy đủ chiều gửi/nhận, người gửi (`sender_name`), nội dung, đính kèm,
 * trạng thái gửi (`delivery_status`, `error_message`) và thông tin đối chiếu AI
 * (`ai_suggested_content`, `was_ai_edited`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - toArray(Request $request): xuất mảng thông tin tin nhắn chuẩn hóa.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Model `InboxMessage` và `Request`.
 * - OUTPUT: array<string, mixed> dữ liệu tin nhắn cho UI Live Chat.
 * =====================================================================
 */
class InboxMessageResource extends JsonResource
{
    /**
     * CHỨC NĂNG: Chuyển đổi `InboxMessage` thành mảng dữ liệu JSON cho Live Chat.
     * INPUT: Request $request. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $payload = is_array($this->platform_payload_json) ? $this->platform_payload_json : [];
        $payloadSenderName = isset($payload['sender_name']) ? trim((string) $payload['sender_name']) : '';
        $staffSenderName = $this->whenLoaded('senderUser', fn () => $this->senderUser?->name);
        $resolvedSenderName = (is_string($staffSenderName) && trim($staffSenderName) !== '')
            ? trim($staffSenderName)
            : ($payloadSenderName !== '' ? $payloadSenderName : null);

        $replyTo = null;
        if ($this->relationLoaded('replyToMessage') && $this->replyToMessage !== null) {
            $rt = $this->replyToMessage;
            $rtPayload = is_array($rt->platform_payload_json) ? $rt->platform_payload_json : [];
            $rtSenderName = isset($rtPayload['sender_name']) && trim((string) $rtPayload['sender_name']) !== ''
                ? trim((string) $rtPayload['sender_name'])
                : ($rt->direction === 'inbound' ? 'Khách hàng' : 'Shop');

            $replyTo = [
                'id'           => $rt->id,
                'sender_type'  => $rt->sender_type,
                'sender_name'  => $rtSenderName,
                'message_type' => $rt->message_type,
                'content'      => $rt->content,
            ];
        } elseif (is_array($payload['inbound_quote'] ?? null) && trim((string) ($payload['inbound_quote']['text'] ?? '')) !== '') {
            $replyTo = [
                'id'           => $this->reply_to_message_id,
                'sender_type'  => null,
                'sender_name'  => 'Tin nhắn được trích dẫn',
                'message_type' => 'text',
                'content'      => trim((string) $payload['inbound_quote']['text']),
            ];
        }

        return [
            'id'                  => $this->id,
            'conversation_id'     => $this->conversation_id,
            'direction'           => $this->direction,
            'sender_type'         => $this->sender_type,
            'sender_user_id'      => $this->sender_user_id,
            'sender_name'         => $resolvedSenderName,
            'sender_role'         => isset($payload['sender_role']) && trim((string) $payload['sender_role']) !== ''
                ? trim((string) $payload['sender_role'])
                : null,
            'sender_uid'          => isset($payload['sender_uid']) && trim((string) $payload['sender_uid']) !== ''
                ? trim((string) $payload['sender_uid'])
                : null,
            'sender_avatar'       => isset($payload['sender_avatar']) && trim((string) $payload['sender_avatar']) !== ''
                ? trim((string) $payload['sender_avatar'])
                : null,
            'external_message_id' => $this->external_message_id,
            'reply_to_message_id' => $this->reply_to_message_id,
            'reply_to'            => $replyTo,
            'message_type'         => $this->message_type,
            'content'              => $this->content,
            'attachments_json'     => $this->attachments_json ?? [],
            'delivery_status'      => $this->delivery_status,
            'error_code'           => $this->error_code,
            'error_message'        => $this->error_message,
            'ai_run_id'            => $this->ai_run_id,
            'ai_suggested_content' => $this->ai_suggested_content,
            'was_ai_edited'        => (bool) $this->was_ai_edited,
            'sent_at'              => ($this->sent_at ?? $this->created_at)?->toIso8601String(),
            'created_at'          => $this->created_at?->toIso8601String(),
        ];
    }
}
