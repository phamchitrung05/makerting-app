<?php

namespace Modules\OmniInbox\Services;

use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Settings\OmniInboxSettings;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp nhất cấu hình mặc định 3 tầng cho OmniInbox:
 *   OmniInboxSettings (Module Settings) -> InboxChannel -> InboxConversation.
 * =====================================================================
 *
 * Bảo đảm đọc an toàn ngay cả khi bảng `settings` chưa chạy migration
 * `Modules/OmniInbox/database/settings` (fallback về defaults/config).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - globalDefaults(): đọc và hợp nhất `OmniInboxSettings` với giá trị mặc định.
 * - defaultWritingProfileId() / defaultVisualStyleId(): phân giải ID hồ sơ theo chuỗi 3 tầng.
 * - defaultAiMode() / debounceSeconds() / humanPauseMinutes(): phân giải cấu hình theo kênh -> global.
 * - maxHistoryMessages() / agentPresetKey() / globalSalesInstructions(): lấy cấu hình ngữ cảnh AI.
 * - autoGenerateImageEnabled() / rateLimitPerMin() / escalateNotifyEnabled(): các cờ & giới hạn vận hành.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `?InboxChannel`, `?InboxConversation` tùy chọn cần phân giải cấu hình.
 * - OUTPUT: Giá trị cấu hình cuối cùng đã kế thừa đúng thứ tự ưu tiên 3 tầng.
 * =====================================================================
 */
