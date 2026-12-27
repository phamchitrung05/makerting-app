<?php

namespace Modules\AiAgentStudio\Services\Learning;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\AiAgentStudio\Enums\EpisodeStatus;
use Modules\AiAgentStudio\Enums\ScenarioStatus;
use Modules\AiAgentStudio\Models\AiClusterMember;
use Modules\AiAgentStudio\Models\AiClusterRun;
use Modules\AiAgentStudio\Models\AiLearningEpisode;
use Modules\AiAgentStudio\Models\AiLearningVector;
use Modules\AiAgentStudio\Models\AiScenario;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ khám phá Tình huống mới theo lô (HDBSCAN + LLM)
 * (`ScenarioDiscoveryService`) — chỉ chạy ngoài luồng chat realtime.
 * =====================================================================
 *
 * Quy trình 4 bước:
 * 1. Tải các `AiLearningEpisode` chưa gán Scenario đã có vector (`entity_type = episode`).
 * 2. Gọi Python `/api/learning/cluster` (HDBSCAN) gom cụm & tách nhiễu.
 * 3. Lưu `AiClusterRun` + `AiClusterMember` để truy vết minh bạch.
 * 4. Với mỗi cụm đạt ngưỡng `min_distinct_boxes` độc lập -> tổng hợp thành
 *    1 `AiScenario` trạng thái `draft` chờ duyệt (TUYỆT ĐỐI không tự ghi đè
 *    Scenario đã duyệt!).
 * =====================================================================
 */
class ScenarioDiscoveryService
{
    public function __construct(
        private readonly LearningEngineClient $learningEngine,
        private readonly ScenarioLifecycleService $lifecycle,
        private readonly ?CoreAiGatewayContract $aiGateway = null,
    ) {}

