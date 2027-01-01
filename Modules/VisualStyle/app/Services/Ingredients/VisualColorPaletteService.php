<?php

namespace Modules\VisualStyle\Services\Ingredients;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Jobs\SyncVisualReferenceVectorJob;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Services\Dna\VisualColorPaletteDnaBuilder;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaBridge;
use Modules\VisualStyle\Services\Imaging\VisualPaletteRoleAssigner;
use Modules\VisualStyle\Services\Matching\VisualBriefSignalParser;
use Modules\VisualStyle\Services\VisualReferenceService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Xem trước, lưu và đo lại bảng màu không dùng mô hình ngôn ngữ.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): Nhận dịch vụ đo, dựng DNA và lưu chất liệu.
 * - preview(), create(): Xem thử và lưu màu đã chọn theo nguồn.
 * - updateColors(), remeasure(): Sửa tay hoặc đo lại trên ảnh hiện tại.
 * - analyzeFromMetrics(): Dùng số đo có sẵn khi nạp ảnh.
 * - sourceReference(), lockPalette(): Kiểm tra nguồn và khóa bảng cần ghi.
 * - familyKey(), duplicate(): Nhận diện bảng trùng trong cùng phạm vi.
 * - writeAnalysis(): Lưu phiên bản DNA, kiểu phối, màu gốc và yêu cầu lập chỉ mục.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Nguồn màu, vai trò đã chọn hoặc chất liệu cần đo lại.
 * - OUTPUT: Bản xem trước, chất liệu hoặc phiên bản phân tích.
 * =====================================================================
 */
final class VisualColorPaletteService
{
    private const CATEGORY = VisualIngredientCategory::ColorPalette->value;

    /** CHỨC NĂNG: Nhận phụ thuộc. INPUT: Dịch vụ màu và kho. OUTPUT: Dịch vụ bảng màu. */
    public function __construct(
        private readonly VisualColorPaletteTextParser $parser,
        private readonly VisualPaletteRoleAssigner $assigner,
        private readonly VisualColorPaletteMeasurer $measurer,
        private readonly VisualReferenceService $references,
        private readonly VisualColorPaletteDnaBuilder $builder,
        private readonly VisualIngredientDnaBridge $bridge,
        private readonly VisualBriefSignalParser $signals,
        private readonly VisualIngredientAutoDescribeService $describer,
    ) {}

