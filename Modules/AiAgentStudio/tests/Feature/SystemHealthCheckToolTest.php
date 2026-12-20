<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Ai\Tools\Request as ToolRequest;
use Modules\AiAgentStudio\Ai\Tools\SystemHealthCheckTool;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Tools\AuthorizedSdkToolWrapper;
use Modules\AiAgentStudio\Tools\ToolTraceCollector;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\CoreAi\Models\AiProvider;
use Modules\CoreAi\Models\AiRun;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\TaskCenter\Models\SystemAlert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử tool `system.health_check` (Step 3 #1).
 * =====================================================================
 */
class SystemHealthCheckToolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('task-center.view', 'admin');
        Permission::findOrCreate('omni_inbox.view', 'admin');
    }

    private function makeUser(array $perms = []): User
    {
        $user = User::query()->create([
            'name'     => 'Health Check Owner',
            'email'    => 'health-' . uniqid() . '@example.test',
            'password' => Hash::make('secret123'),
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return $user;
    }

    public function test_tool_is_registered_and_enforces_task_center_view_permission(): void
    {
        /** @var AgentToolRegistryContract $registry */
        $registry = app(AgentToolRegistryContract::class);
        $this->assertTrue($registry->has(SystemHealthCheckTool::KEY));

        $tool = $registry->get(SystemHealthCheckTool::KEY);
        $this->assertSame('task-center.view', $tool->requiredPermission());

        $noPermUser = $this->makeUser([]);
        $wrapper = new AuthorizedSdkToolWrapper(
            $tool,
            new AgentExecutionContext(userId: $noPermUser->id),
            new ToolTraceCollector(),
        );

        $decoded = json_decode((string) $wrapper->handle(new ToolRequest([])), true);
        $this->assertFalse($decoded['ok'] ?? true);
        $this->assertSame('permission_denied', $decoded['error'] ?? null);
    }

    public function test_reports_critical_warnings_without_leaking_secrets_and_respects_inbox_permission(): void
    {
        InboxChannel::query()->create([
            'code'                => 'ch_down_health',
            'name'                => 'Zalo Rớt Mạng',
            'platform'            => InboxPlatform::ZaloPersonal->value,
            'external_channel_id' => 'ext_down_1',
            'status'              => ChannelStatus::Disconnected->value,
            'default_ai_mode'     => ConversationAiMode::AiAuto->value,
        ]);

        AiProvider::query()->create([
            'key'               => 'health-fail-provider',
            'driver'            => 'openai',
            'name'              => 'Provider Lỗi Test',
            'base_url'          => 'https://api.example.test/v1',
            'api_key_encrypted' => 'sk-super-secret-value',
            'is_active'         => true,
            'test_status'       => AiProvider::TEST_FAILED,
            'last_tested_at'    => now(),
        ]);

        AiRun::query()->create([
            'id'            => (string) Str::uuid(),
            'module'        => 'omniinbox',
            'operation'     => 'inbox_image_vision',
            'status'        => AiRun::STATUS_FAILED,
            'input_json'    => [],
            'error_code'    => 'INSUFFICIENT_BALANCE',
            'error_message' => 'Insufficient account balance',
        ]);

        SystemAlert::query()->create([
            'severity' => SystemAlert::SEV_CRITICAL,
            'category' => 'queue',
            'title'    => 'Worker dừng',
            'message'  => 'Worker ai-agent mất kết nối',
        ]);

        DB::table('failed_jobs')->insert([
            'uuid'       => (string) Str::uuid(),
            'connection' => 'database',
            'queue'      => 'ai-agent',
            'payload'    => '{}',
            'exception'  => "RuntimeException: Simulated failure\n#0 trace",
            'failed_at'  => now(),
        ]);

        $tool = new SystemHealthCheckTool();

        // User không có omni_inbox.view -> ẩn phần kênh OmniInbox.
        $limited = $this->makeUser(['task-center.view']);
        $limitedRes = json_decode($tool->execute([], new AgentExecutionContext(userId: $limited->id)), true);
        $this->assertTrue($limitedRes['ok'] ?? false);
        $this->assertFalse($limitedRes['omni_inbox']['permitted'] ?? true);

        // Owner đầy đủ quyền -> thấy toàn bộ cảnh báo nhưng không lộ API key.
        $owner = $this->makeUser(['task-center.view', 'omni_inbox.view']);
        $raw = $tool->execute(['include_details' => true, 'lookback_hours' => 24], new AgentExecutionContext(userId: $owner->id));
        $this->assertStringNotContainsString('sk-super-secret-value', $raw);

        $res = json_decode($raw, true);
        $this->assertTrue($res['ok'] ?? false);
        $this->assertSame('critical', $res['overall_status'] ?? null);
        $this->assertTrue($res['database']['ok'] ?? false);
        $this->assertSame(1, $res['queues']['failed_jobs_count'] ?? 0);
        $this->assertSame(1, $res['task_center']['unread_critical'] ?? 0);
        $this->assertSame(1, count($res['omni_inbox']['unhealthy_channels'] ?? []));
        $this->assertSame('Zalo Rớt Mạng', $res['omni_inbox']['unhealthy_channels'][0]['name'] ?? null);
        $this->assertSame(1, count($res['ai']['providers_failed'] ?? []));
        $this->assertSame(1, $res['ai']['failed_runs_window'] ?? 0);
        $this->assertTrue($res['disk']['ok'] ?? false);
    }
}
