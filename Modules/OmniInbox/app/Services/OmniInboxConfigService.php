<?php

namespace Modules\OmniInbox\Services;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\Schema;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\CoreAi\Models\AiModel;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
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
     * CHỨC NĂNG: Lấy số tin nhắn gần nhất đưa vào ngữ cảnh AI (5..500 tin, mặc định 15).
     * INPUT: không. OUTPUT: int.
     */
    public function maxHistoryMessages(): int
    {
        return max(5, min(500, (int) ($this->globalDefaults()['max_history_messages'] ?? 15)));
    }

    /**
     * CHỨC NĂNG: Kiểm tra có bật tính năng Tóm tắt cuốn chiếu dài hạn (Rolling Summary) không.
     * INPUT: không. OUTPUT: bool.
     */
    public function rollingSummaryEnabled(): bool
    {
        return (bool) ($this->globalDefaults()['rolling_summary_enabled'] ?? true);
    }

    /**
     * CHỨC NĂNG: Số tin nhắn tươi giữ nguyên văn sau khi nén lịch sử cũ vào Rolling Summary (10..60).
     * INPUT: không. OUTPUT: int.
     */
    public function rollingSummaryRecentWindow(): int
    {
        return max(10, min(60, (int) ($this->globalDefaults()['rolling_summary_recent_window'] ?? 25)));
    }

    /**
     * CHỨC NĂNG: Số tin nhắn trôi ra ngoài cửa sổ tươi cần tích lũy đủ mới chạy 1 lần nén cuốn chiếu (5..50).
     * INPUT: không. OUTPUT: int.
     */
    public function rollingSummaryBatchSize(): int
    {
        return max(5, min(50, (int) ($this->globalDefaults()['rolling_summary_batch_size'] ?? 15)));
    }

    /**
     * CHỨC NĂNG: Lấy mã AI Agent Preset áp dụng cho kênh (`ai_agent_preset_key` -> global -> fallback).
     * Tự động kiểm tra Agent còn tồn tại & đang bật (hoặc là preset `omni_inbox` hệ thống),
     * tránh lỗi nếu Agent nhân bản gắn trước đó đã bị xóa hoặc tạm tắt.
     * INPUT: ?InboxChannel $channel. OUTPUT: string.
     */
    public function agentPresetKey(?InboxChannel $channel = null): string
    {
        $channelPreset = trim((string) ($channel?->setting('ai_agent_preset_key') ?? ''));
        if ($channelPreset !== '' && $this->isSelectableChannelAgentCode($channelPreset)) {
            return $channelPreset;
        }

        $globalPreset = trim((string) ($this->globalDefaults()['ai_agent_preset_key'] ?? 'omni_inbox.sales_consultant'));
        if ($globalPreset !== '' && $this->isSelectableChannelAgentCode($globalPreset)) {
            return $globalPreset;
        }

        return 'omni_inbox.sales_consultant';
    }

    /**
     * CHỨC NĂNG: Kiểm tra mã Agent có hợp lệ & đang khả dụng để gán cho kênh OmniInbox hay không.
     * INPUT: string $code. OUTPUT: bool.
     */
    public function isSelectableChannelAgentCode(string $code): bool
    {
        $normalized = trim($code);
        if ($normalized === '') {
            return false;
        }

        try {
            if (class_exists(AiAgent::class) && Schema::hasTable('ai_agents')) {
                $agent = AiAgent::query()->where('code', $normalized)->first(['id', 'module_scope', 'is_active']);
                if ($agent !== null) {
                    return (bool) $agent->is_active && $agent->module_scope === AiAgent::SCOPE_OMNI_INBOX;
                }
            }
        } catch (Throwable) {
            return true;
        }

        if (class_exists(AgentPresetRegistry::class) && app()->bound(AgentPresetRegistry::class)) {
            foreach (app(AgentPresetRegistry::class)->all() as $preset) {
                if ($preset->code() === $normalized && $preset->moduleScope() === AiAgent::SCOPE_OMNI_INBOX) {
                    return true;
                }
            }
        }

        return ! class_exists(AiAgent::class) || ! Schema::hasTable('ai_agents');
    }

    /**
     * CHỨC NĂNG: Rule validate dùng chung cho FormRequest khi gán `settings_json.ai_agent_preset_key`.
     * INPUT: mixed $value, Closure $fail. OUTPUT: void.
     */
    public function validateChannelAgentPresetCode(mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            return;
        }

        if (! $this->isSelectableChannelAgentCode($value)) {
            $fail('AI Agent đã chọn không tồn tại, đang tạm tắt hoặc không thuộc phạm vi omni_inbox.');
        }
    }

    /**
     * CHỨC NĂNG: Trả về múi giờ hiển thị thực tế của hệ thống (`GeneralSettings::$timezone`,
     * fallback `config('app.timezone')`) để định dạng giờ gửi cho AI và khung ngoài giờ hành chính.
     * INPUT: không. OUTPUT: string IANA timezone (vd: `Asia/Ho_Chi_Minh`).
     */
    public function displayTimezone(): string
    {
        try {
            if (class_exists(\Modules\Settings\Settings\GeneralSettings::class)) {
                $tz = trim((string) (app(\Modules\Settings\Settings\GeneralSettings::class)->timezone ?? ''));
                if ($tz !== '' && in_array($tz, timezone_identifiers_list(), true)) {
                    return $tz;
                }
            }
        } catch (Throwable) {
            // Chưa chạy migration settings 'site' trong test cô lập -> fallback về config('app.timezone').
        }

        $appTz = trim((string) config('app.timezone', 'UTC'));

        return $appTz !== '' && in_array($appTz, timezone_identifiers_list(), true)
            ? $appTz
            : 'UTC';
    }

    /**
     * CHỨC NĂNG: Lấy thời gian chờ tối đa cho mỗi lượt gọi AI (15..120 giây).
     * INPUT: không. OUTPUT: int (mặc định 45).
     */
    public function aiTimeoutSeconds(): int
    {
        $val = $this->globalDefaults()['ai_timeout_seconds'] ?? null;
        if ($val !== null && is_numeric($val)) {
            return max(15, min(120, (int) $val));
        }

        return max(15, min(120, (int) config('omniinbox.ai.timeout_seconds', 45)));
    }

    /**
     * CHỨC NĂNG: Phân giải cặp `(provider_key, model_id)` trong `CoreAi` cho luồng chat hoặc phân tích ngầm OmniInbox.
     * - Tư vấn chat (`$analysisOnly = false`): dùng `chat_ai_model_id` (null = kế thừa Agent / CoreAi mặc định).
     * - Phân tích ngầm (`$analysisOnly = true`): ưu tiên `analysis_ai_model_id`, fallback về `chat_ai_model_id`.
     * INPUT: bool $analysisOnly.
     * OUTPUT: array{model_db_id: ?int, provider_key: ?string, model_id: ?string}.
     *
     * @return array{model_db_id: ?int, provider_key: ?string, model_id: ?string}
     */
    public function resolveAiModelTarget(bool $analysisOnly = false): array
    {
        $defaults = $this->globalDefaults();
        $chatModelId = isset($defaults['chat_ai_model_id']) && is_numeric($defaults['chat_ai_model_id'])
            ? (int) $defaults['chat_ai_model_id']
            : null;
        $analysisModelId = isset($defaults['analysis_ai_model_id']) && is_numeric($defaults['analysis_ai_model_id'])
            ? (int) $defaults['analysis_ai_model_id']
            : null;

        $selectedId = $analysisOnly
            ? ($analysisModelId ?: $chatModelId)
            : $chatModelId;

        return $this->lookupUsableAiModel($selectedId);
    }

    /**
     * CHỨC NĂNG: Phân giải cặp `(provider_key, model_id)` riêng cho tool sinh ảnh mockup OmniInbox.
     * INPUT: không. OUTPUT: array{model_db_id: ?int, provider_key: ?string, model_id: ?string}.
     *
     * @return array{model_db_id: ?int, provider_key: ?string, model_id: ?string}
     */
    public function resolveImageAiModelTarget(): array
    {
        $defaults = $this->globalDefaults();
        $imageModelId = isset($defaults['image_ai_model_id']) && is_numeric($defaults['image_ai_model_id'])
            ? (int) $defaults['image_ai_model_id']
            : null;

        return $this->lookupUsableAiModel($imageModelId);
    }

    /**
     * CHỨC NĂNG: Phân giải cặp `(provider_key, model_id)` riêng cho bước Đọc ảnh (Vision) trong OmniInbox.
     * Chỉ chấp nhận model đang khả dụng và khai báo capability `vision` trong `CoreAi`.
     * INPUT: không. OUTPUT: array{model_db_id: ?int, provider_key: ?string, model_id: ?string}.
     *
     * @return array{model_db_id: ?int, provider_key: ?string, model_id: ?string}
     */
    public function resolveVisionAiModelTarget(): array
    {
        $defaults = $this->globalDefaults();
        $visionModelId = isset($defaults['vision_ai_model_id']) && is_numeric($defaults['vision_ai_model_id'])
            ? (int) $defaults['vision_ai_model_id']
            : null;

        return $this->lookupUsableAiModel($visionModelId, AiModel::CAP_VISION);
    }

    /**
     * CHỨC NĂNG: Tra bản ghi `AiModel` khả dụng + provider đang active từ `CoreAi` theo ID cấu hình.
     * INPUT: ?int $aiModelId, ?string $requiredCapability (tùy chọn kiểm tra capability).
     * OUTPUT: array{model_db_id: ?int, provider_key: ?string, model_id: ?string}.
     *
     * @return array{model_db_id: ?int, provider_key: ?string, model_id: ?string}
     */
    protected function lookupUsableAiModel(?int $aiModelId, ?string $requiredCapability = null): array
    {
        $empty = ['model_db_id' => null, 'provider_key' => null, 'model_id' => null];
        if (! $aiModelId || $aiModelId <= 0 || ! class_exists(AiModel::class)) {
            return $empty;
        }

        try {
            /** @var ?AiModel $model */
            $model = AiModel::query()->usable()->with('provider')->find($aiModelId);
        } catch (Throwable) {
            return $empty;
        }

        if ($model === null || $model->provider === null || ! $model->provider->is_active) {
            return $empty;
        }

        if ($requiredCapability !== null && ! $model->hasCapability($requiredCapability)) {
            return $empty;
        }

        $providerKey = trim((string) $model->provider->key);
        $remoteModelId = trim((string) $model->remote_model_id);
        if ($providerKey === '' || $remoteModelId === '') {
            return $empty;
        }

        return [
            'model_db_id'  => (int) $model->id,
            'provider_key' => $providerKey,
            'model_id'     => $remoteModelId,
        ];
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
     * CHỨC NĂNG: Lấy tên xưng hô riêng của Trợ lý AI cấu hình theo từng kênh (`settings_json.ai_persona_name`).
     * INPUT: ?InboxChannel $channel. OUTPUT: ?string.
     */
    public function aiPersonaName(?InboxChannel $channel = null): ?string
    {
        $name = trim((string) data_get($channel?->settings_json, 'ai_persona_name', ''));

        return $name !== '' ? $name : null;
    }

    /**
     * CHỨC NĂNG: Lấy lời chào mẫu cho lượt phản hồi đầu tiên (thay thế `{channel_name}` và `{assistant_name}` nếu có).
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

        $assistantName = $this->aiPersonaName($channel) ?? 'Trợ lý';

        return str_replace(
            ['{channel_name}', '{assistant_name}', '{ten_AI}', '{ten_ai}'],
            [$channelName, $assistantName, $assistantName, $assistantName],
            $template
        );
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
     * CHỨC NĂNG: Kiểm tra cấu hình có bật chỉ dẫn Reply Quote cho AI Agent hay không.
     * INPUT: không. OUTPUT: bool.
     */
    public function replyQuoteEnabled(): bool
    {
        return (bool) ($this->globalDefaults()['reply_quote_enabled'] ?? false);
    }

    /**
     * CHỨC NĂNG: Lấy phạm vi áp dụng Reply Quote (`multi_topic` | `group_only` | `all`).
     * INPUT: không. OUTPUT: string.
     */
    public function replyQuoteMode(): string
    {
        $mode = trim((string) ($this->globalDefaults()['reply_quote_mode'] ?? 'multi_topic'));

        return in_array($mode, ['multi_topic', 'group_only', 'all'], true) ? $mode : 'multi_topic';
    }

    /**
     * CHỨC NĂNG: Lấy nội dung chỉ dẫn chi tiết cho việc dùng Reply Quote trong box chat.
     * INPUT: không. OUTPUT: ?string.
     */
    public function replyQuoteInstructions(): ?string
    {
        $text = trim((string) ($this->globalDefaults()['reply_quote_instructions'] ?? ''));

        return $text !== '' ? $text : null;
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

    /**
     * CHỨC NĂNG: Lấy thời gian chờ nhường chủ shop trả lời trước khi AI đáp trong Nhóm (5..300 giây, mặc định 35).
     * INPUT: ?InboxChannel $channel. OUTPUT: int.
     */
    public function groupGraceSeconds(?InboxChannel $channel = null): int
    {
        $channelVal = $channel?->setting('group_grace_seconds');
        if ($channelVal !== null && is_numeric($channelVal)) {
            return max(5, min(300, (int) $channelVal));
        }

        return max(5, min(300, (int) config('omniinbox.zca_bridge.group_grace_seconds', 35)));
    }

    /**
     * CHỨC NĂNG: Lấy số phút tạm dừng AI sau khi chủ shop nhắn trực tiếp trong Nhóm (1..1440 phút, mặc định 20).
     * INPUT: ?InboxChannel $channel. OUTPUT: int.
     */
    public function ownerPauseMinutes(?InboxChannel $channel = null): int
    {
        $channelVal = $channel?->setting('owner_pause_minutes');
        if ($channelVal !== null && is_numeric($channelVal)) {
            return max(1, min(1440, (int) $channelVal));
        }

        return max(1, min(1440, (int) config('omniinbox.zca_bridge.owner_pause_minutes', 20)));
    }

    /**
     * CHỨC NĂNG: Lấy chế độ trả lời của Trợ lý AI trong Nhóm (`away_auto` | `mention_only` | `after_hours`).
     * INPUT: ?InboxChannel $channel. OUTPUT: string.
     */
    public function groupReplyMode(?InboxChannel $channel = null): string
    {
        $mode = strtolower(trim((string) ($channel?->setting('group_reply_mode', 'away_auto') ?? 'away_auto')));

        return in_array($mode, ['away_auto', 'mention_only', 'after_hours'], true)
            ? $mode
            : 'away_auto';
    }

    /**
     * CHỨC NĂNG: Chế độ AI tự `@tag` lại khách khi trả lời trong Nhóm Zalo (`when_mentioned` | `always` | `off`).
     * INPUT: ?InboxChannel $channel. OUTPUT: string.
     */
    public function groupTagCustomerMode(?InboxChannel $channel = null): string
    {
        $mode = strtolower(trim((string) ($channel?->setting('group_tag_customer_mode', 'when_mentioned') ?? 'when_mentioned')));

        return in_array($mode, ['when_mentioned', 'always', 'off'], true)
            ? $mode
            : 'when_mentioned';
    }

    /**
     * CHỨC NĂNG: Kiểm tra kênh có bật chế độ tách câu trả lời AI thành nhiều tin nhắn ngắn liên tiếp không.
     * INPUT: ?InboxChannel $channel. OUTPUT: bool (mặc định true).
     */
    public function aiSplitBubblesEnabled(?InboxChannel $channel = null): bool
    {
        $val = $channel?->setting('ai_split_bubbles');

        return $val === null ? true : (bool) $val;
    }

    /**
     * CHỨC NĂNG: Số bong bóng tin nhắn tối đa mỗi lượt AI tự trả lời (1..3, mặc định 3).
     * INPUT: ?InboxChannel $channel. OUTPUT: int.
     */
    public function aiMaxBubbles(?InboxChannel $channel = null): int
    {
        $val = $channel?->setting('ai_max_bubbles');
        if ($val !== null && is_numeric($val)) {
            return max(1, min(3, (int) $val));
        }

        return 3;
    }

    /**
     * CHỨC NĂNG: Kiểm tra kênh có cho phép AI trả lời hội thoại 1-1 trên Zalo Cá nhân hay không.
     * INPUT: ?InboxChannel $channel. OUTPUT: bool.
     */
    public function allowsDirectOneOnOne(?InboxChannel $channel = null): bool
    {
        $val = $channel?->setting('allow_direct_1on1');

        return $val === null ? true : (bool) $val;
    }

    /**
     * CHỨC NĂNG: Danh sách từ khóa kích hoạt `@mention` khi dùng chế độ `mention_only` trong Nhóm.
     * INPUT: ?InboxChannel $channel. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function groupMentionKeywords(?InboxChannel $channel = null): array
    {
        $raw = $channel?->setting('mention_keywords');
        if (is_string($raw)) {
            $raw = array_map('trim', preg_split('/[,;\n]+/', $raw) ?: []);
        }
        if (! is_array($raw) || $raw === []) {
            return ['@Trợ lý', '@AI'];
        }

        $keywords = array_values(array_filter(array_map(
            static fn ($item): string => trim((string) $item),
            $raw
        ), static fn (string $k): bool => $k !== ''));

        return $keywords !== [] ? $keywords : ['@Trợ lý', '@AI'];
    }

    /**
     * CHỨC NĂNG: Kiểm tra thời điểm `$at` có nằm trong khung giờ ngoài hành chính (`after_hours_window`) hay không.
     * Hỗ trợ khung qua đêm như `21:00` -> `08:00`.
     * INPUT: ?InboxChannel $channel, ?CarbonInterface $at. OUTPUT: bool.
     */
    public function isWithinAfterHours(?InboxChannel $channel = null, ?CarbonInterface $at = null): bool
    {
        $window = $channel?->setting('after_hours_window');
        $start = trim((string) (is_array($window) ? ($window['start'] ?? '21:00') : '21:00'));
        $end = trim((string) (is_array($window) ? ($window['end'] ?? '08:00') : '08:00'));

        if (! preg_match('/^\d{2}:\d{2}$/', $start) || ! preg_match('/^\d{2}:\d{2}$/', $end)) {
            $start = '21:00';
            $end = '08:00';
        }

        $current = ($at ?? now())->copy()->timezone($this->displayTimezone())->format('H:i');

        if ($start === $end) {
            return true;
        }

        if ($start < $end) {
            return $current >= $start && $current < $end;
        }

        return $current >= $start || $current < $end;
    }

    /**
     * CHỨC NĂNG: Quyết định AI có được phép trả lời tin nhắn khách trong Nhóm hay chỉ chạy phân tích ngầm (`analysisOnly`).
     * INPUT: InboxChannel $channel, InboxConversation $conversation, InboxMessage $message, ?CarbonInterface $at.
     * OUTPUT: bool.
     */
    public function shouldGroupAiReply(
        InboxChannel $channel,
        InboxConversation $conversation,
        InboxMessage $message,
        ?CarbonInterface $at = null,
    ): bool {
        if ($conversation->thread_type !== 'group') {
            return $this->allowsDirectOneOnOne($channel);
        }

        if ($channel->setting('group_enabled') === false) {
            return false;
        }

        $mode = $this->groupReplyMode($channel);
        if ($mode === 'after_hours') {
            return $this->isWithinAfterHours($channel, $at);
        }

        if ($mode === 'mention_only') {
            return $this->messageMentionsBot($channel, $message);
        }

        return true;
    }

    /**
     * CHỨC NĂNG: Kiểm tra tin nhắn có `@tag` trực tiếp nick bot (`mentions.*.uid` hoặc `@TênKênh`)
     * hay chứa từ khóa kích hoạt (`mention_keywords`, mặc định `@Trợ lý`, `@AI`) hay không.
     * INPUT: InboxChannel $channel, InboxMessage|array<string, mixed> $source.
     * OUTPUT: bool.
     *
     * @param  InboxMessage|array{content?: ?string, payload?: array<string, mixed>}  $source
     */
    public function messageMentionsBot(InboxChannel $channel, InboxMessage|array $source): bool
    {
        $content = $source instanceof InboxMessage
            ? (string) ($source->content ?? '')
            : (string) ($source['content'] ?? '');
        $payload = $source instanceof InboxMessage
            ? (is_array($source->platform_payload_json) ? $source->platform_payload_json : [])
            : (is_array($source['payload'] ?? null) ? $source['payload'] : []);

        foreach ($this->groupMentionKeywords($channel) as $kw) {
            if ($kw !== '' && mb_stripos($content, $kw, 0, 'UTF-8') !== false) {
                return true;
            }
        }

        $channelName = trim((string) ($channel->name ?? ''));
        if ($channelName !== '' && mb_stripos($content, '@' . $channelName, 0, 'UTF-8') !== false) {
            return true;
        }

        $personaName = $this->aiPersonaName($channel);
        if ($personaName !== null && mb_stripos($content, '@' . $personaName, 0, 'UTF-8') !== false) {
            return true;
        }

        $ownUid = trim((string) ($channel->external_channel_id ?? ''));
        if ($ownUid !== '') {
            $mentionedUids = array_map(
                'strval',
                (array) data_get($payload, 'mentions.*.uid', [])
            );
            if (in_array($ownUid, $mentionedUids, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * CHỨC NĂNG: Kiểm tra có bật khóa tuần tự 1 worker / 1 ô chat (`WithoutOverlapping`) hay không.
     * INPUT: không. OUTPUT: bool (mặc định true).
     */
    public function singleWorkerPerConversation(): bool
    {
        return (bool) ($this->globalDefaults()['single_worker_per_conversation'] ?? true);
    }

    /**
     * CHỨC NĂNG: Kiểm tra có bật bước kiểm tra lại A2 sau Vision & sau LLM trước khi gửi tin hay không.
     * INPUT: không. OUTPUT: bool (mặc định true).
     */
    public function doubleCheckAfterLlm(): bool
    {
        return (bool) ($this->globalDefaults()['double_check_after_llm'] ?? true);
    }

    /**
     * CHỨC NĂNG: Thời gian chờ tối thiểu (0..60 giây) khi khách gửi ảnh không kèm chữ (0 = không nâng thêm).
     * INPUT: không. OUTPUT: int (mặc định 12).
     */
    public function imageOnlyMinDebounceSeconds(): int
    {
        return max(0, min(60, (int) ($this->globalDefaults()['image_only_min_debounce_seconds'] ?? 12)));
    }

    /**
     * CHỨC NĂNG: Số ảnh Vision phân tích tối đa mỗi lượt chat (1..10 ảnh, mặc định 2).
     * INPUT: không. OUTPUT: int.
     */
    public function visionMaxImagesPerTurn(): int
    {
        return max(1, min(10, (int) ($this->globalDefaults()['vision_max_images_per_turn'] ?? 2)));
    }

    /**
     * CHỨC NĂNG: Ngưỡng số ảnh outbound liên tiếp để coi là album mẫu (0 = tắt cắt album, 0..50, mặc định 5).
     * INPUT: không. OUTPUT: int.
     */
    public function visionBulkAlbumMinImages(): int
    {
        return max(0, min(50, (int) ($this->globalDefaults()['vision_bulk_album_min_images'] ?? 5)));
    }

    /**
     * CHỨC NĂNG: Khoảng cách tối đa (5..120 giây) giữa các ảnh liên tiếp trong cùng album mẫu (mặc định 30).
     * INPUT: không. OUTPUT: int.
     */
    public function visionBulkAlbumGapSeconds(): int
    {
        return max(5, min(120, (int) ($this->globalDefaults()['vision_bulk_album_gap_seconds'] ?? 30)));
    }

    /**
     * CHỨC NĂNG: Đọc danh sách UID Zalo của Chủ shop / Quản trị viên được phân quyền trên kênh.
     * INPUT: InboxChannel $channel. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function ownerUids(InboxChannel $channel): array
    {
        $raw = data_get($channel->settings_json, 'owner_zalo_uids', []);
        if (is_string($raw)) {
            $raw = preg_split('/[\s,;]+/', $raw) ?: [];
        }
        if (! is_array($raw)) {
            return [];
        }

        $uids = [];
        foreach ($raw as $uid) {
            $clean = trim((string) $uid);
            if ($clean !== '') {
                $uids[] = $clean;
            }
        }

        return array_values(array_unique($uids));
    }

    /**
     * CHỨC NĂNG: Kiểm tra kênh có phải Kênh Điều hành Nội bộ (chuyên chạy Center Agent cho Chủ shop) không.
     * INPUT: ?InboxChannel $channel. OUTPUT: bool.
     */
    public function isExecutiveChannel(?InboxChannel $channel = null): bool
    {
        return (bool) ($channel?->setting('is_executive_channel') ?? false);
    }

    /**
     * CHỨC NĂNG: Phân giải User Admin đại diện quyền Spatie khi chạy Center Agent trên kênh/hội thoại.
     * Ưu tiên: `settings_json.executive_admin_user_id` -> `context_json.executive_admin_user_id`
     * -> `conversation->assigned_user_id` -> `channel->updated_by` -> `channel->created_by`.
     */
    public function executiveAdminUserId(InboxChannel $channel, ?InboxConversation $conversation = null): ?int
    {
        $candidates = [
            $channel->setting('executive_admin_user_id'),
            $conversation ? data_get($conversation->context_json, 'executive_admin_user_id') : null,
            $conversation?->assigned_user_id,
            $channel->updated_by,
            $channel->created_by,
        ];

        foreach ($candidates as $candidate) {
            if (is_numeric($candidate) && (int) $candidate > 0) {
                return (int) $candidate;
            }
        }

        return null;
    }
}
