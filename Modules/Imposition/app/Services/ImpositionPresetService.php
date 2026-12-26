<?php

namespace Modules\Imposition\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Modules\Imposition\Models\ImpositionSheetPreset;
use RuntimeException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service quản lý Phôi Khổ Giấy & Bon máy bế
 * (`imposition_sheet_presets`).
 * =====================================================================
 *
 * - Lưu file `.pdf` bon & `.plt` mẫu vào thư mục path-jail `presets/{code}/`.
 * - Tự gọi `ImpositionEngineClient::inspectPreset()` để trích kích thước,
 *   4 dấu bon, `safe_box_json` và header `.plt`.
 * - Bảo đảm duy nhất 1 khổ giấy có `is_default = true` trong DB transaction.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): tiêm `ImpositionEngineClient`.
 * - create(): tạo mới phôi khổ giấy + upload & inspect `.pdf`/`.plt`.
 * - update(): cập nhật phôi khổ giấy + re-inspect nếu tải file mới.
 * - setDefault(): đặt 1 khổ giấy làm mặc định duy nhất.
 * - delete(): xóa khổ giấy (chặn nếu đã có phiên bình tham chiếu).
 * - resolveDefaultPreset(): tìm khổ giấy theo ID hoặc khổ mặc định active.
 * - storeTemplateFiles() / applyInspectionIfFilesProvided() / normalizeCode(): helper nội bộ.
 * =====================================================================
 */
class ImpositionPresetService
{
    /**
     * CHỨC NĂNG: Tiêm HTTP client giao tiếp Python Graphics Engine.
     * INPUT : ImpositionEngineClient $engineClient. OUTPUT: void. SIDE EFFECT: không.
     */
    public function __construct(
        private readonly ImpositionEngineClient $engineClient,
    ) {}

    /**
     * CHỨC NĂNG: Tạo mới phôi khổ giấy; tự gọi Python `/presets/inspect` khi có file `.pdf`/`.plt`.
     * INPUT : array<string, mixed> $data, ?UploadedFile $pdfFile, ?UploadedFile $pltFile, bool $extractCleanPdf.
     * OUTPUT: array{preset: ImpositionSheetPreset, inspect_warnings: list<string>}.
     * SIDE EFFECT: ghi file vào `storage/app/imposition/presets/`, ghi DB trong `DB::transaction`.
     *
     * @param  array<string, mixed>  $data
     * @return array{preset: ImpositionSheetPreset, inspect_warnings: list<string>}
     */
    public function create(
        array $data,
        ?UploadedFile $pdfFile = null,
        ?UploadedFile $pltFile = null,
        bool $extractCleanPdf = true,
    ): array {
        $code = $this->normalizeCode((string) ($data['code'] ?? ''), (string) ($data['name'] ?? 'sheet'));
        $storedPaths = $this->storeTemplateFiles($code, $pdfFile, $pltFile);
        $warnings = [];

        $merged = $this->applyInspectionIfFilesProvided(
            attributes: array_merge($data, ['code' => $code], $storedPaths),
            code: $code,
            extractCleanPdf: $extractCleanPdf,
            warnings: $warnings,
        );

        $preset = DB::transaction(function () use ($merged): ImpositionSheetPreset {
            $wantDefault = (bool) ($merged['is_default'] ?? false);
            $hasAnyPreset = ImpositionSheetPreset::query()->exists();
            if ($wantDefault || ! $hasAnyPreset) {
                ImpositionSheetPreset::query()->update(['is_default' => false]);
                $merged['is_default'] = true;
            }

            return ImpositionSheetPreset::query()->create($merged);
        });

        return ['preset' => $preset->fresh(), 'inspect_warnings' => $warnings];
    }

    /**
     * CHỨC NĂNG: Cập nhật phôi khổ giấy; tự phân tích lại khi upload `.pdf`/`.plt` mới.
     * INPUT : ImpositionSheetPreset $preset, array<string, mixed> $data, ?UploadedFile $pdfFile, ?UploadedFile $pltFile, bool $extractCleanPdf.
     * OUTPUT: array{preset: ImpositionSheetPreset, inspect_warnings: list<string>}.
     * SIDE EFFECT: ghi file mới (nếu có), cập nhật DB trong `DB::transaction`.
     *
     * @param  array<string, mixed>  $data
     * @return array{preset: ImpositionSheetPreset, inspect_warnings: list<string>}
     */
    public function update(
        ImpositionSheetPreset $preset,
        array $data,
        ?UploadedFile $pdfFile = null,
        ?UploadedFile $pltFile = null,
        bool $extractCleanPdf = true,
    ): array {
        $code = isset($data['code']) && trim((string) $data['code']) !== ''
            ? $this->normalizeCode((string) $data['code'], $preset->name, $preset->id)
            : $preset->code;

        $storedPaths = $this->storeTemplateFiles($code, $pdfFile, $pltFile);
        $warnings = [];

        $payload = array_merge($data, ['code' => $code], $storedPaths);
        if ($pdfFile !== null || $pltFile !== null) {
            $payload = $this->applyInspectionIfFilesProvided(
                attributes: array_merge([
                    'template_pdf_path' => $preset->template_pdf_path,
                    'template_plt_path' => $preset->template_plt_path,
                ], $payload),
                code: $code,
                extractCleanPdf: $extractCleanPdf,
                warnings: $warnings,
            );
        }

        $updated = DB::transaction(function () use ($preset, $payload): ImpositionSheetPreset {
            if (($payload['is_default'] ?? false) === true) {
                ImpositionSheetPreset::query()
                    ->whereKeyNot($preset->id)
                    ->update(['is_default' => false]);
            }

            $preset->fill($payload);
            $preset->save();

            return $preset->fresh();
        });

        return ['preset' => $updated, 'inspect_warnings' => $warnings];
    }

