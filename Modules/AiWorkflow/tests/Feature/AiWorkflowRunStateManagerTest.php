<?php

namespace Modules\AiWorkflow\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Services\Engine\WorkflowRunStateManager;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử chuẩn hóa lược đồ `state_json` của
 * `AiWorkflowRun` thông qua `WorkflowRunStateManager` (Task 1).
 * =====================================================================
 */
class AiWorkflowRunStateManagerTest extends TestCase
{
    use RefreshDatabase;

    public function test_initial_state_contains_all_canonical_keys_with_strict_defaults(): void
    {
        $manager = app(WorkflowRunStateManager::class);
        $state = $manager->initialState();

        $this->assertSame([], $state[WorkflowRunStateManager::KEY_SLOTS]);
        $this->assertSame([], $state[WorkflowRunStateManager::KEY_SLOTS_META]);
        $this->assertSame(1, $state[WorkflowRunStateManager::KEY_BRIEF_VERSION]);
        $this->assertFalse($state[WorkflowRunStateManager::KEY_FOLLOWUP_OPTED_OUT]);
        $this->assertSame([], $state[WorkflowRunStateManager::KEY_PENDING_ATTACHMENTS]);
        $this->assertSame([], $state[WorkflowRunStateManager::KEY_IDEMPOTENCY_KEYS]);
    }

    public function test_mutating_existing_slot_bumps_brief_version_and_tracks_slot_metadata(): void
    {
        $manager = app(WorkflowRunStateManager::class);

        // Lần 1: gom thông số ban đầu -> giữ brief_version = 1
        $state = $manager->mergePatch($manager->initialState(), [
            'slots'      => ['size' => '5cm', 'qty' => 500],
            'slots_meta' => [
                'size' => ['status' => WorkflowRunStateManager::SLOT_STATUS_INFERRED, 'source' => 'vision'],
            ],
        ]);

        $this->assertSame(1, $manager->briefVersion($state));
        $this->assertSame('5cm', $state['slots']['size']);
        $this->assertSame(500, $state['slots']['qty']);
        $this->assertSame('inferred', $state['slots_meta']['size']['status']);
        $this->assertSame('vision', $state['slots_meta']['size']['source']);
        $this->assertSame('confirmed', $state['slots_meta']['qty']['status']);
        $this->assertSame(1, $state['slots_meta']['qty']['version']);

        // Lần 2: nhập lại y hệt giá trị cũ (chỉ khác kiểu '500' vs 500) -> không tăng version giả
        $state = $manager->mergePatch($state, [
            'slots' => ['qty' => '500'],
        ]);
        $this->assertSame(1, $manager->briefVersion($state));

        // Lần 3: khách đổi số lượng 500 -> 1000 & xóa báo giá cũ -> tự tăng brief_version = 2
        $state['quote_result'] = ['total' => 350000];
        $state = $manager->mergePatch($state, [
            'slots'       => ['qty' => 1000],
            '_unset_keys' => ['quote_result', 'slots'], // khóa cốt lõi 'slots' được bảo vệ
        ]);

        $this->assertSame(2, $manager->briefVersion($state));
        $this->assertSame(1000, $state['slots']['qty']);
        $this->assertSame(2, $state['slots_meta']['qty']['version']);
        $this->assertArrayNotHasKey('quote_result', $state);
        $this->assertArrayHasKey('slots', $state);
        $this->assertArrayNotHasKey('_unset_keys', $state);
    }

    public function test_specialist_attachments_handoff_tray_idempotency_and_opt_out_flag(): void
    {
        $manager = app(WorkflowRunStateManager::class);

        $state = $manager->mergePatch($manager->initialState(), [
            WorkflowRunStateManager::KEY_FOLLOWUP_OPTED_OUT => true,
            WorkflowRunStateManager::PATCH_APPEND_ATTACHMENTS => [
                ['media_asset_id' => 101, 'url' => 'https://cdn.test/mockup-v1.png'],
                ['media_asset_id' => 101, 'url' => 'https://cdn.test/mockup-v1.png'], // trùng lặp -> tự khử
                ['media_asset_id' => 102, 'url' => 'https://cdn.test/mockup-v2.png'],
            ],
            WorkflowRunStateManager::PATCH_RECORD_IDEMPOTENCY => [
                'key'    => 'order.create_draft:v1:abc123',
                'result' => ['order_id' => 77],
            ],
        ]);

        $this->assertTrue($manager->isFollowupOptedOut($state));
        $this->assertCount(2, $manager->pendingAttachments($state));
        $this->assertTrue($manager->hasIdempotencyKey($state, 'order.create_draft:v1:abc123'));
        $this->assertSame(77, $manager->getIdempotencyRecord($state, 'order.create_draft:v1:abc123')['result']['order_id']);

        // Sau khi Agent kênh gửi ảnh ra cho khách -> dọn sạch khay bàn giao
        $state = $manager->mergePatch($state, [
            WorkflowRunStateManager::PATCH_CONSUME_ATTACHMENTS => true,
        ]);

        $this->assertSame([], $manager->pendingAttachments($state));
        $this->assertArrayNotHasKey(WorkflowRunStateManager::PATCH_CONSUME_ATTACHMENTS, $state);
    }
}