class OmniInboxConfigService
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đọc toàn bộ cài đặt toàn cục từ `OmniInboxSettings` có fallback an toàn.
     * =====================================================================
     *
     * INPUT:
     * - Không có.
     *
     * OUTPUT:
     * - array<string, mixed>: mảng cấu hình hợp nhất từ defaults + DB settings (hoặc config nếu chưa migrate).
     * =====================================================================
     *
     * @return array<string, mixed>
     */
    public function globalDefaults(): array
    {
        $defaults = OmniInboxSettings::defaults();

        try {
            $registered = config('settings.settings', []);
            if (! in_array(OmniInboxSettings::class, $registered, true)) {
                config(['settings.settings' => array_merge($registered, [OmniInboxSettings::class])]);
            }

            /** @var OmniInboxSettings $settings */
            $settings = app(OmniInboxSettings::class);
            $values = $settings->toArray();

            return array_merge($defaults, $values);
        } catch (Throwable) {
            return array_merge($defaults, [
                'debounce_seconds'    => (int) config('omniinbox.defaults.debounce_seconds', $defaults['debounce_seconds']),
                'human_pause_minutes' => (int) config('omniinbox.defaults.human_pause_minutes', $defaults['human_pause_minutes']),
                'rate_limit_per_min'  => (int) config('omniinbox.defaults.rate_limit_per_min', $defaults['rate_limit_per_min']),
            ]);
        }
    }

    /**
     * CHỨC NĂNG: Phân giải `writing_profile_id` theo thứ tự Conversation -> Channel -> Global Settings.
     * INPUT: ?InboxChannel $channel, ?InboxConversation $conversation. OUTPUT: ?int.
     */
    public function defaultWritingProfileId(?InboxChannel $channel = null, ?InboxConversation $conversation = null): ?int
    {
        if ($conversation?->writing_profile_id) {
            return (int) $conversation->writing_profile_id;
        }
        if ($channel?->default_writing_profile_id) {
            return (int) $channel->default_writing_profile_id;
        }

        $globalId = $this->globalDefaults()['default_writing_profile_id'] ?? null;

        return $globalId ? (int) $globalId : null;
    }

    /**
     * CHỨC NĂNG: Phân giải `visual_style_id` theo thứ tự Conversation -> Channel -> Global Settings.
     * INPUT: ?InboxChannel $channel, ?InboxConversation $conversation. OUTPUT: ?int.
     */
    public function defaultVisualStyleId(?InboxChannel $channel = null, ?InboxConversation $conversation = null): ?int
    {
        if ($conversation?->visual_style_id) {
            return (int) $conversation->visual_style_id;
        }
        if ($channel?->default_visual_style_id) {
            return (int) $channel->default_visual_style_id;
        }

        $globalId = $this->globalDefaults()['default_visual_style_id'] ?? null;

        return $globalId ? (int) $globalId : null;
    }

    /**
     * CHỨC NĂNG: Lấy chế độ AI mặc định (`ai_auto` | `ai_draft` | `human_takeover`) theo Channel -> Global.
     * INPUT: ?InboxChannel $channel. OUTPUT: string hợp lệ theo `ConversationAiMode`.
     */
    public function defaultAiMode(?InboxChannel $channel = null): string
    {
        if ($channel && is_string($channel->default_ai_mode) && $channel->default_ai_mode !== '') {
            return $channel->default_ai_mode;
        }

        $mode = (string) ($this->globalDefaults()['default_ai_mode'] ?? ConversationAiMode::AiDraft->value);

        return in_array($mode, ConversationAiMode::values(), true) ? $mode : ConversationAiMode::AiDraft->value;
    }

    /**
     * CHỨC NĂNG: Lấy thời gian chờ debounce (1..30 giây) ưu tiên theo kênh rồi tới global.
     * INPUT: ?InboxChannel $channel. OUTPUT: int (mặc định 4).
     */
    public function debounceSeconds(?InboxChannel $channel = null): int
    {
        $channelVal = $channel?->setting('debounce_seconds');
        if ($channelVal !== null && is_numeric($channelVal)) {
            return max(1, min(30, (int) $channelVal));
        }

        return max(1, min(30, (int) ($this->globalDefaults()['debounce_seconds'] ?? 4)));
    }

    /**
     * CHỨC NĂNG: Lấy số phút tạm dừng AI khi nhân viên gõ tin thủ công (1..1440 phút).
     * INPUT: ?InboxChannel $channel. OUTPUT: int (mặc định 30).
     */
    public function humanPauseMinutes(?InboxChannel $channel = null): int
    {
        $channelVal = $channel?->setting('human_pause_minutes');
        if ($channelVal !== null && is_numeric($channelVal)) {
            return max(1, min(1440, (int) $channelVal));
        }

        return max(1, min(1440, (int) ($this->globalDefaults()['human_pause_minutes'] ?? 30)));
    }

    /**
     * CHỨC NĂNG: Lấy số tin nhắn gần nhất đưa vào ngữ cảnh AI (5..50 tin, mặc định 15).
     * INPUT: không. OUTPUT: int.
     */
    public function maxHistoryMessages(): int
    {
        return max(5, min(50, (int) ($this->globalDefaults()['max_history_messages'] ?? 15)));
    }

    /**
     * CHỨC NĂNG: Lấy mã AI Agent Preset áp dụng cho kênh (`ai_agent_preset_key` -> global -> fallback).
     * INPUT: ?InboxChannel $channel. OUTPUT: string.
     */
    public function agentPresetKey(?InboxChannel $channel = null): string
    {
        $channelPreset = trim((string) ($channel?->setting('ai_agent_preset_key') ?? ''));
        if ($channelPreset !== '') {
            return $channelPreset;
        }

        $globalPreset = trim((string) ($this->globalDefaults()['ai_agent_preset_key'] ?? 'omni_inbox.sales_consultant'));

        return $globalPreset !== '' ? $globalPreset : 'omni_inbox.sales_consultant';
    }

    /**
     * CHỨC NĂNG: Lấy chỉ dẫn bán hàng chung (chính sách, giờ làm việc...) từ Settings toàn cục.
     * INPUT: không. OUTPUT: ?string.
     */
    public function globalSalesInstructions(): ?string
    {
        $text = trim((string) ($this->globalDefaults()['global_sales_instructions'] ?? ''));

        return $text !== '' ? $text : null;
    }

    /**
     * CHỨC NĂNG: Lấy lời chào mẫu cho lượt phản hồi đầu tiên (thay thế `{channel_name}` nếu có).
     * INPUT: ?InboxChannel $channel. OUTPUT: ?string.
     */
    public function firstReplyGreeting(?InboxChannel $channel = null): ?string
    {
        $template = trim((string) ($this->globalDefaults()['first_reply_greeting'] ?? ''));
        if ($template === '') {
            return null;
        }

        $channelName = trim((string) ($channel?->name ?? ''));
        if ($channelName === '') {
            $channelName = 'Shop';
        }

        return str_replace('{channel_name}', $channelName, $template);
    }

    /**
     * CHỨC NĂNG: Lấy danh sách tình huống đặc biệt đang bật từ Settings OmniInbox.
     * INPUT: không. OUTPUT: list<array{title: string, condition: string, guidance: string}>.
     *
     * @return list<array{title: string, condition: string, guidance: string}>
     */
    public function specialCaseScenarios(): array
    {
        $raw = $this->globalDefaults()['special_case_scenarios'] ?? [];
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
     * CHỨC NĂNG: Kiểm tra kênh/hệ thống có cho phép AI tự gọi sinh ảnh mockup hay không.
     * INPUT: ?InboxChannel $channel. OUTPUT: bool.
     */
    public function autoGenerateImageEnabled(?InboxChannel $channel = null): bool
    {
        $channelVal = $channel?->setting('ai_auto_generate_image');
        if ($channelVal !== null) {
            return (bool) $channelVal;
        }

        return (bool) ($this->globalDefaults()['ai_auto_generate_image'] ?? true);
    }

    /**
     * CHỨC NĂNG: Lấy giới hạn số tin gửi ra tối đa mỗi phút trên một kênh (5..120, mặc định 30).
     * INPUT: không. OUTPUT: int.
     */
    public function rateLimitPerMin(): int
    {
        return max(5, min(120, (int) ($this->globalDefaults()['rate_limit_per_min'] ?? 30)));
    }

    /**
     * CHỨC NĂNG: Kiểm tra có bật đẩy cảnh báo lên TaskCenter khi AI escalate sang nhân viên không.
     * INPUT: không. OUTPUT: bool.
     */
    public function escalateNotifyEnabled(): bool
    {
        return (bool) ($this->globalDefaults()['escalate_notify_enabled'] ?? true);
    }
}
