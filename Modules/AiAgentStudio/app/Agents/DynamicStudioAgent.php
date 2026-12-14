<?php

namespace Modules\AiAgentStudio\Agents;

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Ai\Concerns\RemembersConversations as RemembersConversationsTrait;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasSkills;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\RemembersConversations;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Promptable;
use Laravel\Ai\Skills\Skill;
use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\Contracts\StudioKnowledgeRepositoryContract;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Contracts\WritingStyleProviderContract;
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
 * - instructions()                 : ghép system_prompt, văn phong mặc định, rule domain, entity schema & biến runtime.
 * - buildDefaultWritingStyleSection(): nạp Writing Profile mặc định của Agent qua `WritingStyleProviderContract`.
 * - tools()                        : trả danh sách Tool đã bọc quyền Spatie & loop guard.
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
        protected ?StudioKnowledgeRepositoryContract $knowledgeRepository = null,
        protected ?QueryableEntityRegistryContract $queryEntityRegistry = null,
    ) {}

    /**
     * CHỨC NĂNG: Trả chỉ dẫn hệ thống (system prompt + khối Nguyên tắc vận hành + biến ngữ cảnh runtime).
     * INPUT: không. OUTPUT: Stringable|string.
     */
    public function instructions(): Stringable|string
    {
        $parts = [trim((string) $this->agentRecord->system_prompt)];

        $writingStyleSection = $this->buildDefaultWritingStyleSection();
        if ($writingStyleSection !== null) {
            $parts[] = $writingStyleSection;
        }

        $rulesSection = $this->buildKnowledgeRulesSection();
        if ($rulesSection !== null) {
            $parts[] = $rulesSection;
        }

        $queryEntitiesSection = $this->buildQueryEntitiesSection();
        if ($queryEntitiesSection !== null) {
            $parts[] = $queryEntitiesSection;
        }

        $variables = $this->context->variables();
        if ($variables !== []) {
            $encoded = json_encode($variables, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            $parts[] = "[NGỮ CẢNH RUNTIME]\n" . ($encoded ?: '{}');
        }

        return implode("\n\n", array_values(array_filter($parts, static fn (string $p): bool => $p !== '')));
    }

    /**
     * CHỨC NĂNG: Nạp Hồ sơ Văn phong mặc định gắn trực tiếp trên `AiAgent` (nếu có)
     * thông qua `WritingStyleProviderContract` ở `Core`, chỉ chạy khi ngữ cảnh runtime
     * (kênh/hội thoại OmniInbox...) chưa áp dụng hồ sơ văn phong ghi đè riêng.
     * INPUT: không. OUTPUT: ?string.
     */
    protected function buildDefaultWritingStyleSection(): ?string
    {
        $profileId = (int) ($this->agentRecord->writing_profile_id ?? 0);
        if ($profileId <= 0) {
            return null;
        }

        if (
            (bool) $this->context->variable('writing_profile_applied', false)
            || (is_numeric($this->context->variable('writing_profile_id')) && (int) $this->context->variable('writing_profile_id') > 0)
        ) {
            return null;
        }

        if (! app()->bound(WritingStyleProviderContract::class)) {
            return null;
        }

        return app(WritingStyleProviderContract::class)->renderPromptSection($profileId);
    }

    /**
     * CHỨC NĂNG: Tự nạp danh sách `rule` đã duyệt thuộc `allowed_knowledge_domains` (giới hạn số rule & độ dài chống phình token).
     * INPUT: không. OUTPUT: ?string.
     */
    protected function buildKnowledgeRulesSection(): ?string
    {
        if (! Schema::hasTable('ai_agent_knowledge_items')) {
            return null;
        }

        $repo = $this->knowledgeRepository
            ?? (app()->bound(StudioKnowledgeRepositoryContract::class) ? app(StudioKnowledgeRepositoryContract::class) : null);

        if ($repo === null) {
            return null;
        }

        $contextDomains = $this->context->variable('allowed_knowledge_domains');
        $domains = is_array($contextDomains) && $contextDomains !== []
            ? array_values(array_unique(array_filter(array_map('strval', $contextDomains))))
            : $this->agentRecord->allowedKnowledgeDomains();

        $channelScopeRaw = $this->context->variable('inbox_channel_id');
        $channelScopeId = is_numeric($channelScopeRaw) && (int) $channelScopeRaw > 0
            ? (int) $channelScopeRaw
            : null;

        $maxRules = max(1, min(30, (int) config('aiagentstudio.knowledge_rules_limit', 20)));
        $maxChars = max(500, min(8000, (int) config('aiagentstudio.knowledge_rules_max_chars', 3500)));

        $rules = $repo->activeRulesForDomains($domains, $channelScopeId, $maxRules);
        if ($rules === []) {
            return null;
        }

        $lines = ['### Nguyên tắc & Kịch bản vận hành'];
        $currentLength = mb_strlen($lines[0], 'UTF-8');

        foreach ($rules as $entry) {
            $title = trim((string) ($entry['title'] ?? ''));
            $condition = trim((string) ($entry['condition_text'] ?? ''));
            $ruleBody = trim((string) ($entry['rule'] ?? ''));

            if ($title === '' || $ruleBody === '') {
                continue;
            }

            $condSuffix = $condition !== '' ? " (Khi: {$condition})" : '';
            $line = "- **{$title}**{$condSuffix}: " . Str::limit($ruleBody, 450, '...');
            $lineLen = mb_strlen($line, 'UTF-8') + 1;

            if ($currentLength + $lineLen > $maxChars) {
                break;
            }

            $lines[] = $line;
            $currentLength += $lineLen;
        }

        return count($lines) > 1 ? implode("\n", $lines) : null;
    }

    /**
     * CHỨC NĂNG: Sinh mô tả schema ngắn gọn cho các entity được cấp phép trong `studio.query_data`.
     * Chỉ chèn vào system prompt khi Agent được gắn tool `studio.query_data` và có ít nhất 1 entity hợp lệ.
     * INPUT: không. OUTPUT: ?string.
     */
    protected function buildQueryEntitiesSection(): ?string
    {
        if (! in_array(QuerySystemDataTool::KEY, $this->agentRecord->enabledTools(), true)) {
            return null;
        }

        $registry = $this->queryEntityRegistry
            ?? (app()->bound(QueryableEntityRegistryContract::class) ? app(QueryableEntityRegistryContract::class) : null);

        if ($registry === null) {
            return null;
        }

        $allowAny = (bool) $this->context->variable('allow_any_query_entity', false);
        $contextEntities = $this->context->variable('allowed_query_entities');
        $allowedKeys = is_array($contextEntities)
            ? array_values(array_unique(array_filter(array_map(
                static fn ($item): string => strtolower(trim((string) $item)),
                $contextEntities
            ))))
            : $this->agentRecord->allowedQueryEntities();

        if (! $allowAny && $allowedKeys === []) {
            return null;
        }

        $catalog = $registry->describeForCatalog($allowAny && $allowedKeys === [] ? null : $allowedKeys);
        if ($catalog === []) {
            return null;
        }

        $lines = [
            '### Danh mục dữ liệu có thể tra cứu (`studio.query_data`)',
            'Chỉ truy vấn các `entity` và `fields` liệt kê dưới đây:',
        ];

        foreach ($catalog as $entry) {
            $fieldKeys = implode(', ', array_keys((array) ($entry['fields'] ?? [])));
            $filterKeys = implode(', ', array_keys((array) ($entry['filters'] ?? [])));
            $includeKeys = implode(', ', array_keys((array) ($entry['includes'] ?? [])));

            $line = "- **{$entry['entity']}** ({$entry['label']}): {$entry['description']} | fields: [{$fieldKeys}]";
            if ($filterKeys !== '') {
                $line .= " | filters: [{$filterKeys}]";
            }
            if ($includeKeys !== '') {
                $line .= " | includes: [{$includeKeys}]";
            }

            $lines[] = $line;
        }

        return implode("\n", $lines);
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
