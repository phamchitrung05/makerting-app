<?php

namespace Modules\AiAgentStudio\Agents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\HasStructuredOutput;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Biến thể DynamicStudioAgent ép đầu ra JSON cấu trúc.
 * =====================================================================
 *
 * `Laravel\Ai\Promptable` kiểm tra `$this instanceof HasStructuredOutput`
 * để kích hoạt chế độ Structured Output (trả về `StructuredAgentResponse`).
 * Class này chỉ được `AgentStudioRunner` chọn khi `AiAgent::hasStructuredOutput()`
 * là `true`, tránh ép JSON lên các Agent chat/viết bài tự do.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - schema(): dựng mảng `Illuminate\JsonSchema\Types\Type` từ `output_schema_json`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : AiAgent có `output_schema_json` + tools + context.
 * - OUTPUT: Structured Agent tương thích 100% `laravel/ai`.
 * =====================================================================
 */
class DynamicStructuredStudioAgent extends DynamicStudioAgent implements HasStructuredOutput
{
    /**
     * CHỨC NĂNG: Dựng schema đầu ra từ `ai_agents.output_schema_json`.
     * INPUT: JsonSchema $schema.
     * OUTPUT: array<string, \Illuminate\JsonSchema\Types\Type>.
     */
    public function schema(JsonSchema $schema): array
    {
        $definition = is_array($this->agentRecord->output_schema_json)
            ? $this->agentRecord->output_schema_json
            : [];

        return DynamicJsonSchemaBuilder::build($schema, $definition);
    }
}
