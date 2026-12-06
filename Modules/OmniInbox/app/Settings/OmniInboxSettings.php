<?php

namespace Modules\OmniInbox\Settings;

use Illuminate\Validation\Rule;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\Settings\Contracts\ModularSettingsContract;
use Spatie\LaravelSettings\Settings;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Nhóm cài đặt mặc định cho module OmniInbox
 * (`group = 'omni_inbox'`) đăng ký vào SettingsRegistry.
 * =====================================================================
 *
 * Là tầng mặc định toàn hệ thống trong chuỗi kế thừa 3 tầng:
 *   OmniInboxSettings (Global) -> InboxChannel -> InboxConversation.
 *
 * Cho phép admin chọn mặc định Writing Style, Visual Style, chế độ AI,
 * AI Agent Preset, thời gian debounce gom tin nhắn, thời gian tạm dừng AI
 * khi nhân viên tiếp quản và các ngưỡng an toàn vận hành.
 * =====================================================================
 */
class OmniInboxSettings extends Settings implements ModularSettingsContract
{
    /** @var int Khóa lạc quan — client gửi expected_version để chống ghi đè. */
    public int $version;

    /** @var int|null writing_profiles.id mặc định áp cho hội thoại OmniInbox. */
    public ?int $default_writing_profile_id;

    /** @var int|null visual_styles.id mặc định áp cho hội thoại OmniInbox. */
    public ?int $default_visual_style_id;

    /** @var string Chế độ AI mặc định (ai_draft | ai_auto | human_takeover). */
    public string $default_ai_mode;

    /** @var string Mã AI Agent Preset trong AiAgentStudio. */
    public string $ai_agent_preset_key;

    /** @var string|null Chỉ dẫn chung áp dụng cho mọi cuộc tư vấn (giờ làm việc, chính sách...). */
    public ?string $global_sales_instructions;

    /** @var int Số giây gom tin nhắn liên tiếp trước khi kích hoạt AI (1–30s). */
    public int $debounce_seconds;

    /** @var int Số phút tự tạm dừng AI khi nhân viên gõ tin thủ công (1–1440 phút). */
    public int $human_pause_minutes;

    /** @var int Số tin nhắn gần nhất đưa vào ngữ cảnh AI (5–50). */
    public int $max_history_messages;

    /** @var bool Cho phép AI tự gọi VisualStyle/Media sinh ảnh mockup trong chế độ tự động. */
    public bool $ai_auto_generate_image;

    /** @var int Giới hạn số tin gửi ra tối đa mỗi phút trên 1 kênh (5–120). */
    public int $rate_limit_per_min;

    /** @var bool Gửi cảnh báo lên TaskCenter khi AI gọi escalate_to_staff. */
    public bool $escalate_notify_enabled;

    public static function group(): string
    {
        return 'omni_inbox';
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'default_writing_profile_id' => null,
            'default_visual_style_id'    => null,
            'default_ai_mode'            => ConversationAiMode::AiDraft->value,
            'ai_agent_preset_key'        => 'omni_inbox.sales_consultant',
            'global_sales_instructions'  => null,
            'debounce_seconds'           => 4,
            'human_pause_minutes'        => 30,
            'max_history_messages'       => 15,
            'ai_auto_generate_image'     => true,
            'rate_limit_per_min'         => 30,
            'escalate_notify_enabled'    => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function validationRules(): array
    {
        return [
            'default_writing_profile_id' => ['nullable', 'integer', 'exists:writing_profiles,id'],
            'default_visual_style_id'    => ['nullable', 'integer', 'exists:visual_styles,id'],
            'default_ai_mode'            => ['sometimes', 'required', 'string', Rule::in(ConversationAiMode::values())],
            'ai_agent_preset_key'        => ['sometimes', 'required', 'string', 'max:100'],
            'global_sales_instructions'  => ['nullable', 'string', 'max:5000'],
            'debounce_seconds'           => ['sometimes', 'required', 'integer', 'min:1', 'max:30'],
            'human_pause_minutes'        => ['sometimes', 'required', 'integer', 'min:1', 'max:1440'],
            'max_history_messages'       => ['sometimes', 'required', 'integer', 'min:5', 'max:50'],
            'ai_auto_generate_image'     => ['sometimes', 'required', 'boolean'],
            'rate_limit_per_min'         => ['sometimes', 'required', 'integer', 'min:5', 'max:120'],
            'escalate_notify_enabled'    => ['sometimes', 'required', 'boolean'],
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function secretProperties(): array
    {
        return [];
    }

    public static function permission(): string
    {
        return 'settings.omni_inbox';
    }
}
