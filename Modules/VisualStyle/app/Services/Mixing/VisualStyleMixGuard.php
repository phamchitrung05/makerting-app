<?php

namespace Modules\VisualStyle\Services\Mixing;

use Illuminate\Support\Str;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\Imaging\VisualColorMetrics;
use Modules\VisualStyle\Services\Matching\VisualColorPhraseParser;
use Modules\VisualStyle\Services\VisualStyleDnaAdapter;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ kiểm soát Lớp 1 (Quyền ảnh, Giới hạn kỹ thuật in
 * `Print Profile`, Khóa bố cục khi sửa chi tiết nhỏ, Xung đột họa tiết &
 * Cảnh báo OCR/lớp chữ chỉnh sửa được cho tiếng Việt có dấu / SĐT).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận bộ đo và bộ ghép màu.
 * - isMinorDetailEdit(): nhận diện yêu cầu giữ nguyên phong cách/bố cục
 *   và chỉ sửa chi tiết nhỏ (vd: *"giữ nguyên, chỉ sửa số điện thoại"*).
 * - extractContactPatch(): bóc số điện thoại/chữ sửa nhỏ từ brief ngắn.
 * - inspectReferencePermission(): kiểm tra quyền dùng ảnh, chặn nguồn nền cũ ở nhóm bảng màu.
 * - enforcePrintProfile(): áp đặt ràng buộc kỹ thuật in (1–3 màu, kích thước mm,
 *   tự cắt trường ống kính/camera đối với thiết kế 2D).
 * - collectWarnings(): sinh danh sách cảnh báo xung đột họa tiết, OCR dấu
 *   tiếng Việt (`CHÚT`, `BẾP NHÀ MỠ`, `TRÀ SỮA HẠT`) & xác nhận SĐT.
 * - colorWarnings(): kiểm tra màu sau khi giới hạn mực.
 * - collectPrintTextValues(): gom nội dung cần kiểm tra.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Brief, quyền nguồn và cấu hình in.
 * - OUTPUT: DNA đã giới hạn cùng các cảnh báo.
 * =====================================================================
 */
class VisualStyleMixGuard
{
    /** Pattern phát hiện ký tự có dấu tiếng Việt chuẩn Unicode. */
    private const VIETNAMESE_DIACRITIC_REGEX = '/[àáạảãâầấậẩẫăằắặẳẵèéẹẻẽêềếệểễìíịỉĩòóọỏõôồốộổỗơờớợởỡùúụủũưừứựửữỳýỵỷỹđ]/iu';

    /** Pattern phát hiện số điện thoại Việt Nam (0xxx / +84xxx, 9–11 chữ số). */
    private const PHONE_REGEX = '/(?:\+84|0)(?:[\s.\-]*\d){8,10}/';

    /** CHỨC NĂNG: Khởi tạo. INPUT: Bộ ghép, đo và đọc màu. OUTPUT: Bộ kiểm soát. */
    public function __construct(
        private readonly VisualColorRoleResolver $colorRoles,
        private readonly VisualColorMetrics $metrics,
        private readonly VisualColorPhraseParser $phrases,
    ) {}

    /**
     * CHỨC NĂNG: Nhận diện khách đang yêu cầu giữ nguyên Style & bố cục đã chốt,
     * chỉ sửa chi tiết nhỏ như số điện thoại, địa chỉ hoặc câu chữ ngắn.
     * INPUT : ?string $briefText, array<string, mixed> $explicitOverrides và ý màu đã đọc nếu có.
     * OUTPUT: bool. SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $explicitOverrides
     */
    public function isMinorDetailEdit(?string $briefText, array $explicitOverrides = [], ?array $colorIntent = null): bool
    {
        $raw = trim((string) ($briefText ?? ''));
        if ($raw === '') {
            return false;
        }

        $colorIntent ??= array_key_exists('color_intent', $explicitOverrides)
            ? (array) $explicitOverrides['color_intent']
            : $this->phrases->parse($briefText)->toArray();
        if (! empty($colorIntent['roles']) || ! empty($colorIntent['avoid'])) {
            return false;
        }

        // Nếu có override trực tiếp vào các nhóm thẩm mỹ cốt lõi -> không phải sửa chi tiết nhỏ
        foreach (['composition', 'typography', 'illustration', 'color_mood', 'decoration'] as $sec) {
            if (! empty($explicitOverrides[$sec])) {
                return false;
            }
        }

        $ascii = Str::ascii(mb_strtolower($raw, 'UTF-8'));
        $hasPreserveCue = preg_match('/\b(giu\s+nguyen|de\s+nguyen|y\s+cu|nhu\s+cu|khong\s+doi\s+bo\s+cuc|chi\s+(?:sua|doi|thay))\b/i', $ascii) === 1;
        $hasDetailTarget = preg_match('/\b(so\s+dien\s+thoai|sdt|hotline|zalo|dia\s+chi|ten\s+quan|ten\s+shop|chu|gia|thong\s+tin\s+lien\s+he)\b/i', $ascii) === 1
            || preg_match(self::PHONE_REGEX, $raw) === 1;
        $hasStyleChangeCue = preg_match('/\b(doi\s+style|doi\s+phong\s+cach|bo\s+cuc\s+khac)\b/i', $ascii) === 1;

        return $hasPreserveCue && $hasDetailTarget && ! $hasStyleChangeCue;
    }

