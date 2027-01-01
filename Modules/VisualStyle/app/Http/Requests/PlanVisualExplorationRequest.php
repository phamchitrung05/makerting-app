<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Media\Support\MediaMetadataHelper;
use Modules\VisualStyle\DTOs\VisualColorIntentDto;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualExplorationStrategy;
use Modules\VisualStyle\Http\Requests\Concerns\ValidatesVisualColorIntent;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest kiểm tra payload cho API lập bộ công thức
 * nhiều phương án (`POST /explorations/plan`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép (phân quyền Spatie xử lý ở middleware route).
 * - rules(): kiểm tra ý màu, màu ghi đè và mã bảng màu.
 * - messages(): thông báo lỗi chọn bảng màu.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu API.
 * - OUTPUT: Quy tắc kiểm tra brief, chiến lược, tỷ lệ ảnh, thông số in.
 * =====================================================================
 */
class PlanVisualExplorationRequest extends FormRequest
{
    use ValidatesVisualColorIntent {
        messages as private intentMessages;
    }

    /** INPUT: Không có. OUTPUT: Lỗi tiếng Việt cho mã bảng màu và ý màu. */
    public function messages(): array
    {
        return $this->intentMessages() + [
            'color_palette_reference_id.integer' => 'Mã bảng màu phải là số nguyên.',
            'color_palette_reference_id.min' => 'Mã bảng màu phải lớn hơn 0.',
        ];
    }

    /**
     * CHỨC NĂNG: Cho phép request đi qua FormRequest (quyền kiểm tra tại middleware).
     * INPUT : không. OUTPUT: bool. SIDE EFFECT: không.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Quy tắc kiểm tra dữ liệu đầu vào khi lập bộ phương án.
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $hex = ['string', 'regex:/^#[0-9a-fA-F]{6}$/D'];

        return [
            ...$this->colorIntentRules(onlyIntent: true),
            'overrides' => ['nullable', 'array:color_intent,color_mood'],
            'overrides.color_mood' => ['array:palette_hex,color_roles,background_color'],
            'overrides.color_mood.palette_hex' => ['array', 'list', 'max:8'],
            'overrides.color_mood.palette_hex.*' => $hex,
            'overrides.color_mood.background_color' => $hex,
            'overrides.color_mood.color_roles' => ['array', 'list', 'max:8'],
            'overrides.color_mood.color_roles.*' => ['array:role,hex'],
            'overrides.color_mood.color_roles.*.role' => ['required', Rule::in(VisualColorIntentDto::ROLES)],
            'overrides.color_mood.color_roles.*.hex' => ['required', ...$hex],
            'color_palette_reference_id' => ['nullable', 'integer', 'min:1'],
            'case_id'                  => ['required', 'string', 'max:120'],
            'brief_text'               => ['required', 'string', 'max:4000'],
            'design_type'              => ['nullable', 'string', Rule::in(VisualDesignType::values())],
            'customer_id'              => ['nullable', 'integer', 'exists:customers,id'],
            'conversation_id'          => ['nullable', 'integer', 'min:1'],
            'strategy'                 => ['nullable', 'string', Rule::in(VisualExplorationStrategy::values())],
            'variant_count'            => [
                'nullable',
                'required_if:strategy,' . VisualExplorationStrategy::Custom->value,
                'integer',
                'min:' . VisualExplorationStrategy::minVariants(),
                'max:' . VisualExplorationStrategy::maxVariants(),
            ],
            'aspect_ratio'             => ['nullable', 'string', Rule::in(MediaMetadataHelper::aspectRatioValues())],
            'image_model_id'           => ['nullable', 'integer', 'min:1'],
            'brief'                    => ['nullable', 'array'],
            'brief.brand_name'         => ['nullable', 'string', 'max:255'],
            'brief.product_name'       => ['nullable', 'string', 'max:255'],
            'brief.slogan'             => ['nullable', 'string', 'max:255'],
            'brief.phone'              => ['nullable', 'string', 'max:255'],
            'brief.address'            => ['nullable', 'string', 'max:255'],
            'brief.website'            => ['nullable', 'string', 'max:255'],
            'print_profile'            => ['nullable', 'array'],
            'print_profile.width_mm'   => ['nullable', 'numeric', 'min:1', 'max:5000'],
            'print_profile.height_mm'  => ['nullable', 'numeric', 'min:1', 'max:5000'],
            'print_profile.bleed_mm'   => ['nullable', 'numeric', 'min:0', 'max:50'],
            'print_profile.max_colors' => ['nullable', 'integer', 'min:1', 'max:12'],
        ];
    }
}
