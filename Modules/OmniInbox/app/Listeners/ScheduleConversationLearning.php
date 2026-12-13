<?php

namespace Modules\OmniInbox\Listeners;

use Illuminate\Support\Str;
use Modules\OmniInbox\Ai\Learning\ConversationLearningService;
use Modules\OmniInbox\Enums\ConversationOutcome;
use Modules\OmniInbox\Enums\ConversationStatus;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\QaExampleSourceType;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Events\OutboundMessageSent;
use Modules\TaskCenter\Contracts\TaskTrackerContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Listener tự động đưa hội thoại vào hàng đợi AI Tự Học
 * khi xảy ra 1 trong 3 sự kiện tự động (`ScheduleConversationLearning`).
 * =====================================================================
 *
 * 1. `OutboundMessageSent` với `was_ai_edited = true`
 *    → Xếp hàng học ngay (`source_type = 'draft_edit'`).
 * 2. `OutboundMessageSent` từ Chủ shop / Nhân viên (`sender_type = 'staff'`,
 *    không phải lệnh `/ai on`/`/ai off`)
 *    → Xếp hàng học thụ động có độ trễ debounce (`shadow_debounce_minutes`,
 *      mặc định 15 phút sau tin cuối cùng để gom trọn phiên tư vấn).
 * 3. `ConversationUpdated` với `reason = 'staff_updated'` khi hội thoại
 *    đạt `outcome = 'won'` hoặc `status = 'resolved'`
 *    → Xếp hàng học ngay (`source_type = 'won_conversation'`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - handle(): điều phối sự kiện `OutboundMessageSent` hoặc `ConversationUpdated`.
 * - handleOutboundSent(): xử lý nhánh sửa nháp AI & học thụ động Chủ shop/Nhân viên.
 * - handleConversationUpdated(): xử lý nhánh chốt đơn `won` / `resolved`.
 * =====================================================================
 */
class ScheduleConversationLearning
{
    public function __construct(
        protected readonly ConversationLearningService $learningService,
    ) {}

    /**
     * CHỨC NĂNG: Điều phối event sang nhánh xếp hàng tự học tương ứng.
     * INPUT: OutboundMessageSent|ConversationUpdated $event. OUTPUT: void.
     */
    public function handle(OutboundMessageSent|ConversationUpdated $event): void
    {
        if (! config('omniinbox.learning.enabled', true)) {
            return;
        }

        if (! app()->bound(TaskTrackerContract::class)) {
            return;
        }

        // Cô lập Phòng Train AI (`is_training = true`): không chạy học thụ động tự động (chỉ học chủ động qua lệnh `/`).
        if ($event->conversation->isTrainingRoom()) {
            return;
        }

        if ($event instanceof OutboundMessageSent) {
            $this->handleOutboundSent($event);

            return;
        }

        $this->handleConversationUpdated($event);
    }

    /**
     * CHỨC NĂNG: Xử lý sau khi gửi tin nhắn outbound (sửa nháp AI hoặc Chủ shop/Nhân viên tư vấn).
     */
    protected function handleOutboundSent(OutboundMessageSent $event): void
    {
        $message = $event->message;
        $conversation = $event->conversation;
        $content = trim((string) ($message->content ?? ''));

        if ($content === '') {
            return;
        }

        $lower = mb_strtolower($content, 'UTF-8');
        if (in_array($lower, ['/ai on', '/ai off'], true)) {
            return;
        }

        // Nhánh 1: Nhân viên sửa nháp AI rồi duyệt gửi -> xếp hàng học ngay.
        if ((bool) $message->was_ai_edited) {
            $this->learningService->enqueue(
                conversation: $conversation,
                sourceType: QaExampleSourceType::DraftEdit->value,
                sourceMessageId: (int) $message->id,
                initiatedBy: $message->sender_user_id ? (int) $message->sender_user_id : null,
            );

            return;
        }

        // Nhánh 2: Tin trả lời trực tiếp của Chủ shop hoặc Nhân viên -> debounce học thụ động sau N phút.
        if ($message->sender_type !== MessageSenderType::Staff->value) {
            return;
        }

        $debounceMinutes = max(1, (int) config('omniinbox.learning.shadow_debounce_minutes', 15));
        $delaySeconds = $debounceMinutes * 60;
        $token = Str::random(24);

        $this->learningService->storeShadowDebounceToken($conversation->id, $token, $delaySeconds);

        $this->learningService->enqueue(
            conversation: $conversation,
            sourceType: QaExampleSourceType::OwnerShadow->value,
            sourceMessageId: null,
            initiatedBy: $message->sender_user_id ? (int) $message->sender_user_id : null,
            delaySeconds: $delaySeconds,
            debounceToken: $token,
        );
    }

    /**
     * CHỨC NĂNG: Xử lý khi nhân viên cập nhật kết quả hội thoại sang `won` hoặc `resolved`.
     */
    protected function handleConversationUpdated(ConversationUpdated $event): void
    {
        if ($event->reason !== 'staff_updated') {
            return;
        }

        $conversation = $event->conversation;
        $isWonOrResolved = $conversation->outcome === ConversationOutcome::Won->value
            || $conversation->status === ConversationStatus::Resolved->value;

        if (! $isWonOrResolved) {
            return;
        }

        $this->learningService->enqueue(
            conversation: $conversation,
            sourceType: QaExampleSourceType::WonConversation->value,
        );
    }
}
