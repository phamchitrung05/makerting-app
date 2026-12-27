<?php

namespace Modules\AiAgentStudio\Services\Learning;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\AiAgentStudio\Contracts\VectorIndexContract;
use Modules\AiAgentStudio\Enums\EpisodeStatus;
use Modules\AiAgentStudio\Enums\ScenarioStatus;
use Modules\AiAgentStudio\Models\AiLearningEpisode;
use Modules\AiAgentStudio\Models\AiLearningVector;
use Modules\AiAgentStudio\Models\AiScenario;
use Modules\AiAgentStudio\Models\AiScenarioAgentBinding;
use Modules\AiAgentStudio\Models\AiScenarioVersion;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service quản lý vòng đời Thẻ Tình huống (`AiScenario`):
 * tạo mới, chỉnh sửa kèm lưu phiên bản (`ai_scenario_versions`), duyệt,
 * tắt nhanh, khôi phục phiên bản cũ (rollback) và gắn riêng theo Agent.
 * =====================================================================
 */
class ScenarioLifecycleService
{
    public function __construct(
        private readonly VectorIndexContract $vectorIndex,
        private readonly KnowledgeVectorSyncService $vectorSync,
        private readonly QaCandidateAnalyzerService $qaAnalyzer,
    ) {}

    /**
     * CHỨC NĂNG: Tạo Thẻ Tình huống mới (nháp hoặc duyệt) kèm bản ghi Version 1.
     *
     * @param  array<string, mixed>  $data
     */
    public function createScenario(array $data, ?int $userId = null): AiScenario
    {
        $title = trim((string) ($data['title'] ?? ''));
        $trigger = trim((string) ($data['trigger_summary'] ?? ''));
        $doGuide = trim((string) ($data['do_guidelines'] ?? ''));
        if ($title === '' || $trigger === '' || $doGuide === '') {
            throw new InvalidArgumentException('Thẻ Tình huống cần có đủ Tên, Mô tả nhận diện và Hướng dẫn nên làm.');
        }

        $dontGuide = isset($data['dont_guidelines']) ? trim((string) $data['dont_guidelines']) ?: null : null;
        $priceCheck = $this->qaAnalyzer->normalizeAndInspect($trigger, $doGuide . ' ' . ($dontGuide ?? ''));

        $scenario = DB::transaction(function () use ($data, $title, $trigger, $doGuide, $dontGuide, $priceCheck, $userId): AiScenario {
            $rawStatus = (string) ($data['status'] ?? ScenarioStatus::Draft->value);
            $status = in_array($rawStatus, ScenarioStatus::values(), true)
                ? $rawStatus
                : ScenarioStatus::Draft->value;

            $sc = AiScenario::query()->create([
                'code'                  => $this->generateUniqueCode(),
                'knowledge_domain'      => trim((string) ($data['knowledge_domain'] ?? 'chuyen_mon_tu_van')) ?: 'chuyen_mon_tu_van',
                'title'                 => Str::limit($title, 250, ''),
                'trigger_summary'       => $trigger,
                'signals_json'          => $this->normalizeList($data['signals'] ?? $data['signals_json'] ?? []),
                'exclusions_json'       => $this->normalizeList($data['exclusions'] ?? $data['exclusions_json'] ?? []),
                'do_guidelines'         => $doGuide,
                'dont_guidelines'       => $dontGuide,
                'examples_json'         => is_array($data['examples'] ?? $data['examples_json'] ?? null)
                    ? array_values($data['examples'] ?? $data['examples_json'])
                    : [],
                'counter_examples_json' => is_array($data['counter_examples'] ?? $data['counter_examples_json'] ?? null)
                    ? array_values($data['counter_examples'] ?? $data['counter_examples_json'])
                    : [],
                'status'                => $status,
                'active_version_number' => 1,
                'source_cluster_run_id' => isset($data['source_cluster_run_id']) ? (int) $data['source_cluster_run_id'] : null,
                'source_cluster_label'  => isset($data['source_cluster_label']) ? (int) $data['source_cluster_label'] : null,
                'distinct_box_count'    => max(0, (int) ($data['distinct_box_count'] ?? 0)),
                'dynamic_price_risk'    => (bool) $priceCheck['dynamic_price_risk'],
                'approved_by'           => $status === ScenarioStatus::Approved->value ? $userId : null,
                'approved_at'           => $status === ScenarioStatus::Approved->value ? now() : null,
                'created_by'            => $userId,
            ]);

            AiScenarioVersion::query()->create([
                'scenario_id'    => (int) $sc->id,
                'version_number' => 1,
                'snapshot_json'  => $sc->toVersionSnapshot(),
                'change_note'    => (string) ($data['change_note'] ?? 'Khởi tạo thẻ tình huống'),
                'created_by'     => $userId,
            ]);

            if (is_array($data['agent_ids'] ?? null)) {
                $this->syncAgentBindings($sc, $data['agent_ids']);
            }

            return $sc->fresh(['versions', 'agentBindings']);
        });

        $this->syncScenarioVector($scenario);

        return $scenario;
    }

