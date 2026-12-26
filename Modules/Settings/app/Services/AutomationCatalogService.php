<?php

namespace Modules\Settings\Services;

use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Event as ScheduleEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;
use ReflectionClass;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quét & tổng hợp toàn bộ Artisan Command, Queue Job /
 * Worker và lịch chạy (Scheduler) theo từng Module cho tab Tự động hóa.
 * =====================================================================
 */
class AutomationCatalogService
{
    private const MODULE_LABELS = [
        'Media'         => 'Media & Lưu trữ',
        'AiAgentStudio' => 'AI Agent Studio',
        'OmniInbox'     => 'OmniInbox (Hộp thư đa kênh)',
        'VisualStyle'   => 'Visual Style (DNA Ảnh)',
        'WritingStyle'  => 'Writing Style (DNA Văn phong)',
        'TaskCenter'    => 'Task Center (Trung tâm tiến trình)',
        'Settings'      => 'Cài đặt hệ thống',
        'CoreAi'        => 'Core AI Gateway',
        'VideoStudio'   => 'Video Studio',
        'SocialPublisher' => 'Social Publisher',
        'ContentPlanner'=> 'Content Planner',
        'Blog'          => 'Blog & SEO Content',
        'Imposition'    => 'Bình File In Ấn (Imposition)',
    ];

