<?php

use Illuminate\Support\Facades\Route;
use Modules\VisualStyle\Http\Controllers\ImageDnaAnalyzeController;
use Modules\VisualStyle\Http\Controllers\VisualColorPaletteController;
use Modules\VisualStyle\Http\Controllers\VisualExplorationController;
use Modules\VisualStyle\Http\Controllers\VisualIngredientController;
use Modules\VisualStyle\Http\Controllers\VisualIngredientDiscoveryController;
use Modules\VisualStyle\Http\Controllers\VisualMatchFeedbackController;
use Modules\VisualStyle\Http\Controllers\VisualPinterestController;
use Modules\VisualStyle\Http\Controllers\VisualReferenceController;
use Modules\VisualStyle\Http\Controllers\VisualReferenceCropImageController;
use Modules\VisualStyle\Http\Controllers\VisualStyleController;
use Modules\VisualStyle\Http\Controllers\VisualStyleDnaLabController;
use Modules\VisualStyle\Http\Controllers\VisualStyleGovernanceController;
use Modules\VisualStyle\Http\Controllers\VisualStylePlaygroundController;
use Modules\VisualStyle\Http\Controllers\VisualStyleV2Controller;

/*
 * =====================================================================
 * CHỨC NĂNG FILE: Route API module VisualStyle — prefix /api/v1/admin/visual-style
 * =====================================================================
 * - POST   /ingredients/palettes/preview  : xem trước bảng màu
 * - POST   /ingredients/palettes/harmonies : gợi ý chín kiểu phối
 * - POST   /ingredients/palettes          : lưu bảng màu
 * - PUT    /ingredients/{reference}/palette : sửa bảng màu
 * - POST   /styles/color-intent/read      : đọc màu từ câu của khách
 * - GET    /styles/options                : cấu hình DNA, vai trò và danh mục màu
 * - POST   /styles/analyze                : giải mã DNA từ ảnh tham chiếu (202 + job)
 * - GET    /styles/analyses/{taskRun}     : poll trạng thái giải mã DNA ảnh
 * - POST   /styles/{visual_style}/dna-lab : chạy Phòng thử DNA qua Agent (202 + job)
 * - GET    /styles/dna-lab/{taskRun}      : poll trạng thái & ảnh Phòng thử DNA
 * - GET/POST/PUT/DELETE /styles           : CRUD hồ sơ Visual Style
 * - GET    /api/v1/visual-style/reference-crops/{reference}/{revision}
 *                                         : ảnh JPEG vùng đã cắt ký tạm thời (signed, không cần đăng nhập) cho Google Lens
 *
 * CÁC HÀM/METHOD TRONG FILE: Không có, chỉ đăng ký route.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Đường dẫn và phương thức HTTP.
 * - OUTPUT: Controller xử lý kèm middleware của từng route.
 * Route tĩnh (options/analyze/analyses/dna-lab/{taskRun}) khai báo TRƯỚC
 * apiResource để tránh bị parameter `{visual_style}` nuốt.
 * =====================================================================
 */