    /**
     * CHỨC NĂNG: Cập nhật nội dung Thẻ Tình huống và tự động tăng `version_number` lưu bản chụp mới.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateScenario(AiScenario $scenario, array $data, ?int $userId = null): AiScenario
    {
        $updated = DB::transaction(function () use ($scenario, $data, $userId): AiScenario {
            $patch = [];
            foreach (['title', 'trigger_summary', 'do_guidelines', 'dont_guidelines', 'knowledge_domain'] as $f) {
                if (array_key_exists($f, $data)) {
                    $patch[$f] = is_string($data[$f]) ? trim($data[$f]) : $data[$f];
                }
            }
            if (array_key_exists('signals', $data) || array_key_exists('signals_json', $data)) {
                $patch['signals_json'] = $this->normalizeList($data['signals'] ?? $data['signals_json'] ?? []);
            }
            if (array_key_exists('exclusions', $data) || array_key_exists('exclusions_json', $data)) {
                $patch['exclusions_json'] = $this->normalizeList($data['exclusions'] ?? $data['exclusions_json'] ?? []);
            }
            if (array_key_exists('examples', $data) || array_key_exists('examples_json', $data)) {
                $raw = $data['examples'] ?? $data['examples_json'] ?? [];
                $patch['examples_json'] = is_array($raw) ? array_values($raw) : [];
            }
            if (array_key_exists('counter_examples', $data) || array_key_exists('counter_examples_json', $data)) {
                $raw = $data['counter_examples'] ?? $data['counter_examples_json'] ?? [];
                $patch['counter_examples_json'] = is_array($raw) ? array_values($raw) : [];
            }

            $scenario->fill($patch);
            $priceCheck = $this->qaAnalyzer->normalizeAndInspect(
                (string) $scenario->trigger_summary,
                (string) $scenario->do_guidelines . ' ' . (string) ($scenario->dont_guidelines ?? ''),
            );
            $scenario->dynamic_price_risk = (bool) $priceCheck['dynamic_price_risk'];

            $nextVer = ((int) ($scenario->versions()->max('version_number') ?? $scenario->active_version_number)) + 1;
            $scenario->active_version_number = $nextVer;
            $scenario->save();

            AiScenarioVersion::query()->create([
                'scenario_id'    => (int) $scenario->id,
                'version_number' => $nextVer,
                'snapshot_json'  => $scenario->toVersionSnapshot(),
                'change_note'    => trim((string) ($data['change_note'] ?? 'Chỉnh sửa nội dung tình huống')),
                'created_by'     => $userId,
            ]);

            if (array_key_exists('agent_ids', $data) && is_array($data['agent_ids'])) {
                $this->syncAgentBindings($scenario, $data['agent_ids']);
            }

            return $scenario->fresh(['versions', 'agentBindings']);
        });

        $this->syncScenarioVector($updated);

        return $updated;
    }

    /**
     * CHỨC NĂNG: Phê duyệt Thẻ Tình huống để bắt đầu áp dụng cho các Agent đã gắn.
     *
     * @param  list<int>|null  $agentIds
     */
    public function approve(AiScenario $scenario, ?int $userId = null, ?array $agentIds = null): AiScenario
    {
        $approved = DB::transaction(function () use ($scenario, $userId, $agentIds): AiScenario {
            $scenario->update([
                'status'      => ScenarioStatus::Approved->value,
                'approved_by' => $userId,
                'approved_at' => now(),
            ]);

            if ($agentIds !== null) {
                $this->syncAgentBindings($scenario, $agentIds);
            }

            AiLearningEpisode::query()
                ->where('assigned_scenario_id', $scenario->id)
                ->update(['status' => EpisodeStatus::Assigned->value]);

            return $scenario->fresh(['versions', 'agentBindings']);
        });

        $this->syncScenarioVector($approved);

        return $approved;
    }

