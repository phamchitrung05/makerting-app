<?php

namespace Modules\CoreAi\Services;

use Modules\CoreAi\DTOs\AiResolvedModelDto;
use Modules\CoreAi\Models\AiRun;
use Modules\TaskCenter\Models\AiUsageLog;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Giữ ngữ cảnh runtime cho bridge & telemetry Laravel AI.
 * =====================================================================
 *
 * `LaravelAiTelemetrySubscriber` lắng nghe event nội bộ của `laravel/ai`
 * (PromptingAgent, StepCompleted, ToolInvoked, AgentPrompted, AgentFailed)
 * vốn chỉ mang thông tin SDK (runtime provider name, model id, usage).
 *
 * Class singleton này đóng vai trò cầu nối ngữ cảnh trong tiến trình:
 * - Lưu scope nghiệp vụ hiện tại (`module`, `operation`, `capability`,
 *   `channel_group_id`, `social_account_id`, `initiated_by`, `session_id`).
 * - Ánh xạ runtime provider name (`coreai_<provider>_k<idx>_...`) về đúng
 *   `AiResolvedModelDto` + `key_index` đang chạy failover.
 * - Theo dõi `invocationId` → timestamp bắt đầu / số step / `lastRunId`
 *   để `LaravelAiProviderBridge::lastRun()` hoạt động giống `CoreAiGateway`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - withContext()            : đẩy scope ngữ cảnh, chạy callback và pop an toàn.
 * - registerRuntimeProvider(): gắn metadata DB theo runtime provider name.
 * - resolveContext()         : gộp scope hiện tại + metadata provider.
 * - trackInvocation()        : lưu trạng thái theo dõi cho 1 invocationId.
 * - lastRun()                : lấy AiRun gần nhất tạo qua bridge.
 * - flush()                  : xóa toàn bộ trạng thái trong bộ nhớ worker.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Ngữ cảnh module/provider/invocation trước khi gọi Agent::prompt().
 * - OUTPUT: Metadata sạch (không secret) cho TelemetrySubscriber & lastRun().
 * =====================================================================
 */
class LaravelAiTelemetryContext
{
    /** @var array<int, array<string, mixed>> */
    protected array $scopes = [];

    /** @var array<string, array<string, mixed>> */
    protected array $providerContexts = [];

    /** @var array<string, array<string, mixed>> */
    protected array $invocations = [];

    protected ?string $lastRunId = null;

    /**
     * =====================================================================
     * CHỨC NĂNG: Chạy callback trong một scope telemetry và luôn pop khi thoát.
     * =====================================================================
     * INPUT: array $context, callable $callback.
     * OUTPUT: mixed giá trị trả về của callback.
     * SIDE EFFECT: push/pop mảng $this->scopes.
     * =====================================================================
     */
    public function withContext(array $context, callable $callback): mixed
    {
        $this->scopes[] = $context;

        try {
            return $callback();
        } finally {
            array_pop($this->scopes);
        }
    }

    /**
     * CHỨC NĂNG: Gắn metadata của cặp provider+key vào tên runtime SDK.
     * INPUT: string $runtimeName, array $meta. OUTPUT: void.
     */
    public function registerRuntimeProvider(string $runtimeName, array $meta): void
    {
        $this->providerContexts[$runtimeName] = $meta;
    }