Route::middleware(['auth:sanctum'])->prefix('v1/admin/visual-style')->name('visual-style.')->group(function () {
    // Static routes trước resource (tránh {visual_style} nuốt).
    Route::get('styles/options', [VisualStyleController::class, 'options'])
        ->middleware('permission:visual.style.view')
        ->name('styles.options');

    Route::post('styles/analyze', [ImageDnaAnalyzeController::class, 'store'])
        ->middleware('permission:visual.style.create')
        ->name('styles.analyze');

    Route::get('styles/analyses/{taskRun}', [ImageDnaAnalyzeController::class, 'show'])
        ->middleware('permission:visual.style.view')
        ->name('styles.analyses.show');

    Route::get('styles/dna-lab/{taskRun}', [VisualStyleDnaLabController::class, 'show'])
        ->middleware('permission:visual.style.view')
        ->name('styles.dna-lab.show');

    // Visual Style V2 Phase 2 — Playground Tìm Style 3 kiểu & Phối trộn DNA 3 lớp (0 tốn tiền sinh ảnh).
    Route::post('styles/match', [VisualStylePlaygroundController::class, 'match'])
        ->middleware('permission:visual.style.view')
        ->name('styles.match');

    Route::post('styles/color-intent/read', [VisualStylePlaygroundController::class, 'readColorIntent'])
        ->middleware(['permission:visual.style.view', 'throttle:30,1'])
        ->name('styles.color-intent.read');

    Route::post('styles/mix/resolve', [VisualStylePlaygroundController::class, 'resolveMix'])
        ->middleware('permission:visual.style.view')
        ->name('styles.mix.resolve');

    Route::get('styles/mixes/{caseId}', [VisualStylePlaygroundController::class, 'listMixes'])
        ->middleware('permission:visual.style.view')
        ->name('styles.mixes.index');

    Route::post('styles/mixes/{mix}/lock', [VisualStylePlaygroundController::class, 'lockMix'])
        ->middleware('permission:visual.style.create')
        ->name('styles.mixes.lock');

    // Visual Style V2 — Phối đa phương án (Exploration Pack) & Hồ sơ gu khách hàng.
    Route::get('explorations', [VisualExplorationController::class, 'index'])
        ->middleware('permission:visual.style.view')
        ->name('explorations.index');

    Route::post('explorations/plan', [VisualExplorationController::class, 'store'])
        ->middleware('permission:visual.style.view')
        ->name('explorations.plan');

    Route::get('explorations/{pack}', [VisualExplorationController::class, 'show'])
        ->whereNumber('pack')
        ->middleware('permission:visual.style.view')
        ->name('explorations.show');

    Route::post('explorations/{pack}/generate', [VisualExplorationController::class, 'generate'])
        ->whereNumber('pack')
        ->middleware('permission:visual.style.create')
        ->name('explorations.generate');

    Route::post('explorations/{pack}/select', [VisualExplorationController::class, 'select'])
        ->whereNumber('pack')
        ->middleware('permission:visual.style.create')
        ->name('explorations.select');

    Route::get('customers/{customerId}/taste-profile', [VisualExplorationController::class, 'tasteProfile'])
        ->whereNumber('customerId')
        ->middleware('permission:visual.style.view')
        ->name('customers.taste-profile');

    // Visual Style V2 Phase 3 — Vòng phản hồi vận hành (`visual_matches`) & thống kê KPI.
    Route::get('visual-matches/metrics', [VisualMatchFeedbackController::class, 'metrics'])
        ->middleware('permission:visual.style.view')
        ->name('visual-matches.metrics');
    Route::get('visual-matches', [VisualMatchFeedbackController::class, 'index'])
        ->middleware('permission:visual.style.view')
        ->name('visual-matches.index');
    Route::post('visual-matches/{visualMatch}/feedback', [VisualMatchFeedbackController::class, 'storeFeedback'])
        ->whereNumber('visualMatch')
        ->middleware('permission:visual.style.create')
        ->name('visual-matches.feedback');

    // Visual Style V2 Phase 3 (Task 3.4) — Công tắc Tự chọn theo Agent & Đề xuất Biến thể mới.
    Route::get('agent-policies', [VisualStyleGovernanceController::class, 'listPolicies'])
        ->middleware('permission:visual.style.view')
        ->name('agent-policies.index');
    Route::put('agent-policies/{agentCode}', [VisualStyleGovernanceController::class, 'upsertPolicy'])
        ->where('agentCode', '[A-Za-z0-9._\-]+')
        ->middleware('permission:visual.style.manage')
        ->name('agent-policies.upsert');
    Route::get('variant-proposals', [VisualStyleGovernanceController::class, 'listProposals'])
        ->middleware('permission:visual.style.view')
        ->name('variant-proposals.index');
    Route::post('variant-proposals/scan', [VisualStyleGovernanceController::class, 'scanProposals'])
        ->middleware('permission:visual.style.manage')
        ->name('variant-proposals.scan');
    Route::post('variant-proposals/{proposal}/approve', [VisualStyleGovernanceController::class, 'approveProposal'])
        ->whereNumber('proposal')
        ->middleware('permission:visual.style.manage')
        ->name('variant-proposals.approve');
    Route::post('variant-proposals/{proposal}/reject', [VisualStyleGovernanceController::class, 'rejectProposal'])
        ->whereNumber('proposal')
        ->middleware('permission:visual.style.manage')
        ->name('variant-proposals.reject');

    Route::post('styles/{visual_style}/dna-lab', [VisualStyleDnaLabController::class, 'store'])
        ->middleware('permission:visual.style.create')
        ->name('styles.dna-lab.store');

    // Visual Style V2 — Quản lý Ảnh tham chiếu độc lập (multi-reference, crop, duplicates, analyze V2).
    Route::get('visual-references', [VisualReferenceController::class, 'index'])
        ->middleware('permission:visual.style.view')
        ->name('visual-references.index');
    Route::post('visual-references', [VisualReferenceController::class, 'store'])
        ->middleware('permission:visual.style.create')
        ->name('visual-references.store');
    Route::patch('visual-references/{reference}/crop', [VisualReferenceController::class, 'updateCrop'])
        ->middleware('permission:visual.style.create')
        ->name('visual-references.crop');
    Route::get('visual-references/{reference}/duplicates', [VisualReferenceController::class, 'duplicates'])
        ->middleware('permission:visual.style.view')
        ->name('visual-references.duplicates');
    Route::post('visual-references/{reference}/analyze', [VisualReferenceController::class, 'analyze'])
        ->middleware('permission:visual.style.create')
        ->name('visual-references.analyze');
    Route::patch('visual-references/{reference}/permissions', [VisualReferenceController::class, 'updatePermissions'])
        ->middleware('permission:visual.style.manage')
        ->name('visual-references.permissions');
    Route::post('visual-references/{reference}/revoke', [VisualReferenceController::class, 'revoke'])
        ->middleware('permission:visual.style.manage')
        ->name('visual-references.revoke');

    // Visual Style V2 — Liên kết ảnh, khóa trường/preset, tổng hợp DNA nháp, phát hành & rollback.
    Route::get('styles/{visual_style}/references', [VisualStyleV2Controller::class, 'listReferences'])
        ->middleware('permission:visual.style.view')
        ->name('styles.references.index');
    Route::post('styles/{visual_style}/references', [VisualStyleV2Controller::class, 'attachReference'])
        ->middleware('permission:visual.style.create')
        ->name('styles.references.attach');
    Route::delete('styles/{visual_style}/references/{reference}', [VisualStyleV2Controller::class, 'detachReference'])
        ->middleware('permission:visual.style.create')
        ->name('styles.references.detach');
    Route::patch('styles/{visual_style}/locks', [VisualStyleV2Controller::class, 'updateLocksAndPreset'])
        ->middleware('permission:visual.style.create')
        ->name('styles.locks.update');
    Route::post('styles/{visual_style}/aggregate', [VisualStyleV2Controller::class, 'aggregate'])
        ->middleware('permission:visual.style.create')
        ->name('styles.aggregate');
    Route::post('styles/{visual_style}/publish', [VisualStyleV2Controller::class, 'publish'])
        ->middleware('permission:visual.style.manage')
        ->name('styles.publish');
    Route::get('styles/{visual_style}/versions', [VisualStyleV2Controller::class, 'listVersions'])
        ->middleware('permission:visual.style.view')
        ->name('styles.versions.index');
    Route::post('styles/{visual_style}/rollback/{version}', [VisualStyleV2Controller::class, 'rollback'])
        ->whereNumber('version')
        ->middleware('permission:visual.style.manage')
        ->name('styles.rollback');

    // PLAN-VISUAL-STYLE-INGREDIENTS — Kho Chất liệu Thiết kế 6 Ngăn, Nạp mẫu khách chốt & Tìm kiếm/Lens.
    Route::get('ingredients', [VisualIngredientController::class, 'index'])
        ->middleware('permission:visual.style.view')
        ->name('ingredients.index');
    Route::post('ingredients/batch', [VisualIngredientController::class, 'storeBatch'])
        ->middleware('permission:visual.style.create')
        ->name('ingredients.batch');
    Route::post('ingredients/approved-order', [VisualIngredientController::class, 'ingestApprovedOrder'])
        ->middleware('permission:visual.style.create')
        ->name('ingredients.approved-order');
    Route::post('ingredients/batch-analyze', [VisualIngredientController::class, 'batchAnalyze'])
        ->middleware('permission:visual.style.create')
        ->name('ingredients.batch-analyze');
    Route::post('ingredients/discover/search', [VisualIngredientDiscoveryController::class, 'searchTopic'])
        ->middleware('permission:visual.style.view')
        ->name('ingredients.discover.search');
    Route::post('ingredients/discover/similar', [VisualIngredientDiscoveryController::class, 'searchSimilar'])
        ->middleware('permission:visual.style.view')
        ->name('ingredients.discover.similar');
    Route::post('ingredients/discover/import', [VisualIngredientDiscoveryController::class, 'importSelected'])
        ->middleware('permission:visual.style.create')
        ->name('ingredients.discover.import');
    Route::post('ingredients/palettes/preview', [VisualColorPaletteController::class, 'preview'])
        ->middleware('permission:visual.style.create')
        ->name('ingredients.palettes.preview');
    Route::post('ingredients/palettes/harmonies', [VisualColorPaletteController::class, 'harmonies'])
        ->middleware(['permission:visual.style.create', 'throttle:60,1'])
        ->name('ingredients.palettes.harmonies');
    Route::post('ingredients/palettes', [VisualColorPaletteController::class, 'store'])
        ->middleware('permission:visual.style.create')
        ->name('ingredients.palettes.store');
    Route::put('ingredients/{reference}/palette', [VisualColorPaletteController::class, 'update'])
        ->whereNumber('reference')
        ->middleware('permission:visual.style.create')
        ->name('ingredients.palettes.update');
    Route::patch('ingredients/{reference}', [VisualIngredientController::class, 'update'])
        ->whereNumber('reference')
        ->middleware('permission:visual.style.create')
        ->name('ingredients.update');
    Route::post('ingredients/{reference}/draft-style', [VisualIngredientController::class, 'createDraftStyle'])
        ->whereNumber('reference')
        ->middleware('permission:visual.style.create')
        ->name('ingredients.draft-style');

    // PLAN-VISUAL-STYLE-INGREDIENTS — Kết nối Pinterest API v5 OAuth2 & Đồng bộ Board cá nhân.
    Route::get('pinterest/status', [VisualPinterestController::class, 'status'])
        ->middleware('permission:visual.style.view|settings.pinterest.view')
        ->name('pinterest.status');
    Route::post('pinterest/test', [VisualPinterestController::class, 'testConnection'])
        ->middleware('permission:visual.style.manage|settings.pinterest.manage')
        ->name('pinterest.test');
    Route::get('pinterest/authorize-url', [VisualPinterestController::class, 'authorizeUrl'])
        ->middleware('permission:visual.style.manage|settings.pinterest.manage')
        ->name('pinterest.authorize-url');
    Route::post('pinterest/disconnect', [VisualPinterestController::class, 'disconnect'])
        ->middleware('permission:visual.style.manage|settings.pinterest.manage')
        ->name('pinterest.disconnect');
    Route::get('pinterest/boards', [VisualPinterestController::class, 'boards'])
        ->middleware('permission:visual.style.view|settings.pinterest.view')
        ->name('pinterest.boards.index');
    Route::post('pinterest/boards/refresh', [VisualPinterestController::class, 'refreshBoards'])
        ->middleware('permission:visual.style.create|settings.pinterest.manage')
        ->name('pinterest.boards.refresh');
    Route::patch('pinterest/boards/{board}', [VisualPinterestController::class, 'updateBoard'])
        ->whereNumber('board')
        ->middleware('permission:visual.style.create')
        ->name('pinterest.boards.update');
    Route::get('pinterest/boards/{board}/pins', [VisualPinterestController::class, 'boardPins'])
        ->whereNumber('board')
        ->middleware('permission:visual.style.view')
        ->name('pinterest.boards.pins');
    Route::post('pinterest/boards/{board}/sync', [VisualPinterestController::class, 'syncBoard'])
        ->whereNumber('board')
        ->middleware('permission:visual.style.create')
        ->name('pinterest.boards.sync');

    Route::apiResource('styles', VisualStyleController::class)
        ->parameters(['styles' => 'visual_style'])
        ->middlewareFor('index', 'permission:visual.style.view')
        ->middlewareFor('show', 'permission:visual.style.view')
        ->middlewareFor('store', 'permission:visual.style.create')
        ->middlewareFor('update', 'permission:visual.style.create')
        ->middlewareFor('destroy', 'permission:visual.style.manage');
});

// Callback OAuth2 Pinterest v5 (trình duyệt redirect trực tiếp từ pinterest.com, xác thực qua one-time signed state).
Route::get('v1/admin/visual-style/pinterest/callback', [VisualPinterestController::class, 'callback'])
    ->name('visual-style.pinterest.callback');

// Ảnh JPEG vùng đã cắt phục vụ Google Lens (Serper /lens) truy cập từ ngoài nên không yêu cầu đăng nhập;
// được bảo vệ bằng URL ký tạm 15 phút (`signed:relative`), giới hạn tốc độ (`throttle:60,1`), khớp `revision` và trạng thái chưa thu hồi.
Route::get('v1/visual-style/reference-crops/{reference}/{revision}', [VisualReferenceCropImageController::class, 'show'])
    ->whereNumber('reference')
    ->whereNumber('revision')
    ->middleware(['signed:relative', 'throttle:60,1'])
    ->name('visual-style.reference-crops.show');
