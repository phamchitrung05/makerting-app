<?php

namespace Modules\VisualStyle\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Http\Requests\ImportVisualIngredientRequest;
use Modules\VisualStyle\Http\Requests\SearchSimilarVisualIngredientRequest;
use Modules\VisualStyle\Http\Requests\SearchVisualIngredientTopicRequest;
use Modules\VisualStyle\Http\Resources\VisualReferenceResource;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\Ingredients\VisualIngredientDiscoveryService;
use Symfony\Component\HttpFoundation\Response;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller tìm chất liệu trên web, tìm ảnh tương tự và
 * lưu ảnh đã chọn vào kho (`/ingredients/discover/*`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - searchTopic(), searchSimilar(), importSelected().
 * =====================================================================
 */
class VisualIngredientDiscoveryController extends Controller
{
    /** CHỨC NĂNG: Nhận các dịch vụ phụ thuộc qua DI. */
    public function __construct(
        private readonly VisualIngredientDiscoveryService $discovery,
    ) {}

    /** CHỨC NĂNG: Tìm chất liệu trên web theo chủ đề. */
    public function searchTopic(SearchVisualIngredientTopicRequest $request): JsonResponse
    {
        $validated = $request->validated();

        try {
            $res = $this->discovery->searchByTopic(
                query: $validated['query'],
                ingredientCategory: $validated['ingredient_category'] ?? VisualIngredientCategory::DecorationMotif->value,
                siteFilter: array_key_exists('site_filter', $validated) ? $validated['site_filter'] : 'pinterest.com',
                limit: (int) ($validated['limit'] ?? 24),
                userId: $request->user()?->id ? (int) $request->user()->id : null,
                extraExcludeTerms: $validated['exclude_terms'] ?? [],
                page: (int) ($validated['page'] ?? 1),
            );
        } catch (AiGatewayException|InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return BaseResponse::success($res);
    }

    /** CHỨC NĂNG: Tìm ảnh tương tự từ 1 chất liệu có sẵn hoặc 1 URL ảnh. */
    public function searchSimilar(SearchSimilarVisualIngredientRequest $request): JsonResponse
    {
        $validated = $request->validated();

        if (empty($validated['visual_reference_id']) && empty($validated['image_url'])) {
            return BaseResponse::error('Cần truyền visual_reference_id hoặc image_url để tìm ảnh tương tự.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $userId = $request->user()?->id ? (int) $request->user()->id : null;
        $limit = (int) ($validated['limit'] ?? 24);

        try {
            if (! empty($validated['visual_reference_id'])) {
                $ref = VisualReference::query()->findOrFail((int) $validated['visual_reference_id']);
                $res = $this->discovery->findSimilarFromReference($ref, $validated['query_hint'] ?? null, $limit, $userId);
            } else {
                $res = $this->discovery->findSimilarByImageUrl(
                    imageUrl: (string) $validated['image_url'],
                    queryHint: $validated['query_hint'] ?? null,
                    ingredientCategory: $validated['ingredient_category'] ?? VisualIngredientCategory::DecorationMotif->value,
                    limit: $limit,
                    userId: $userId,
                );
            }
        } catch (AiGatewayException|InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return BaseResponse::success($res);
    }

    /** CHỨC NĂNG: Tải và lưu các ảnh đã chọn vào kho (0đ LLM). */
    public function importSelected(ImportVisualIngredientRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $userId = $request->user()?->id ? (int) $request->user()->id : null;
        $summary = $this->discovery->importSelectedImages($validated['items'], $validated['ingredient_category'], $userId);

        return BaseResponse::created([
            'imported_count'          => $summary['imported_count'],
            'skipped_duplicate_count' => $summary['skipped_duplicate_count'],
            'failed_count'            => $summary['failed_count'],
            'imported'                => VisualReferenceResource::collection($summary['imported'])->resolve($request),
            'skipped'                 => $summary['skipped'],
            'failed'                  => $summary['failed'],
        ], "Đã lưu {$summary['imported_count']} chất liệu vào kho (0đ LLM).");
    }
}
