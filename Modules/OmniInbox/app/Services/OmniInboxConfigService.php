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
 * =====================================================================
 */
class OmniInboxConfigService
{
    /**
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

    public function defaultAiMode(?InboxChannel $channel = null): string
    {
        if ($channel && is_string($channel->default_ai_mode) && $channel->default_ai_mode !== '') {
            return $channel->default_ai_mode;
        }

        $mode = (string) ($this->globalDefaults()['default_ai_mode'] ?? ConversationAiMode::AiDraft->value);

        return in_array($mode, ConversationAiMode::values(), true) ? $mode : ConversationAiMode::AiDraft->value;
    }

    public function debounceSeconds(?InboxChannel $channel = null): int
    {
        $channelVal = $channel?->setting('debounce_seconds');
        if ($channelVal !== null && is_numeric($channelVal)) {
            return max(1, min(30, (int) $channelVal));
        }

        return max(1, min(30, (int) ($this->globalDefaults()['debounce_seconds'] ?? 4)));
    }

    public function humanPauseMinutes(?InboxChannel $channel = null): int
    {
        $channelVal = $channel?->setting('human_pause_minutes');
        if ($channelVal !== null && is_numeric($channelVal)) {
            return max(1, min(1440, (int) $channelVal));
        }

        return max(1, min(1440, (int) ($this->globalDefaults()['human_pause_minutes'] ?? 30)));
    }

    public function maxHistoryMessages(): int
    {
        return max(5, min(50, (int) ($this->globalDefaults()['max_history_messages'] ?? 15)));
    }

    public function agentPresetKey(?InboxChannel $channel = null): string
    {
        $channelPreset = trim((string) ($channel?->setting('ai_agent_preset_key') ?? ''));
        if ($channelPreset !== '') {
            return $channelPreset;
        }

        $globalPreset = trim((string) ($this->globalDefaults()['ai_agent_preset_key'] ?? 'omni_inbox.sales_consultant'));

        return $globalPreset !== '' ? $globalPreset : 'omni_inbox.sales_consultant';
    }

    public function globalSalesInstructions(): ?string
    {
        $text = trim((string) ($this->globalDefaults()['global_sales_instructions'] ?? ''));

        return $text !== '' ? $text : null;
    }

    public function autoGenerateImageEnabled(?InboxChannel $channel = null): bool
    {
        $channelVal = $channel?->setting('ai_auto_generate_image');
        if ($channelVal !== null) {
            return (bool) $channelVal;
        }

        return (bool) ($this->globalDefaults()['ai_auto_generate_image'] ?? true);
    }

    public function rateLimitPerMin(): int
    {
        return max(5, min(120, (int) ($this->globalDefaults()['rate_limit_per_min'] ?? 30)));
    }

    public function escalateNotifyEnabled(): bool
    {
        return (bool) ($this->globalDefaults()['escalate_notify_enabled'] ?? true);
    }
}
