<?php

namespace Modules\VisualStyle\Services\Exploration;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Modules\Media\Support\MediaMetadataHelper;
use Modules\VisualStyle\DTOs\VisualExplorationPackRequestDto;
use Modules\VisualStyle\DTOs\VisualStyleMatchRequestDto;
use Modules\VisualStyle\DTOs\VisualStyleMatchResultDto;
use Modules\VisualStyle\DTOs\VisualStyleMixRequestDto;
use Modules\VisualStyle\Enums\VisualExplorationPackStatus;
use Modules\VisualStyle\Enums\VisualExplorationVariantStatus;
use Modules\VisualStyle\Enums\VisualMatchDecision;
use Modules\VisualStyle\Models\VisualExplorationPack;
use Modules\VisualStyle\Models\VisualExplorationVariant;
use Modules\VisualStyle\Services\Matching\VisualIngredientMatcherService;
use Modules\VisualStyle\Services\Matching\VisualStyleMatchService;
use Modules\VisualStyle\Services\Mixing\VisualStyleMixResolverService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ lập bộ công thức nhiều phương án (0đ, chưa tạo ảnh)
 * (`VisualExplorationPackService`). Từ yêu cầu của khách, tìm Style nền và
 * chất liệu 5 nhóm, lập 3–7 công thức khác nhau có chủ đích rồi lưu trọn bộ
 * pack, bản phối nhánh (`branch_case_id`) và prompt đã biên dịch trong 1
 * transaction nguyên tử.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nạp dịch vụ tìm mẫu, lập ma trận, phối, biên dịch, gu và bảng màu.
 * - planPack(): điều phối trọn luồng lập 1 bộ phương án chưa sinh ảnh.
 * - resolveCustomerTaste(): đọc điểm cộng chất liệu và công thức theo gu cũ (an toàn khi lỗi).
 * - validateRequest(): kiểm tra `caseId`, `briefText` và `aspectRatio`.
 * - nearestAspectRatio(): tìm tỷ lệ gần khổ in nhất.
 * - resolveDesignType(): xác định `design_type` theo thứ tự ưu tiên chuẩn.
 * - extractStyleCandidates(): rút danh sách Style nền truyền cho MatrixBuilder.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Yêu cầu thiết kế → bộ phương án và bản phối từng nhánh.
 * =====================================================================
 */