    /**
     * CHỨC NĂNG: Chạy 1 lượt phân cụm HDBSCAN và sinh các Thẻ Tình huống nháp chờ duyệt.
     *
     * @param  array<string, mixed>  $options
     * @return array{cluster_run: AiClusterRun, scenarios: list<AiScenario>, message: string}
     */
    public function discover(array $options = [], ?int $initiatedBy = null): array
    {
        $domain = trim((string) ($options['knowledge_domain'] ?? 'chuyen_mon_tu_van')) ?: 'chuyen_mon_tu_van';
        $minClusterSize = max(2, (int) ($options['min_cluster_size'] ?? 3));
        $minSamples = max(1, (int) ($options['min_samples'] ?? 2));
        $minDistinctBoxes = max(2, (int) ($options['min_distinct_boxes'] ?? 3));
        $maxPerConv = max(1, (int) ($options['max_per_conversation'] ?? 3));

        $episodes = AiLearningEpisode::query()
            ->where('knowledge_domain', $domain)
            ->whereIn('status', [EpisodeStatus::Unassigned->value])
            ->whereNull('assigned_scenario_id')
            ->latest('id')
            ->limit(1500)
            ->get();

        if ($episodes->count() < $minClusterSize) {
            $run = AiClusterRun::query()->create([
                'knowledge_domain' => $domain,
                'algorithm'        => 'hdbscan',
                'params_json'      => compact('minClusterSize', 'minSamples', 'minDistinctBoxes', 'maxPerConv'),
                'episodes_count'   => $episodes->count(),
                'status'           => 'skipped_insufficient_data',
                'summary_json'     => ['reason' => "Cần ít nhất {$minClusterSize} episode chưa phân cụm (hiện có {$episodes->count()})."],
                'initiated_by'     => $initiatedBy,
            ]);

            return [
                'cluster_run' => $run,
                'scenarios'   => [],
                'message'     => "Chưa đủ dữ liệu để phân cụm (cần tối thiểu {$minClusterSize} episode, hiện có {$episodes->count()}).",
            ];
        }

        $vectorsByEp = AiLearningVector::query()
            ->where('entity_type', AiLearningVector::TYPE_EPISODE)
            ->whereIn('entity_id', $episodes->pluck('id')->all())
            ->get()
            ->keyBy('entity_id');

        $profileKey = 'default';
        $clusterPayload = [];
        $epById = $episodes->keyBy('id');
        foreach ($episodes as $ep) {
            $vecRow = $vectorsByEp->get($ep->id);
            if ($vecRow === null) {
                continue;
            }
            $vec = $vecRow->unpackVector();
            if (count($vec) < 2) {
                continue;
            }
            $profileKey = (string) $vecRow->profile_key;
            $clusterPayload[] = [
                'id'                  => (int) $ep->id,
                'conversation_id'     => $ep->conversation_id !== null ? (int) $ep->conversation_id : null,
                'was_staff_corrected' => (bool) $ep->was_staff_corrected,
                'outcome'             => (string) ($ep->outcome ?: 'unknown'),
                'vector'              => $vec,
            ];
        }

        $clusterRes = $this->learningEngine->clusterEpisodes(
            episodes: $clusterPayload,
            minClusterSize: $minClusterSize,
            minSamples: $minSamples,
            maxPerConversation: $maxPerConv,
            maxRepresentatives: 5,
        );

        /** @var AiClusterRun $run */
        $run = DB::transaction(static function () use (
            $domain, $profileKey, $clusterRes, $clusterPayload, $minClusterSize, $minSamples, $minDistinctBoxes, $maxPerConv, $initiatedBy
        ): AiClusterRun {
            $r = AiClusterRun::query()->create([
                'knowledge_domain' => $domain,
                'profile_key'      => $profileKey,
                'algorithm'        => (string) ($clusterRes['algorithm'] ?? 'hdbscan'),
                'params_json'      => compact('minClusterSize', 'minSamples', 'minDistinctBoxes', 'maxPerConv'),
                'episodes_count'   => count($clusterPayload),
                'clusters_found'   => count($clusterRes['clusters']),
                'noise_count'      => (int) ($clusterRes['noise_count'] ?? 0),
                'elapsed_ms'       => (float) ($clusterRes['elapsed_ms'] ?? 0.0),
                'status'           => 'completed',
                'initiated_by'     => $initiatedBy,
            ]);

            foreach ($clusterRes['members'] as $m) {
                AiClusterMember::query()->create([
                    'cluster_run_id'      => (int) $r->id,
                    'episode_id'          => (int) $m['episode_id'],
                    'cluster_label'       => (int) $m['cluster_label'],
                    'is_noise'            => (bool) ($m['is_noise'] ?? false),
                    'membership_prob'     => (float) ($m['membership_prob'] ?? 0.0),
                    'is_representative'   => (bool) ($m['is_representative'] ?? false),
                    'representative_role' => $m['representative_role'] ?? null,
                ]);
            }

            return $r;
        });

        $membersByCluster = collect($clusterRes['members'])
            ->filter(static fn (array $m): bool => ! ($m['is_noise'] ?? false) && (int) ($m['cluster_label'] ?? -1) >= 0)
            ->groupBy('cluster_label');

        $createdScenarios = [];
        foreach ($clusterRes['clusters'] as $cluster) {
            $distinctBoxes = (int) ($cluster['distinct_conversation_count'] ?? 0);
            if ($distinctBoxes < $minDistinctBoxes) {
                continue;
            }

            $label = (int) $cluster['cluster_label'];
            $repIds = array_map('intval', is_array($cluster['representative_episode_ids'] ?? null) ? $cluster['representative_episode_ids'] : []);
            $repEpisodes = collect($repIds)->map(static fn (int $id) => $epById->get($id))->filter()->values();
            if ($repEpisodes->isEmpty()) {
                continue;
            }

            $synthesized = $this->synthesizeScenarioDraft($repEpisodes, $distinctBoxes);
            $scenario = $this->lifecycle->createScenario(array_merge($synthesized, [
                'knowledge_domain'      => $domain,
                'status'                => ScenarioStatus::Draft->value,
                'source_cluster_run_id' => (int) $run->id,
                'source_cluster_label'  => $label,
                'distinct_box_count'    => $distinctBoxes,
                'change_note'           => "Đề xuất tự động từ HDBSCAN Run #{$run->id} (Cụm #{$label}, {$distinctBoxes} box Zalo)",
            ]), $initiatedBy);

            // Gắn liên kết các episode trong cụm vào Scenario nháp để nhân viên kiểm tra bằng chứng
            $clusterEpIds = collect($membersByCluster->get($label, []))
                ->pluck('episode_id')
                ->map(static fn ($v): int => (int) $v)
                ->all();

            if ($clusterEpIds !== []) {
                AiLearningEpisode::query()
                    ->whereIn('id', $clusterEpIds)
                    ->update([
                        'assigned_scenario_id' => (int) $scenario->id,
                        'status'               => EpisodeStatus::Clustered->value,
                    ]);
            }

            $createdScenarios[] = $scenario;
        }

        $run->update([
            'draft_scenarios_created' => count($createdScenarios),
            'summary_json'            => [
                'clusters_found'          => count($clusterRes['clusters']),
                'draft_scenarios_created' => count($createdScenarios),
                'noise_count'             => (int) ($clusterRes['noise_count'] ?? 0),
            ],
        ]);

        return [
            'cluster_run' => $run->fresh(),
            'scenarios'   => $createdScenarios,
            'message'     => sprintf(
                'Phân cụm xong %d episode: tìm thấy %d cụm, tạo %d thẻ Tình huống nháp chờ duyệt (%d điểm nhiễu).',
                count($clusterPayload),
                count($clusterRes['clusters']),
                count($createdScenarios),
                (int) ($clusterRes['noise_count'] ?? 0),
            ),
        ];
    }