    /**
     * CHỨC NĂNG: Đặt `$preset` làm phôi mặc định duy nhất và bật trạng thái active.
     * INPUT : ImpositionSheetPreset $preset. OUTPUT: ImpositionSheetPreset.
     * SIDE EFFECT: cập nhật cờ `is_default` trên bảng `imposition_sheet_presets` trong `DB::transaction`.
     */
    public function setDefault(ImpositionSheetPreset $preset): ImpositionSheetPreset
    {
        return DB::transaction(function () use ($preset): ImpositionSheetPreset {
            ImpositionSheetPreset::query()->whereKeyNot($preset->id)->update(['is_default' => false]);
            $preset->update(['is_default' => true, 'is_active' => true]);

            return $preset->fresh();
        });
    }

    /**
     * CHỨC NĂNG: Xóa phôi khổ giấy chưa được dùng trong bất kỳ phiên bình nào; tự chuyển mặc định nếu cần.
     * INPUT : ImpositionSheetPreset $preset. OUTPUT: void.
     * SIDE EFFECT: xóa bản ghi DB trong `DB::transaction`. EXCEPTION: RuntimeException nếu đã được dùng.
     */
    public function delete(ImpositionSheetPreset $preset): void
    {
        if ($preset->projects()->exists()) {
            throw new RuntimeException('Không thể xóa khổ giấy đã được sử dụng trong phiên bình file.');
        }

        DB::transaction(function () use ($preset): void {
            $wasDefault = (bool) $preset->is_default;
            $preset->delete();

            if ($wasDefault) {
                $replacement = ImpositionSheetPreset::query()->active()->orderBy('id')->first();
                $replacement?->update(['is_default' => true]);
            }
        });
    }

    /**
     * CHỨC NĂNG: Lấy phôi active theo `$presetId` hoặc fallback về phôi mặc định của xưởng.
     * INPUT : ?int $presetId. OUTPUT: ?ImpositionSheetPreset. SIDE EFFECT: chỉ đọc DB.
     */
    public function resolveDefaultPreset(?int $presetId = null): ?ImpositionSheetPreset
    {
        if ($presetId !== null && $presetId > 0) {
            $found = ImpositionSheetPreset::query()->active()->find($presetId);
            if ($found !== null) {
                return $found;
            }
        }

        return ImpositionSheetPreset::query()
            ->active()
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();
    }

    /**
     * CHỨC NĂNG: Lưu file `.pdf` bon và `.plt` mẫu đã upload vào đúng thư mục path-jail `presets/{code}/`.
     * INPUT : string $code, ?UploadedFile $pdfFile, ?UploadedFile $pltFile.
     * OUTPUT: array<string, string> (đường dẫn tương đối tính từ `storage.root`). SIDE EFFECT: ghi đĩa cục bộ.
     *
     * @return array<string, string>
     */
    private function storeTemplateFiles(string $code, ?UploadedFile $pdfFile, ?UploadedFile $pltFile): array
    {
        $root = rtrim((string) config('imposition.storage.root', storage_path('app/imposition')), '/\\');
        $subdir = trim((string) config('imposition.storage.presets_subdir', 'presets'), '/\\');
        $targetDir = $root . DIRECTORY_SEPARATOR . $subdir . DIRECTORY_SEPARATOR . $code;

        $result = [];

        if ($pdfFile !== null) {
            File::ensureDirectoryExists($targetDir);
            $filename = 'template-bon-' . now()->format('YmdHis') . '.pdf';
            $pdfFile->move($targetDir, $filename);
            $result['template_pdf_path'] = $subdir . '/' . $code . '/' . $filename;
        }

        if ($pltFile !== null) {
            File::ensureDirectoryExists($targetDir);
            $filename = 'template-cut-' . now()->format('YmdHis') . '.plt';
            $pltFile->move($targetDir, $filename);
            $result['template_plt_path'] = $subdir . '/' . $code . '/' . $filename;
        }

        return $result;
    }