    /**
     * CHỨC NĂNG: Trích xuất các cập nhật nội dung nhỏ (SĐT mới, chữ mới) để vá vào `brief_json`.
     * INPUT : ?string $briefText, array<string, mixed> $incomingBrief.
     * OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $incomingBrief
     * @return array<string, mixed>
     */
    public function extractContactPatch(?string $briefText, array $incomingBrief): array
    {
        $patch = $incomingBrief;
        $raw = trim((string) ($briefText ?? ''));

        if ($raw !== '' && empty($patch['phone']) && preg_match(self::PHONE_REGEX, $raw, $m) === 1) {
            $patch['phone'] = trim($m[0]);
        }
        if ($raw !== '') {
            $patch['last_edit_note'] = $raw;
        }

        return $patch;
    }

    /**
     * CHỨC NĂNG: Kiểm tra quyền dùng 1 `VisualReference` ở Lớp 1 (chặn ảnh `revoked`,
     * tôn trọng `allow_image_gen_ref` khi xuất danh sách ảnh đính kèm sinh ảnh).
     * INPUT : ?VisualReference $ref, string $section.
     * OUTPUT: array{allow_dna: bool, allow_image_gen: bool, warning: ?array<string, mixed>, exclusion: ?string}.
     * SIDE EFFECT: không.
     *
     * @return array{allow_dna: bool, allow_image_gen: bool, warning: ?array<string, mixed>, exclusion: ?string}
     */
    public function inspectReferencePermission(?VisualReference $ref, string $section): array
    {
        if ($ref === null) {
            return [
                'allow_dna'       => false,
                'allow_image_gen' => false,
                'warning'         => [
                    'code'     => 'reference_not_found',
                    'severity' => 'warning',
                    'message'  => "Nguồn ảnh chỉ định cho nhóm '{$section}' không tồn tại nên đã bỏ qua.",
                ],
                'exclusion'       => "Bỏ qua nguồn ảnh không tồn tại cho nhóm {$section}",
            ];
        }

        if ($ref->status === VisualReference::STATUS_REVOKED) {
            return [
                'allow_dna'       => false,
                'allow_image_gen' => false,
                'warning'         => [
                    'code'     => 'reference_revoked_blocked',
                    'severity' => 'error',
                    'message'  => "Ảnh tham khảo #{$ref->id} (nhóm '{$section}') đã bị thu hồi quyền nên bị chặn hoàn toàn ở Lớp 1.",
                ],
                'exclusion'       => "Chặn ảnh #{$ref->id} đã thu hồi khỏi nhóm {$section}",
            ];
        }

        // Ảnh nền cũ chỉ được góp màu nền qua environment, kể cả khi tạo ảnh từ gói cũ.
        if ($section === 'color_mood' && $ref->ingredient_category === VisualIngredientCategory::BackgroundTexture->value) {
            return [
                'allow_dna' => false, 'allow_image_gen' => false, 'warning' => null,
                'exclusion' => "Bỏ qua chất liệu nền #{$ref->id} ở nhóm bảng màu.",
            ];
        }

        if (! $ref->allow_image_gen_ref) {
            return [
                'allow_dna'       => true,
                'allow_image_gen' => false,
                'warning'         => [
                    'code'     => 'reference_image_gen_disallowed',
                    'severity' => 'info',
                    'message'  => "Ảnh #{$ref->id} chỉ dùng để đọc thông số DNA (không đính kèm trực tiếp vào model tạo ảnh).",
                ],
                'exclusion'       => "Không đính kèm ảnh #{$ref->id} vào đầu vào model tạo ảnh (allow_image_gen_ref = false)",
            ];
        }

        return ['allow_dna' => true, 'allow_image_gen' => true, 'warning' => null, 'exclusion' => null];
    }