    /**
     * CHỨC NĂNG: Gọi LLM tổng hợp Thẻ Tình huống nháp từ các mẫu đại diện (fallback template nếu không gọi được LLM).
     *
     * @param  Collection<int, AiLearningEpisode>  $repEpisodes
     * @return array<string, mixed>
     */
    private function synthesizeScenarioDraft(Collection $repEpisodes, int $distinctBoxes): array
    {
        $gateway = $this->aiGateway ?? (app()->bound(CoreAiGatewayContract::class) ? app(CoreAiGatewayContract::class) : null);

        if ($gateway !== null && Schema::hasTable('ai_models')) {
            try {
                $lines = [];
                foreach ($repEpisodes as $idx => $ep) {
                    $sigs = is_array($ep->signals_json) ? implode(', ', $ep->signals_json) : '';
                    $lines[] = sprintf(
                        "Mẫu #%d (Box #%s | Kết quả: %s | Nhân viên sửa AI: %s):\n- Bối cảnh trước: %s\n- Tín hiệu: %s\n- Hành động nhân viên: %s\n- Trích đoạn: %s",
                        $idx + 1,
                        (string) ($ep->conversation_id ?? 'N/A'),
                        (string) ($ep->outcome ?: 'unknown'),
                        $ep->was_staff_corrected ? 'CÓ' : 'Không',
                        (string) $ep->context_before,
                        $sigs,
                        (string) ($ep->observed_action ?? ''),
                        (string) ($ep->staff_response_excerpt ?? ''),
                    );
                }

                $schema = [
                    'type'                 => 'object',
                    'additionalProperties' => false,
                    'properties'           => [
                        'title'           => ['type' => 'string'],
                        'trigger_summary' => ['type' => 'string'],
                        'signals'         => ['type' => 'array', 'items' => ['type' => 'string']],
                        'exclusions'      => ['type' => 'array', 'items' => ['type' => 'string']],
                        'do_guidelines'   => ['type' => 'string'],
                        'dont_guidelines' => ['type' => 'string'],
                    ],
                    'required'             => ['title', 'trigger_summary', 'signals', 'exclusions', 'do_guidelines', 'dont_guidelines'],
                ];

                $req = new AiStructuredRequest(
                    messages: [
                        [
                            'role'    => 'system',
                            'content' => 'Bạn là Chuyên gia huấn luyện kỹ năng tư vấn bán hàng in ấn. Hãy tổng hợp các ví dụ hội thoại cùng nhóm thành 1 Thẻ Kinh nghiệm Tình huống ngắn gọn, tự nhiên. TUYỆT ĐỐI KHÔNG chứa số tiền/giá cụ thể hay hứa miễn phí thiết kế/ship (giá luôn lấy từ Product/Tool). Trả JSON thuần.',
                        ],
                        [
                            'role'    => 'user',
                            'content' => "Tổng hợp {$distinctBoxes} box Zalo đại diện sau thành 1 Thẻ Tình huống:\n\n" . implode("\n\n", $lines),
                        ],
                    ],
                    schema: $schema,
                    options: ['temperature' => 0.2, 'max_tokens' => 900, 'timeout' => 45],
                    module: 'ai_agent_studio',
                    operation: 'scenario_synthesis',
                );

                $res = $gateway->executeStructured($req);
                if (is_array($res->data) && ! empty($res->data['title']) && ! empty($res->data['do_guidelines'])) {
                    return [
                        'title'           => (string) $res->data['title'],
                        'trigger_summary' => (string) ($res->data['trigger_summary'] ?? $repEpisodes->first()->context_before),
                        'signals'         => is_array($res->data['signals'] ?? null) ? $res->data['signals'] : [],
                        'exclusions'      => is_array($res->data['exclusions'] ?? null) ? $res->data['exclusions'] : [],
                        'do_guidelines'   => (string) $res->data['do_guidelines'],
                        'dont_guidelines' => (string) ($res->data['dont_guidelines'] ?? ''),
                        'examples'        => $repEpisodes->take(3)->map(static fn (AiLearningEpisode $e): string => (string) ($e->staff_response_excerpt ?: $e->observed_action ?: $e->context_before))->values()->all(),
                    ];
                }
            } catch (Throwable) {
                // Fallback sang tổng hợp cấu trúc an toàn không cần LLM
            }
        }

        // Fallback mẫu cấu trúc khi LLM chưa sẵn sàng
        $allSignals = $repEpisodes->flatMap(static fn (AiLearningEpisode $e): array => is_array($e->signals_json) ? $e->signals_json : [])
            ->countBy()
            ->sortDesc()
            ->keys()
            ->take(5)
            ->values()
            ->all();

        $first = $repEpisodes->first();
        $actions = $repEpisodes->pluck('observed_action')->filter()->unique()->take(3)->values()->all();

        return [
            'title'           => 'Tình huống phát hiện (' . ($allSignals !== [] ? implode(', ', array_slice($allSignals, 0, 2)) : "{$distinctBoxes} box") . ')',
            'trigger_summary' => (string) ($first?->context_before ?? 'Tình huống lặp lại qua nhiều cuộc hội thoại khách hàng.'),
            'signals'         => $allSignals,
            'exclusions'      => ['Khách cũ đã có file sẵn và chỉ yêu cầu in lại'],
            'do_guidelines'   => $actions !== []
                ? ('Áp dụng cách xử lý đã quan sát: ' . implode('; ', $actions) . '.')
                : 'Tư vấn nhẹ nhàng theo bối cảnh, ưu tiên trả lời thẳng câu hỏi khách đang quan tâm.',
            'dont_guidelines' => 'Không tự ý báo giá ngoài bảng Product/Tool; không hứa miễn phí thiết kế; không hỏi dồn nhiều thông tin cùng lúc.',
            'examples'        => $repEpisodes->take(3)->map(static fn (AiLearningEpisode $e): string => (string) ($e->staff_response_excerpt ?: $e->context_before))->values()->all(),
        ];
    }
}
