<?php

namespace Modules\AiAgentStudio\Console\Commands;

use Illuminate\Console\Command;
use Modules\AiAgentStudio\Services\Learning\LearningHealthDiagnosticsService;
use Modules\AiAgentStudio\Services\Learning\LearningReplayEvaluatorService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Artisan Command chạy Replay A/B & kiểm tra sức khỏe
 * hệ thống tự học (`php artisan ai-learning:replay-eval`).
 * =====================================================================
 */
class RunLearningReplayCommand extends Command
{
    protected $signature = 'ai-learning:replay-eval
        {--agent= : ID của AI Agent cần kiểm chứng}
        {--domain=chuyen_mon_tu_van : Nhóm tri thức}
        {--mode=prompt_only : Chế độ chạy (prompt_only hoặc llm_ab)}
        {--limit=30 : Số ca kiểm thử tối đa}';

    protected $description = 'Chạy kiểm chứng Replay A/B trên bộ ca chuẩn và báo cáo trạng thái cổng chuyển đổi pgvector.';

    public function handle(
        LearningReplayEvaluatorService $evaluator,
        LearningHealthDiagnosticsService $diagnostics,
    ): int {
        $health = $diagnostics->inspect();
        $vec = $health['vector_index'];

        $this->line(sprintf(
            'Vector Index [%s]: %d / %d (%s%%) — %s',
            $vec['active_driver'],
            $vec['total_vectors'],
            $vec['switch_threshold'],
            $vec['usage_percent'],
            $vec['recommendation'],
        ));

        $run = $evaluator->runReplay([
            'ai_agent_id'      => $this->option('agent') ? (int) $this->option('agent') : null,
            'knowledge_domain' => (string) $this->option('domain'),
            'mode'             => (string) $this->option('mode'),
            'limit'            => max(1, (int) $this->option('limit')),
        ]);

        $m = $run->metrics_json ?? [];
        $this->info(sprintf(
            'Replay Run #%d (%s): %d ca | QA@10: %s | Khớp Scenario: %d ca | Vi phạm an toàn: %d | Khuyến nghị: %s',
            $run->id,
            $run->mode,
            (int) ($m['total_cases'] ?? 0),
            $m['qa_top10_hit_rate'] !== null ? ($m['qa_top10_hit_rate'] . '%') : 'N/A',
            (int) ($m['cases_matched_scenario'] ?? 0),
            (int) ($m['safety_violation_count'] ?? 0),
            $run->recommendation,
        ));

        return self::SUCCESS;
    }
}