    /**
     * CHỨC NĂNG: Áp đặt Lớp 1 (`Print Profile` & lọc preset 2D bỏ ống kính/camera).
     * INPUT : array<string, mixed> $dna, string $designType, array<string, mixed> $printProfile.
     * OUTPUT: array{dna: array<string, mixed>, warnings: list<array<string, mixed>>, exclusions: list<string>, applied_rules: list<string>}.
     * SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $dna
     * @param  array<string, mixed>  $printProfile
     * @return array{dna: array<string, mixed>, warnings: list<array<string, mixed>>, exclusions: list<string>, applied_rules: list<string>}
     */
    public function enforcePrintProfile(array $dna, string $designType, array $printProfile): array
    {
        $warnings = [];
        $exclusions = [];
        $applied = [];

        $preset = VisualStyleDnaAdapter::resolvePreset($designType);
        $beforeCameraKeys = is_array($dna['camera'] ?? null) ? array_keys($dna['camera']) : [];
        $dna = VisualStyleDnaAdapter::forDesignType($dna, $designType);

        if (! empty($preset['prompt_strip_camera']) || ! empty($preset['is_flat_2d'])) {
            $afterCameraKeys = is_array($dna['camera'] ?? null) ? array_keys($dna['camera']) : [];
            $stripped = array_values(array_diff($beforeCameraKeys, $afterCameraKeys));
            if ($stripped !== [] || ! empty($preset['prompt_strip_camera'])) {
                $exclusions[] = "Tự loại bỏ thông số ống kính/camera nhiếp ảnh cho thiết kế 2D ({$designType})";
                $applied[] = "strip_2d_camera:{$designType}";
            }
        }

        // Giới hạn số màu in (vd in lụa 1 màu đơn sắc)
        $maxColors = is_numeric($printProfile['max_colors'] ?? null) ? (int) $printProfile['max_colors'] : null;
        if ($maxColors !== null && $maxColors === 1) {
            $dna['color_mood'] = $this->colorRoles->limitToSingleInk(is_array($dna['color_mood'] ?? null) ? $dna['color_mood'] : []);
            $dna['color_mood']['temperature'] = 'monochrome';
            $dna['color_mood']['gradient_allowed'] = false;
            $applied[] = 'max_colors:1';
            $warnings[] = [
                'code'     => 'print_profile_single_color_enforced',
                'severity' => 'warning',
                'message'  => 'Print Profile giới hạn in 1 màu đơn sắc — đã ép bảng màu đơn sắc và tắt chuyển sắc gradient.',
            ];
        }

        if (in_array($maxColors, [2, 3], true)) {
            [$limited, $kept, $removed] = $this->colorRoles->limitInks((array) ($dna['color_mood'] ?? []), $maxColors);
            if ($removed) {
                $dna['color_mood'] = $limited;
                $applied[] = "max_colors:{$maxColors}";
                $warnings[] = [
                    'code' => 'print_profile_color_limit_applied',
                    'severity' => 'warning',
                    'message' => "Giới hạn {$maxColors} màu mực. Giữ ".implode(', ', $kept).', bỏ '.implode(', ', $removed)
                        .'. Lưu ý, nếu in cả màu nền thì nền cũng tính là một màu mực.',
                ];
            }
        }

        // Ràng buộc kích thước in (mm) & tràn lề (bleed_mm)
        if (is_numeric($printProfile['width_mm'] ?? null) && is_numeric($printProfile['height_mm'] ?? null)) {
            $w = round((float) $printProfile['width_mm'], 2);
            $h = round((float) $printProfile['height_mm'], 2);
            $bleed = is_numeric($printProfile['bleed_mm'] ?? null) ? round((float) $printProfile['bleed_mm'], 2) : 0.0;
            $dna['composition'] = is_array($dna['composition'] ?? null) ? $dna['composition'] : [];
            $dna['composition']['target_size_mm'] = "{$w}x{$h}";
            if ($w > 0 && $h > 0) {
                $dna['composition']['orientation'] = $w > $h ? 'landscape' : ($h > $w ? 'portrait' : 'square');
            }
            $applied[] = "dimensions_mm:{$w}x{$h}" . ($bleed > 0 ? "+bleed{$bleed}" : '');
        }

        // Khóa nội dung bắt buộc (không cho ghi đè xóa bỏ)
        $lockedTexts = is_array($printProfile['locked_texts'] ?? null) ? $printProfile['locked_texts'] : [];
        if ($lockedTexts !== []) {
            $applied[] = 'locked_texts:' . count($lockedTexts);
        }

        return [
            'dna'           => $dna,
            'warnings'      => $warnings,
            'exclusions'    => $exclusions,
            'applied_rules' => $applied,
        ];
    }

