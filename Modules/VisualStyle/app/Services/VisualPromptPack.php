<?php

namespace Modules\VisualStyle\Services;

use Illuminate\Validation\ValidationException;
use Modules\CoreAi\DTOs\AiStructuredResponse;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\Media\Support\MediaMetadataHelper;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cổng đọc cấu hình DNA từ `config/config.php` &
 * `config/dna_field.php` + tiện ích schema/kiểm tra dữ liệu dùng chung.
 * =====================================================================
 *
 * Cấu hình từ điển DNA đọc từ `Modules/VisualStyle/config/`:
 *   - `config('visualstyle.dna_sections')`
 *   - `config('visualstyle.dna_field')`
 *   - `config('visualstyle.subject_rule_suggestions')`
 *   - `config('visualstyle.analysis.max_context_chars')`
 * Tỷ lệ khung hình (`aspectRatios()`) đọc tập trung từ `Modules/Media`
 * (`config('media.aspect_ratios')`) qua `MediaMetadataHelper`.
 *
 * System prompt AI (`visual_style.dna_analyzer`, `visual_style.art_director`)
 * do `Modules/AiAgentStudio` quản lý tập trung; tạo ảnh dùng `media.generate_image`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - version(), dnaSections(), dnaFields(), aspectRatios(), dict(), limit().
 * - objectSchema(), json(), checkContext(), requireComplete().
 * =====================================================================
 */
final class VisualPromptPack
{
    /**
     * CHỨC NĂNG: Phiên bản schema DNA hiện hành (số nguyên).
     * OUTPUT: int — giá trị config('visualstyle.prompt_version', 1).
     */
    public static function version(): int
    {
        return (int) config('visualstyle.prompt_version', 1);
    }

    /**
     * CHỨC NĂNG: Giới hạn cấu hình (vd `max_context_chars`) từ `visualstyle.analysis.*`.
     * INPUT: string $name, mixed $default. OUTPUT: mixed.
     */
    public static function limit(string $name, mixed $default = null): mixed
    {
        return config('visualstyle.analysis.'.$name, $default);
    }

    /**
     * CHỨC NĂNG: Đọc từ điển cấu hình (`dna_fields` -> `visualstyle.dna_field`).
     * INPUT: string $name. OUTPUT: mixed.
     */
    public static function dict(string $name): mixed
    {
        $configKey = $name === 'dna_fields' ? 'dna_field' : $name;

        return config('visualstyle.'.$configKey) ?? config('visualstyle.'.$name);
    }

    /**
     * CHỨC NĂNG: Từ điển 5 nhóm DNA từ `config('visualstyle.dna_field')`.
     * OUTPUT: array.
     */
    public static function dnaFields(): array
    {
        return (array) config('visualstyle.dna_field', []);
    }

    /**
     * CHỨC NĂNG: Danh sách 5 nhóm DNA bắt buộc theo thứ tự cấu hình.
     * OUTPUT: string[] — vd ['composition','camera',...].
     */
    public static function dnaSections(): array
    {
        return (array) config('visualstyle.dna_sections', []);
    }

    /**
     * CHỨC NĂNG: Danh sách tỷ lệ khung hình hỗ trợ đọc tập trung từ module Media.
     * OUTPUT: string[] — vd ['1:1','4:3','3:4','16:9','9:16'].
     */
    public static function aspectRatios(): array
    {
        return MediaMetadataHelper::aspectRatioValues();
    }

    /**
     * CHỨC NĂNG: Danh sách preset góc chụp gợi ý theo kênh.
     * OUTPUT: array<int, array<string, mixed>>.
     */
    public static function shotPresets(): array
    {
        return (array) config('visualstyle.shot_presets', []);
    }

    /**
     * CHỨC NĂNG: Dựng JSON Schema object strict — mọi property đều required
     * + additionalProperties:false (chuẩn OpenAI strict json_schema).
     */
    public static function objectSchema(array $fields): array
    {
        return [
            'type' => 'object',
            'properties' => $fields,
            'required' => array_keys($fields),
            'additionalProperties' => false,
        ];
    }

    /**
     * CHỨC NĂNG: Mã hóa JSON an toàn — không escape unicode + chặn tag HTML.
     */
    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
    }

    /**
     * CHỨC NĂNG: Chặn đầu vào quá dài trước khi gọi AI Agent (bảo vệ context).
     * EXCEPTION: ValidationException (422) khi vượt `analysis.max_context_chars`.
     */
    public static function checkContext(string ...$parts): void
    {
        if (array_sum(array_map('mb_strlen', $parts)) > (int) self::limit('max_context_chars', 40000)) {
            throw ValidationException::withMessages([
                'dna' => 'Dữ liệu DNA quá dài. Hãy rút gọn mô tả DNA hoặc yêu cầu người dùng.',
            ]);
        }
    }

    /**
     * CHỨC NĂNG: Bảo đảm AI hoàn tất đầu ra (finish_reason hợp lệ).
     * EXCEPTION: AiGatewayException khi phản hồi bị cắt giữa chừng.
     */
    public static function requireComplete(AiStructuredResponse $response): void
    {
        $reason = $response->raw['choices'][0]['finish_reason']
            ?? $response->raw['stop_reason']
            ?? $response->raw['candidates'][0]['finishReason']
            ?? null;

        if ($reason !== null && ! in_array($reason, ['stop', 'end_turn', 'stop_sequence', 'tool_use', 'STOP'], true)) {
            throw new AiGatewayException(
                'AI chưa hoàn thành đầu ra. Hãy kiểm tra giới hạn hoặc thử lại.',
                'truncated_output',
            );
        }
    }
}
