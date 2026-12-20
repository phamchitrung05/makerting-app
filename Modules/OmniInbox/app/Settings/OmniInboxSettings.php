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
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - group(): trả mã nhóm cài đặt 'omni_inbox'.
 * - defaults(): trả mảng giá trị mặc định dùng khi khởi tạo hoặc fallback.
 * - validationRules(): trả quy tắc kiểm tra dữ liệu khi Admin lưu Settings.
 * - secretProperties(): danh sách thuộc tính bí mật cần mã hóa (hiện rỗng).
 * - permission(): trả prefix quyền 'settings.omni_inbox'.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Thuộc tính cấu hình lưu trên bảng `settings` (Spatie Laravel Settings).
 * - OUTPUT: Schema settings, rules validation và metadata quyền cho `SettingsRegistry`.
 * =====================================================================
 */
class OmniInboxSettings extends Settings implements ModularSettingsContract
{
    /** Các mốc số lượng tin nhắn tải mỗi đợt trên ô chat Live Chat. */
    public const CHAT_MESSAGES_PAGE_SIZE_OPTIONS = [100, 150, 200];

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

    /** @var int|null ai_models.id riêng cho luồng AI tư vấn & trả lời khách hàng (null = theo Agent/hệ thống). */
    public ?int $chat_ai_model_id;

    /** @var int|null ai_models.id riêng cho luồng AI phân tích ngầm/tóm tắt nhóm (null = theo Model Tư vấn/hệ thống). */
    public ?int $analysis_ai_model_id;

    /** @var int|null ai_models.id riêng cho tool sinh ảnh mockup trong OmniInbox (null = theo AI Settings). */
    public ?int $image_ai_model_id;

    /** @var int|null ai_models.id riêng có capability `vision` để đọc ảnh khách gửi / mẫu thiết kế (null = CoreAi tự chọn model có Vision). */
    public ?int $vision_ai_model_id;

    /** @var int Thời gian chờ tối đa mỗi lượt AI (15–120 giây). */
    public int $ai_timeout_seconds;

    /** @var string|null Chỉ dẫn chung áp dụng cho mọi cuộc tư vấn (giờ làm việc, chính sách...). */
    public ?string $global_sales_instructions;

    /** @var string|null Lời chào mẫu gợi ý cho lượt phản hồi đầu tiên (AI biến tấu theo WritingStyle). */
    public ?string $first_reply_greeting;

    /** Danh sách tình huống đặc biệt & hướng dẫn phản hồi cho AI. */
    public array $special_case_scenarios;

    /** @var bool Bật/tắt chỉ dẫn Reply Quote (trích dẫn tin nhắn khi trả lời). */
    public bool $reply_quote_enabled;

    /** @var bool Cho phép AI chủ động chọn im lặng (`should_reply = false`) khi hội thoại đã khép lại hoặc chống lặp ý. */
    public bool $allow_ai_silence;

    /** @var string Phạm vi áp dụng Reply Quote (multi_topic | group_only | all). */
    public string $reply_quote_mode;

    /** @var string|null Chỉ dẫn chi tiết cho AI khi dùng thao tác Reply Quote. */
    public ?string $reply_quote_instructions;

    /** @var int Số giây gom tin nhắn liên tiếp trước khi kích hoạt AI (1–30s). */
    public int $debounce_seconds;

    /** @var int Số phút tự tạm dừng AI khi nhân viên gõ tin thủ công (1–1440 phút). */
    public int $human_pause_minutes;

    /** @var int Số tin nhắn gần nhất đưa vào ngữ cảnh AI (5–500). */
    public int $max_history_messages;

    /** @var int Số tin nhắn hiển thị ban đầu & mỗi đợt tự động tải thêm khi cuộn lên trên ô chat (100 | 150 | 200). */
    public int $chat_messages_page_size;

    /** @var bool Bật tính năng Tóm tắt cuốn chiếu dài hạn (Rolling Summary) khi hội thoại vượt ngưỡng. */
    public bool $rolling_summary_enabled;

    /** @var int Số tin nhắn tươi giữ nguyên văn sau khi nén phần cũ vào Rolling Summary (10–60). */
    public int $rolling_summary_recent_window;

    /** @var int Số tin nhắn tối thiểu trôi ra ngoài cửa sổ tươi mới kích hoạt 1 lần nén cuốn chiếu (5–50). */
    public int $rolling_summary_batch_size;