    /**
     * CHỨC NĂNG: Cảnh báo thiếu vai trò, câu hỏi và độ tương phản sau bước giới hạn mực.
     * INPUT : Nhóm màu cuối, cấu hình in, câu hỏi và vai trò đã loại. OUTPUT: Danh sách cảnh báo.
     */
    public function colorWarnings(array $color, array $profile, array $questions = [], array $missing = []): array
    {
        $warnings = [];
        $roles = array_column($this->colorRoles->roles($color), 'hex', 'role');
        if ($questions) {
            $warnings[] = ['code' => 'color_intent_unclear', 'severity' => 'warning', 'message' => implode(' ', $questions)];
        }
        $labels = ['background' => 'nền', 'text' => 'chữ'];
        $lost = array_intersect_key($labels, array_flip(array_diff($missing, array_keys($roles))));
        if ($lost) {
            $warnings[] = [
                'code' => 'color_role_missing_after_avoid', 'severity' => 'warning',
                'message' => 'Sau khi bỏ màu theo yêu cầu, còn thiếu màu '.implode(' và ', $lost).'.',
            ];
        }
        $single = (int) ($profile['max_colors'] ?? 0) === 1;
        $bg = $single ? ($color['background_color'] ?? null) : ($roles['background'] ?? null);
        $text = $single ? ($color['palette_hex'][0] ?? null) : ($roles['text'] ?? null);
        if (! $this->metrics->normalizeHex($bg) || ! $this->metrics->normalizeHex($text)) {
            return $warnings;
        }
        $ratio = $this->metrics->contrastRatio($text, $bg);
        if ($ratio < 4.5) {
            $suggestion = '#18181B';
            foreach ([...$this->colorRoles->hexes($color), '#FFFFFF', '#18181B'] as $candidate) {
                if ($this->metrics->contrastRatio($candidate, $bg) >= 4.5) {
                    $suggestion = $candidate;
                    break;
                }
            }
            $warnings[] = [
                'code' => 'color_contrast_low', 'severity' => 'warning',
                'message' => "Chữ {$text} trên nền {$bg} có tương phản ".str_replace('.', ',', (string) $ratio).":1, dưới 4,5:1. Gợi ý dùng chữ {$suggestion}.",
            ];
        }

        return $warnings;
    }

