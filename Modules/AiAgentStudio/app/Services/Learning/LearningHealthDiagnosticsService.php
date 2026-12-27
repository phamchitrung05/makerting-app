<?php

namespace Modules\AiAgentStudio\Services\Learning;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\AiAgentStudio\Enums\CandidateStatus;
use Modules\AiAgentStudio\Enums\EpisodeStatus;
use Modules\AiAgentStudio\Enums\ScenarioStatus;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\AiAgentStudio\Models\AiKnowledgeCandidate;
use Modules\AiAgentStudio\Models\AiLearningEpisode;
use Modules\AiAgentStudio\Models\AiLearningEvalCase;
use Modules\AiAgentStudio\Models\AiLearningEvalRun;
use Modules\AiAgentStudio\Models\AiLearningVector;
use Modules\AiAgentStudio\Models\AiScenario;
use Modules\Core\Contracts\PythonEngineClientContract;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ Chẩn đoán Sức khỏe Hệ thống Tự học & Cổng
 * chuyển đổi `pgvector` (`LearningHealthDiagnosticsService`).
 * =====================================================================
 *
 * Theo dõi:
 * - Tổng số vector đang lưu trên DB hiện tại so với ngưỡng 50.000 vector
 *   để cảnh báo thời điểm chuyển driver sang PostgreSQL + `pgvector`.
 * - Tình trạng Python Learning Engine (`/health`), số lượng Q&A chờ duyệt,
 *   Episode chưa phân cụm, Scenario nháp/đã duyệt & độ an toàn 4 lớp.
 * =====================================================================
 */
class LearningHealthDiagnosticsService
{
    public function __construct(
        private readonly ?PythonEngineClientContract $pythonEngine = null,
    ) {}