    /**
     * @return array<string, mixed>
     */
    public function getCatalog(): array
    {
        $scheduledCommands = [];
        $scheduledJobs = [];
        $this->collectSchedules($scheduledCommands, $scheduledJobs);

        $adaptersByModule = $this->collectTaskCenterAdapters();
        $modulesMap = [];

        foreach ($this->discoverModuleNames() as $moduleName) {
            $commands = $this->discoverModuleCommands($moduleName, $scheduledCommands);
            $jobs = $this->discoverModuleJobs($moduleName, $scheduledJobs);
            $moduleKey = strtolower($moduleName);
            $adapters = $adaptersByModule[$moduleKey] ?? [];

            if ($commands === [] && $jobs === []) {
                continue;
            }

            $modulesMap[$moduleName] = [
                'module'                    => $moduleName,
                'label'                     => self::MODULE_LABELS[$moduleName] ?? $moduleName,
                'has_task_center_contract'  => $adapters !== [],
                'registration_mode'         => $adapters !== [] ? 'hybrid_task_center' : 'module_standalone',
                'registration_note'         => $adapters !== []
                    ? 'Tự khai báo Command/Job riêng; có đăng ký UI hiển thị tiến trình qua TaskRunAdapterContract.'
                    : 'Tự khai báo Command/Job/Schedule độc lập trong module, không dùng contract chung.',
                'task_adapters'             => $adapters,
                'commands'                  => $commands,
                'jobs'                      => $jobs,
                'commands_count'            => count($commands),
                'jobs_count'                => count($jobs),
            ];
        }

        $modules = array_values($modulesMap);
        $totalCommands = array_sum(array_column($modules, 'commands_count'));
        $totalJobs = array_sum(array_column($modules, 'jobs_count'));
        $queueStats = $this->collectQueueStats();

        return [
            'summary' => [
                'total_modules'      => count($modules),
                'total_commands'     => $totalCommands,
                'total_jobs'         => $totalJobs,
                'queue_connection'   => (string) config('queue.default', 'sync'),
                'pending_queue_jobs' => $queueStats['pending'],
                'failed_queue_jobs'  => $queueStats['failed'],
                'queue_breakdown'    => $queueStats['by_queue'],
            ],
            'architecture' => [
                'has_shared_worker_contract' => false,
                'has_task_ui_contract'       => class_exists(TaskRunAdapterRegistry::class),
                'summary'                    => 'Hiện tại các module tự khai báo Artisan Command ($commands trong ModuleServiceProvider), Queue Job (ShouldQueue + onQueue) và Schedule (configureSchedules) độc lập. Chỉ phần hiển thị tiến trình UI mới dùng chung TaskRunAdapterContract của TaskCenter (áp dụng cho 4 module AI/Inbox).',
            ],
            'modules' => $modules,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function discoverModuleNames(): array
    {
        $paths = glob(base_path('Modules/*'), GLOB_ONLYDIR) ?: [];
        $names = array_map(static fn (string $path): string => basename($path), $paths);
        sort($names);

        return $names;
    }

    /**
     * @param  array<string, array{expression: string, without_overlapping: bool}>  $scheduledCommands
     * @return array<int, array<string, mixed>>
     */
    private function discoverModuleCommands(string $moduleName, array $scheduledCommands): array
    {
        $files = glob(base_path("Modules/{$moduleName}/app/Console/Commands/*.php")) ?: [];
        sort($files);

        $artisanByClass = [];
        try {
            foreach (Artisan::all() as $name => $command) {
                $artisanByClass[get_class($command)] = [
                    'name'        => $name,
                    'description' => $command instanceof Command ? $command->getDescription() : '',
                ];
            }
        } catch (Throwable) {
            // Bỏ qua nếu Artisan chưa bootstrap đầy đủ.
        }

        $items = [];
        foreach ($files as $file) {
            $shortName = pathinfo($file, PATHINFO_FILENAME);
            $fqcn = "Modules\\{$moduleName}\\Console\\Commands\\{$shortName}";
            if (! class_exists($fqcn)) {
                continue;
            }

            $ref = new ReflectionClass($fqcn);
            if ($ref->isAbstract() || ! $ref->isSubclassOf(Command::class)) {
                continue;
            }

            $defaults = $ref->getDefaultProperties();
            $signatureRaw = (string) ($defaults['signature'] ?? '');
            $artisanName = $artisanByClass[$fqcn]['name'] ?? $this->extractCommandNameFromSignature($signatureRaw, $shortName);
            $description = (string) ($artisanByClass[$fqcn]['description'] ?? $defaults['description'] ?? '');
            $schedule = $scheduledCommands[$artisanName] ?? null;

            $items[] = [
                'name'                => $artisanName,
                'cli'                 => "php artisan {$artisanName}",
                'signature'           => trim($signatureRaw) !== '' ? trim(preg_replace('/\s+/', ' ', $signatureRaw) ?? $signatureRaw) : $artisanName,
                'description'         => $description !== '' ? $description : $this->extractFileDocSummary($file),
                'class'               => $fqcn,
                'short_name'          => $shortName,
                'registered'          => isset($artisanByClass[$fqcn]),
                'trigger_type'        => $schedule !== null ? 'scheduler' : 'manual_or_vps_cron',
                'schedule_expression' => $schedule['expression'] ?? null,
                'without_overlapping' => $schedule['without_overlapping'] ?? false,
                'source_path'         => "Modules/{$moduleName}/app/Console/Commands/{$shortName}.php",
            ];
        }

        return $items;
    }

    /**
     * @param  array<string, array{expression: string, without_overlapping: bool}>  $scheduledJobs
     * @return array<int, array<string, mixed>>
     */
    private function discoverModuleJobs(string $moduleName, array $scheduledJobs): array
    {
        $files = glob(base_path("Modules/{$moduleName}/app/Jobs/*.php")) ?: [];
        sort($files);

        $items = [];
        foreach ($files as $file) {
            $shortName = pathinfo($file, PATHINFO_FILENAME);
            $fqcn = "Modules\\{$moduleName}\\Jobs\\{$shortName}";
            if (! class_exists($fqcn)) {
                continue;
            }

            $ref = new ReflectionClass($fqcn);
            if ($ref->isAbstract() || ! $ref->implementsInterface(ShouldQueue::class)) {
                continue;
            }

            $defaults = $ref->getDefaultProperties();
            $source = (string) (@file_get_contents($file) ?: '');
            $queue = $this->extractQueueName($source, $defaults);
            $schedule = $scheduledJobs[$fqcn] ?? $scheduledJobs[$shortName] ?? null;

            $items[] = [
                'class'               => $fqcn,
                'short_name'          => $shortName,
                'queue'               => $queue,
                'tries'               => isset($defaults['tries']) ? (int) $defaults['tries'] : 1,
                'timeout'             => isset($defaults['timeout']) ? (int) $defaults['timeout'] : null,
                'description'         => $this->extractFileDocSummary($file),
                'trigger_type'        => $schedule !== null ? 'scheduler' : 'event_or_api_dispatch',
                'schedule_expression' => $schedule['expression'] ?? null,
                'without_overlapping' => $schedule['without_overlapping'] ?? false,
                'source_path'         => "Modules/{$moduleName}/app/Jobs/{$shortName}.php",
            ];
        }

        return $items;
    }

    /**
     * @param  array<string, array{expression: string, without_overlapping: bool}>  $scheduledCommands
     * @param  array<string, array{expression: string, without_overlapping: bool}>  $scheduledJobs
     */
    private function collectSchedules(array &$scheduledCommands, array &$scheduledJobs): void
    {
        try {
            $schedule = app(Schedule::class);
            foreach ($schedule->events() as $event) {
                if (! $event instanceof ScheduleEvent) {
                    continue;
                }

                $meta = [
                    'expression'          => $event->expression,
                    'without_overlapping' => (bool) $event->withoutOverlapping,
                ];

                $commandStr = (string) ($event->command ?? '');
                if ($commandStr !== '' && preg_match('/artisan[\'"]?\s+([^\s\'"]+)/', $commandStr, $m)) {
                    $scheduledCommands[$m[1]] = $meta;
                }

                $desc = (string) ($event->description ?? '');
                if ($desc !== '') {
                    $scheduledJobs[$desc] = $meta;
                }
            }
        } catch (Throwable) {
            // Bỏ qua nếu Scheduler chưa khởi tạo.
        }
    }

    /**
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function collectTaskCenterAdapters(): array
    {
        if (! class_exists(TaskRunAdapterRegistry::class) || ! app()->bound(TaskRunAdapterRegistry::class)) {
            return [];
        }

        $grouped = [];
        try {
            /** @var TaskRunAdapterRegistry $registry */
            $registry = app(TaskRunAdapterRegistry::class);
            foreach ($registry->all() as $meta) {
                $moduleKey = strtolower((string) ($meta['module'] ?? ''));
                if ($moduleKey === '') {
                    continue;
                }
                $grouped[$moduleKey][] = [
                    'task_type'   => $meta['taskType'] ?? '',
                    'label'       => $meta['label'] ?? '',
                    'category'    => $meta['category'] ?? 'normal',
                    'cancellable' => (bool) ($meta['cancellable'] ?? false),
                ];
            }
        } catch (Throwable) {
            return [];
        }

        return $grouped;
    }