    /**
     * CHỨC NĂNG: Gọi Python `/presets/inspect` để tự điền kích thước, lề, `safe_box`, dấu bon và profile `.plt`.
     * INPUT : array<string, mixed> $attributes, string $code, bool $extractCleanPdf, list<string> &$warnings.
     * OUTPUT: array<string, mixed> đã hợp nhất thông số trích xuất. SIDE EFFECT: gọi HTTP sang Engine.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $warnings
     * @return array<string, mixed>
     */
    private function applyInspectionIfFilesProvided(
        array $attributes,
        string $code,
        bool $extractCleanPdf,
        array &$warnings,
    ): array {
        $pdfPath = trim((string) ($attributes['template_pdf_path'] ?? ''));
        $pltPath = trim((string) ($attributes['template_plt_path'] ?? ''));

        if ($pdfPath === '' && $pltPath === '') {
            return $attributes;
        }

        $subdir = trim((string) config('imposition.storage.presets_subdir', 'presets'), '/\\');
        $inspectPayload = array_filter([
            'template_pdf_path'      => $pdfPath !== '' ? $pdfPath : null,
            'template_plt_path'      => $pltPath !== '' ? $pltPath : null,
            'extract_clean_pdf_path' => ($extractCleanPdf && $pdfPath !== '')
                ? ($subdir . '/' . $code . '/bon-clean.pdf')
                : null,
        ], static fn (mixed $v): bool => $v !== null);

        $inspected = $this->engineClient->inspectPreset($inspectPayload);
        $warnings = array_values(array_map('strval', is_array($inspected['warnings'] ?? null) ? $inspected['warnings'] : []));

        if (is_numeric($inspected['width_mm'] ?? null)) {
            $attributes['width_mm'] = (float) $inspected['width_mm'];
        }
        if (is_numeric($inspected['height_mm'] ?? null)) {
            $attributes['height_mm'] = (float) $inspected['height_mm'];
        }

        $margins = is_array($inspected['margins_mm'] ?? null) ? $inspected['margins_mm'] : [];
        if (is_numeric($margins['top_mm'] ?? null)) {
            $attributes['margin_top_mm'] = (float) $margins['top_mm'];
        }
        if (is_numeric($margins['right_mm'] ?? null)) {
            $attributes['margin_right_mm'] = (float) $margins['right_mm'];
        }
        if (is_numeric($margins['bottom_mm'] ?? null)) {
            $attributes['margin_bottom_mm'] = (float) $margins['bottom_mm'];
        }
        if (is_numeric($margins['left_mm'] ?? null)) {
            $attributes['margin_left_mm'] = (float) $margins['left_mm'];
        }

        if (is_array($inspected['safe_box_mm'] ?? null)) {
            $safeBox = $inspected['safe_box_mm'];
            if (is_array($inspected['keepout_rects_mm'] ?? null) && $inspected['keepout_rects_mm'] !== []) {
                $safeBox['keepout_rects'] = $inspected['keepout_rects_mm'];
            }
            $attributes['safe_box_json'] = $safeBox;
        }
        if (is_array($inspected['marks'] ?? null)) {
            $attributes['marks_json'] = $inspected['marks'];
        }
        if (is_array($inspected['plt_profile'] ?? null) && $inspected['plt_profile'] !== []) {
            $attributes['plt_profile_json'] = $inspected['plt_profile'];
        }
        if (is_array($inspected['cut_layer_config'] ?? null) && $inspected['cut_layer_config'] !== []) {
            $attributes['cut_layer_config_json'] = $inspected['cut_layer_config'];
        }
        if (is_string($inspected['clean_pdf_path'] ?? null) && trim($inspected['clean_pdf_path']) !== '') {
            $attributes['template_pdf_path'] = trim($inspected['clean_pdf_path']);
        }

        return $attributes;
    }

    /**
     * CHỨC NĂNG: Sinh mã `code` snake_case duy nhất không trùng trong bảng `imposition_sheet_presets`.
     * INPUT : string $rawCode, string $fallbackName, ?int $ignoreId. OUTPUT: string. SIDE EFFECT: chỉ đọc DB.
     */
    private function normalizeCode(string $rawCode, string $fallbackName, ?int $ignoreId = null): string
    {
        $base = Str::slug(trim($rawCode) !== '' ? $rawCode : $fallbackName, '_');
        if ($base === '') {
            $base = 'sheet_preset';
        }

        $candidate = Str::limit($base, 72, '');
        $suffix = 1;
        while (
            ImpositionSheetPreset::query()
                ->where('code', $candidate)
                ->when($ignoreId !== null, static fn ($q) => $q->whereKeyNot($ignoreId))
                ->exists()
        ) {
            $candidate = Str::limit($base, 68, '') . '_' . $suffix++;
        }

        return $candidate;
    }
}