    /**
     * CHỨC NĂNG: Gỡ metadata của danh sách runtime provider sau khi chạy xong.
     * INPUT: string[] $runtimeNames. OUTPUT: void.
     */
    public function unregisterRuntimeProviders(array $runtimeNames): void
    {
        foreach ($runtimeNames as $name) {
            unset($this->providerContexts[$name]);
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy ngữ cảnh gộp cho subscriber tại thời điểm event phát ra.
     * =====================================================================
     * INPUT: ?string $runtimeProviderName tên provider từ AgentPrompt.
     * OUTPUT: array<string, mixed> (ưu tiên metadata riêng của runtimeName).
     * =====================================================================
     */
    public function resolveContext(?string $runtimeProviderName = null): array
    {
        $scope = $this->currentScope();
        $providerMeta = $runtimeProviderName !== null
            ? ($this->providerContexts[$runtimeProviderName] ?? [])
            : [];

        return array_merge([
            'module' => 'ai_agent',
            'operation' => 'agent_prompt',
            'capability' => AiUsageLog::CAP_TEXT,
        ], $scope, $providerMeta);
    }

    /**
     * CHỨC NĂNG: Lấy scope trên cùng hiện tại (rỗng nếu gọi agent trực tiếp).
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function currentScope(): array
    {
        if ($this->scopes === []) {
            return [];
        }

        return $this->scopes[array_key_last($this->scopes)];
    }

    /**
     * CHỨC NĂNG: Bắt đầu theo dõi một invocation của Laravel AI.
     * INPUT: string $invocationId, array $meta. OUTPUT: void.
     */
    public function trackInvocation(string $invocationId, array $meta): void
    {
        $existing = $this->invocations[$invocationId] ?? [];

        $this->invocations[$invocationId] = array_merge($existing, $meta);
    }

    /**
     * CHỨC NĂNG: Lấy thông tin theo dõi theo invocationId.
     * INPUT: string $invocationId. OUTPUT: array<string, mixed>.
     */
    public function getInvocation(string $invocationId): array
    {
        return $this->invocations[$invocationId] ?? [];
    }

    /**
     * CHỨC NĂNG: Tăng bộ đếm step đã chạy trong invocation.
     * INPUT: string $invocationId. OUTPUT: int số step sau khi tăng.
     */
    public function incrementStepCount(string $invocationId): int
    {
        $count = (int) (($this->invocations[$invocationId]['steps_count'] ?? 0) + 1);
        $this->invocations[$invocationId]['steps_count'] = $count;

        return $count;
    }

    /**
     * CHỨC NĂNG: Cập nhật AiResolvedModelDto gắn với invocation hiện tại.
     * INPUT: string $invocationId. OUTPUT: ?AiResolvedModelDto.
     */
    public function resolvedForInvocation(string $invocationId): ?AiResolvedModelDto
    {
        $resolved = $this->invocations[$invocationId]['resolved'] ?? null;

        return $resolved instanceof AiResolvedModelDto ? $resolved : null;
    }

    /**
     * CHỨC NĂNG: Xóa cache theo dõi khi invocation kết thúc.
     * INPUT: string $invocationId. OUTPUT: void.
     */
    public function forgetInvocation(string $invocationId): void
    {
        unset($this->invocations[$invocationId]);
    }

    /**
     * CHỨC NĂNG: Ghi nhận id AiRun vừa được bridge/subscriber xử lý.
     * INPUT: ?string $runId. OUTPUT: void.
     */
    public function setLastRunId(?string $runId): void
    {
        $this->lastRunId = $runId;
    }

    /** INPUT: không. OUTPUT: ?string ID AiRun gần nhất. */
    public function lastRunId(): ?string
    {
        return $this->lastRunId;
    }

    /**
     * CHỨC NĂNG: Tải model AiRun gần nhất từ DB (giống CoreAiGateway::lastRun).
     * INPUT: không. OUTPUT: ?AiRun.
     */
    public function lastRun(): ?AiRun
    {
        if ($this->lastRunId === null) {
            return null;
        }

        return AiRun::query()->find($this->lastRunId);
    }

    /**
     * CHỨC NĂNG: Dọn toàn bộ state tạm trên memory worker / test.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: reset scopes/providers/invocations.
     */
    public function flush(bool $clearLastRun = true): void
    {
        $this->scopes = [];
        $this->providerContexts = [];
        $this->invocations = [];

        if ($clearLastRun) {
            $this->lastRunId = null;
        }
    }
}