    /** @var bool Cho phép AI tự gọi VisualStyle/Media sinh ảnh mockup trong chế độ tự động. */
    public bool $ai_auto_generate_image;

    /** @var int Giới hạn số tin gửi ra tối đa mỗi phút trên 1 kênh (5–120). */
    public int $rate_limit_per_min;

    /** @var bool Gửi cảnh báo lên TaskCenter khi AI gọi escalate_to_staff. */
    public bool $escalate_notify_enabled;

    /** @var bool Khóa tuần tự 1 worker / 1 ô chat tại một thời điểm (WithoutOverlapping). */
    public bool $single_worker_per_conversation;

    /** @var bool Bật kiểm tra lại trạng thái mới nhất (A2) sau Vision và sau LLM trước khi gửi tin. */
    public bool $double_check_after_llm;

    /** @var int Thời gian chờ tối thiểu (giây) khi khách gửi ảnh không kèm chữ (0 = tắt, 0–60s). */
    public int $image_only_min_debounce_seconds;

    /** @var int Số ảnh Vision phân tích tối đa mỗi lượt chat (1–10 ảnh). */
    public int $vision_max_images_per_turn;

    /** @var int Ngưỡng số ảnh outbound liên tiếp để coi là album mẫu (0 = tắt cắt album, 0–50 ảnh). */
    public int $vision_bulk_album_min_images;

    /** @var int Khoảng cách thời gian tối đa (giây) giữa các ảnh trong cùng 1 album mẫu (5–120s). */
    public int $vision_bulk_album_gap_seconds;

    /** @var bool Bật/tắt tự động phân loại & tải ảnh khách gửi về thư viện Media theo quy tắc. */
    public bool $media_archive_enabled;

    /** Danh sách danh mục ảnh tự lưu (mô tả Vision, folder đích, visibility). */
    public array $media_archive_rules;

    /**
     * CHỨC NĂNG: Trả về tên nhóm cài đặt Spatie Settings của module OmniInbox.
     * INPUT: không. OUTPUT: string ('omni_inbox').
     */
    public static function group(): string
    {
        return 'omni_inbox';
    }

