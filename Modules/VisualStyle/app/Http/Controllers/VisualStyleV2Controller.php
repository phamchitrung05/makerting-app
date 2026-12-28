<?php

namespace Modules\VisualStyle\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Http\Resources\VisualReferenceResource;
use Modules\VisualStyle\Http\Resources\VisualStyleResource;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Services\VisualReferenceService;
use Modules\VisualStyle\Services\VisualStyleAggregationService;
use Modules\VisualStyle\Services\VisualStyleVersionService;
use Symfony\Component\HttpFoundation\Response;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller quản trị đa ảnh tham chiếu, khóa trường,
 * tổng hợp DNA nháp (Diff), phát hành phiên bản & Rollback cho Visual
 * Style V2 (Task 1.5).
 * =====================================================================
 */
class VisualStyleV2Controller extends Controller
{
    public function __construct(
        private readonly VisualReferenceService $referenceService,
        private readonly VisualStyleAggregationService $aggregator,
        private readonly VisualStyleVersionService $versions,
    ) {}

    public function listReferences(Request $request, VisualStyle $visualStyle): JsonResponse
    {
        $links = $visualStyle->styleReferences()
            ->with(['reference.mediaAsset', 'reference.latestAnalysis'])
            ->get();

        $items = $links->map(static function ($link) use ($request): array {
            $ref = $link->reference;

            return [
                'id'                  => (int) $link->id,
                'visual_reference_id' => (int) $link->visual_reference_id,
                'role'                => (string) $link->role,
                'allowed_traits'      => is_array($link->allowed_traits_json) ? array_values($link->allowed_traits_json) : [],
                'is_negative_example' => (bool) $link->is_negative_example,
                'review_state'        => (string) $link->review_state,
                'sort_order'          => (int) $link->sort_order,
                'note'                => $link->note,
                'reference'           => $ref ? (new VisualReferenceResource($ref))->resolve($request) : null,
            ];
        })->values()->all();

        return BaseResponse::success(['items' => $items]);
    }

