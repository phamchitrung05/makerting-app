<?php

namespace Modules\AiAgentStudio\Agents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Modules\AiAgentStudio\Contracts\StudioKnowledgeRepositoryContract;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Biến thể DynamicStudioAgent ép đầu ra JSON cấu trúc.
 * =====================================================================
 *
 * `Laravel\Ai\Promptable` kiểm tra `$this instanceof HasStructuredOutput`
 * để kích hoạt chế độ Structured Output (trả về `StructuredAgentResponse`).
 * Class này chỉ được `AgentStudioRunner` chọn khi Agent hoặc runtime input
 * có `output_schema_json` hợp lệ, tránh ép JSON lên các Agent chat/viết bài tự do.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - schema(): dựng mảng `Illuminate\JsonSchema\Types\Type` từ `overrideOutputSchema`
 *             (nếu có) hoặc `ai_agents.output_schema_json`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : AiAgent có `output_schema_json` (hoặc runtime override schema) + tools + context.
 * - OUTPUT: Structured Agent tương thích 100% `laravel/ai`.
 * =====================================================================
 */
class DynamicStructuredStudioAgent extends DynamicStudioAgent implements HasStructuredOutput
{
    /**
     * @param  list<\Laravel\Ai\Contracts\Tool>  $wrappedTools
     * @param  list<\Laravel\Ai\Skills\Skill>  $sdkSkills
     * @param  array<string, mixed>|null  $overrideOutputSchema
     */
    public function __construct(
        AiAgent $agentRecord,
        array $wrappedTools,
        AgentExecutionContextContract $context,
        array $sdkSkills = [],
        protected ?array $overrideOutputSchema = null,
        ?StudioKnowledgeRepositoryContract $knowledgeRepository = null,
        ?QueryableEntityRegistryContract $queryEntityRegistry = null,
    ) {
        parent::__construct($agentRecord, $wrappedTools, $context, $sdkSkills, $knowledgeRepository, $queryEntityRegistry);
    }

    /**
     * CHỨC NĂNG: Dựng schema đầu ra từ `overrideOutputSchema` hoặc `ai_agents.output_schema_json`.
     * INPUT: JsonSchema $schema.
     * OUTPUT: array<string, \Illuminate\JsonSchema\Types\Type>.
     */
    public function schema(JsonSchema $schema): array
    {
        $definition = is_array($this->overrideOutputSchema) && $this->overrideOutputSchema !== []
            ? $this->overrideOutputSchema
            : (is_array($this->agentRecord->output_schema_json) ? $this->agentRecord->output_schema_json : []);

        return DynamicJsonSchemaBuilder::build($schema, $definition);
    }
}
