<?php

namespace Modules\AiWorkflow\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Services\AiWorkflowService;
use Modules\Core\Contracts\SystemWorkflowRegistryContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo và xuất bản các quy trình hệ thống do module khai báo.
 * =====================================================================
 *
 * Chỉ tạo khi `code` chưa từng có (kể cả đã xóa mềm). Chạy lại nhiều lần
 * không ghi đè phần chủ shop đã chỉnh.
 * =====================================================================
 */
class InstallSystemWorkflowsCommand extends Command
{
    protected $signature = 'ai-workflow:install-system';

    protected $description = 'Tạo các quy trình hệ thống còn thiếu, không ghi đè quy trình đã có.';

    /** CHỨC NĂNG: Tạo quy trình còn thiếu. TRANSACTION: tạo và xuất bản từng quy trình cùng lúc. */
    public function handle(SystemWorkflowRegistryContract $registry, AiWorkflowService $workflows): int
    {
        foreach ($registry->all() as $code => $definition) {
            if (AiWorkflow::withTrashed()->where('code', $code)->exists()) {
                $this->line("Đã có `{$code}`, giữ nguyên.");

                continue;
            }

            DB::transaction(static function () use ($code, $definition, $workflows): void {
                $workflow = $workflows->create(['code' => $code] + $definition());
                $workflow->update(['is_system' => true]);
                $workflows->publish($workflow, null, 'Tạo quy trình hệ thống');
            });
            $this->info("Đã tạo và xuất bản `{$code}`.");
        }

        return self::SUCCESS;
    }
}