    public function attachReference(Request $request, VisualStyle $visualStyle): JsonResponse
    {
        $validated = $request->validate([
            'visual_reference_id' => ['required', 'integer', 'exists:visual_references,id'],
            'role'                => ['nullable', 'string', 'in:' . implode(',', VisualReferenceRole::values())],
            'allowed_traits'      => ['nullable', 'array'],
            'allowed_traits.*'    => ['string'],
            'is_negative_example' => ['nullable', 'boolean'],
            'review_state'        => ['nullable', 'string', 'in:pending,approved,rejected'],
            'sort_order'          => ['nullable', 'integer', 'min:0'],
            'note'                => ['nullable', 'string', 'max:1000'],
        ]);

        $reference = VisualReference::query()->findOrFail((int) $validated['visual_reference_id']);
        $userId = $request->user()?->id ? (int) $request->user()->id : null;

        try {
            $link = $this->referenceService->attachToStyle($visualStyle, $reference, $validated, $userId);
        } catch (InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return BaseResponse::success([
            'id'                  => (int) $link->id,
            'visual_style_id'     => (int) $link->visual_style_id,
            'visual_reference_id' => (int) $link->visual_reference_id,
            'role'                => (string) $link->role,
            'allowed_traits'      => $link->allowed_traits_json ?? [],
            'is_negative_example' => (bool) $link->is_negative_example,
            'review_state'        => (string) $link->review_state,
        ], 'Đã gắn ảnh tham chiếu vào Visual Style.');
    }

    public function detachReference(VisualStyle $visualStyle, VisualReference $reference): JsonResponse
    {
        $this->referenceService->detachFromStyle($visualStyle, $reference);

        return BaseResponse::success(['detached' => true], 'Đã gỡ ảnh tham chiếu khỏi Visual Style (ảnh gốc vẫn được giữ lại).');
    }

    public function updateLocksAndPreset(Request $request, VisualStyle $visualStyle): JsonResponse
    {
        $validated = $request->validate([
            'design_type'      => ['sometimes', 'string', 'in:' . implode(',', VisualDesignType::values())],
            'field_locks_json' => ['sometimes', 'array'],
        ]);

        $patch = [];
        if (array_key_exists('design_type', $validated)) {
            $patch['design_type'] = $validated['design_type'];
        }
        if (array_key_exists('field_locks_json', $validated)) {
            $patch['field_locks_json'] = $validated['field_locks_json'];
        }
        if ($patch !== []) {
            $visualStyle->forceFill($patch)->save();
        }

        return BaseResponse::success(
            (new VisualStyleResource($visualStyle->fresh(['referenceMedia', 'categories', 'tags', 'shots'])))->resolve($request),
            'Đã cập nhật preset & khóa trường DNA.',
        );
    }

    public function aggregate(VisualStyle $visualStyle): JsonResponse
    {
        $result = $this->aggregator->aggregateToDraft($visualStyle);

        return BaseResponse::success($result, 'Đã tổng hợp bản nháp 8 DNA và tạo bảng diff thay đổi.');
    }

    public function publish(Request $request, VisualStyle $visualStyle): JsonResponse
    {
        $validated = $request->validate([
            'change_note' => ['nullable', 'string', 'max:1000'],
            'dna_json'    => ['nullable', 'array'],
        ]);

        $userId = $request->user()?->id ? (int) $request->user()->id : null;

        try {
            $version = $this->versions->publishDraft(
                style: $visualStyle,
                changeNote: $validated['change_note'] ?? null,
                userId: $userId,
                dnaOverride: $validated['dna_json'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return BaseResponse::success([
            'version' => [
                'id'             => (int) $version->id,
                'version_number' => (int) $version->version_number,
                'schema_version' => (string) $version->schema_version,
                'design_type'    => (string) $version->design_type,
                'status'         => (string) $version->status,
                'change_note'    => $version->change_note,
                'published_at'   => $version->published_at?->toIso8601String(),
            ],
            'style' => (new VisualStyleResource($visualStyle->fresh(['referenceMedia', 'categories', 'tags', 'shots'])))->resolve($request),
        ], "Đã phát hành phiên bản v{$version->version_number}.");
    }

    public function listVersions(VisualStyle $visualStyle): JsonResponse
    {
        $versions = $this->versions->listVersions($visualStyle)->map(static fn ($v): array => [
            'id'                        => (int) $v->id,
            'version_number'            => (int) $v->version_number,
            'schema_version'            => (string) $v->schema_version,
            'design_type'               => (string) $v->design_type,
            'dna_json'                  => $v->dna_json,
            'subject_rules_json'        => $v->subject_rules_json,
            'field_locks_json'          => $v->field_locks_json,
            'source_reference_ids_json' => $v->source_reference_ids_json ?? [],
            'status'                    => (string) $v->status,
            'change_note'               => $v->change_note,
            'published_by'              => $v->published_by,
            'published_at'              => $v->published_at?->toIso8601String(),
            'created_at'                => $v->created_at?->toIso8601String(),
        ])->values()->all();

        return BaseResponse::success([
            'active_version_number' => (int) ($visualStyle->active_version_number ?: $visualStyle->version ?: 1),
            'items'                 => $versions,
        ]);
    }

    public function rollback(Request $request, VisualStyle $visualStyle, int $version): JsonResponse
    {
        $userId = $request->user()?->id ? (int) $request->user()->id : null;
        $note = $request->input('change_note');

        try {
            $restored = $this->versions->rollbackToVersion($visualStyle, $version, $userId, is_string($note) ? $note : null);
        } catch (InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return BaseResponse::success([
            'version' => [
                'id'             => (int) $restored->id,
                'version_number' => (int) $restored->version_number,
                'change_note'    => $restored->change_note,
                'published_at'   => $restored->published_at?->toIso8601String(),
            ],
            'style' => (new VisualStyleResource($visualStyle->fresh(['referenceMedia', 'categories', 'tags', 'shots'])))->resolve($request),
        ], "Đã khôi phục Visual Style về phiên bản v{$version} (ghi nhận v{$restored->version_number}).");
    }
}
