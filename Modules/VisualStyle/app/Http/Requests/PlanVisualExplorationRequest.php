<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Media\Support\MediaMetadataHelper;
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
 * - rules(): kiểm tra cả ý màu nhân viên xác nhận.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu API.
 * - OUTPUT: Quy tắc kiểm tra brief, chiến lược, tỷ lệ ảnh, thông số in.
 * =====================================================================
 */
class PlanVisualExplorationRequest extends FormRequest
{
    use ValidatesVisualColorIntent;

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
        return [
            ...$this->colorIntentRules(onlyIntent: true),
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