    /** CHỨC NĂNG: Xem thử không ghi kho. INPUT: Đúng một nguồn. OUTPUT: Nguồn, màu và tên gợi ý. */
    public function preview(array $input): array
    {
        $sources = [$input['text'] ?? null, $input['media_asset_id'] ?? null, $input['source_reference_id'] ?? null];
        if (count(array_filter($sources, static fn ($value) => $value !== null)) !== 1) {
            throw new InvalidArgumentException('Hãy chọn đúng một nguồn màu.');
        }
        if (isset($input['text'])) {
            $hexes = $this->parser->parse($input['text']);
            $colors = $this->assigner->assign(array_map(static fn ($hex) => ['hex' => $hex], $hexes));

            return ['source' => 'manual', 'colors' => $colors, 'suggested_title' => null];
        }

        $source = isset($input['source_reference_id']) ? $this->sourceReference($input['source_reference_id']) : null;
        $result = $this->measurer->measure($source?->media_asset_id ?? $input['media_asset_id'], $source?->crop_rect_json);

        return [
            'source' => $source ? 'reference' : 'image',
            'colors' => $result['colors'],
            'suggested_title' => $source ? mb_substr('Bảng màu từ '.($source->title ?: "#{$source->id}"), 0, 180) : null,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lưu màu người dùng chốt, kế thừa quyền của chất liệu nguồn.
     * INPUT : Màu, kiểu phối kèm bảng gốc, tên, cảm xúc, nguồn ảnh tùy chọn và mã người tạo.
     * OUTPUT: Chất liệu và cờ phân biệt bản mới với bản trùng.
     * SIDE EFFECT: Đo ảnh tải lên, ghi chất liệu cùng phân tích và xếp hàng vector.
     * EXCEPTION/TRANSACTION: Khóa nguồn và kiểm tra trùng trong giao dịch, đo ảnh bên ngoài.
     * =====================================================================
     * @return array{reference: VisualReference, created: bool}
     */
    public function create(array $data, ?int $userId): array
    {
        if (isset($data['media_asset_id'], $data['source_reference_id'])) {
            throw new InvalidArgumentException('Chỉ chọn một ảnh hoặc một chất liệu nguồn.');
        }
        $key = $this->familyKey($data['colors']);
        $metrics = [];
        if (isset($data['media_asset_id'])) {
            // Trả ngay bảng đã có kể cả khi Python đang tắt. Kiểm tra lại dưới khóa sau khi đo.
            $existing = $this->duplicate($key, VisualReferenceUsageScope::LibraryShared->value);
            if ($existing) {
                return ['reference' => $existing, 'created' => false];
            }
            $metrics = $this->measurer->measure($data['media_asset_id'], null)['python_metrics'];
        }

        return DB::transaction(function () use ($data, $userId, $key, $metrics): array {
            $source = isset($data['source_reference_id']) ? $this->sourceReference($data['source_reference_id'], true) : null;
            $scope = $source?->usage_scope ?? VisualReferenceUsageScope::LibraryShared->value;
            $existing = $this->duplicate($key, $scope);
            if ($existing) {
                return ['reference' => $existing, 'created' => false];
            }

            $reference = $this->references->createReference([
                'ingredient_category' => self::CATEGORY,
                'title' => $data['title'] ?? null,
                'media_asset_id' => $source?->media_asset_id ?? $data['media_asset_id'] ?? null,
                'crop_rect_json' => $source?->crop_rect_json,
                'source_type' => $source?->source_type,
                'source_note' => $source ? "Lấy màu từ chất liệu #{$source->id}" : null,
                'usage_scope' => $scope,
                'allow_image_gen_ref' => false,
                'duplicate_family_key' => $key,
            ], $userId);
            $this->writeAnalysis($reference, $data, $metrics, $source?->id);

            return ['reference' => $reference->refresh(), 'created' => true];
        }, 3);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thay màu đã chốt, giữ cảm xúc và kiểu phối nếu bỏ qua các trường đó.
     * INPUT : Chất liệu và dữ liệu sửa đã kiểm tra.
     * OUTPUT: Bảng màu mới nhất.
     * SIDE EFFECT: Tăng phiên bản để kết quả đo đang chạy không ghi đè màu sửa tay.
     * EXCEPTION/TRANSACTION: Khóa bản ghi trong giao dịch, từ chối bảng trùng hoặc sai ngăn.
     * =====================================================================
     */
    public function updateColors(VisualReference $reference, array $data): VisualReference
    {
        return DB::transaction(function () use ($reference, $data): VisualReference {
            $locked = $this->lockPalette($reference);
            if ($this->duplicate($this->familyKey($data['colors']), $locked->usage_scope, $locked->id)) {
                throw new InvalidArgumentException('Bảng màu này đã có trong kho.');
            }
            $locked->revision++;
            if (array_key_exists('title', $data)) {
                $locked->title = $data['title'];
            }
            $this->writeAnalysis($locked, $data, $locked->python_metrics_json ?? []);

            return $locked->refresh();
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đo lại vùng cắt hoặc khôi phục màu gốc của bảng nhập tay đã phối.
     * INPUT : Chất liệu ở thời điểm bắt đầu đo.
     * OUTPUT: Phân tích hiện có hoặc kết quả đo kèm cờ hết hiệu lực.
     * SIDE EFFECT: Ghi phân tích không có kiểu phối, dùng lại bản cũ nếu bảng nhập tay đã ở màu gốc.
     * EXCEPTION/TRANSACTION: Đo trước khi khóa, báo lỗi nếu bảng nhập tay thiếu phân tích.
     * =====================================================================
     */
    public function remeasure(VisualReference $reference): VisualReferenceAnalysis
    {
        $revision = $reference->revision;
        $result = $reference->media_asset_id === null
            ? null
            : $this->measurer->measure($reference->media_asset_id, $reference->crop_rect_json);

        return DB::transaction(function () use ($reference, $revision, $result): VisualReferenceAnalysis {
            $locked = $this->lockPalette($reference);
            if ($result === null) {
                $analysis = $locked->latestAnalysis ?? throw new InvalidArgumentException('Bảng màu nhập tay chưa có bản phân tích.');
                if ($revision !== $locked->revision) {
                    return $analysis;
                }
                $original = $analysis->diagnostics_json['palette_source_colors'] ?? null;
                if ($original) {
                    return $this->writeAnalysis(
                        $locked, ['colors' => $original, 'harmony' => null], $locked->python_metrics_json ?? [],
                    );
                }
                $locked->update(['status' => VisualReference::STATUS_READY, 'allow_image_gen_ref' => false]);

                return $analysis;
            }

            return $this->writeAnalysis(
                $locked, ['colors' => $result['colors'], 'harmony' => null], $result['python_metrics'], expectedRevision: $revision,
            );
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo DNA màu gốc từ lần đo khi nạp lô hoặc lưu ảnh web, bỏ kiểu phối cũ.
     * INPUT : Chất liệu vừa nạp, số đo Python và dữ liệu ảnh nếu có.
     * OUTPUT: Không trả về, cập nhật đối tượng đầu vào khi thành công.
     * SIDE EFFECT: Ghi phân tích hoặc cảnh báo, giữ ảnh chờ đo nếu có lỗi.
     * EXCEPTION/TRANSACTION: Chỉ hoàn tác phần phân tích, không hủy ảnh đã nạp.
     * =====================================================================
     */
    public function analyzeFromMetrics(VisualReference $reference, ?array $pythonMetrics, ?string $binary = null): void
    {
        if (empty($pythonMetrics['palette'])) {
            return;
        }
        try {
            $colors = $this->measurer->assignFromMetrics($pythonMetrics, $binary);
            DB::transaction(function () use ($reference, $colors, $pythonMetrics): void {
                $locked = $this->lockPalette($reference);
                $this->writeAnalysis(
                    $locked, ['colors' => $colors, 'harmony' => null], $pythonMetrics, expectedRevision: $reference->revision,
                );
            });
            $reference->refresh()->load('latestAnalysis');
        } catch (Throwable $e) {
            Log::warning('Không tạo được bảng màu khi nạp ảnh.', ['reference_id' => $reference->id, 'error_type' => $e::class]);
        }
    }

    /** CHỨC NĂNG: Kiểm tra nguồn. INPUT: Mã và yêu cầu khóa khi lưu. OUTPUT: Chất liệu có ảnh còn hiệu lực. */
    private function sourceReference(int $id, bool $lock = false): VisualReference
    {
        $source = VisualReference::query()->when($lock, fn ($query) => $query->lockForUpdate())->find($id);
        if (! $source || $source->status === VisualReference::STATUS_REVOKED) {
            throw new InvalidArgumentException('Chất liệu nguồn không tồn tại hoặc đã bị thu hồi.');
        }
        if ($source->media_asset_id === null) {
            throw new InvalidArgumentException('Chất liệu nguồn không có ảnh để lấy màu.');
        }

        return $source;
    }

    /** CHỨC NĂNG: Khóa và kiểm tra ngăn. INPUT: Chất liệu. OUTPUT: Bảng màu còn hiệu lực trong giao dịch. */
    private function lockPalette(VisualReference $reference): VisualReference
    {
        $locked = VisualReference::query()->lockForUpdate()->find($reference->id);
        if ($locked?->ingredient_category !== self::CATEGORY || $locked->status === VisualReference::STATUS_REVOKED) {
            throw new InvalidArgumentException('Chất liệu không thuộc ngăn Bảng màu hoặc đã bị thu hồi.');
        }

        return $locked;
    }

    /** CHỨC NĂNG: Tạo khóa độc lập thứ tự. INPUT: Danh sách màu. OUTPUT: Khóa theo vai trò và mã hex. */
    private function familyKey(array $colors): string
    {
        $pairs = array_map(static fn ($row) => $row['role'].':'.strtoupper($row['hex']), $colors);
        sort($pairs, SORT_STRING);

        return 'palette:'.sha1(implode('|', $pairs));
    }

    /** CHỨC NĂNG: Tìm trùng khi ghi. INPUT: Khóa, phạm vi và mã cần bỏ qua. OUTPUT: Bảng trùng hoặc null. */
    private function duplicate(string $key, string $scope, ?int $except = null): ?VisualReference
    {
        $query = VisualReference::query()
            ->where('duplicate_family_key', $key)
            ->where('ingredient_category', self::CATEGORY)
            ->where('usage_scope', $scope)
            ->where('status', '!=', VisualReference::STATUS_REVOKED)
            ->when($except, fn ($query) => $query->whereKeyNot($except));

        return DB::transactionLevel() > 0 ? $query->lockForUpdate()->first() : $query->first();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đồng bộ DNA, dải màu hiển thị và màu Lab từ cùng dữ liệu cuối.
     * INPUT : Bảng đã khóa, màu và kiểu phối, số đo, mã nguồn và phiên bản trước khi đo.
     * OUTPUT: Bản phân tích vừa tạo.
     * SIDE EFFECT: Lưu lịch sử, điền mô tả và xếp hàng vector riêng cho kho chung.
     * EXCEPTION/TRANSACTION: Trong giao dịch của nơi gọi, kết quả đo cũ chỉ lưu lịch sử.
     * =====================================================================
     */
    private function writeAnalysis(
        VisualReference $reference,
        array $data,
        array $metrics,
        ?int $sourceId = null,
        ?int $expectedRevision = null,
    ): VisualReferenceAnalysis {
        // Cắt ảnh đã đánh dấu bản cũ hết hiệu lực, vẫn cần đọc nó để giữ cảm xúc và nguồn.
        $previous = $reference->analyses()->where('ingredient_category', self::CATEGORY)->first();
        $sourceId ??= $previous?->diagnostics_json['source_reference_id'] ?? null;
        $mood = array_key_exists('mood_group', $data)
            ? $data['mood_group']
            : ($previous?->ingredient_dna_json['fields']['mood_group'] ?? null);
        $colors = $data['colors'];
        if (array_key_exists('harmony', $data)) {
            $harmony = $data['harmony'];
            $sourceColors = $harmony !== null ? $data['source_colors'] : null;
        } else {
            $harmony = $previous?->ingredient_dna_json['fields']['harmony'] ?? null;
            $sourceColors = $previous?->diagnostics_json['palette_source_colors'] ?? null;
            // Chỉ sau khi khóa mới biết kiểu được kế thừa từ lần sửa gần nhất.
            if ($harmony !== null && array_diff(['primary', 'secondary'], array_column($colors, 'role'))) {
                throw new InvalidArgumentException('Bảng phối phải có màu chủ đạo và màu phụ.');
            }
        }
        $missing = count(array_filter($colors, static fn ($row) => ! isset($row['ratio'])));
        $share = $missing ? max(0, 1 - array_sum(array_column($colors, 'ratio'))) / $missing : 0;
        foreach ($colors as $index => $color) {
            $colors[$index]['ratio'] ??= $share;
        }
        $dna = $this->builder->build($colors, $mood, $harmony);
        $raw = $this->bridge->toCanonical(self::CATEGORY, $dna);
        $metrics['palette'] = array_map(fn ($row) => [
            'hex' => $row['hex'], 'ratio' => $row['ratio'], 'lab' => $this->signals->hexToLab($row['hex']),
        ], $dna['fields']['color_roles']);

        $revision = $expectedRevision ?? $reference->revision;
        $stale = $revision !== $reference->revision;
        $source = $sourceId ? 'reference' : ($reference->media_asset_id ? 'image' : 'manual');
        if ($sourceId) {
            unset($metrics['sha256'], $metrics['phash'], $metrics['dhash']);
        }
        if (! $stale) {
            $reference->analyses()->where('is_stale', false)->update(['is_stale' => true]);
        }
        $analysis = $reference->analyses()->create([
            'reference_revision' => $revision,
            'schema_version' => '2.0',
            'ingredient_category' => self::CATEGORY,
            'ingredient_dna_json' => $dna,
            'raw_dna_json' => $raw,
            'section_states_json' => $raw['section_states'],
            'metrics_json' => $metrics,
            'confidence' => null,
            'model_name' => null,
            'provider_key' => 'measured',
            'is_stale' => $stale,
            'diagnostics_json' => array_filter([
                'palette_source' => $source,
                'palette_source_colors' => $sourceColors,
                'source_reference_id' => $sourceId,
                'stale_reason' => $stale ? 'revision_changed_during_analysis' : null,
            ]),
        ]);
        if ($stale) {
            return $analysis;
        }

        $reference->update([
            'status' => VisualReference::STATUS_READY,
            'allow_image_gen_ref' => false,
            'python_metrics_json' => $metrics,
            'duplicate_family_key' => $this->familyKey($colors),
            'sha256' => $sourceId ? null : ($metrics['sha256'] ?? $reference->sha256),
            'phash' => $sourceId ? null : ($metrics['phash'] ?? $reference->phash),
            'dhash' => $sourceId ? null : ($metrics['dhash'] ?? $reference->dhash),
            'indexed_at' => null,
        ]);
        $this->describer->fillMissing($reference, $analysis);
        if ($reference->usage_scope === VisualReferenceUsageScope::LibraryShared->value) {
            DB::afterCommit(static fn () => SyncVisualReferenceVectorJob::dispatch($reference->id));
        }

        return $analysis;
    }
}
