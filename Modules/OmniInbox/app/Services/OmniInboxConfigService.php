<?php

namespace Modules\OmniInbox\Services;

use Carbon\CarbonInterface;
use Closure;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\Config\AiModelTargetResolver;
use Modules\OmniInbox\Services\Config\ChannelAgentResolver;
use Modules\OmniInbox\Services\Config\ChannelGroupPolicyResolver;
use Modules\OmniInbox\Services\Config\PromptPolicyConfigResolver;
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
    protected readonly ChannelGroupPolicyResolver $groupPolicy;

    protected readonly AiModelTargetResolver $modelResolver;

    protected readonly PromptPolicyConfigResolver $promptPolicy;

    protected readonly ChannelAgentResolver $agentResolver;

    public function __construct(
        ?ChannelGroupPolicyResolver $groupPolicy = null,
        ?AiModelTargetResolver $modelResolver = null,
        ?PromptPolicyConfigResolver $promptPolicy = null,
        ?ChannelAgentResolver $agentResolver = null,
    ) {
        $this->groupPolicy = $groupPolicy ?? new ChannelGroupPolicyResolver();
        $this->modelResolver = $modelResolver ?? new AiModelTargetResolver();
        $this->promptPolicy = $promptPolicy ?? new PromptPolicyConfigResolver();
        $this->agentResolver = $agentResolver ?? new ChannelAgentResolver();
    }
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
     * CHỨC NĂNG: Lấy số tin nhắn hiển thị mặc định & kích thước mỗi đợt tải thêm trên ô chat Live Chat (100 | 150 | 200).
     * INPUT: không. OUTPUT: int.
     */
    public function chatMessagesPageSize(): int
    {
        $raw = (int) ($this->globalDefaults()['chat_messages_page_size'] ?? 100);

        return in_array($raw, OmniInboxSettings::CHAT_MESSAGES_PAGE_SIZE_OPTIONS, true)
            ? $raw
            : 100;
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

    /** Kiểm tra mã Agent có hợp lệ & đang khả dụng để gán cho kênh OmniInbox hay không. */
    public function isSelectableChannelAgentCode(string $code): bool
    {
        return $this->agentResolver->isSelectableChannelAgentCode($code);
    }

    /** Rule validate dùng chung cho FormRequest khi gán `settings_json.ai_agent_preset_key`. */
    public function validateChannelAgentPresetCode(mixed $value, Closure $fail): void
    {
        $this->agentResolver->validateChannelAgentPresetCode($value, $fail);
    }

    /**
     * CHỨC NĂNG: Lấy ID quy trình AI Workflow đang gắn cho kênh (`settings_json.ai_workflow_id`).
     * Chỉ trả ID khi quy trình tồn tại, đã xuất bản (`published`) và đang bật; ngược lại trả null
     * để kênh tự fallback về chế độ Agent tự do (100% tương thích ngược).
     */
    public function workflowId(?InboxChannel $channel = null): ?int
    {
        if ($channel === null || $this->isExecutiveChannel($channel)) {
            return null;
        }

        $rawId = $channel->setting('ai_workflow_id');
        if (! is_numeric($rawId) || (int) $rawId <= 0) {
            return null;
        }

        $workflowId = (int) $rawId;
        if (! app()->bound(WorkflowDispatcherContract::class)) {
            return null;
        }

        try {
            $dispatcher = app(WorkflowDispatcherContract::class);

            return $dispatcher->isSelectableWorkflow($workflowId, 'omni_inbox') ? $workflowId : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * CHỨC NĂNG: Lấy chế độ thực thi AI Workflow của kênh (`live` | `shadow`).
     * - `live`: Workflow trực tiếp xử lý & trả lời khách.
     * - `shadow`: Agent tự do vẫn trả lời khách thật, Workflow chạy ngầm đối chiếu (`is_shadow = true`).
     */
    public function workflowMode(?InboxChannel $channel = null): string
    {
        if ($channel === null) {
            return 'live';
        }

        $raw = strtolower(trim((string) ($channel->setting('ai_workflow_mode') ?? 'live')));

        return $raw === 'shadow' ? 'shadow' : 'live';
    }

    /** Rule validate dùng chung cho FormRequest khi gán `settings_json.ai_workflow_id`. */
    public function validateChannelWorkflowId(mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_numeric($value) || (int) $value <= 0) {
            $fail('Quy trình AI Workflow được chọn không hợp lệ.');

            return;
        }

        if (! app()->bound(WorkflowDispatcherContract::class)) {
            $fail('Module AiWorkflow chưa được kích hoạt nên không thể gắn quy trình cho kênh.');

            return;
        }

        if (! app(WorkflowDispatcherContract::class)->isSelectableWorkflow((int) $value, 'omni_inbox')) {
            $fail('Quy trình AI Workflow đã chọn không tồn tại, chưa xuất bản (Publish) hoặc đang tạm dừng.');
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
     *
     * @return array{model_db_id: ?int, provider_key: ?string, model_id: ?string}
     */
    public function resolveAiModelTarget(bool $analysisOnly = false): array
    {
        return $this->modelResolver->resolveChatOrAnalysis($this->globalDefaults(), $analysisOnly);
    }

    /**
     * CHỨC NĂNG: Phân giải cặp `(provider_key, model_id)` riêng cho tool sinh ảnh mockup OmniInbox.
     *
     * @return array{model_db_id: ?int, provider_key: ?string, model_id: ?string}
     */
    public function resolveImageAiModelTarget(): array
    {
        return $this->modelResolver->resolveImage($this->globalDefaults());
    }

    /**
     * CHỨC NĂNG: Phân giải cặp `(provider_key, model_id)` riêng cho bước Đọc ảnh (Vision) trong OmniInbox.
     *
     * @return array{model_db_id: ?int, provider_key: ?string, model_id: ?string}
     */
    public function resolveVisionAiModelTarget(): array
    {
        return $this->modelResolver->resolveVision($this->globalDefaults());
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

    public function firstReplyGreeting(?InboxChannel $channel = null): ?string
    {
        return $this->promptPolicy->firstReplyGreeting($this->globalDefaults(), $channel, $this->aiPersonaName($channel));
    }

    /** @return list<array{title: string, condition: string, guidance: string}> */
    public function specialCaseScenarios(): array
    {
        return $this->promptPolicy->specialCaseScenarios($this->globalDefaults());
    }

    /**
     * CHỨC NĂNG: Kiểm tra công tắc cho phép AI chủ động chọn im lặng (`should_reply = false`).
     * INPUT: ?InboxChannel $channel. OUTPUT: bool.
     */
    public function allowAiSilence(?InboxChannel $channel = null): bool
    {
        return $this->promptPolicy->allowAiSilence($this->globalDefaults(), $channel);
    }

    public function replyQuoteEnabled(): bool
    {
        return $this->promptPolicy->replyQuoteEnabled($this->globalDefaults());
    }

    public function replyQuoteMode(): string
    {
        return $this->promptPolicy->replyQuoteMode($this->globalDefaults());
    }

    public function replyQuoteInstructions(): ?string
    {
        return $this->promptPolicy->replyQuoteInstructions($this->globalDefaults());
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
        return $this->groupPolicy->groupGraceSeconds($channel);
    }

    public function ownerPauseMinutes(?InboxChannel $channel = null): int
    {
        return $this->groupPolicy->ownerPauseMinutes($channel);
    }

    public function groupReplyMode(?InboxChannel $channel = null): string
    {
        return $this->groupPolicy->groupReplyMode($channel);
    }

    public function groupTagCustomerMode(?InboxChannel $channel = null): string
    {
        return $this->groupPolicy->groupTagCustomerMode($channel);
    }

    public function aiSplitBubblesEnabled(?InboxChannel $channel = null): bool
    {
        return $this->groupPolicy->aiSplitBubblesEnabled($channel);
    }

    public function aiMaxBubbles(?InboxChannel $channel = null): int
    {
        return $this->groupPolicy->aiMaxBubbles($channel);
    }

    public function allowsDirectOneOnOne(?InboxChannel $channel = null): bool
    {
        return $this->groupPolicy->allowsDirectOneOnOne($channel);
    }

    /** @return list<string> */
    public function groupMentionKeywords(?InboxChannel $channel = null): array
    {
        return $this->groupPolicy->groupMentionKeywords($channel);
    }

    public function isWithinAfterHours(?InboxChannel $channel = null, ?CarbonInterface $at = null): bool
    {
        return $this->groupPolicy->isWithinAfterHours($channel, $this->displayTimezone(), $at);
    }

    public function shouldGroupAiReply(
        InboxChannel $channel,
        InboxConversation $conversation,
        InboxMessage $message,
        ?CarbonInterface $at = null,
    ): bool {
        return $this->groupPolicy->shouldGroupAiReply($channel, $conversation, $message, $this->displayTimezone(), $this->aiPersonaName($channel), $at);
    }

    /** @param  InboxMessage|array{content?: ?string, payload?: array<string, mixed>}  $source */
    public function messageMentionsBot(InboxChannel $channel, InboxMessage|array $source): bool
    {
        return $this->groupPolicy->messageMentionsBot($channel, $source, $this->aiPersonaName($channel));
    }

    /**
     * Kiểm tra xem trong nhóm chat có tin `@tag` gọi bot của Chủ shop chưa được AI trả lời hay không.
     *
     * @param  \Illuminate\Support\Collection<int, InboxMessage>|null  $messages
     */
    public function hasPendingOwnerSummon(
        InboxChannel $channel,
        InboxConversation $conversation,
        ?\Illuminate\Support\Collection $messages = null,
        int $maxAgeMinutes = 10,
        ?CarbonInterface $at = null,
    ): bool {
        return $this->groupPolicy->hasPendingOwnerSummon(
            $channel,
            $conversation,
            $messages,
            $this->aiPersonaName($channel),
            $maxAgeMinutes,
            $at,
        );
    }

    /** Kiểm tra có bật khóa tuần tự 1 worker / 1 ô chat (`WithoutOverlapping`) hay không. */
    public function singleWorkerPerConversation(): bool
    {
        return (bool) ($this->globalDefaults()['single_worker_per_conversation'] ?? true);
    }

    /** Kiểm tra có bật bước kiểm tra lại A2 sau Vision & sau LLM trước khi gửi tin hay không. */
    public function doubleCheckAfterLlm(): bool
    {
        return (bool) ($this->globalDefaults()['double_check_after_llm'] ?? true);
    }

    /** Thời gian chờ tối thiểu (0..60 giây) khi khách gửi ảnh không kèm chữ (0 = không nâng thêm). */
    public function imageOnlyMinDebounceSeconds(): int
    {
        return max(0, min(60, (int) ($this->globalDefaults()['image_only_min_debounce_seconds'] ?? 12)));
    }

    /** Số ảnh Vision phân tích tối đa mỗi lượt chat (1..10 ảnh, mặc định 2). */
    public function visionMaxImagesPerTurn(): int
    {
        return max(1, min(10, (int) ($this->globalDefaults()['vision_max_images_per_turn'] ?? 2)));
    }

    /** Ngưỡng số ảnh outbound liên tiếp để coi là album mẫu (0 = tắt cắt album, 0..50, mặc định 5). */
    public function visionBulkAlbumMinImages(): int
    {
        return max(0, min(50, (int) ($this->globalDefaults()['vision_bulk_album_min_images'] ?? 5)));
    }

    /** Khoảng cách tối đa (5..120 giây) giữa các ảnh liên tiếp trong cùng album mẫu (mặc định 30). */
    public function visionBulkAlbumGapSeconds(): int
    {
        return max(5, min(120, (int) ($this->globalDefaults()['vision_bulk_album_gap_seconds'] ?? 30)));
    }

    /** Kiểm tra có bật tự động phân loại & tải ảnh khách gửi về thư viện Media không. */
    public function mediaArchiveEnabled(): bool
    {
        return $this->promptPolicy->mediaArchiveEnabled($this->globalDefaults());
    }

    /**
     * Lấy danh sách danh mục tự lưu ảnh đang bật (đánh số 1..N).
     *
     * @return list<array{index: int, description: string, folder: string, visibility: string}>
     */
    public function mediaArchiveRules(): array
    {
        return $this->promptPolicy->mediaArchiveRules($this->globalDefaults());
    }

    /**
     * CHỨC NĂNG: Đọc danh sách UID Zalo của Chủ shop / Quản trị viên được phân quyền trên kênh.
     *
     * @return list<string>
     */
    public function ownerUids(InboxChannel $channel): array
    {
        return $this->agentResolver->ownerUids($channel);
    }

    /** Kiểm tra kênh có phải Kênh Điều hành Nội bộ (chuyên chạy Center Agent cho Chủ shop) không. */
    public function isExecutiveChannel(?InboxChannel $channel = null): bool
    {
        return $this->agentResolver->isExecutiveChannel($channel);
    }

    /** Phân giải User Admin đại diện quyền Spatie khi chạy Center Agent trên kênh/hội thoại. */
    public function executiveAdminUserId(InboxChannel $channel, ?InboxConversation $conversation = null): ?int
    {
        return $this->agentResolver->executiveAdminUserId($channel, $conversation);
    }
}
