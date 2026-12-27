<?php

use Illuminate\Support\Facades\Route;
use Modules\OmniInbox\Http\Controllers\AiAssistController;
use Modules\OmniInbox\Http\Controllers\ChannelOAuthController;
use Modules\OmniInbox\Http\Controllers\ChannelQrSessionController;
use Modules\OmniInbox\Http\Controllers\ConversationChecklistController;
use Modules\OmniInbox\Http\Controllers\ConversationController;
use Modules\OmniInbox\Http\Controllers\ConversationCustomerController;
use Modules\OmniInbox\Http\Controllers\ConversationMediaController;
use Modules\OmniInbox\Http\Controllers\ConversationMessageController;
use Modules\OmniInbox\Http\Controllers\InboxChannelController;
use Modules\OmniInbox\Http\Controllers\InboxOptionsController;
use Modules\OmniInbox\Http\Controllers\QaExampleController;
use Modules\OmniInbox\Http\Controllers\WebhookController;

/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo toàn bộ Route API của module OmniInbox
 * (Webhooks công khai và Admin API Live Chat / Kênh kết nối / AI Nháp).
 * =====================================================================
 *
 * 1. Public Webhooks (`/api/v1/webhooks/omni-inbox`):
 *    - GET  /{platform}/{channelCode}      -> WebhookController::verify
 *    - POST /{platform}/{channelCode}      -> WebhookController::receive
 *    - GET|POST /zalo_oa/{channelCode}/test -> WebhookController::zaloTestPing (ép trả 200 để test kết nối Zalo)
 *
 * 2. Public OAuth Callback (`/api/v1/admin/omni-inbox/channels/oauth/{platform}/callback`):
 *    - GET -> InboxChannelController::oauthCallback (xác thực qua `state` Cache PKCE).
 *
 * 3. Admin API (`/api/v1/admin/omni-inbox`, middleware `auth:sanctum`):
 *    - GET    /options
 *    - CRUD   /channels + POST /channels/{channel}/test, /oauth/redirect, /refresh-token
 *    - GET    /conversations, GET /conversations/{id}, PATCH /conversations/{id}
 *    - POST   /conversations/{id}/messages, POST .../messages/{message}/retry
 *    - POST/DELETE /conversations/{id}/ai-draft/{generate,approve,}
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : HTTP requests tới Webhook và Admin API OmniInbox.
 * - OUTPUT: Ánh xạ endpoint vào các Controller tương ứng.
 * =====================================================================
 */

Route::prefix('v1/webhooks/omni-inbox')->name('omni-inbox.webhooks.')->group(function () {
    Route::match(['get', 'post'], 'zalo_oa/{channelCode}/test', [WebhookController::class, 'zaloTestPing'])
        ->name('zalo_oa.test');
    Route::get('{platform}/{channelCode}', [WebhookController::class, 'verify'])->name('verify');
    Route::post('{platform}/{channelCode}', [WebhookController::class, 'receive'])->name('receive');
});

Route::get('v1/admin/omni-inbox/channels/oauth/{platform}/callback', [ChannelOAuthController::class, 'oauthCallback'])
    ->name('omni-inbox.channels.oauth.callback');