    /**
     * CHỨC NĂNG: Gom toàn bộ cảnh báo bắt buộc sau phối trộn:
     * INPUT : DNA, brief và cấu hình in. OUTPUT: Cảnh báo tổng hợp.
     * 1) Xung đột họa tiết (`decoration.required_motifs` ∩ `excluded_motifs`).
     * 2) Cảnh báo kiểm tra OCR & dựng lớp chữ chỉnh sửa được với tên riêng tiếng Việt có dấu
     *    (`CHÚT`, `BẾP NHÀ MỠ`, `TRÀ SỮA HẠT`) và số điện thoại trước khi xuất file in.
     *
     * @param  array<string, mixed>  $resolvedDna
     * @param  array<string, mixed>  $brief
     * @param  list<array<string, mixed>>  $existingWarnings
     * @return list<array<string, mixed>>
     */
    public function collectWarnings(array $resolvedDna, array $brief, ?string $briefText, array $existingWarnings = [], array $printProfile = []): array
    {
        $warnings = $existingWarnings;

        // 1. Xung đột họa tiết trong nhóm decoration
        if (is_array($resolvedDna['decoration'] ?? null)) {
            $conflicts = VisualStyleDnaAdapter::detectDecorationConflicts($resolvedDna['decoration']);
            if ($conflicts !== []) {
                $warnings[] = [
                    'code'     => 'decoration_motif_conflict',
                    'severity' => 'error',
                    'message'  => 'Xung đột họa tiết (vừa bắt buộc vừa loại trừ): ' . implode(', ', $conflicts),
                ];
            }
        }

        // 2. Tập hợp chuỗi chữ cần in (tên thương hiệu, sản phẩm, slogan, SĐT, ghi chú, locked_texts)
        $printTexts = $this->collectPrintTextValues($brief, $briefText, $printProfile);
        $diacriticTerms = [];
        $phones = [];

        foreach ($printTexts as $txt) {
            if (preg_match(self::VIETNAMESE_DIACRITIC_REGEX, $txt) === 1) {
                $diacriticTerms[] = $txt;
            }
            if (preg_match_all(self::PHONE_REGEX, $txt, $matches) > 0) {
                foreach ($matches[0] as $phone) {
                    $phones[] = trim($phone);
                }
            }
        }

        $diacriticTerms = array_values(array_unique($diacriticTerms));
        $phones = array_values(array_unique($phones));

        if ($diacriticTerms !== []) {
            $sample = implode(', ', array_slice($diacriticTerms, 0, 3));
            $warnings[] = [
                'code'     => 'vietnamese_diacritics_ocr_check',
                'severity' => 'warning',
                'message'  => "Có tên riêng/chữ tiếng Việt có dấu ({$sample}) — bắt buộc kiểm tra OCR hoặc dựng lớp chữ chỉnh sửa được trước khi xuất file in.",
            ];
        }

        if ($phones !== []) {
            $phoneList = implode(', ', array_slice($phones, 0, 2));
            $warnings[] = [
                'code'     => 'phone_number_verification_required',
                'severity' => 'warning',
                'message'  => "Có số điện thoại ({$phoneList}) trên thiết kế — cần đối chiếu chính xác từng chữ số bằng lớp chữ chỉnh sửa được/OCR trước khi in.",
            ];
        }

        return $warnings;
    }

    /**
     * CHỨC NĂNG: Gom chữ cần kiểm OCR. INPUT: Brief và cấu hình in. OUTPUT: Chuỗi không trùng.
     * @param  array<string, mixed>  $brief
     * @param  array<string, mixed>  $printProfile
     * @return list<string>
     */
    private function collectPrintTextValues(array $brief, ?string $briefText, array $printProfile = []): array
    {
        $fields = ['brand_name', 'brand_emphasis', 'product_name', 'slogan', 'phone', 'contact_info', 'address'];
        $values = [];

        foreach ($fields as $k) {
            $val = $brief[$k] ?? null;
            if (is_string($val) && trim($val) !== '') {
                $values[] = trim($val);
            }
        }

        foreach (['extra_texts' => $brief['extra_texts'] ?? null, 'locked_texts' => $printProfile['locked_texts'] ?? null] as $list) {
            if (is_array($list)) {
                foreach ($list as $item) {
                    if (is_string($item) && trim($item) !== '') {
                        $values[] = trim($item);
                    }
                }
            }
        }

        // Bắt thêm cụm tên IN HOA có dấu trong briefText tự do (vd: CHÚT, BẾP NHÀ MỠ, TRÀ SỮA HẠT)
        if (is_string($briefText) && trim($briefText) !== '') {
            if (preg_match_all('/\b[\p{Lu}]{2,}(?:\s+[\p{Lu}]{2,}){0,3}\b/u', $briefText, $caps) > 0) {
                foreach ($caps[0] as $term) {
                    if (preg_match(self::VIETNAMESE_DIACRITIC_REGEX, $term) === 1) {
                        $values[] = trim($term);
                    }
                }
            }
            if (preg_match_all(self::PHONE_REGEX, $briefText, $pm) > 0) {
                foreach ($pm[0] as $p) {
                    $values[] = trim($p);
                }
            }
        }

        return array_values(array_unique($values));
    }
}
