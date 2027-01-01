<?php

namespace Modules\CoreAi\Settings;

use Modules\Settings\Contracts\ModularSettingsContract;
use Spatie\LaravelSettings\Settings;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Nhóm cài đặt AI (group 'ai') — mô hình mặc định theo
 * từng loại tác vụ/tầng Fast, ngôn ngữ mặc định và cấu hình Web/Image Search (`Serper`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - group()             : khóa nhóm 'ai'.
 * - defaults()          : giá trị mặc định ban đầu (null + locale 'vi' + serper).
 * - validationRules()   : rule validate khi PUT.
 * - secretProperties()  : che `serper_api_key` thành `serper_api_key_configured`.
 * - encrypted()         : mã hóa `serper_api_key` khi lưu xuống bảng `settings`.
 * - permission()        : tiền tố 'settings.ai'.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): giá trị cấu hình → cài đặt AI đã kiểm định.
 * =====================================================================
 */
class AiSettings extends Settings implements ModularSettingsContract
{
    /** @var int Khóa lạc quan — client gửi expected_version, hệ thống so khớp. */
    public int $version;

    /** @var int|null ai_models.id mặc định cho tác vụ sinh văn bản (LLM). */
    public ?int $default_text_model_id;

    /** @var int|null ai_models.id cho LLM nhanh/nhẹ; null dùng model văn bản mặc định. */
    public ?int $default_fast_model_id;

    /** @var int|null ai_models.id mặc định cho tác vụ sinh hình ảnh. */
    public ?int $default_image_model_id;

    /** @var int|null ai_models.id mặc định cho tác vụ sinh video. */
    public ?int $default_video_model_id;

    /** @var string Locale mặc định của nội dung AI sinh ra (vi|en|ja). */
    public string $default_language;

    /** @var string Driver tìm kiếm web/ảnh dùng chung (hiện hỗ trợ 'serper'). */
    public string $web_search_driver;

    /** @var string|null Khóa API Serper.dev (được mã hóa khi lưu DB). */
    public ?string $serper_api_key;

    /** @var string Endpoint gốc của Serper API. */
    public string $serper_base_url;

    /** INPUT: Không. OUTPUT: Mã nhóm cài đặt AI. */
    public static function group(): string
    {
        return 'ai';
    }

    /** INPUT: Không. OUTPUT: Giá trị khởi tạo, Fast chưa cấu hình dùng Văn bản. */
    public static function defaults(): array
    {
        return [
            'default_text_model_id'  => null,
            'default_fast_model_id'  => null,
            'default_image_model_id' => null,
            'default_video_model_id' => null,
            'default_language'       => 'vi',
            'web_search_driver'      => 'serper',
            'serper_api_key'         => null,
            'serper_base_url'        => 'https://google.serper.dev',
        ];
    }

    /** INPUT: Không. OUTPUT: Rule kiểm định giá trị model và cấu hình AI khi PUT. */
    public static function validationRules(): array
    {
        return [
            'default_text_model_id'  => ['nullable', 'integer', 'exists:ai_models,id'],
            'default_fast_model_id'  => ['nullable', 'integer', 'exists:ai_models,id'],
            'default_image_model_id' => ['nullable', 'integer', 'exists:ai_models,id'],
            'default_video_model_id' => ['nullable', 'integer', 'exists:ai_models,id'],
            'default_language'       => ['sometimes', 'required', 'string', 'in:vi,en,ja'],
            'web_search_driver'      => ['sometimes', 'required', 'string', 'in:serper'],
            'serper_api_key'         => ['nullable', 'string', 'min:8', 'max:500'],
            'serper_base_url'        => ['sometimes', 'required', 'url:http,https', 'max:255'],
        ];
    }

    /** INPUT: Không. OUTPUT: Các thuộc tính bí mật cần che khi trả API. */
    public static function secretProperties(): array
    {
        return ['serper_api_key'];
    }

    /**
     * CHỨC NĂNG: Mã hóa `serper_api_key` trong bảng `settings` qua Spatie Settings.
     * INPUT: Không. OUTPUT: Danh sách thuộc tính được mã hóa.
     *
     * @return list<string>
     */
    public static function encrypted(): array
    {
        return ['serper_api_key'];
    }

    /** INPUT: Không. OUTPUT: Tiền tố quyền cho nhóm AI. */
    public static function permission(): string
    {
        return 'settings.ai';
    }
}
