<?php

namespace Modules\OmniInbox\Ai\Memory;

use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\OmniInboxConfigService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ nhớ hồ sơ khách hàng & ngữ cảnh kênh (`CustomerProfileMemory`)
 * cho AI Agent OmniInbox.
 * =====================================================================
 *
 * Tổng hợp thông tin dài hạn từ `inbox_contacts` (tên, SĐT, email, địa chỉ,
 * ghi chú CRM), thông tin kênh (`inbox_channels`), loại hội thoại (1-1 hoặc
 * Nhóm 3 bên) và `context_json` thành mục `## 1` nạp vào prompt AI.
 *
 * Là điểm mở rộng duy nhất khi nối thêm dữ liệu hồ sơ từ module `Customer`
 * hoặc lịch sử đơn hàng `Order` mà không phải sửa `ConversationAiOrchestrator`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - formatSection(): dựng mục `## 1. THÔNG TIN HỘI THOẠI & KHÁCH HÀNG`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxChannel` và `InboxConversation` (đã eager load `contact`).
 * - OUTPUT: Chuỗi văn bản mô tả hồ sơ khách hàng và ngữ cảnh kênh cho prompt.
 * =====================================================================
 */
class CustomerProfileMemory
{
    /**
     * CHỨC NĂNG: Dựng mục `## 1. THÔNG TIN HỘI THOẠI & KHÁCH HÀNG` nạp vào prompt AI.
     * INPUT: InboxChannel $channel, InboxConversation $conversation. OUTPUT: string.
     */
    public function formatSection(InboxChannel $channel, InboxConversation $conversation): string
    {
        $isGroup = $conversation->thread_type === 'group';
        $contact = $conversation->contact;
        $tz = app(OmniInboxConfigService::class)->displayTimezone();
        $nowLocal = now()->timezone($tz)->format('d/m/Y H:i');

        $infoLines = [
            '## 1. THÔNG TIN HỘI THOẠI & KHÁCH HÀNG',
            "- ID hội thoại OmniInbox: {$conversation->id}",
            "- Thời gian hiện tại hệ thống: {$nowLocal} ({$tz})",
            "- Kênh: {$channel->name} ({$channel->platform})",
            '- Loại hội thoại: ' . ($isGroup ? 'Nhóm chat 3 bên (Chủ shop + Trợ lý AI + Khách hàng)' : 'Chat trực tiếp 1-1'),
            '- Khách hàng: ' . ($contact?->display_name ?? 'Khách'),
            '- SĐT: ' . ($contact?->phone ?: 'Chưa có') . ' | Email: ' . ($contact?->email ?: 'Chưa có'),
            '- Địa chỉ: ' . ($contact?->address ?: 'Chưa có'),
            '- Ghi chú CRM: ' . ($contact?->notes ?: 'Không có'),
            '- Ngữ cảnh trang/kênh (context_json): ' . json_encode($conversation->context_json ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];

        if ($isGroup) {
            $infoLines[] = '- Quy tắc Nhóm 3 bên: Tuyệt đối tuân thủ mức giá, chiết khấu, thời hạn và cam kết mà [Chủ shop - ...] đã chốt trước đó trong nhóm; xưng hô đúng vai Trợ lý của shop và không hỏi lại thông tin Chủ shop đã giải quyết.';
        }

        return implode("\n", $infoLines);
    }
}