    /**
     * CHỨC NĂNG: Tắt nhanh 1 Thẻ Tình huống và gỡ vector khỏi tìm kiếm realtime.
     */
    public function disable(AiScenario $scenario): AiScenario
    {
        $scenario->update(['status' => ScenarioStatus::Disabled->value]);
        $this->vectorIndex->deleteForEntity([AiLearningVector::TYPE_SCENARIO], (int) $scenario->id);

        return $scenario->fresh(['versions', 'agentBindings']);
    }

    /**
     * CHỨC NĂNG: Khôi phục Thẻ Tình huống về 1 phiên bản cũ (`version_number`) kèm ghi nhật ký phiên bản mới.
     */
    public function rollbackToVersion(AiScenario $scenario, int $versionNumber, ?int $userId = null): AiScenario
    {
        $targetVer = AiScenarioVersion::query()
            ->where('scenario_id', $scenario->id)
            ->where('version_number', $versionNumber)
            ->first();

        if ($targetVer === null || ! is_array($targetVer->snapshot_json)) {
            throw new InvalidArgumentException("Không tìm thấy phiên bản v{$versionNumber} của tình huống #{$scenario->id}.");
        }

        return $this->updateScenario(
            $scenario,
            array_merge($targetVer->snapshot_json, [
                'change_note' => "Khôi phục về phiên bản v{$versionNumber}",
            ]),
            $userId,
        );
    }

    /**
     * CHỨC NĂNG: Đồng bộ danh sách Agent được phép áp dụng Thẻ Tình huống này.
     *
     * @param  list<int|string>  $agentIds
     */
    public function syncAgentBindings(AiScenario $scenario, array $agentIds): void
    {
        $cleanIds = array_values(array_unique(array_filter(
            array_map('intval', $agentIds),
            static fn (int $id): bool => $id > 0,
        )));

        AiScenarioAgentBinding::query()
            ->where('scenario_id', $scenario->id)
            ->whereNotIn('ai_agent_id', $cleanIds === [] ? [0] : $cleanIds)
            ->delete();

        foreach ($cleanIds as $idx => $agentId) {
            AiScenarioAgentBinding::query()->updateOrCreate(
                ['scenario_id' => (int) $scenario->id, 'ai_agent_id' => $agentId],
                ['is_enabled' => true, 'priority' => ($idx + 1) * 10],
            );
        }
    }

    /**
     * CHỨC NĂNG: Đồng bộ vector nhận diện của Thẻ Tình huống (CHỈ từ tên + mô tả nhận diện + tín hiệu).
     */
    public function syncScenarioVector(AiScenario $scenario): void
    {
        if ($scenario->status !== ScenarioStatus::Approved) {
            $this->vectorIndex->deleteForEntity([AiLearningVector::TYPE_SCENARIO], (int) $scenario->id);

            return;
        }

        $signals = is_array($scenario->signals_json) ? $scenario->signals_json : [];
        $text = trim(implode("\n", array_filter([
            (string) $scenario->title,
            (string) $scenario->trigger_summary,
            $signals !== [] ? ('Tín hiệu: ' . implode(', ', $signals)) : '',
        ])));

        $embedded = $this->vectorSync->embedText($text, 'RETRIEVAL_DOCUMENT');
        if ($embedded === null) {
            return;
        }

        $this->vectorIndex->upsert(
            entityType: AiLearningVector::TYPE_SCENARIO,
            entityId: (int) $scenario->id,
            vector: $embedded['vector'],
            contentHash: hash('sha256', $text),
            knowledgeDomain: (string) $scenario->knowledge_domain,
            channelScopeId: null,
            profileKey: $embedded['profile_key'],
        );
    }

    /** @return list<string> */
    private function normalizeList(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = preg_split('/[\r\n,]+/u', $raw) ?: [];
        }
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(static fn ($v): string => trim((string) $v), $raw),
            static fn (string $v): bool => $v !== '',
        )));
    }

    private function generateUniqueCode(): string
    {
        $prefix = 'SCN-' . now()->format('dmy') . '-';
        $seq = AiScenario::query()->where('code', 'like', $prefix . '%')->count() + 1;

        while (AiScenario::query()->where('code', $prefix . str_pad((string) $seq, 3, '0', STR_PAD_LEFT))->exists()) {
            $seq++;
        }

        return $prefix . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
    }
}
