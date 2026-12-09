<?php

namespace Modules\Media\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use InvalidArgumentException;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Media\Contracts\MediaUsageServiceContract;
use Modules\Media\Http\Requests\MediaUsageAttachRequest;
use Modules\Media\Http\Requests\MediaUsageDetachRequest;
use Modules\Media\Http\Requests\MediaUsageIndexRequest;
use Modules\Media\Http\Resources\MediaAssetUsageResource;
use Modules\Media\Models\MediaAssetUsage;
use Modules\Media\Registries\MediaSlotRegistry;
use Modules\Media\Traits\HasMediaSlots;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller API quản lý slot và liên kết polymorphic media usages.
 * =====================================================================
 * Endpoint:
 * - GET    /api/v1/admin/media/slots   metadata các slot đã đăng ký
 * - GET    /api/v1/admin/media/usages  list usages của 1 model + slot
 * - POST   /api/v1/admin/media/usages  attach/replace/sync media vào model theo slot
 * - DELETE /api/v1/admin/media/usages  detach media khỏi slot của model
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - slots()        : Trả metadata MediaSlotRegistry (kind, maxItems, visibility).
 * - usages()       : Trả danh sách usages theo sort_order của model đích + slot.
 * - attach()       : Gán/thay thế/đồng bộ danh sách media_asset_ids vào slot.
 * - detach()       : Gỡ từng media_asset_id hoặc gỡ toàn bộ slot.
 * - resolveModel() : Nạp model đích an toàn (bắt buộc sử dụng trait HasMediaSlots).
 * =====================================================================
 */
class MediaUsageController extends Controller
{
    public function __construct(
        private readonly MediaUsageServiceContract $usageService,
        private readonly MediaSlotRegistry $slots,
    ) {}

    /**
     * =====================================================================
     * GET /api/v1/admin/media/slots
     * =====================================================================
     * Metadata các slot đã đăng ký — dùng cho UI biết kind/maxItems/visibility.
     * INPUT: không.
     * OUTPUT: BaseResponse::success MediaSlotRegistry::describe().
     * =====================================================================
     */
    public function slots()
    {
        return BaseResponse::success($this->slots->describe());
    }

    /**
     * =====================================================================
     * GET /api/v1/admin/media/usages
     * =====================================================================
     * List usages của 1 model+slot (theo sort_order).
     * INPUT: MediaUsageIndexRequest (linkable_type, linkable_id, slot).
     * OUTPUT: BaseResponse::success MediaAssetUsageResource[].
     * SIDE EFFECT: SELECT model đích & bảng media_asset_usages.
     * =====================================================================
     */
    public function usages(MediaUsageIndexRequest $request)
    {
        $validated = $request->validated();

        $model = $this->resolveModel($validated['linkable_type'], (int) $validated['linkable_id']);
        if (! $model) {
            return BaseResponse::error('Model đích không tồn tại.', 404);
        }

        // Dùng morphClass từ model thay vì input linkable_type thô — tránh
        // lệch kiểu (alias 'post' vs FQCN) giữa lúc ghi và lúc đọc.
        $usages = MediaAssetUsage::query()
            ->with('mediaAsset')
            ->where('linkable_type', $model->getMorphClass())
            ->where('linkable_id', $model->getKey())
            ->where('slot', $validated['slot'])
            ->orderBy('sort_order')
            ->get();

        return BaseResponse::success(MediaAssetUsageResource::collection($usages));
    }

    /**
     * =====================================================================
     * POST /api/v1/admin/media/usages
     * =====================================================================
     * Gán/sync media vào model theo slot.
     * INPUT: MediaUsageAttachRequest (linkable_type/linkable_id/slot/media_asset_ids[]/mode).
     * OUTPUT: BaseResponse::success MediaAssetUsageResource[] hoặc 404/422.
     * SIDE EFFECT: Ghi/cập nhật bản ghi media_asset_usages qua MediaUsageServiceContract.
     * =====================================================================
     */
    public function attach(MediaUsageAttachRequest $request)
    {
        $data = $request->validated();
        $model = $this->resolveModel($data['linkable_type'], (int) $data['linkable_id']);
        if (! $model) {
            return BaseResponse::error('Model đích không tồn tại.', 404);
        }

        $mode = $data['mode'] ?? 'attach';
        $ids = array_map('intval', $data['media_asset_ids']);

        try {
            $usages = match ($mode) {
                'sync' => $this->usageService->sync($model, $ids, $data['slot']),
                'replace' => $this->usageService->attachMany($model, $ids, $data['slot'], true),
                default => $this->usageService->attachMany($model, $ids, $data['slot'], false),
            };
        } catch (InvalidArgumentException $e) {
            return BaseResponse::error($e->getMessage(), 422);
        }

        // Eager load mediaAsset cho từng usage (Support Collection -> Eloquent Collection).
        $eloquent = new EloquentCollection($usages->all());
        $eloquent->load('mediaAsset');

        return BaseResponse::success(
            MediaAssetUsageResource::collection($eloquent),
            'Đã gán media vào slot ' . $data['slot'],
        );
    }

    /**
     * =====================================================================
     * DELETE /api/v1/admin/media/usages
     * =====================================================================
     * Gỡ media khỏi slot của model.
     * INPUT: MediaUsageDetachRequest (linkable_type/linkable_id/slot/detach_all/media_asset_ids[]).
     * OUTPUT: BaseResponse::success { detached: int } hoặc 404.
     * SIDE EFFECT: Xóa bản ghi media_asset_usages qua MediaUsageServiceContract.
     * =====================================================================
     */
    public function detach(MediaUsageDetachRequest $request)
    {
        $data = $request->validated();
        $model = $this->resolveModel($data['linkable_type'], (int) $data['linkable_id']);
        if (! $model) {
            return BaseResponse::error('Model đích không tồn tại.', 404);
        }

        $detached = 0;
        if (! empty($data['detach_all'])) {
            $detached = $this->usageService->detachAll($model, $data['slot']);
        } else {
            foreach ($data['media_asset_ids'] ?? [] as $id) {
                if ($this->usageService->detach($model, (int) $id, $data['slot'])) {
                    $detached++;
                }
            }
        }

        return BaseResponse::success(
            ['detached' => $detached],
            'Đã gỡ ' . $detached . ' media khỏi slot ' . $data['slot'],
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nạp model đích từ morph_type alias/FQCN + id.
     * =====================================================================
     * Bảo mật: CHỈ chấp nhận model có trait `HasMediaSlots` (hợp đồng gán
     * media theo slot). Model tùy ý (User/OAuthClientApp/Role...) kế thừa
     * Eloquent nhưng không dùng trait sẽ trả null -> controller trả 404.
     *
     * INPUT: string $type (alias morphMap hoặc FQCN), int $id.
     * OUTPUT: ?Model — null khi class không tồn tại / không phải Model /
     *         không dùng HasMediaSlots / không tìm thấy bản ghi.
     * SIDE EFFECT: SELECT model đích.
     * =====================================================================
     */
    private function resolveModel(string $type, int $id): ?Model
    {
        // Ưu tiên morphMap alias; fallback FQCN.
        $class = Relation::getMorphedModel($type) ?? $type;

        if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            return null;
        }

        // Chỉ cho phép model đã khai báo trait HasMediaSlots —
        // chặn gán media vào model tùy ý (User, Role, OAuthClientApp...).
        if (! in_array(HasMediaSlots::class, class_uses_recursive($class), true)) {
            return null;
        }

        return $class::find($id);
    }
}