    /**
     * @return array{pending: int, failed: int, by_queue: array<string, int>}
     */
    private function collectQueueStats(): array
    {
        $pending = 0;
        $failed = 0;
        $byQueue = [];

        try {
            if (config('queue.default') === 'database' && Schema::hasTable('jobs')) {
                $rows = DB::table('jobs')
                    ->selectRaw('queue, COUNT(*) as total')
                    ->groupBy('queue')
                    ->get();

                foreach ($rows as $row) {
                    $count = (int) $row->total;
                    $byQueue[(string) $row->queue] = $count;
                    $pending += $count;
                }
            }

            if (Schema::hasTable('failed_jobs')) {
                $failed = DB::table('failed_jobs')->count();
            }
        } catch (Throwable) {
            // Bỏ qua nếu bảng queue chưa tồn tại.
        }

        return [
            'pending'  => $pending,
            'failed'   => $failed,
            'by_queue' => $byQueue,
        ];
    }

    private function extractCommandNameFromSignature(string $signature, string $fallback): string
    {
        $trimmed = trim($signature);
        if ($trimmed === '') {
            return $fallback;
        }

        $parts = preg_split('/\s+/', $trimmed);

        return $parts[0] ?? $fallback;
    }

    /**
     * @param  array<string, mixed>  $defaults
     */
    private function extractQueueName(string $source, array $defaults): string
    {
        if (preg_match('/onQueue\s*\([^)]*config\s*\(\s*[\'"]([^\'"]+)[\'"]\s*,\s*[\'"]([^\'"]+)[\'"]\s*\)/', $source, $m)) {
            return (string) config($m[1], $m[2]);
        }

        if (preg_match('/onQueue\s*\(\s*[\'"]([^\'"]+)[\'"]\s*\)/', $source, $m)) {
            return $m[1];
        }

        if (! empty($defaults['queue']) && is_string($defaults['queue'])) {
            return $defaults['queue'];
        }

        return 'default';
    }

    private function extractFileDocSummary(string $filePath): string
    {
        $content = (string) (@file_get_contents($filePath) ?: '');
        if (preg_match('/CHỨC NĂNG FILE:\s*(.+?)(?:={5,}|\*\/)/s', $content, $m)) {
            $lines = array_map(
                static fn (string $l): string => trim(ltrim(trim($l), '*')),
                explode("\n", trim($m[1]))
            );
            $joined = trim(implode(' ', array_filter($lines)));
            if ($joined !== '') {
                return $joined;
            }
        }

        return '';
    }
}
