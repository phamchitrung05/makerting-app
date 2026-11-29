<?php

namespace Modules\AiAgentStudio\Agents;

use Laravel\Ai\Concerns\RemembersConversations as RemembersConversationsTrait;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasSkills;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\RemembersConversations;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Promptable;
use Laravel\Ai\Skills\Skill;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Vỏ Agent động dùng chung chuẩn `laravel/ai` đọc từ DB.
 * =====================================================================
 *
 * Thay vì tạo hàng chục file class Agent cứng, `DynamicStudioAgent` nạp
 * động cấu hình từ 1 bản ghi `AiAgent` (system_prompt, temperature,
 * max_steps, max_tokens) + danh sách Tool đã bọc qua `AuthorizedSdkToolWrapper`
 * + lịch sử hội thoại (`RemembersConversations`).
 *
 * `Laravel\Ai\Gateway\TextGenerationOptions::forAgent()` tự động đọc các
 * method `maxSteps()`, `maxTokens()`, `temperature()` trên instance này.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - instructions() : ghép system_prompt của Agent + biến ngữ cảnh runtime.
 * - tools()        : trả danh sách Tool đã bọc quyền Spatie & loop guard.
 * - maxSteps()     : trả giới hạn bước suy luận (khóa trần theo config).
 * - maxTokens()    : trả giới hạn token đầu ra.
 * - temperature()  : trả nhiệt độ sinh văn bản.
 * - agentRecord()  : trả bản ghi Eloquent `AiAgent` nguồn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : AiAgent record, list<Tool> wrappedTools, AgentExecutionContextContract.
 * - OUTPUT: Agent chuẩn `laravel/ai` sẵn sàng chạy qua `LaravelAiProviderBridge`.
 * =====================================================================
 */
class DynamicStudioAgent implements Agent, HasSkills, HasTools, RemembersConversations
{
    use Promptable;
    use RemembersConversationsTrait;

    /**
     * @param  list<Tool>  $wrappedTools
     * @param  list<Skill>  $sdkSkills
     */
    public function __construct(
        protected AiAgent $agentRecord,
        protected array $wrappedTools,
        protected AgentExecutionContextContract $context,
        protected array $sdkSkills = [],
    ) {}

    /**
     * CHỨC NĂNG: Trả chỉ dẫn hệ thống (system prompt + biến ngữ cảnh runtime).
     * INPUT: không. OUTPUT: Stringable|string.
     */
    public function instructions(): Stringable|string
    {
        $basePrompt = trim((string) $this->agentRecord->system_prompt);
        $variables = $this->context->variables();

        if ($variables === []) {
            return $basePrompt;
        }

        $encoded = json_encode($variables, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        return $basePrompt . "\n\n[NGỮ CẢNH RUNTIME]\n" . ($encoded ?: '{}');
    }

    /**
     * CHỨC NĂNG: Trả danh sách Tool đã bọc bảo mật cho `laravel/ai`.
     * INPUT: không. OUTPUT: list<Tool>.
     */
    public function tools(): iterable
    {
        return $this->wrappedTools;
    }

    /**
     * CHỨC NĂNG: Trả danh sách Skill kiến thức cho `laravel/ai` (`LoadSkill`).
     * INPUT: không. OUTPUT: list<Skill>.
     */
    public function skills(): iterable
    {
        return $this->sdkSkills;
    }

    /**
     * CHỨC NĂNG: Trả giới hạn số bước suy luận (bị khóa trần an toàn bởi config).
     * INPUT: không. OUTPUT: int.
     */
    public function maxSteps(): int
    {
        $configured = (int) ($this->agentRecord->max_steps ?: config('aiagentstudio.default_max_steps', 6));
        $limit = max(1, (int) config('aiagentstudio.max_steps_limit', 15));

        return max(1, min($configured, $limit));
    }

    /**
     * CHỨC NĂNG: Trả giới hạn max_tokens sinh ra cho mỗi bước LLM.
     * INPUT: không. OUTPUT: int.
     */
    public function maxTokens(): int
    {
        return max(64, (int) ($this->agentRecord->max_tokens ?: config('aiagentstudio.default_max_tokens', 4096)));
    }

    /**
     * CHỨC NĂNG: Trả temperature cấu hình của Agent (khóa trong dải 0.0..2.0).
     * INPUT: không. OUTPUT: float.
     */
    public function temperature(): float
    {
        $temp = (float) $this->agentRecord->temperature;

        return max(0.0, min(2.0, $temp));
    }

    /**
     * CHỨC NĂNG: Lấy model `AiAgent` gắn với instance này.
     * INPUT: không. OUTPUT: AiAgent.
     */
    public function agentRecord(): AiAgent
    {
        return $this->agentRecord;
    }
}