    /**
     * CHỨC NĂNG: Trả về mảng giá trị mặc định ban đầu cho cài đặt OmniInbox.
     * INPUT: không. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'default_writing_profile_id' => null,
            'default_visual_style_id'    => null,
            'default_ai_mode'            => ConversationAiMode::AiDraft->value,
            'ai_agent_preset_key'        => 'omni_inbox.sales_consultant',
            'chat_ai_model_id'           => null,
            'analysis_ai_model_id'       => null,
            'image_ai_model_id'          => null,
            'vision_ai_model_id'         => null,
            'ai_timeout_seconds'         => 45,
            'global_sales_instructions'  => null,
            'first_reply_greeting'       => null,
            'special_case_scenarios'     => [],
            'reply_quote_enabled'        => false,
            'allow_ai_silence'           => true,
            'reply_quote_mode'           => 'multi_topic',
            'reply_quote_instructions'   => null,
            'debounce_seconds'           => 4,
            'human_pause_minutes'        => 30,
            'max_history_messages'            => 15,
            'chat_messages_page_size'         => 100,
            'rolling_summary_enabled'         => true,
            'rolling_summary_recent_window'   => 25,
            'rolling_summary_batch_size'      => 15,
            'ai_auto_generate_image'          => true,
            'rate_limit_per_min'              => 30,
            'escalate_notify_enabled'         => true,
            'single_worker_per_conversation'  => true,
            'double_check_after_llm'          => true,
            'image_only_min_debounce_seconds' => 12,
            'vision_max_images_per_turn'      => 2,
            'vision_bulk_album_min_images'    => 5,
            'vision_bulk_album_gap_seconds'   => 30,
            'media_archive_enabled'           => false,
            'media_archive_rules'             => [],
        ];
    }

    /**
     * CHỨC NĂNG: Trả về quy tắc validation khi quản trị viên cập nhật cài đặt OmniInbox.
     * INPUT: không. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public static function validationRules(): array
    {
        return [
            'default_writing_profile_id' => ['nullable', 'integer', 'exists:writing_profiles,id'],
            'default_visual_style_id'    => ['nullable', 'integer', 'exists:visual_styles,id'],
            'default_ai_mode'            => ['sometimes', 'required', 'string', Rule::in(ConversationAiMode::values())],
            'ai_agent_preset_key'        => ['sometimes', 'required', 'string', 'max:100'],
            'chat_ai_model_id'           => ['nullable', 'integer', 'exists:ai_models,id'],
            'analysis_ai_model_id'       => ['nullable', 'integer', 'exists:ai_models,id'],
            'image_ai_model_id'          => ['nullable', 'integer', 'exists:ai_models,id'],
            'vision_ai_model_id'         => ['nullable', 'integer', 'exists:ai_models,id'],
            'ai_timeout_seconds'         => ['sometimes', 'required', 'integer', 'min:15', 'max:120'],
            'global_sales_instructions'           => ['nullable', 'string', 'max:5000'],
            'first_reply_greeting'                => ['nullable', 'string', 'max:500'],
            'special_case_scenarios'              => ['sometimes', 'array', 'max:20'],
            'special_case_scenarios.*.title'      => ['required', 'string', 'max:120'],
            'special_case_scenarios.*.condition'  => ['nullable', 'string', 'max:500'],
            'special_case_scenarios.*.guidance'   => ['required', 'string', 'max:1000'],
            'special_case_scenarios.*.is_active'  => ['sometimes', 'boolean'],
            'reply_quote_enabled'                 => ['sometimes', 'boolean'],
            'allow_ai_silence'                    => ['sometimes', 'boolean'],
            'reply_quote_mode'                    => ['sometimes', 'required', 'string', Rule::in(['multi_topic', 'group_only', 'all'])],
            'reply_quote_instructions'            => ['nullable', 'string', 'max:2000'],
            'debounce_seconds'                    => ['sometimes', 'required', 'integer', 'min:1', 'max:30'],
            'human_pause_minutes'        => ['sometimes', 'required', 'integer', 'min:1', 'max:1440'],
            'max_history_messages'            => ['sometimes', 'required', 'integer', 'min:5', 'max:500'],
            'chat_messages_page_size'         => ['sometimes', 'required', 'integer', Rule::in(self::CHAT_MESSAGES_PAGE_SIZE_OPTIONS)],
            'rolling_summary_enabled'         => ['sometimes', 'boolean'],
            'rolling_summary_recent_window'   => ['sometimes', 'required', 'integer', 'min:10', 'max:60'],
            'rolling_summary_batch_size'      => ['sometimes', 'required', 'integer', 'min:5', 'max:50'],
            'ai_auto_generate_image'          => ['sometimes', 'required', 'boolean'],
            'rate_limit_per_min'              => ['sometimes', 'required', 'integer', 'min:5', 'max:120'],
            'escalate_notify_enabled'         => ['sometimes', 'required', 'boolean'],
            'single_worker_per_conversation'  => ['sometimes', 'required', 'boolean'],
            'double_check_after_llm'          => ['sometimes', 'required', 'boolean'],
            'image_only_min_debounce_seconds' => ['sometimes', 'required', 'integer', 'min:0', 'max:60'],
            'vision_max_images_per_turn'      => ['sometimes', 'required', 'integer', 'min:1', 'max:10'],
            'vision_bulk_album_min_images'        => ['sometimes', 'required', 'integer', 'min:0', 'max:50'],
            'vision_bulk_album_gap_seconds'       => ['sometimes', 'required', 'integer', 'min:5', 'max:120'],
            'media_archive_enabled'               => ['sometimes', 'boolean'],
            'media_archive_rules'                 => ['sometimes', 'array', 'max:15'],
            'media_archive_rules.*.description'   => ['required', 'string', 'max:300'],
            'media_archive_rules.*.folder'        => ['required', 'string', 'max:120', 'not_regex:#(^|[/\\\\])\.\.?([/\\\\]|$)#', 'not_regex:/[\x00-\x1f<>:"|?*]/'],
            'media_archive_rules.*.visibility'    => ['required', 'string', Rule::in(['public', 'private'])],
            'media_archive_rules.*.is_active'     => ['sometimes', 'boolean'],
        ];
    }

    /**
     * CHỨC NĂNG: Danh sách tên thuộc tính chứa bí mật cần ẩn/mã hóa trên Settings UI.
     * INPUT: không. OUTPUT: array<int, string> (hiện không có trường secret).
     *
     * @return array<int, string>
     */
    public static function secretProperties(): array
    {
        return [];
    }

    /**
     * CHỨC NĂNG: Trả về mã permission gốc kiểm soát quyền xem/sửa cài đặt OmniInbox.
     * INPUT: không. OUTPUT: string ('settings.omni_inbox').
     */
    public static function permission(): string
    {
        return 'settings.omni_inbox';
    }
}
