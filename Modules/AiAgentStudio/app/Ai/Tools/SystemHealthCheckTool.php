<?php

namespace Modules\AiAgentStudio\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\CoreAi\Models\AiProvider;
use Modules\CoreAi\Models\AiRun;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\TaskCenter\Models\SystemAlert;
use Modules\TaskCenter\Models\SystemTaskRun;
use Stringable;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `system.health_check` (chỉ đọc) kiểm tra nhanh
 * sức khỏe hệ thống cho Chủ shop / Center Agent: Database, Queue/Failed
 * Jobs, TaskCenter alerts, kênh OmniInbox, AI Providers/Runs lỗi và dung
 * lượng ổ đĩa lưu trữ.
 * =====================================================================
 */
class SystemHealthCheckTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'system.health_check';

    private const MAX_LOOKBACK_HOURS = 168;

    private const DEFAULT_LOOKBACK_HOURS = 24;

    private const DISK_WARN_PERCENT = 85.0;

    private const DISK_CRIT_PERCENT = 95.0;

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'aiagentstudio';
    }

    public function label(): string
    {
        return 'Kiểm tra sức khỏe hệ thống';
    }

    public function description(): string
    {
        return 'Kiểm tra nhanh tình trạng kỹ thuật (chỉ đọc): kết nối DB, hàng đợi jobs & failed_jobs, tiến trình nền/cảnh báo TaskCenter, trạng thái kết nối các kênh Zalo/Messenger, tin nhắn gửi lỗi, AI Providers/runs lỗi gần đây và dung lượng ổ đĩa. Không lộ API key hay dữ liệu nhạy cảm.';
    }

    public function requiredPermission(): ?string
    {
        return 'task-center.view';
    }

    /** CHỨC NĂNG: Phân loại tool dùng chung (`generic`). INPUT: không. OUTPUT: string. */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_GENERIC;
    }

    /** CHỨC NĂNG: Mức tác động chỉ đọc (`read`). INPUT: không. OUTPUT: string. */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_READ;
    }

    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        return new class($owner, $context) implements Tool
        {
            public function __construct(
                protected SystemHealthCheckTool $owner,
                protected AgentExecutionContextContract $context,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->execute($request->all(), $this->context);
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'include_details' => $schema->boolean()
                        ->nullable()
                        ->description('true (mặc định) để kèm danh sách ngắn các job/run lỗi và kênh mất kết nối; false để chỉ lấy số đếm tổng quan.'),
                    'lookback_hours' => $schema->integer()
                        ->min(1)
                        ->max(168)
                        ->nullable()
                        ->description('Số giờ nhìn lại để đếm job/AI run/tin nhắn lỗi (1..168, mặc định 24).'),
                ];
            }
        };
    }

    /**
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, AgentExecutionContextContract $context): string
    {
        $includeDetails = array_key_exists('include_details', $args)
            ? (bool) $args['include_details']
            : true;

        $lookbackHours = isset($args['lookback_hours']) && is_numeric($args['lookback_hours'])
            ? max(1, min(self::MAX_LOOKBACK_HOURS, (int) $args['lookback_hours']))
            : self::DEFAULT_LOOKBACK_HOURS;

        $since = now()->subHours($lookbackHours);
        $issues = [];
        $severity = 'ok';

        $raise = static function (string $level, string $message) use (&$severity, &$issues): void {
            $issues[] = ['level' => $level, 'message' => $message];
            if ($level === 'critical') {
                $severity = 'critical';
            } elseif ($level === 'warning' && $severity === 'ok') {
                $severity = 'warning';
            }
        };

        $dbCheck = $this->checkDatabase($raise);
        $queueCheck = $this->checkQueues($includeDetails, $raise);
        $taskCenterCheck = $this->checkTaskCenter($since, $raise);
        $channelsCheck = $this->checkInboxChannels($context, $since, $includeDetails, $raise);
        $aiCheck = $this->checkAiSubsystem($since, $includeDetails, $raise);
        $diskCheck = $this->checkDisk($raise);

        return json_encode([
            'ok'             => true,
            'overall_status' => $severity,
            'checked_at'     => now()->toIso8601String(),
            'lookback_hours' => $lookbackHours,
            'issues'         => $issues,
            'database'       => $dbCheck,
            'queues'         => $queueCheck,
            'task_center'    => $taskCenterCheck,
            'omni_inbox'     => $channelsCheck,
            'ai'             => $aiCheck,
            'disk'           => $diskCheck,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }

    /**
     * @param  callable(string, string): void  $raise
     * @return array<string, mixed>
     */
    private function checkDatabase(callable $raise): array
    {
        try {
            DB::select('SELECT 1');

            return ['ok' => true];
        } catch (Throwable $e) {
            $raise('critical', 'Lỗi kết nối cơ sở dữ liệu: ' . Str::limit($e->getMessage(), 120));

            return ['ok' => false, 'error' => Str::limit($e->getMessage(), 180)];
        }
    }

    /**
     * @param  callable(string, string): void  $raise
     * @return array<string, mixed>
     */
    private function checkQueues(bool $includeDetails, callable $raise): array
    {
        $result = [
            'pending_jobs_count' => 0,
            'pending_by_queue'   => [],
            'failed_jobs_count'  => 0,
            'recent_failed_jobs' => [],
        ];

        try {
            if (Schema::hasTable('jobs')) {
                $result['pending_jobs_count'] = (int) DB::table('jobs')->count();
                $byQueue = DB::table('jobs')
                    ->select('queue', DB::raw('COUNT(*) as total'))
                    ->groupBy('queue')
                    ->pluck('total', 'queue')
                    ->map(static fn ($v): int => (int) $v)
                    ->all();
                $result['pending_by_queue'] = $byQueue;

                if ($result['pending_jobs_count'] >= 100) {
                    $raise('warning', "Hàng đợi đang tồn {$result['pending_jobs_count']} jobs chưa xử lý.");
                }
            }

            if (Schema::hasTable('failed_jobs')) {
                $result['failed_jobs_count'] = (int) DB::table('failed_jobs')->count();

                if ($result['failed_jobs_count'] > 0) {
                    $raise('warning', "Có {$result['failed_jobs_count']} job lỗi trong bảng failed_jobs.");
                }

                if ($includeDetails && $result['failed_jobs_count'] > 0) {
                    $rows = DB::table('failed_jobs')
                        ->orderByDesc('failed_at')
                        ->limit(5)
                        ->get(['id', 'queue', 'failed_at', 'exception']);

                    $result['recent_failed_jobs'] = $rows->map(static function ($row): array {
                        $firstLine = strtok((string) ($row->exception ?? ''), "\n") ?: '';

                        return [
                            'id'        => $row->id,
                            'queue'     => (string) ($row->queue ?? ''),
                            'failed_at' => (string) ($row->failed_at ?? ''),
                            'error'     => Str::limit(trim($firstLine), 180),
                        ];
                    })->values()->all();
                }
            }
        } catch (Throwable $e) {
            $raise('warning', 'Không kiểm tra được bảng hàng đợi: ' . Str::limit($e->getMessage(), 100));
        }

        return $result;
    }

    /**
     * @param  callable(string, string): void  $raise
     * @return array<string, mixed>
     */
    private function checkTaskCenter(\Carbon\CarbonInterface $since, callable $raise): array
    {
        $result = [
            'available'           => false,
            'active_runs_count'   => 0,
            'failed_runs_window'  => 0,
            'unread_alerts_count' => 0,
            'unread_critical'     => 0,
            'unread_warning'      => 0,
        ];

        try {
            if (class_exists(SystemTaskRun::class) && Schema::hasTable('system_task_runs')) {
                $result['available'] = true;
                $result['active_runs_count'] = (int) SystemTaskRun::query()
                    ->whereIn('status', [SystemTaskRun::STATUS_QUEUED, SystemTaskRun::STATUS_RUNNING])
                    ->count();
                $result['failed_runs_window'] = (int) SystemTaskRun::query()
                    ->where('status', SystemTaskRun::STATUS_FAILED)
                    ->where('updated_at', '>=', $since)
                    ->count();

                if ($result['failed_runs_window'] > 0) {
                    $raise('warning', "TaskCenter có {$result['failed_runs_window']} tiến trình thất bại trong khoảng thời gian kiểm tra.");
                }
            }

            if (class_exists(SystemAlert::class) && Schema::hasTable('system_alerts')) {
                $result['available'] = true;
                $base = SystemAlert::query()->whereNull('read_at');
                $result['unread_alerts_count'] = (int) (clone $base)->count();
                $result['unread_critical'] = (int) (clone $base)->where('severity', SystemAlert::SEV_CRITICAL)->count();
                $result['unread_warning'] = (int) (clone $base)->where('severity', SystemAlert::SEV_WARNING)->count();

                if ($result['unread_critical'] > 0) {
                    $raise('critical', "Có {$result['unread_critical']} cảnh báo mức nghiêm trọng (critical) chưa đọc.");
                } elseif ($result['unread_warning'] > 0) {
                    $raise('warning', "Có {$result['unread_warning']} cảnh báo (warning) chưa đọc.");
                }
            }
        } catch (Throwable $e) {
            $raise('warning', 'Không đọc được trạng thái TaskCenter: ' . Str::limit($e->getMessage(), 100));
        }

        return $result;
    }

    /**
     * @param  callable(string, string): void  $raise
     * @return array<string, mixed>
     */
    private function checkInboxChannels(
        AgentExecutionContextContract $context,
        \Carbon\CarbonInterface $since,
        bool $includeDetails,
        callable $raise,
    ): array {
        $userId = $context->userId();
        if ($userId !== null) {
            $user = User::query()->find($userId);
            if ($user !== null && ! $user->hasPermissionTo('omni_inbox.view', 'admin') && ! $user->can('omni_inbox.view')) {
                return ['permitted' => false];
            }
        }

        $result = [
            'permitted'                => true,
            'channels_total'           => 0,
            'channels_by_status'       => [],
            'unhealthy_channels'       => [],
            'failed_messages_window'   => 0,
        ];

        try {
            if (! class_exists(InboxChannel::class) || ! Schema::hasTable('inbox_channels')) {
                return $result;
            }

            $channels = InboxChannel::query()->get(['id', 'name', 'platform', 'status', 'last_webhook_at']);
            $result['channels_total'] = $channels->count();

            $counts = [];
            $unhealthy = [];
            foreach ($channels as $ch) {
                $status = (string) ($ch->status ?? '');
                $counts[$status] = ($counts[$status] ?? 0) + 1;

                if ($status !== ChannelStatus::Active->value) {
                    $unhealthy[] = [
                        'id'              => $ch->id,
                        'name'            => (string) $ch->name,
                        'platform'        => (string) $ch->platform,
                        'status'          => $status,
                        'last_webhook_at' => $ch->last_webhook_at?->toIso8601String(),
                    ];
                }
            }

            $result['channels_by_status'] = $counts;
            if ($unhealthy !== []) {
                $names = implode(', ', array_slice(array_column($unhealthy, 'name'), 0, 5));
                $raise('warning', 'Có ' . count($unhealthy) . " kênh không ở trạng thái hoạt động: {$names}.");
                if ($includeDetails) {
                    $result['unhealthy_channels'] = $unhealthy;
                }
            }

            if (class_exists(InboxMessage::class) && Schema::hasTable('inbox_messages')) {
                $result['failed_messages_window'] = (int) InboxMessage::query()
                    ->where('delivery_status', MessageDeliveryStatus::Failed->value)
                    ->where('updated_at', '>=', $since)
                    ->count();

                if ($result['failed_messages_window'] > 0) {
                    $raise('warning', "Có {$result['failed_messages_window']} tin nhắn OmniInbox gửi lỗi trong khoảng thời gian kiểm tra.");
                }
            }
        } catch (Throwable $e) {
            $raise('warning', 'Không kiểm tra được kênh OmniInbox: ' . Str::limit($e->getMessage(), 100));
        }

        return $result;
    }

    /**
     * @param  callable(string, string): void  $raise
     * @return array<string, mixed>
     */
    private function checkAiSubsystem(
        \Carbon\CarbonInterface $since,
        bool $includeDetails,
        callable $raise,
    ): array {
        $result = [
            'providers_total'      => 0,
            'providers_active'     => 0,
            'providers_failed'     => [],
            'failed_runs_window'   => 0,
            'recent_failed_runs'   => [],
        ];

        try {
            if (class_exists(AiProvider::class) && Schema::hasTable('ai_providers')) {
                $providers = AiProvider::query()->get(['key', 'name', 'driver', 'is_active', 'test_status', 'last_tested_at']);
                $result['providers_total'] = $providers->count();
                $result['providers_active'] = $providers->where('is_active', true)->count();

                $failedProviders = $providers
                    ->filter(static fn (AiProvider $p): bool => (bool) $p->is_active && $p->test_status === AiProvider::TEST_FAILED)
                    ->values();

                if ($failedProviders->isNotEmpty()) {
                    $names = $failedProviders->pluck('name')->implode(', ');
                    $raise('warning', "Provider AI đang báo test lỗi: {$names}.");
                    if ($includeDetails) {
                        $result['providers_failed'] = $failedProviders->map(static fn (AiProvider $p): array => [
                            'key'            => (string) $p->key,
                            'name'           => (string) $p->name,
                            'driver'         => (string) $p->driver,
                            'last_tested_at' => $p->last_tested_at?->toIso8601String(),
                        ])->all();
                    }
                }
            }

            if (class_exists(AiRun::class) && Schema::hasTable('ai_runs')) {
                $failedQuery = AiRun::query()
                    ->where('status', AiRun::STATUS_FAILED)
                    ->where('updated_at', '>=', $since);

                $result['failed_runs_window'] = (int) (clone $failedQuery)->count();
                if ($result['failed_runs_window'] > 0) {
                    $raise('warning', "Có {$result['failed_runs_window']} lượt chạy AI thất bại trong khoảng thời gian kiểm tra.");
                }

                if ($includeDetails && $result['failed_runs_window'] > 0) {
                    $result['recent_failed_runs'] = (clone $failedQuery)
                        ->orderByDesc('updated_at')
                        ->limit(5)
                        ->get(['module', 'operation', 'error_code', 'error_message', 'updated_at'])
                        ->map(static fn (AiRun $run): array => [
                            'module'        => (string) $run->module,
                            'operation'     => (string) $run->operation,
                            'error_code'    => $run->error_code,
                            'error_message' => Str::limit((string) ($run->error_message ?? ''), 160),
                            'updated_at'    => $run->updated_at?->toIso8601String(),
                        ])->all();
                }
            }
        } catch (Throwable $e) {
            $raise('warning', 'Không kiểm tra được trạng thái AI: ' . Str::limit($e->getMessage(), 100));
        }

        return $result;
    }

    /**
     * @param  callable(string, string): void  $raise
     * @return array<string, mixed>
     */
    private function checkDisk(callable $raise): array
    {
        try {
            $path = storage_path();
            $free = @disk_free_space($path);
            $total = @disk_total_space($path);

            if ($free === false || $total === false || $total <= 0) {
                return ['ok' => false];
            }

            $usedPercent = round((($total - $free) / $total) * 100, 1);
            if ($usedPercent >= self::DISK_CRIT_PERCENT) {
                $raise('critical', "Ổ đĩa lưu trữ sắp đầy nghiêm trọng ({$usedPercent}% đã dùng).");
            } elseif ($usedPercent >= self::DISK_WARN_PERCENT) {
                $raise('warning', "Ổ đĩa lưu trữ đã dùng {$usedPercent}%.");
            }

            return [
                'ok'           => true,
                'free_gb'      => round($free / (1024 ** 3), 2),
                'total_gb'     => round($total / (1024 ** 3), 2),
                'used_percent' => $usedPercent,
            ];
        } catch (Throwable) {
            return ['ok' => false];
        }
    }
}
