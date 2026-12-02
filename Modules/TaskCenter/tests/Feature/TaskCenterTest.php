<?php

namespace Modules\TaskCenter\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\Identity\Models\User;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Modules\TaskCenter\DTOs\TaskProgressUpdateDto;
use Modules\TaskCenter\Models\SystemAlert;
use Modules\TaskCenter\Models\SystemTaskRun;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;
use Modules\TaskCenter\Services\AccountHealthAlertService;
use Modules\TaskCenter\Services\TaskTrackerService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test cho module TaskCenter.
 * =====================================================================
 * Kiểm chứng dedupe, vòng đời task, API active/cancel, alert + permission.
 * =====================================================================
 */
class TaskCenterTest extends TestCase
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

    private function admin(array $perms): User
    {
        $user = User::create([
            'name' => 'Admin', 'email' => 'admin@test.local',
            'password' => Hash::make('secret123'),
        ]);
        $user->givePermissionTo($perms);

        return $user;
    }

    private function token(User $u): array
    {
        return ['Authorization' => 'Bearer '.$u->createToken('t')->plainTextToken];
    }

    public function test_dedupe_tra_task_cu(): void
    {
        $s = app(TaskTrackerService::class);
        $dto = new CreateTaskRunDto('k1', 'VideoStudio', 'video_render', 'Render A');

        $t1 = $s->create($dto);
        $t2 = $s->create($dto);

        $this->assertTrue($t1->wasRecentlyCreated);
        $this->assertFalse($t2->wasRecentlyCreated);
        $this->assertSame($t1->id, $t2->id);
        $this->assertSame(1, SystemTaskRun::count());
    }

    public function test_vong_doi_task_progress_complete(): void
    {
        $s = app(TaskTrackerService::class);
        $t = $s->create(new CreateTaskRunDto('k2', 'CoreAi', 'ai_analysis', 'Phân tích'));

        $s->start($t->id);
        $s->progress($t->id, new TaskProgressUpdateDto(45, 'Đang chạy'));
        $s->complete($t->id);

        $done = $s->get($t->id);
        $this->assertSame('completed', $done->status);
        $this->assertSame(100, $done->progress);
        $this->assertSame('Đang chạy', $done->meta_json['last_message']);
        $this->assertNotNull($done->completed_at);
    }

    public function test_api_tasks_active_va_cancel(): void
    {
        $user = $this->admin(['task-center.view', 'task-center.manage']);
        $s = app(TaskTrackerService::class);
        $t = $s->create(new CreateTaskRunDto('k3', 'CoreAi', 'ai_analysis', 'Active Task'));
        $s->start($t->id);

        // active list
        $res = $this->getJson('/api/v1/admin/task-center/tasks/active', $this->token($user));
        $res->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.status', 'running');

        // cancel
        $c = $this->postJson("/api/v1/admin/task-center/tasks/{$t->id}/cancel", [], $this->token($user));
        $c->assertOk()->assertJsonPath('data.status', 'cancelled');

        // cancel lại -> 409
        $again = $this->postJson("/api/v1/admin/task-center/tasks/{$t->id}/cancel", [], $this->token($user));
        $again->assertStatus(409);
    }

    public function test_post_tasks_dedupe_202(): void
    {
        $user = $this->admin(['task-center.view', 'task-center.manage']);
        $h = $this->token($user);

        // lần 1 -> 201
        $r1 = $this->postJson('/api/v1/admin/task-center/tasks', [
            'dedupe_key' => 'dup-1', 'module' => 'CoreAi',
            'task_type' => 'ai_analysis', 'title' => 'Job 1',
        ], $h);
        $r1->assertStatus(201);

        // lần 2 cùng dedupe_key -> 202
        $r2 = $this->postJson('/api/v1/admin/task-center/tasks', [
            'dedupe_key' => 'dup-1', 'module' => 'CoreAi',
            'task_type' => 'ai_analysis', 'title' => 'Job 1',
        ], $h);
        $r2->assertStatus(202);
    }

    public function test_alert_raise_va_read(): void
    {
        $user = $this->admin(['task-center.view', 'task-center.manage']);
        $a = app(AccountHealthAlertService::class);
        $al = $a->raiseTokenExpiry('Fanpage Test', 'facebook', 'hết hạn sau 2 ngày');

        $this->assertSame(1, SystemAlert::unread()->count());

        // unread count endpoint
        $c = $this->getJson('/api/v1/admin/task-center/alerts/unread-count', $this->token($user));
        $c->assertOk()->assertJsonPath('data.count', 1);

        // mark read
        $r = $this->postJson("/api/v1/admin/task-center/alerts/{$al->id}/read", [], $this->token($user));
        $r->assertOk();
        $this->assertSame(0, SystemAlert::unread()->count());
    }

    public function test_user_khong_quyen_bi_403(): void
    {
        $user = $this->admin([]);
        $res = $this->getJson('/api/v1/admin/task-center/tasks', $this->token($user));
        $res->assertStatus(403);
    }

    public function test_adapter_registry_meta(): void
    {
        $reg = app(TaskRunAdapterRegistry::class);
        $meta = $reg->meta('CoreAi', 'ai_analysis');
        $this->assertSame('ai_analysis', $meta['taskType']);
        $this->assertSame('ai_analysis', $meta['label']); // fallback
        $this->assertArrayHasKey('icon', $meta);
    }

    public function test_popup_today_phan_loai_ai_va_normal_loai_bo_ngay_cu(): void
    {
        $user = $this->admin(['task-center.view']);
        $s = app(TaskTrackerService::class);

        $todayAi = $s->create(new CreateTaskRunDto('t-ai-1', 'visualstyle', 'visual_style.analyze', 'AI Task Today'));
        $s->complete($todayAi->id);

        $todayNormal = $s->create(new CreateTaskRunDto('t-normal-1', 'VideoStudio', 'video_render', 'Normal Task Running'));
        $s->start($todayNormal->id);
        $s->progress($todayNormal->id, new TaskProgressUpdateDto(55, 'Đang render'));

        // Task hoàn thành hôm qua theo giờ VN phải bị ẩn khỏi popup hôm nay.
        $yesterdayDone = $s->create(new CreateTaskRunDto('y-old-1', 'VideoStudio', 'video_render', 'Yesterday Done'));
        $s->complete($yesterdayDone->id);
        SystemTaskRun::query()->whereKey($yesterdayDone->id)->update([
            'created_at' => now('Asia/Ho_Chi_Minh')->subDay()->utc(),
        ]);

        $res = $this->getJson('/api/v1/admin/task-center/tasks/active', $this->token($user));
        $res->assertOk()
            ->assertJsonPath('data.active_count', 1)
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.id', $todayNormal->id)
            ->assertJsonPath('data.items.0.category', 'normal')
            ->assertJsonPath('data.items.1.id', $todayAi->id)
            ->assertJsonPath('data.items.1.category', 'ai');

        // Endpoint xem chi tiết /tasks/{id}
        $detail = $this->getJson("/api/v1/admin/task-center/tasks/{$todayNormal->id}", $this->token($user));
        $detail->assertOk()
            ->assertJsonPath('data.id', $todayNormal->id)
            ->assertJsonPath('data.progress', 55)
            ->assertJsonPath('data.category', 'normal');
    }

    public function test_base_adapter_format_title_cancellable_visible_va_steps(): void
    {
        $user = $this->admin(['task-center.view', 'task-center.manage']);
        $reg = app(TaskRunAdapterRegistry::class);

        $reg->register(new class extends \Modules\TaskCenter\Adapters\BaseTaskRunAdapter
        {
            public function module(): string { return 'custommod'; }

            public function taskType(): string { return 'locked_sync'; }

            public function label(): string { return 'Đồng bộ dữ liệu khóa'; }

            public function category(): string { return self::CATEGORY_AI; }

            public function cancellable(): bool { return false; }
        });

        $reg->register(new class extends \Modules\TaskCenter\Adapters\BaseTaskRunAdapter
        {
            public function module(): string { return 'custommod'; }

            public function taskType(): string { return 'silent_bg'; }

            public function label(): string { return 'Dọn bộ nhớ đệm ngầm'; }

            public function visibleInPanel(): bool { return false; }
        });

        $tracker = app(TaskTrackerService::class);

        // Để title rỗng -> tự gọi formatTitle() của Adapter + tự nhận category = 'ai'.
        $lockedTask = $tracker->create(new CreateTaskRunDto(
            dedupeKey: 'custom-locked-1',
            module: 'custommod',
            taskType: 'locked_sync',
            title: '',
            meta: ['subject' => 'Chiến dịch Q4'],
        ));
        $tracker->start($lockedTask->id);

        $this->assertSame('Đồng bộ dữ liệu khóa — Chiến dịch Q4', $lockedTask->title);
        $this->assertSame('ai', $lockedTask->meta_json['task_category'] ?? null);

        // Task có visibleInPanel = false không xuất hiện trong /tasks/active.
        $silentTask = $tracker->create(new CreateTaskRunDto(
            dedupeKey: 'custom-silent-1',
            module: 'custommod',
            taskType: 'silent_bg',
            title: '',
        ));
        $tracker->start($silentTask->id);

        $activeRes = $this->getJson('/api/v1/admin/task-center/tasks/active', $this->token($user));
        $activeRes->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $lockedTask->id)
            ->assertJsonPath('data.items.0.ui.cancellable', false);

        // Hủy task có cancellable = false -> 409 Conflict.
        $this->postJson("/api/v1/admin/task-center/tasks/{$lockedTask->id}/cancel", [], $this->token($user))
            ->assertStatus(409);

        // Endpoint show() trả kèm steps của Adapter cho Timeline Tree.
        $showRes = $this->getJson("/api/v1/admin/task-center/tasks/{$lockedTask->id}", $this->token($user));
        $showRes->assertOk()
            ->assertJsonPath('data.ui.label', 'Đồng bộ dữ liệu khóa')
            ->assertJsonPath('data.ui.hasImageColumn', false)
            ->assertJsonPath('data.image_preview', null)
            ->assertJsonCount(4, 'data.steps');
    }

    public function test_adapter_co_the_dang_ky_cot_anh_ben_trai(): void
    {
        $user = $this->admin(['task-center.view']);
        $reg = app(TaskRunAdapterRegistry::class);

        $reg->register(new class extends \Modules\TaskCenter\Adapters\BaseTaskRunAdapter
        {
            public function module(): string { return 'custommedia'; }

            public function taskType(): string { return 'image_render'; }

            public function label(): string { return 'Tạo ảnh thử nghiệm'; }

            public function hasImageColumn(): bool { return true; }

            public function imagePreview(SystemTaskRun $task): ?array
            {
                return [
                    'title' => 'Ảnh vừa mới tạo',
                    'status' => 'ready',
                    'url' => 'https://example.test/output.png',
                    'aspect_ratio' => '3:4',
                    'media_asset_id' => 99,
                ];
            }
        });

        $tracker = app(TaskTrackerService::class);
        $task = $tracker->create(new CreateTaskRunDto(
            dedupeKey: 'custom-img-1',
            module: 'custommedia',
            taskType: 'image_render',
            title: 'Render ảnh custom',
        ));
        $tracker->complete($task->id);

        $this->getJson('/api/v1/admin/task-center/tasks/active', $this->token($user))
            ->assertOk()
            ->assertJsonPath('data.items.0.ui.hasImageColumn', true);

        $this->getJson("/api/v1/admin/task-center/tasks/{$task->id}", $this->token($user))
            ->assertOk()
            ->assertJsonPath('data.ui.hasImageColumn', true)
            ->assertJsonPath('data.image_preview.title', 'Ảnh vừa mới tạo')
            ->assertJsonPath('data.image_preview.status', 'ready')
            ->assertJsonPath('data.image_preview.url', 'https://example.test/output.png')
            ->assertJsonPath('data.image_preview.media_asset_id', 99);
    }
}
