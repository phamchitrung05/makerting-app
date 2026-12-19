<?php

namespace Modules\OmniInbox\Services\Config;

use Modules\OmniInbox\Models\InboxChannel;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Phân giải cấu hình lời chào mở đầu, tình huống đặc biệt,
 * chính sách im lặng (`allow_ai_silence`) và quy tắc Reply Quote của OmniInbox.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - firstReplyGreeting(): dựng lời chào mở đầu đã thay biến kênh/tên AI.
 * - specialCaseScenarios(): chuẩn hóa danh sách tình huống đặc biệt đang bật.
 * - allowAiSilence(): kiểm tra công tắc cho phép AI chủ động im lặng (Kênh -> Global).
 * - replyQuoteEnabled() / replyQuoteMode() / replyQuoteInstructions(): cấu hình Reply Quote.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mảng `$defaults` từ `OmniInboxConfigService` và `?InboxChannel`.
 * - OUTPUT: Giá trị cấu hình chính sách đã chuẩn hóa để nạp vào Rule/Orchestrator.
 * =====================================================================
 */
class PromptPolicyConfigResolver
{
    /**
     * CHỨC NĂNG: Lấy lời chào mẫu cho lượt phản hồi đầu tiên (thay `{channel_name}` và `{assistant_name}`).
     *
     * @param  array<string, mixed>  $defaults
     */
    public function firstReplyGreeting(array $defaults, ?InboxChannel $channel, ?string $assistantName): ?string
    {
        $template = trim((string) ($defaults['first_reply_greeting'] ?? ''));
        if ($template === '') {
            return null;
        }

        $channelName = trim((string) ($channel?->name ?? ''));
        if ($channelName === '') {
            $channelName = 'Shop';
        }

        $resolvedAssistant = ($assistantName !== null && $assistantName !== '') ? $assistantName : 'Trợ lý';

        return str_replace(
            ['{channel_name}', '{assistant_name}', '{ten_AI}', '{ten_ai}'],
            [$channelName, $resolvedAssistant, $resolvedAssistant, $resolvedAssistant],
            $template
        );
    }

    /**
     * CHỨC NĂNG: Lấy danh sách tình huống đặc biệt đang bật từ Settings OmniInbox.
     *
     * @param  array<string, mixed>  $defaults
     * @return list<array{title: string, condition: string, guidance: string}>
     */
    public function specialCaseScenarios(array $defaults): array
    {
        $raw = $defaults['special_case_scenarios'] ?? [];
        if (! is_array($raw)) {
            return [];
        }

        $items = [];
        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            if (array_key_exists('is_active', $entry) && ! (bool) $entry['is_active']) {
                continue;
            }

            $title = trim((string) ($entry['title'] ?? ''));
            $condition = trim((string) ($entry['condition'] ?? ''));
            $guidance = trim((string) ($entry['guidance'] ?? ''));
            if ($title === '' || $guidance === '') {
                continue;
            }

            $items[] = [
                'title'     => $title,
                'condition' => $condition,
                'guidance'  => $guidance,
            ];
        }

        return $items;
    }

    /**
     * CHỨC NĂNG: Kiểm tra chính sách cho phép AI chủ động im lặng (`should_reply = false`).
     * Ưu tiên cấu hình ghi đè trên kênh (`settings_json.allow_ai_silence`) trước giá trị toàn cục.
     *
     * @param  array<string, mixed>  $defaults
     */
    public function allowAiSilence(array $defaults, ?InboxChannel $channel = null): bool
    {
        $channelVal = $channel?->setting('allow_ai_silence');
        if ($channelVal !== null) {
            return (bool) $channelVal;
        }

        return (bool) ($defaults['allow_ai_silence'] ?? true);
    }

    /**
     * @param  array<string, mixed>  $defaults
     */
    public function replyQuoteEnabled(array $defaults): bool
    {
        return (bool) ($defaults['reply_quote_enabled'] ?? false);
    }

    /**
     * @param  array<string, mixed>  $defaults
     */
    public function replyQuoteMode(array $defaults): string
    {
        $mode = trim((string) ($defaults['reply_quote_mode'] ?? 'multi_topic'));

        return in_array($mode, ['multi_topic', 'group_only', 'all'], true) ? $mode : 'multi_topic';
    }

    /**
     * @param  array<string, mixed>  $defaults
     */
    public function replyQuoteInstructions(array $defaults): ?string
    {
        $text = trim((string) ($defaults['reply_quote_instructions'] ?? ''));

        return $text !== '' ? $text : null;
    }
}