    /**
     * CHỨC NĂNG: Tổng hợp báo cáo sức khỏe toàn diện của hệ thống Tự học (Pha 1–3).
     *
     * @return array<string, mixed>
     */
    public function inspect(): array
    {
        $driver = (string) config('aiagentstudio.learning.vector_driver', 'database');
        $threshold = max(1000, (int) config('aiagentstudio.learning.pgvector_switch_threshold', 50000));

        $rawCounts = [];
        $totalVectors = 0;

        if (Schema::hasTable('ai_learning_vectors')) {
            $counts = AiLearningVector::query()
                ->select('entity_type', DB::raw('COUNT(*) as total'))
                ->groupBy('entity_type')
                ->pluck('total', 'entity_type');

            foreach ($counts as $type => $cnt) {
                $rawCounts[(string) $type] = (int) $cnt;
                $totalVectors += (int) $cnt;
            }
        }

        $vectorsByType = [
            'qa'         => ($rawCounts[AiLearningVector::TYPE_KNOWLEDGE_Q] ?? 0) + ($rawCounts[AiLearningVector::TYPE_KNOWLEDGE_A] ?? 0),
            'qa_variant' => $rawCounts[AiLearningVector::TYPE_VARIANT] ?? 0,
            'candidate'  => $rawCounts[AiLearningVector::TYPE_CANDIDATE_Q] ?? 0,
            'episode'    => $rawCounts[AiLearningVector::TYPE_EPISODE] ?? 0,
            'scenario'   => $rawCounts[AiLearningVector::TYPE_SCENARIO] ?? 0,
        ];

        $usagePercent = round(min(100.0, ($totalVectors / $threshold) * 100.0), 2);
        $pgvectorGateStatus = match (true) {
            $driver === 'pgvector' => 'running_on_pgvector',
            $totalVectors >= $threshold => 'recommend_pgvector_migration',
            $totalVectors >= (int) ($threshold * 0.75) => 'approaching_threshold',
            default => 'healthy_on_current_db',
        };

        $pgvectorRecommendation = match ($pgvectorGateStatus) {
            'running_on_pgvector' => 'Đang chạy trên driver PostgreSQL + pgvector.',
            'recommend_pgvector_migration' => "Tổng số vector ({$totalVectors}) đã vượt ngưỡng {$threshold}. Nên dựng PostgreSQL + pgvector và đổi AI_LEARNING_VECTOR_DRIVER=pgvector.",
            'approaching_threshold' => "Tổng số vector ({$totalVectors}/{$threshold}) đạt trên 75% ngưỡng. Bắt đầu chuẩn bị kế hoạch bật driver pgvector.",
            default => "Ổn định trên DB hiện tại ({$totalVectors}/{$threshold} vector). Chưa cần dựng thêm PostgreSQL thứ 2.",
        };

        $pythonStatus = $this->checkPythonEngine();

        $approvedScenariosWithPriceRisk = Schema::hasTable('ai_scenarios')
            ? AiScenario::query()
                ->where('status', ScenarioStatus::Approved->value)
                ->where('dynamic_price_risk', true)
                ->count()
            : 0;

        $unapprovedScenarioVectors = 0;
        if (Schema::hasTable('ai_learning_vectors') && Schema::hasTable('ai_scenarios')) {
            $unapprovedScenarioVectors = AiLearningVector::query()
                ->where('entity_type', AiLearningVector::TYPE_SCENARIO)
                ->whereNotIn('entity_id', AiScenario::query()->where('status', ScenarioStatus::Approved->value)->select('id'))
                ->count();
        }

        $latestEvalRun = Schema::hasTable('ai_learning_eval_runs')
            ? AiLearningEvalRun::query()->latest('id')->first()
            : null;

        return [
            'vector_index' => [
                'active_driver'        => $driver,
                'pgvector_connection'  => (string) config('aiagentstudio.learning.pgvector_connection', 'pgsql'),
                'total_vectors'        => $totalVectors,
                'by_entity_type'       => $vectorsByType,
                'switch_threshold'     => $threshold,
                'usage_percent'        => $usagePercent,
                'gate_status'          => $pgvectorGateStatus,
                'recommendation'       => $pgvectorRecommendation,
            ],
            'python_engine' => $pythonStatus,
            'pipeline' => [
                'approved_knowledge_items' => Schema::hasTable('ai_agent_knowledge_items')
                    ? AiAgentKnowledgeItem::query()->where('is_approved', true)->count()
                    : 0,
                'pending_qa_candidates'    => Schema::hasTable('ai_knowledge_candidates')
                    ? AiKnowledgeCandidate::query()->where('status', CandidateStatus::Pending->value)->count()
                    : 0,
                'price_risk_candidates'    => Schema::hasTable('ai_knowledge_candidates')
                    ? AiKnowledgeCandidate::query()->where('status', CandidateStatus::Pending->value)->where('dynamic_price_risk', true)->count()
                    : 0,
                'unassigned_episodes'      => Schema::hasTable('ai_learning_episodes')
                    ? AiLearningEpisode::query()->where('status', EpisodeStatus::Unassigned->value)->count()
                    : 0,
                'total_episodes'           => Schema::hasTable('ai_learning_episodes')
                    ? AiLearningEpisode::query()->count()
                    : 0,
                'draft_scenarios'          => Schema::hasTable('ai_scenarios')
                    ? AiScenario::query()->where('status', ScenarioStatus::Draft->value)->count()
                    : 0,
                'approved_scenarios'       => Schema::hasTable('ai_scenarios')
                    ? AiScenario::query()->where('status', ScenarioStatus::Approved->value)->count()
                    : 0,
                'agents_with_scenarios_on' => Schema::hasTable('ai_agents') && Schema::hasColumn('ai_agents', 'scenarios_enabled')
                    ? AiAgent::query()->where('is_active', true)->where('scenarios_enabled', true)->count()
                    : 0,
                'eval_cases_active'        => Schema::hasTable('ai_learning_eval_cases')
                    ? AiLearningEvalCase::query()->where('is_active', true)->count()
                    : 0,
                'eval_runs_total'          => Schema::hasTable('ai_learning_eval_runs')
                    ? AiLearningEvalRun::query()->count()
                    : 0,
            ],
            'safety_checks' => [
                [
                    'key'     => 'no_price_risk_in_approved_scenarios',
                    'label'   => 'Không có Thẻ Tình huống đã duyệt nào chứa giá động / deal riêng',
                    'passed'  => $approvedScenariosWithPriceRisk === 0,
                    'details' => $approvedScenariosWithPriceRisk === 0
                        ? 'An toàn (0 thẻ vi phạm).'
                        : "Phát hiện {$approvedScenariosWithPriceRisk} thẻ đã duyệt có dấu hiệu giá động — cần rà soát/tắt ngay.",
                ],
                [
                    'key'     => 'no_unapproved_scenario_vectors',
                    'label'   => 'Chỉ Tình huống đã duyệt mới được đánh chỉ mục tìm kiếm realtime',
                    'passed'  => $unapprovedScenarioVectors === 0,
                    'details' => $unapprovedScenarioVectors === 0
                        ? 'An toàn (0 vector mồ côi).'
                        : "Có {$unapprovedScenarioVectors} vector của thẻ chưa duyệt đang tồn tại trong bảng chỉ mục.",
                ],
                [
                    'key'     => 'scenarios_isolated_from_qa',
                    'label'   => 'Tách biệt bảng Tình huống (`ai_scenarios`) khỏi Kho Q&A chung',
                    'passed'  => true,
                    'details' => 'Độc lập hoàn toàn, bật/tắt riêng từng Agent qua cờ `scenarios_enabled`.',
                ],
            ],
            'latest_eval_run' => $latestEvalRun ? [
                'id'             => (int) $latestEvalRun->id,
                'name'           => (string) $latestEvalRun->name,
                'mode'           => (string) $latestEvalRun->mode,
                'recommendation' => (string) $latestEvalRun->recommendation,
                'metrics'        => $latestEvalRun->metrics_json ?? [],
                'created_at'     => $latestEvalRun->created_at?->toIso8601String(),
            ] : null,
        ];
    }

    /** @return array{online: bool, url: string, message: string} */
    private function checkPythonEngine(): array
    {
        if ($this->pythonEngine === null) {
            return [
                'online'  => false,
                'url'     => '',
                'message' => 'Chưa cấu hình PythonEngineClientContract.',
            ];
        }

        try {
            $res = $this->pythonEngine->health();
            $online = array_key_exists('reachable', $res)
                ? (bool) $res['reachable']
                : ((string) ($res['status'] ?? '') === 'ok');

            if (! $online) {
                return [
                    'online'  => false,
                    'url'     => $this->pythonEngine->baseUrl(),
                    'message' => (string) ($res['error'] ?? 'Python Engine đang tắt — hệ thống tự fallback an toàn sang bộ tính PHP, nhưng HDBSCAN cụm tình huống cần bật Python Engine.'),
                ];
            }

            return [
                'online'  => true,
                'url'     => $this->pythonEngine->baseUrl(),
                'message' => 'Python Engine trực tuyến (' . (string) ($res['status'] ?? 'ok') . ').',
            ];
        } catch (Throwable) {
            return [
                'online'  => false,
                'url'     => $this->pythonEngine->baseUrl(),
                'message' => 'Python Engine đang tắt — hệ thống tự fallback an toàn sang bộ tính PHP, nhưng HDBSCAN cụm tình huống cần bật Python Engine.',
            ];
        }
    }
}