class VisualExplorationPackService
{
    private const CASE_ID_MAX_LENGTH = 120;

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo dịch vụ lập công thức nhiều phương án.
     * =====================================================================
     * INPUT : VisualStyleMatchService, VisualIngredientMatcherService,
     *         VisualStyleMixResolverService, VisualExplorationMatrixBuilder,
     *         VisualExplorationPromptCompiler, CustomerVisualTasteService, VisualExplorationPaletteService.
     * OUTPUT: Instance `VisualExplorationPackService`.
     * SIDE EFFECT: không.
     * =====================================================================
     */
    public function __construct(
        private readonly VisualStyleMatchService $styleMatchService,
        private readonly VisualIngredientMatcherService $ingredientMatcher,
        private readonly VisualStyleMixResolverService $mixResolver,
        private readonly VisualExplorationMatrixBuilder $matrixBuilder,
        private readonly VisualExplorationPromptCompiler $promptCompiler,
        private readonly CustomerVisualTasteService $tasteService,
        private readonly VisualExplorationPaletteService $palettes,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Lập 1 bộ phương án (pack + 3..7 variants + mix nhánh + prompt
     *            đã biên dịch) mà không gọi sinh ảnh.
     * =====================================================================
     * INPUT : VisualExplorationPackRequestDto $dto.
     * OUTPUT: VisualExplorationPack (đã nạp quan hệ `variants`).
     * SIDE EFFECT: Gọi dịch vụ tìm Style/chất liệu (ngoài transaction), sau đó
     *              ghi `visual_exploration_packs`, `visual_style_mixes` (trên
     *              `branch_case_id`) và `visual_exploration_variants` trong 1
     *              `DB::transaction`.
     * EXCEPTION/TRANSACTION: Ném `InvalidArgumentException` khi đầu vào sai,
     *                        yêu cầu mâu thuẫn (`needs_clarification`) hoặc kho
     *                        chưa có mẫu phù hợp. Mọi lỗi trong bước ghi sẽ
     *                        rollback toàn bộ pack/variant/mix.
     * =====================================================================
     */
    public function planPack(VisualExplorationPackRequestDto $dto): VisualExplorationPack
    {
        [$caseId, $briefText, $aspectRatio] = $this->validateRequest($dto);
        $selectedPalette = $this->palettes->selected($dto->colorPaletteReferenceId);
        $requestedDesignType = $dto->designType !== null && trim($dto->designType) !== ''
            ? trim($dto->designType)
            : null;

        // Các bước tìm kiếm và lập ma trận chạy NGOÀI transaction (có thể gọi embedding/mạng).
        $matchResult = $this->styleMatchService->match(new VisualStyleMatchRequestDto(
            caseId: $caseId,
            queryText: $briefText,
            designType: $requestedDesignType,
            explicitOverrides: $dto->overrides,
            printProfile: $dto->printProfile,
            topK: 3,
            persist: false,
            userId: $dto->userId,
        ));

        if ($matchResult->decision === VisualMatchDecision::NeedsClarification->value) {
            $questions = array_values(array_filter(
                array_map(static fn (mixed $q): string => is_scalar($q) ? trim((string) $q) : '', $matchResult->clarificationQuestions),
                static fn (string $q): bool => $q !== '',
            ));
            $detail = $questions !== []
                ? 'Yêu cầu có thông tin mâu thuẫn, cần làm rõ: ' . implode(' ', $questions)
                : 'Yêu cầu có thông tin mâu thuẫn, vui lòng mô tả rõ ràng hơn.';

            throw new InvalidArgumentException($detail);
        }

        $designType = $this->resolveDesignType($requestedDesignType, $matchResult);
        [$tasteBoostByRefId, $historyFormula] = $this->resolveCustomerTaste(
            $dto->customerId,
            $designType,
            $briefText,
        );

        $ingredientsBySection = $this->ingredientMatcher->matchCandidatesBySection(
            queryText: $briefText,
            parsedBrief: $matchResult->parsedBrief,
            perCategoryLimit: 2,
            tasteBoostByRefId: $tasteBoostByRefId,
        );

        [$ingredientsBySection['color_mood'], $historyFormula] = $this->palettes->resolve(
            $selectedPalette, $dto, $matchResult->parsedBrief['color_intent'] ?? [],
            $ingredientsBySection['color_mood'] ?? [], $historyFormula,
        );

        $targetCount = $dto->strategy->resolveVariantCount($dto->variantCount);
        $formulas = $this->matrixBuilder->build(
            styles: $this->extractStyleCandidates($matchResult),
            ingredientsBySection: $ingredientsBySection,
            count: $targetCount,
            historyFormula: $historyFormula,
        );

        if ($formulas === []) {
            throw new InvalidArgumentException(
                'Kho chưa có Style hoặc chất liệu phù hợp với yêu cầu này. Hãy bổ sung mẫu hoặc mô tả rõ hơn.'
            );
        }

        /** @var VisualExplorationPack $pack */
        $pack = DB::transaction(function () use (
            $dto,
            $caseId,
            $briefText,
            $aspectRatio,
            $designType,
            $formulas,
        ): VisualExplorationPack {
            $pack = VisualExplorationPack::query()->create([
                'case_id'            => $caseId,
                'customer_id'        => $dto->customerId,
                'conversation_id'    => $dto->conversationId,
                'design_type'        => $designType,
                'brief_text'         => $briefText,
                'brief_json'         => $dto->brief,
                'print_profile_json' => $dto->printProfile,
                'strategy'           => $dto->strategy,
                'variant_count'      => count($formulas),
                'aspect_ratio'       => $aspectRatio,
                'image_model_id'     => $dto->imageModelId,
                'status'             => VisualExplorationPackStatus::Planned,
                'created_by'         => $dto->userId,
            ]);

            foreach ($formulas as $index => $formula) {
                $slotCode = (string) $formula['slot_code'];
                $branchCaseId = VisualExplorationVariant::makeBranchCaseId($caseId, (int) $pack->id, $slotCode);

                $mixResult = $this->mixResolver->resolve(new VisualStyleMixRequestDto(
                    caseId: $branchCaseId,
                    styleId: $formula['style_id'],
                    designType: $designType,
                    briefText: $briefText,
                    brief: $dto->brief,
                    dnaSources: $formula['dna_sources'],
                    overrides: $dto->overrides,
                    printProfile: $dto->printProfile,
                    userId: $dto->userId,
                    ignorePreviousMix: true,
                ));

                $compiled = $this->promptCompiler->compile(
                    promptPayload: $mixResult->promptPayload,
                    briefText: $briefText,
                    aspectRatio: $aspectRatio,
                );

                VisualExplorationVariant::query()->create([
                    'pack_id'              => $pack->id,
                    'slot_code'            => $slotCode,
                    'branch_case_id'       => $branchCaseId,
                    'label'                => $formula['label'],
                    'angle_key'            => $formula['angle'],
                    'visual_style_mix_id'  => $mixResult->mixId,
                    'style_id'             => $mixResult->styleId ?? $formula['style_id'],
                    'dna_sources_json'     => $formula['dna_sources'],
                    'rationale_text'       => $formula['rationale'],
                    'compiled_prompt_text' => $compiled['prompt'],
                    'negative_prompt_text' => $compiled['negative_prompt'],
                    'status'               => VisualExplorationVariantStatus::Planned,
                    'is_selected'          => false,
                    'sort_order'           => $index + 1,
                ]);
            }

            return $pack;
        });

        return $pack->load('variants');
    }

    /**
     * CHỨC NĂNG: Đọc điểm ưu tiên chất liệu và công thức gu cũ cho khách quen;
     *            nếu brief đòi phong cách mới hoặc đọc gu lỗi thì bỏ qua như khách mới.
     *
     * @return array{0: array<int, float>, 1: ?array{style_id: ?int, name: string, dna_sources: array<string, string>}}
     */
    private function resolveCustomerTaste(?int $customerId, string $designType, string $briefText): array
    {
        if ($customerId === null || $customerId <= 0) {
            return [[], null];
        }

        try {
            if ($this->tasteService->briefRequestsFreshStyle($briefText)) {
                return [[], null];
            }

            return [
                $this->tasteService->buildBoostMapForDesignType($customerId, $designType),
                $this->tasteService->historyFormula($customerId, $designType),
            ];
        } catch (Throwable $e) {
            Log::warning('Không thể đọc hồ sơ gu thẩm mỹ khách hàng, tiếp tục lập công thức như khách mới.', [
                'customer_id' => $customerId,
                'design_type' => $designType,
                'error'       => $e->getMessage(),
            ]);

            return [[], null];
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra hợp lệ `caseId`, `briefText` và `aspectRatio`.
     * =====================================================================
     * INPUT : VisualExplorationPackRequestDto $dto.
     * OUTPUT: array{0: string, 1: string, 2: string}.
     * SIDE EFFECT: không.
     * EXCEPTION/TRANSACTION: Ném `InvalidArgumentException` tiếng Việt nếu sai.
     * =====================================================================
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function validateRequest(VisualExplorationPackRequestDto $dto): array
    {
        $caseId = trim($dto->caseId);
        if ($caseId === '' || mb_strlen($caseId, 'UTF-8') > self::CASE_ID_MAX_LENGTH) {
            throw new InvalidArgumentException(
                sprintf('Mã case không được để trống và không được vượt quá %d ký tự.', self::CASE_ID_MAX_LENGTH)
            );
        }

        $briefText = trim($dto->briefText);
        if ($briefText === '') {
            throw new InvalidArgumentException('Mô tả yêu cầu của khách hàng không được để trống.');
        }

        $allowedRatios = MediaMetadataHelper::aspectRatioValues();
        $aspectRatio = trim((string) $dto->aspectRatio);
        if ($aspectRatio === '') {
            $aspectRatio = $this->nearestAspectRatio($dto->printProfile, $allowedRatios);
        }
        if ($aspectRatio === '' || ! in_array($aspectRatio, $allowedRatios, true)) {
            throw new InvalidArgumentException(
                sprintf(
                    'Tỷ lệ khung hình "%s" không hợp lệ. Giá trị được hỗ trợ: %s.',
                    $aspectRatio,
                    implode(', ', $allowedRatios),
                )
            );
        }

        return [$caseId, $briefText, $aspectRatio];
    }

    /**
     * CHỨC NĂNG: Chọn tỷ lệ ảnh gần nhất với khổ in khi người dùng không chỉ định (vd 40x70mm → 9:16).
     * INPUT : array $printProfile (`width_mm`, `height_mm`), list<string> $allowedRatios.
     * OUTPUT: string (`1:1` khi thiếu khổ in). SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $printProfile
     * @param  list<string>  $allowedRatios
     */
    private function nearestAspectRatio(array $printProfile, array $allowedRatios): string
    {
        $width = is_numeric($printProfile['width_mm'] ?? null) ? (float) $printProfile['width_mm'] : 0.0;
        $height = is_numeric($printProfile['height_mm'] ?? null) ? (float) $printProfile['height_mm'] : 0.0;
        if ($width <= 0 || $height <= 0) {
            return '1:1';
        }

        $best = '1:1';
        $bestDistance = INF;
        foreach ($allowedRatios as $ratio) {
            [$w, $h] = array_map('floatval', explode(':', $ratio) + [1 => '0']);
            $distance = $w > 0 && $h > 0 ? abs(log(($width / $height) / ($w / $h))) : INF;
            if ($distance < $bestDistance) {
                [$best, $bestDistance] = [$ratio, $distance];
            }
        }

        return $best;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xác định `design_type` theo thứ tự ưu tiên: DTO → brief suy
     *            luận → Style đầu tiên → mặc định `product_photo`.
     * =====================================================================
     * INPUT : ?string $requestedDesignType, VisualStyleMatchResultDto $matchResult.
     * OUTPUT: string.
     * SIDE EFFECT: không.
     * =====================================================================
     */
    private function resolveDesignType(?string $requestedDesignType, VisualStyleMatchResultDto $matchResult): string
    {
        if ($requestedDesignType !== null && $requestedDesignType !== '') {
            return $requestedDesignType;
        }

        $inferred = $matchResult->parsedBrief['inferred_design_type'] ?? null;
        if (is_string($inferred) && trim($inferred) !== '') {
            return trim($inferred);
        }

        $firstStyleType = $matchResult->candidates[0]['design_type'] ?? null;
        if (is_string($firstStyleType) && trim($firstStyleType) !== '') {
            return trim($firstStyleType);
        }

        return 'product_photo';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trích xuất danh sách `['style_id', 'name']` từ kết quả tìm
     *            Style để truyền cho `VisualExplorationMatrixBuilder`.
     * =====================================================================
     * INPUT : VisualStyleMatchResultDto $matchResult.
     * OUTPUT: list<array{style_id: int, name: string}>.
     * SIDE EFFECT: không.
     * =====================================================================
     *
     * @return list<array{style_id: int, name: string}>
     */
    private function extractStyleCandidates(VisualStyleMatchResultDto $matchResult): array
    {
        $styles = [];
        foreach ($matchResult->candidates as $candidate) {
            if (! is_array($candidate) || ! isset($candidate['style_id']) || ! is_numeric($candidate['style_id'])) {
                continue;
            }
            $styles[] = [
                'style_id' => (int) $candidate['style_id'],
                'name'     => isset($candidate['style_name']) && is_scalar($candidate['style_name'])
                    ? trim((string) $candidate['style_name'])
                    : '',
            ];
        }

        return $styles;
    }
}
