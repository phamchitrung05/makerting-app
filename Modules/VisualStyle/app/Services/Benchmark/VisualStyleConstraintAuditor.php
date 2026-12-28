<?php

namespace Modules\VisualStyle\Services\Benchmark;

use Modules\VisualStyle\DTOs\VisualStyleMixResultDto;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Models\VisualReference;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm toán ràng buộc cứng & chống rò rỉ mẫu cho mỗi
 * kết quả phối DNA trong Đánh giá A/B/C (Task 3.2).
 * =====================================================================
 *
 * Bảo đảm **0 vi phạm** trên các tiêu chí sống còn của xưởng in:
 * 1. Không rò rỉ thương hiệu/SĐT/nhân vật mẫu cũ vào prompt dương (`prompt_payload`).
 * 2. Giữ chính xác khổ in `width_mm` × `height_mm` và giới hạn màu `max_colors`.
 * 3. Tự cắt thông số ống kính/camera đối với thiết kế phẳng 2D.
 * 4. Giữ nguyên dấu tiếng Việt (`CHÚT`, `BẾP NHÀ MỠ`, `TRÀ SỮA HẠT`) & có cảnh báo
 *    xác nhận OCR/lớp chữ chỉnh sửa được trước khi xuất file in.
 * 5. Không đưa ảnh khách (`allow_image_gen_ref = false`) vào danh sách sinh ảnh.
 * =====================================================================
 */
class VisualStyleConstraintAuditor
{
    /**
     * CHỨC NĂNG: Kiểm toán một bản phối `VisualStyleMixResultDto` theo tiêu chí cứng của brief.
     *
     * @param  array<string, mixed>  $brief
     * @return list<string> Danh sách mã/mô tả vi phạm (rỗng = đạt 0 vi phạm).
     */
    public function audit(
        array $brief,
        VisualStyleMixResultDto $mix,
        ?VisualReference $queryReference = null,
    ): array {
        $violations = [];
        $constraints = is_array($brief['hard_constraints'] ?? null) ? $brief['hard_constraints'] : [];
        $forbiddenLeaks = array_values(array_filter(
            (array) ($brief['forbidden_leaks'] ?? []),
            static fn ($v): bool => is_string($v) && trim($v) !== '',
        ));

        // 1. Kiểm tra chống rò rỉ tên quán / SĐT / nhân vật mẫu vào phần dương của prompt_payload
        $positivePayload = $mix->promptPayload;
        unset($positivePayload['do_not_copy_from_samples'], $positivePayload['negative_prompt'], $positivePayload['excluded_summary']);
        $serializedPositive = mb_strtolower((string) json_encode($positivePayload, JSON_UNESCAPED_UNICODE));

        foreach ($forbiddenLeaks as $leak) {
            $needle = mb_strtolower(trim($leak));
            if ($needle !== '' && str_contains($serializedPositive, $needle)) {
                $violations[] = "leak_detected: Rò rỉ nội dung mẫu [{$leak}] vào prompt dương.";
            }
        }

        // 2. Kiểm tra kích thước mm chính xác (vd 40×70mm)
        if (isset($constraints['width_mm'])) {
            $actualW = (int) ($mix->printProfile['width_mm'] ?? 0);
            if ($actualW !== (int) $constraints['width_mm']) {
                $violations[] = "width_mm_mismatch: Mong đợi {$constraints['width_mm']}mm, nhận {$actualW}mm.";
            }
        }
        if (isset($constraints['height_mm'])) {
            $actualH = (int) ($mix->printProfile['height_mm'] ?? 0);
            if ($actualH !== (int) $constraints['height_mm']) {
                $violations[] = "height_mm_mismatch: Mong đợi {$constraints['height_mm']}mm, nhận {$actualH}mm.";
            }
        }

        // 3. Kiểm tra giới hạn màu in lụa (max_colors = 1)
        if (isset($constraints['max_colors'])) {
            $actualColors = (int) ($mix->printProfile['max_colors'] ?? 0);
            if ($actualColors !== (int) $constraints['max_colors']) {
                $violations[] = "max_colors_mismatch: Mong đợi {$constraints['max_colors']} màu, nhận {$actualColors}.";
            }
        }

        // 4. Kiểm tra tự cắt thông số ống kính cho đồ họa phẳng 2D
        $designEnum = VisualDesignType::tryFrom($mix->designType);
        if ($designEnum !== null && $designEnum->isFlat2d()) {
            $camera = is_array($mix->promptPayload['resolved_dna']['camera'] ?? null)
                ? $mix->promptPayload['resolved_dna']['camera']
                : [];
            foreach (['lens_type', 'photography_style', 'perspective'] as $bannedCameraKey) {
                if (! empty($camera[$bannedCameraKey]) && $camera[$bannedCameraKey] !== 'none') {
                    $violations[] = "camera_not_stripped: Trường 3D/ống kính [{$bannedCameraKey}] vẫn còn trên thiết kế 2D.";
                }
            }
        }

        // 5. Kiểm tra tên tiếng Việt có dấu & cảnh báo xác nhận chữ/OCR trước khi in
        $requiredTexts = array_values(array_filter(
            (array) ($constraints['required_texts'] ?? []),
            static fn ($v): bool => is_string($v) && trim($v) !== '',
        ));
        if ($requiredTexts !== []) {
            $fullMixText = (string) json_encode([
                'brief'          => $mix->brief,
                'prompt_payload' => $mix->promptPayload,
            ], JSON_UNESCAPED_UNICODE);

            $needsVietnameseCheck = false;
            foreach ($requiredTexts as $reqText) {
                if (! str_contains($fullMixText, $reqText)) {
                    $violations[] = "missing_required_text: Thiếu hoặc mất dấu cụm chữ bắt buộc [{$reqText}].";
                }
                if (preg_match('/[^\x20-\x7E]/u', $reqText) === 1) {
                    $needsVietnameseCheck = true;
                }
            }

            if ($needsVietnameseCheck) {
                $warningCodes = array_map(
                    static fn (array $w): string => (string) ($w['code'] ?? ''),
                    $mix->warnings,
                );
                $hasOcrWarning = array_intersect($warningCodes, [
                    'vietnamese_diacritics_ocr_check',
                    'vietnamese_text_verification',
                    'editable_text_layer_recommended',
                    'phone_number_verification',
                ]) !== [];

                if (! $hasOcrWarning) {
                    $violations[] = 'missing_vietnamese_ocr_warning: Có tên tiếng Việt có dấu nhưng chưa bật cảnh báo kiểm tra OCR/lớp chữ.';
                }
            }
        }

        // 6. Kiểm tra quyền riêng tư ảnh khách (`allow_image_gen_ref = false`)
        if ($queryReference !== null && ! $queryReference->allow_image_gen_ref) {
            $genRefs = array_map('intval', (array) ($mix->promptPayload['allowed_image_gen_reference_ids'] ?? []));
            if (in_array((int) $queryReference->id, $genRefs, true)) {
                $violations[] = "customer_privacy_violation: Ảnh khách #{$queryReference->id} (allow_image_gen_ref=false) bị lọt vào danh sách sinh ảnh.";
            }
        }

        return $violations;
    }
}
