<?php

namespace Modules\OmniInbox\Ai\Memory;

use Modules\Core\Contracts\ConversationOrderSummaryContract;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Throwable;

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
        $config = app(OmniInboxConfigService::class);
        $tz = $config->displayTimezone();
        $nowLocal = now()->timezone($tz)->format('d/m/Y H:i');
        $personaName = $config->aiPersonaName($channel);

        $infoLines = [
            '## 1. THÔNG TIN HỘI THOẠI & KHÁCH HÀNG',
            "- ID hội thoại OmniInbox: {$conversation->id}",
            "- Thời gian hiện tại hệ thống: {$nowLocal} ({$tz})",
            "- Kênh: {$channel->name} ({$channel->platform})",
        ];

        if ($personaName !== null) {
            $infoLines[] = "- Tên xưng hô của bạn trên kênh này: {$personaName} (dùng tên này khi giới thiệu hoặc ký tên; luôn giữ đúng cặp đại từ xưng hô của WritingStyle như 'em {$personaName}' - 'anh/chị' hoặc 'mình {$personaName}' - 'bạn').";
        }

        $infoLines = array_merge($infoLines, [
            '- Loại hội thoại: ' . ($isGroup ? 'Nhóm chat 3 bên (Chủ shop + Trợ lý AI + Khách hàng)' : 'Chat trực tiếp 1-1'),
            '- Khách hàng: ' . ($contact?->display_name ?? 'Khách'),
            '- SĐT: ' . ($contact?->phone ?: 'Chưa có') . ' | Email: ' . ($contact?->email ?: 'Chưa có'),
            '- Địa chỉ: ' . ($contact?->address ?: 'Chưa có'),
            '- Ghi chú CRM: ' . ($contact?->notes ?: 'Không có'),
            '- Ngữ cảnh trang/kênh (context_json): ' . json_encode($conversation->context_json ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        $orderLines = $this->formatActiveOrderLines($conversation);
        if ($orderLines !== []) {
            $infoLines = array_merge($infoLines, $orderLines);
        }

        return implode("\n", $infoLines);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nạp tóm tắt đơn hàng hiện có (tối đa 3 đơn chưa hủy) của đúng hội thoại này
     * qua `ConversationOrderSummaryContract` (gồm đã trả, còn lại, trạng thái giao hàng và
     * nhắc quy tắc không tự sửa đơn đã xác nhận / đặt thêm bằng `is_new_order=true`).
     * =====================================================================
     * INPUT : InboxConversation $conversation.
     * OUTPUT: list<string>.
     * SIDE EFFECT: Không có (chỉ đọc).
     * =====================================================================
     *
     * @return list<string>
     */
    protected function formatActiveOrderLines(InboxConversation $conversation): array
    {
        if ($conversation->isTrainingRoom() || $conversation->isExecutiveRoom()) {
            return [];
        }

        if (! app()->bound(ConversationOrderSummaryContract::class)) {
            return [];
        }

        try {
            $orders = app(ConversationOrderSummaryContract::class)
                ->recentOrdersForConversation((int) $conversation->id, 3);
        } catch (Throwable) {
            return [];
        }

        if ($orders === []) {
            return [];
        }

        $hasConfirmedOrder = false;
        $confirmedStatuses = ['pending', 'processing', 'completed'];

        $lines = ['- Đơn hàng hiện có của hội thoại này (CHỈ dùng để tra cứu / gọi `order.render_quote_image` gửi đúng khách này):'];
        foreach ($orders as $order) {
            $totalAmount = (float) ($order['total_amount'] ?? 0);
            $paidAmount = (float) ($order['paid_amount'] ?? 0);
            $remainingAmount = (float) ($order['remaining_amount'] ?? max(0.0, $totalAmount - $paidAmount));
            $deliveryStatusLabel = (string) ($order['delivery_status_label'] ?? 'Chưa giao');

            $totalFormatted = number_format($totalAmount, 0, ',', '.') . 'đ';
            $paidFormatted = number_format($paidAmount, 0, ',', '.') . 'đ';
            $remainingFormatted = number_format($remainingAmount, 0, ',', '.') . 'đ';
            $delivery = ! empty($order['expected_delivery_at']) ? " | Giao: {$order['expected_delivery_at']}" : '';

            $status = (string) ($order['status'] ?? '');
            if (in_array($status, $confirmedStatuses, true)) {
                $hasConfirmedOrder = true;
            }

            $lines[] = "  • ID: {$order['id']} | Mã: {$order['order_code']} | Trạng thái: {$order['status_label']} ({$status}) | Thanh toán: {$order['payment_status']} | Tổng: {$totalFormatted} | Đã trả: {$paidFormatted} | Còn lại: {$remainingFormatted} | Giao hàng: {$deliveryStatusLabel}{$delivery} | Món: {$order['items_summary']}";
        }

        if ($hasConfirmedOrder) {
            $lines[] = '  • Lưu ý: Đơn đã xác nhận (pending/processing/completed) AI không tự sửa; nếu khách muốn đổi đơn cũ thì báo nhân viên xử lý, còn nếu khách đặt thêm đơn mới thì gọi `order.upsert_draft_from_chat` với `is_new_order=true`.';
        }

        return $lines;
    }
}
