<?php

namespace Modules\TaskCenter\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\Identity\Models\User;
use Modules\TaskCenter\Adapters\BaseTaskRunAdapter;
use Modules\TaskCenter\Contracts\RetryableTaskAdapterContract;
use Modules\TaskCenter\Contracts\TaskRunAdapterContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;
use Modules\TaskCenter\Services\TaskTrackerService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test cho Bước 2A của TaskCenter — category
 * `ai_learning`, luật giữ task lỗi qua ngày / ẩn task completed trên
 * `/tasks/active` và API `POST /tasks/{id}/retry`.
 * =====================================================================
 */
class TaskCenterAiLearningTabTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['task-center.view', 'task-center.manage'] as $perm) {
            Permission::findOrCreate($perm, 'admin');
        }
    }

    private function admin(): User
    {
        $user = User::query()->create([
            'name'     => 'Task Admin',
            'email'    => 'task-learning-admin@test.local',
            'password' => Hash::make('secret123'),
        ]);
        $user->givePermissionTo(['task-center.view', 'task-center.manage']);

        return $user;
    }

    private function headers(User $u): array
    {
        return ['Authorization' => 'Bearer ' . $u->createToken('t')->plainTextToken];
    }

    private function registerFakeLearningAdapter(bool &$retriedFlag): void
    {
        /** @var TaskRunAdapterRegistry $registry */
        $registry = app(TaskRunAdapterRegistry::class);

        $adapter = new class($retriedFlag) extends BaseTaskRunAdapter implements RetryableTaskAdapterContract
        {
            public function __construct(private bool &$retriedFlag) {}

            public function module(): string
            {
                return 'omniinbox_test';
            }

            public function taskType(): string
            {
                return 'inbox.ai_learning_test';
            }

            public function label(): string
            {
                return 'AI Tự Học Test';
            }

            public function icon(): string
            {
                return 'tabler-brain';
            }

            public function category(): string
            {
                return TaskRunAdapterContract::CATEGORY_AI_LEARNING;
            }

            public function retry(SystemTaskRun $taskRun): SystemTaskRun
            {
                $this->retriedFlag = true;

                return app(TaskTrackerService::class)->requeue($taskRun->id, 'Đang chạy lại bài học');
            }
        };

        if (! $registry->has($adapter->module(), $adapter->taskType())) {
            $registry->register($adapter);
        }
    }

    public function test_active_endpoint_keeps_old_failed_learning_tasks_and_hides_completed_learning_tasks(): void
    {
        $retried = false;
        $this->registerFakeLearningAdapter($retried);

        $user = $this->admin();
        $tracker = app(TaskTrackerService::class);

        // 1. Learning task bị lỗi từ 3 ngày trước -> PHẢI còn trên popup.
        $oldFailedLearning = $tracker->create(new CreateTaskRunDto(
            dedupeKey: 'learn-old-failed',
            module: 'omniinbox_test',
            taskType: 'inbox.ai_learning_test',
            title: 'Học hội thoại #101 (lỗi 3 ngày trước)',
        ));
        $tracker->fail($oldFailedLearning->id, 'network_timeout', 'Mất kết nối mạng');
        $oldFailedLearning->forceFill(['created_at' => now()->subDays(3)])->saveQuietly();

        // 2. Learning task đã hoàn thành hôm nay -> PHẢI bị ẩn khỏi popup.
        $todayDoneLearning = $tracker->create(new CreateTaskRunDto(
            dedupeKey: 'learn-today-done',
            module: 'omniinbox_test',
            taskType: 'inbox.ai_learning_test',
            title: 'Học hội thoại #102 (đã xong)',
        ));
        $tracker->complete($todayDoneLearning->id);

        // 3. Learning task đang chạy -> PHẢI hiện trên popup.
        $runningLearning = $tracker->create(new CreateTaskRunDto(
            dedupeKey: 'learn-running',
            module: 'omniinbox_test',
            taskType: 'inbox.ai_learning_test',
            title: 'Học hội thoại #103 (đang chạy)',
        ));
        $tracker->start($runningLearning->id);

        // 4. Task AI thường bị lỗi từ 3 ngày trước -> ẩn theo luật popupToday.
        $oldNormalAiFailed = $tracker->create(new CreateTaskRunDto(
            dedupeKey: 'ai-old-failed',
            module: 'CoreAi',
            taskType: 'ai_analysis',
            title: 'AI thường lỗi cũ',
        ));
        $tracker->fail($oldNormalAiFailed->id, 'err', 'Old fail');
        $oldNormalAiFailed->forceFill(['created_at' => now()->subDays(3)])->saveQuietly();

        // 5. Task AI thường hoàn thành hôm nay -> vẫn hiện theo luật popupToday.
        $todayAiDone = $tracker->create(new CreateTaskRunDto(
            dedupeKey: 'ai-today-done',
            module: 'CoreAi',
            taskType: 'ai_analysis',
            title: 'AI thường xong hôm nay',
        ));
        $tracker->complete($todayAiDone->id);

        $res = $this->getJson('/api/v1/admin/task-center/tasks/active', $this->headers($user));
        $res->assertOk()
            ->assertJsonPath('data.active_count', 1)
            ->assertJsonPath('data.failed_learning_count', 1);

        $items = collect($res->json('data.items'));
        $ids = $items->pluck('id')->all();

        $this->assertContains($oldFailedLearning->id, $ids);
        $this->assertContains($runningLearning->id, $ids);
        $this->assertContains($todayAiDone->id, $ids);
        $this->assertNotContains($todayDoneLearning->id, $ids);
        $this->assertNotContains($oldNormalAiFailed->id, $ids);

        $failedItem = $items->firstWhere('id', $oldFailedLearning->id);
        $this->assertSame(TaskRunAdapterContract::CATEGORY_AI_LEARNING, $failedItem['category']);
        $this->assertTrue($failedItem['ui']['retryable']);
    }

    public function test_manual_retry_endpoint_requeues_failed_retryable_task_and_guards_invalid_states(): void
    {
        $retried = false;
        $this->registerFakeLearningAdapter($retried);

        $user = $this->admin();
        $headers = $this->headers($user);
        $tracker = app(TaskTrackerService::class);

        $failedTask = $tracker->create(new CreateTaskRunDto(
            dedupeKey: 'learn-retry-1',
            module: 'omniinbox_test',
            taskType: 'inbox.ai_learning_test',
            title: 'Học hội thoại #201',
        ));
        $tracker->fail($failedTask->id, 'provider_timeout', 'Timeout LLM');

        // Retry thành công -> về queued, xóa error cũ, tăng manual_retry_count.
        $res = $this->postJson("/api/v1/admin/task-center/tasks/{$failedTask->id}/retry", [], $headers);
        $res->assertOk()
            ->assertJsonPath('data.status', SystemTaskRun::STATUS_QUEUED)
            ->assertJsonPath('data.error_code', null)
            ->assertJsonPath('data.error_message', null)
            ->assertJsonPath('data.meta.manual_retry_count', 1);
        $this->assertTrue($retried);

        // Đang queued mà gọi retry lại -> 409 Conflict.
        $this->postJson("/api/v1/admin/task-center/tasks/{$failedTask->id}/retry", [], $headers)
            ->assertStatus(409);

        // Task có adapter không hỗ trợ RetryableTaskAdapterContract -> 422.
        $nonRetryable = $tracker->create(new CreateTaskRunDto(
            dedupeKey: 'non-retryable-1',
            module: 'CoreAi',
            taskType: 'ai_analysis',
            title: 'Task không hỗ trợ retry',
        ));
        $tracker->fail($nonRetryable->id, 'err', 'Failed');

        $this->postJson("/api/v1/admin/task-center/tasks/{$nonRetryable->id}/retry", [], $headers)
            ->assertStatus(422);
    }
}