Route::middleware(['auth:sanctum'])->prefix('v1/admin/omni-inbox')->name('omni-inbox.')->group(function () {
    Route::get('options', [InboxOptionsController::class, 'index'])->name('options');

    Route::post('channels/{channel}/test', [InboxChannelController::class, 'testConnection'])
        ->name('channels.test');
    Route::post('channels/{channel}/oauth/redirect', [ChannelOAuthController::class, 'oauthRedirect'])
        ->name('channels.oauth.redirect');
    Route::post('channels/{channel}/refresh-token', [ChannelOAuthController::class, 'refreshToken'])
        ->name('channels.refresh-token');
    Route::post('channels/{channel}/qr/start', [ChannelQrSessionController::class, 'start'])
        ->name('channels.qr.start');
    Route::get('channels/{channel}/qr/status', [ChannelQrSessionController::class, 'status'])
        ->name('channels.qr.status');
    Route::post('channels/{channel}/qr/restore', [ChannelQrSessionController::class, 'restore'])
        ->name('channels.qr.restore');
    Route::post('channels/{channel}/qr/disconnect', [ChannelQrSessionController::class, 'disconnect'])
        ->name('channels.qr.disconnect');
    Route::apiResource('channels', InboxChannelController::class);

    Route::get('conversations', [ConversationController::class, 'index'])->name('conversations.index');
    Route::get('conversations/{conversation}', [ConversationController::class, 'show'])->name('conversations.show');
    Route::post('conversations/{conversation}/mark-seen', [ConversationController::class, 'markSeen'])
        ->name('conversations.mark-seen');
    Route::patch('conversations/{conversation}', [ConversationController::class, 'update'])->name('conversations.update');
    Route::post('conversations/{conversation}/customer/sync', [ConversationCustomerController::class, 'sync'])
        ->name('conversations.customer.sync');
    Route::get('conversations/{conversation}/customer/candidates', [ConversationCustomerController::class, 'candidates'])
        ->name('conversations.customer.candidates');
    Route::post('conversations/{conversation}/customer/link', [ConversationCustomerController::class, 'link'])
        ->name('conversations.customer.link');
    Route::post('conversations/{conversation}/customer/create-and-link', [ConversationCustomerController::class, 'createAndLink'])
        ->name('conversations.customer.create-and-link');
    Route::delete('conversations/{conversation}/customer/link', [ConversationCustomerController::class, 'unlink'])
        ->name('conversations.customer.unlink');
    Route::post('conversations/{conversation}/customer/push-fields', [ConversationCustomerController::class, 'pushFields'])
        ->name('conversations.customer.push-fields');
    Route::patch('conversations/{conversation}/work-checklist/stages/{stageKey}', [ConversationChecklistController::class, 'updateWorkStage'])
        ->name('conversations.work-checklist.stages.update');
    Route::post('conversations/{conversation}/work-checklist/tasks', [ConversationChecklistController::class, 'addWorkTask'])
        ->name('conversations.work-checklist.tasks.store');
    Route::patch('conversations/{conversation}/work-checklist/tasks/{taskId}/toggle', [ConversationChecklistController::class, 'toggleWorkTask'])
        ->name('conversations.work-checklist.tasks.toggle');
    Route::delete('conversations/{conversation}/work-checklist/tasks/{taskId}', [ConversationChecklistController::class, 'deleteWorkTask'])
        ->name('conversations.work-checklist.tasks.destroy');
    Route::post('conversations/{conversation}/notes', [ConversationChecklistController::class, 'addInternalNote'])
        ->name('conversations.notes.store');
    Route::delete('conversations/{conversation}/notes/{noteId}', [ConversationChecklistController::class, 'deleteInternalNote'])
        ->name('conversations.notes.destroy');
    Route::get('conversations/{conversation}/messages', [ConversationMessageController::class, 'index'])
        ->name('conversations.messages.index');
    Route::post('conversations/{conversation}/messages', [ConversationMessageController::class, 'sendMessage'])
        ->name('conversations.messages.store');
    Route::post('conversations/{conversation}/messages/{message}/retry', [ConversationMessageController::class, 'retryMessage'])
        ->name('conversations.messages.retry');
    Route::post('conversations/{conversation}/messages/{message}/analyze-image', [ConversationMessageController::class, 'analyzeImage'])
        ->name('conversations.messages.analyze-image');
    Route::get('conversations/{conversation}/media', [ConversationMediaController::class, 'mediaIndex'])
        ->name('conversations.media.index');
    Route::get('conversations/{conversation}/members', [ConversationMediaController::class, 'members'])
        ->name('conversations.members');
    Route::get('conversations/{conversation}/qa-examples', [QaExampleController::class, 'indexByConversation'])
        ->name('conversations.qa-examples.index');
    Route::post('conversations/{conversation}/qa-examples/distill', [QaExampleController::class, 'distillConversation'])
        ->name('conversations.qa-examples.distill');
    Route::post('conversations/{conversation}/qa-examples', [QaExampleController::class, 'storeForConversation'])
        ->name('conversations.qa-examples.store');
    Route::patch('qa-examples/{qaExample}', [QaExampleController::class, 'update'])
        ->name('qa-examples.update');
    Route::post('qa-examples/{qaExample}/approve', [QaExampleController::class, 'approve'])
        ->name('qa-examples.approve');
    Route::post('qa-examples/{qaExample}/unapprove', [QaExampleController::class, 'unapprove'])
        ->name('qa-examples.unapprove');
    Route::delete('qa-examples/{qaExample}', [QaExampleController::class, 'destroy'])
        ->name('qa-examples.destroy');
    Route::post('qa-candidates/{candidate}/review', [QaExampleController::class, 'reviewCandidate'])
        ->name('qa-candidates.review');
    Route::post('conversations/{conversation}/media/attach', [ConversationMediaController::class, 'attachMedia'])
        ->name('conversations.media.attach');
    Route::post('conversations/{conversation}/media/save-inbound', [ConversationMediaController::class, 'saveInboundMedia'])
        ->name('conversations.media.save-inbound');

    Route::post('conversations/{conversation}/ai-insights/refresh', [AiAssistController::class, 'refreshInsights'])
        ->name('conversations.ai-insights.refresh');
    Route::post('conversations/{conversation}/rolling-summary/refresh', [AiAssistController::class, 'refreshRollingSummary'])
        ->name('conversations.rolling-summary.refresh');
    Route::post('conversations/{conversation}/ai-draft/generate', [AiAssistController::class, 'generateDraft'])
        ->name('conversations.ai-draft.generate');
    Route::post('conversations/{conversation}/ai-draft/approve', [AiAssistController::class, 'approveDraft'])
        ->name('conversations.ai-draft.approve');
    Route::delete('conversations/{conversation}/ai-draft', [AiAssistController::class, 'discardDraft'])
        ->name('conversations.ai-draft.discard');
});
