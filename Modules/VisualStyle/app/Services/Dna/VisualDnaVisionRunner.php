<?php

namespace Modules\VisualStyle\Services\Dna;

use Illuminate\Support\Facades\Auth;
use Laravel\Ai\Files\Base64Image;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\CoreAi\Models\AiRun;
use Modules\VisualStyle\Services\VisualPromptPack;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ chạy Vision Agent dùng chung (`VisualDnaVisionRunner`)
 * cho các luồng giải mã DNA ảnh trong module VisualStyle.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - run(): đóng gói prompt JSON + kiểm tra context, đính kèm ảnh Base64,
 *   gọi `AgentStudioRunner::runSync()`, giải mã JSON đầu ra và dựng mảng
 *   `diagnostics` chuẩn.
 * =====================================================================
 */
class VisualDnaVisionRunner
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Nhận `AgentStudioRunner` qua DI.
     * =====================================================================
     * INPUT : AgentStudioRunner $runner.
     * OUTPUT: void.
     * =====================================================================
     */
    public function __construct(
        private readonly AgentStudioRunner $runner,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Gọi Vision Agent giải mã ảnh theo schema đầu ra chỉ định và trả về JSON thô cùng diagnostics.
     * =====================================================================
     * INPUT : AiAgent $agent, array $promptPayload, array $outputSchema,
     *         array{mime: string, data: string} $attachment, string $operation,
     *         ?int $channelGroupId, ?int $userId.
     * OUTPUT: array{raw: array<string, mixed>, diagnostics: array<string, mixed>}.
     * SIDE EFFECT: gọi `AgentStudioRunner::runSync()` và truy vấn `AiRun` (nếu có) để đọc diagnostics.
     * EXCEPTION/TRANSACTION: ném `AiGatewayException` mã `truncated_output` khi Agent không trả về JSON hợp lệ.
     * =====================================================================
     *
     * @param  array<string, mixed>  $promptPayload
     * @param  array<string, mixed>  $outputSchema
     * @param  array{mime: string, data: string}  $attachment
     * @return array{raw: array<string, mixed>, diagnostics: array<string, mixed>}
     */
    public function run(
        AiAgent $agent,
        array $promptPayload,
        array $outputSchema,
        array $attachment,
        string $operation,
        ?int $channelGroupId = null,
        ?int $userId = null,
    ): array {
        $userPrompt = VisualPromptPack::json($promptPayload);
        VisualPromptPack::checkContext((string) $agent->system_prompt, $userPrompt);

        $resolvedUserId = $userId ?? (Auth::guard('admin')->id() ?? Auth::id());
        $sdkAttachment = new Base64Image(
            (string) ($attachment['data'] ?? ''),
            (string) ($attachment['mime'] ?? 'image/jpeg'),
        );

        $startedAt = microtime(true);
        $result = $this->runner->runSync(new AgentRunInputDto(
            agentCodeOrId: $agent->code,
            prompt: $userPrompt,
            attachments: [$sdkAttachment],
            context: new AgentExecutionContext(
                userId: is_numeric($resolvedUserId) ? (int) $resolvedUserId : null,
                channelGroupId: $channelGroupId,
            ),
            operation: $operation,
            overrideOutputSchema: $outputSchema,
        ));
        $elapsedMs = (int) round((microtime(true) - $startedAt) * 1000);

        $raw = is_array($result->structuredData) ? $result->structuredData : [];
        if ($raw === [] && trim($result->text) !== '') {
            $decoded = json_decode($result->text, true);
            if (is_array($decoded)) {
                $raw = $decoded;
            }
        }
        if ($raw === []) {
            throw AiGatewayException::withCode('truncated_output', 'Agent giải mã DNA không trả về dữ liệu JSON hợp lệ.');
        }

        $aiRun = $result->aiRunId ? AiRun::query()->find($result->aiRunId) : null;
        $aiDiag = is_array($aiRun?->diagnostics_json) ? $aiRun->diagnostics_json : [];
        $aiSnap = is_array($aiRun?->connection_snapshot_json) ? $aiRun->connection_snapshot_json : [];

        return [
            'raw'         => $raw,
            'diagnostics' => [
                'ai_run_id'    => $result->aiRunId,
                'execution_id' => $result->executionId,
                'agent_code'   => $result->agentCode,
                'model'        => $aiDiag['model'] ?? $aiSnap['remote_model_id'] ?? $agent->model?->remote_model_id,
                'provider'     => $aiDiag['provider'] ?? $aiSnap['provider_key'] ?? $agent->provider?->key,
                'tokens'       => [
                    'input'  => $result->usage['input_tokens'] ?? null,
                    'output' => $result->usage['output_tokens'] ?? null,
                ],
                'latency_ms'   => $aiDiag['latency_ms'] ?? $elapsedMs,
            ],
        ];
    }
}
