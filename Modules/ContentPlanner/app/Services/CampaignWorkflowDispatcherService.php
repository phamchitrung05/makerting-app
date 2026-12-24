<?php

namespace Modules\ContentPlanner\Services;

use Modules\ContentPlanner\Register\RegisterAiWorkflow;
use Modules\Core\Contracts\WorkflowDispatcherContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ kích hoạt Pipeline Sản xuất Nội dung Đa Agent
 * theo lịch chiến dịch (`content.campaign_scheduled`) qua Core Contract.
 * =====================================================================
 *
 * Chuẩn hóa thông tin chiến dịch (`topic`, `keywords`, `target_channels`,
 * `writing_profile_id`, `visual_style_id`) và đẩy sang `AiWorkflow` để chạy
 * tuần tự: Nghiên cứu → Viết bài (`WritingStyle`) → Tạo ảnh (`VisualStyle`)
 * → Cổng chờ duyệt (`waiting_approval`) → Đăng đa kênh (`Blog`/`Social`).
 * =====================================================================
 */
class CampaignWorkflowDispatcherService
{
    /**
     * @param  array<string, mixed>  $campaignInput
     * @return array{dispatched: int, campaign: array<string, mixed>, runs: list<array<string, mixed>>}
     */
    public function dispatchCampaignSlot(array $campaignInput, ?int $userId = null): array
    {
        $slotId = isset($campaignInput['slot_id']) && is_numeric($campaignInput['slot_id'])
            ? (int) $campaignInput['slot_id']
            : null;
        $topic = trim((string) ($campaignInput['topic'] ?? 'Chủ đề chiến dịch nội dung'));
        $keywords = is_array($campaignInput['keywords'] ?? null)
            ? array_values(array_filter(array_map('strval', $campaignInput['keywords'])))
            : [];
        $channels = is_array($campaignInput['target_channels'] ?? null)
            ? array_values(array_filter(array_map('strval', $campaignInput['target_channels'])))
            : ['blog', 'facebook'];

        $writingProfileId = isset($campaignInput['writing_profile_id']) && is_numeric($campaignInput['writing_profile_id'])
            ? (int) $campaignInput['writing_profile_id']
            : null;
        $visualStyleId = isset($campaignInput['visual_style_id']) && is_numeric($campaignInput['visual_style_id'])
            ? (int) $campaignInput['visual_style_id']
            : null;

        $campaign = [
            'campaign_id'        => isset($campaignInput['campaign_id']) ? (int) $campaignInput['campaign_id'] : null,
            'slot_id'            => $slotId,
            'topic'              => $topic,
            'brief'              => trim((string) ($campaignInput['brief'] ?? '')),
            'keywords'           => $keywords,
            'target_channels'    => $channels,
            'writing_profile_id' => $writingProfileId,
            'visual_style_id'    => $visualStyleId,
            'scheduled_at'       => isset($campaignInput['scheduled_at']) ? (string) $campaignInput['scheduled_at'] : now()->toIso8601String(),
        ];

        if (! app()->bound(WorkflowDispatcherContract::class)) {
            return ['dispatched' => 0, 'campaign' => $campaign, 'runs' => []];
        }

        $message = sprintf(
            'Chạy chiến dịch nội dung: "%s" cho các kênh [%s].',
            $topic,
            implode(', ', $channels),
        );

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);
        $runs = $dispatcher->dispatchByTrigger(
            triggerType: RegisterAiWorkflow::TRIGGER_CAMPAIGN_SCHEDULED,
            correlationType: 'content_campaign_slot',
            correlationId: $slotId,
            payload: array_filter([
                'campaign'           => $campaign,
                'writing_profile_id' => $writingProfileId,
                'visual_style_id'    => $visualStyleId,
                'initial_slots'      => [
                    'topic'           => $topic,
                    'target_channels' => implode(', ', $channels),
                ],
            ], static fn (mixed $v): bool => $v !== null),
            messageText: $message,
            userId: $userId,
            skipIfActiveRun: $slotId !== null,
        );

        return [
            'dispatched' => count($runs),
            'campaign'   => $campaign,
            'runs'       => $runs,
        ];
    }
}
