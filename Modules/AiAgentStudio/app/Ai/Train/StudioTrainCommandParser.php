<?php

namespace Modules\AiAgentStudio\Ai\Train;

use Illuminate\Support\Str;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ phân tích cú pháp lệnh `/` và `@tag` Agent/Bot dùng
 * chung toàn hệ thống trong `AiAgentStudio` (`StudioTrainCommandParser`).
 * =====================================================================
 *
 * Hỗ trợ đầy đủ (không phân biệt hoa/thường):
 * - Nhóm 0 tốn LLM: `/ok` (`/oke`, `/okie`, `/duyet`), `/huy` (`/bo`),
 *   `/xoa #<id>`, `/list [domain|keyword]`, `/reset`, `/help`.
 * - Nhóm gọi LLM: `/qa` (`/day`), `/guide` (`/note`), `/rule`, `/sua #<id>`,
 *   `/test [@agent] <câu hỏi>`, `@tag` Bot/Agent và Reply trực tiếp tin AI.
 * =====================================================================
 */
class StudioTrainCommandParser
{
    /** @var array<string, string> */
    private const COMMAND_ALIASES = [
        'qa'    => StudioTrainCommandDto::CMD_QA,
        'day'   => StudioTrainCommandDto::CMD_QA,
        'guide' => StudioTrainCommandDto::CMD_GUIDE,
        'note'  => StudioTrainCommandDto::CMD_GUIDE,
        'rule'  => StudioTrainCommandDto::CMD_RULE,
        'sua'   => StudioTrainCommandDto::CMD_EDIT,
        'xoa'   => StudioTrainCommandDto::CMD_DELETE,
        'list'  => StudioTrainCommandDto::CMD_LIST,
        'test'  => StudioTrainCommandDto::CMD_TEST,
        'reset' => StudioTrainCommandDto::CMD_RESET,
        'help'  => StudioTrainCommandDto::CMD_HELP,
        'ok'    => StudioTrainCommandDto::CMD_APPROVE_DRAFT,
        'oke'   => StudioTrainCommandDto::CMD_APPROVE_DRAFT,
        'okie'  => StudioTrainCommandDto::CMD_APPROVE_DRAFT,
        'duyet' => StudioTrainCommandDto::CMD_APPROVE_DRAFT,
        'huy'   => StudioTrainCommandDto::CMD_CANCEL_DRAFT,
        'bo'    => StudioTrainCommandDto::CMD_CANCEL_DRAFT,
    ];

    /** @var array<string, string> */
    private const DOMAIN_ALIASES = [
        'chung'               => 'chung_toan_shop',
        'shop'                => 'chung_toan_shop',
        'chungtoanshop'       => 'chung_toan_shop',
        'chung_toan_shop'     => 'chung_toan_shop',
        'tuvan'               => 'chuyen_mon_tu_van',
        'sale'                => 'chuyen_mon_tu_van',
        'sales'               => 'chuyen_mon_tu_van',
        'chuyenmontuvan'      => 'chuyen_mon_tu_van',
        'chuyen_mon_tu_van'   => 'chuyen_mon_tu_van',
        'thietke'             => 'chuyen_mon_thiet_ke',
        'design'              => 'chuyen_mon_thiet_ke',
        'in'                  => 'chuyen_mon_thiet_ke',
        'inan'                => 'chuyen_mon_thiet_ke',
        'chuyenmonthietke'    => 'chuyen_mon_thiet_ke',
        'chuyen_mon_thiet_ke' => 'chuyen_mon_thiet_ke',
        'noibo'               => 'noi_bo_quan_ly',
        'quanly'              => 'noi_bo_quan_ly',
        'ql'                  => 'noi_bo_quan_ly',
        'admin'               => 'noi_bo_quan_ly',
        'noiboquanly'         => 'noi_bo_quan_ly',
        'noi_bo_quan_ly'      => 'noi_bo_quan_ly',
    ];

    /** @var array<string, string> */
    private const AGENT_ALIASES = [
        'tuvan'   => 'omni_inbox.sales_consultant',
        'sale'    => 'omni_inbox.sales_consultant',
        'sales'   => 'omni_inbox.sales_consultant',
        'cskh'    => 'omni_inbox.sales_consultant',
        'thietke' => 'visual_style.art_director',
        'design'  => 'visual_style.art_director',
        'art'     => 'visual_style.art_director',
        'vietbai' => 'writing_style.writer',
        'writer'  => 'writing_style.writer',
        'blog'    => 'writing_style.writer',
    ];

    /**
     * CHỨC NĂNG: Kiểm tra tin nhắn có phải trigger train (`/` hợp lệ, `@tag` Bot/Agent hay Reply tin AI).
     */
    public function isTrainingTrigger(string $content, bool $mentionsBot = false, bool $repliesToBot = false): bool
    {
        return $this->parse($content, $mentionsBot, $repliesToBot) !== null;
    }

    /**
     * CHỨC NĂNG: Phân tích nội dung tin nhắn thành `StudioTrainCommandDto`.
     */
    public function parse(string $content, bool $mentionsBot = false, bool $repliesToBot = false): ?StudioTrainCommandDto
    {
        $trimmed = trim($content);
        if ($trimmed === '') {
            return null;
        }

        if (str_starts_with($trimmed, '/')) {
            if (! preg_match('/^\/([a-zA-Z0-9_-]+)(?:\s+(.*))?$/su', $trimmed, $m)) {
                return null;
            }

            $rawCmd = strtolower($m[1]);
            $canonical = self::COMMAND_ALIASES[$rawCmd] ?? null;
            if ($canonical === null) {
                return null;
            }

            $rest = trim((string) ($m[2] ?? ''));

            return match ($canonical) {
                StudioTrainCommandDto::CMD_QA,
                StudioTrainCommandDto::CMD_GUIDE,
                StudioTrainCommandDto::CMD_RULE => $this->parseKnowledgeWrite($canonical, $rawCmd, $rest),
                StudioTrainCommandDto::CMD_EDIT => $this->parseEdit($rawCmd, $rest),
                StudioTrainCommandDto::CMD_DELETE => $this->parseOptionalIdCommand(StudioTrainCommandDto::CMD_DELETE, $rawCmd, $rest),
                StudioTrainCommandDto::CMD_LIST => $this->parseList($rawCmd, $rest),
                StudioTrainCommandDto::CMD_TEST => $this->parseTest($rawCmd, $rest),
                StudioTrainCommandDto::CMD_APPROVE_DRAFT,
                StudioTrainCommandDto::CMD_CANCEL_DRAFT => $this->parseOptionalIdCommand($canonical, $rawCmd, $rest),
                StudioTrainCommandDto::CMD_RESET => new StudioTrainCommandDto(
                    command: StudioTrainCommandDto::CMD_RESET,
                    rawCommand: $rawCmd,
                    requiresLlm: false,
                ),
                StudioTrainCommandDto::CMD_HELP => new StudioTrainCommandDto(
                    command: StudioTrainCommandDto::CMD_HELP,
                    rawCommand: $rawCmd,
                    requiresLlm: false,
                ),
                default => null,
            };
        }

        $detectedAgent = $this->detectAgentMentionInText($trimmed)['agentCode'];
        if ($mentionsBot || $repliesToBot || $detectedAgent !== null) {
            return new StudioTrainCommandDto(
                command: StudioTrainCommandDto::CMD_MENTION,
                rawCommand: $repliesToBot ? 'reply' : 'mention',
                agentHint: $detectedAgent,
                body: $trimmed,
                requiresLlm: true,
            );
        }

        return null;
    }

    /**
     * CHỨC NĂNG: Quét `@<alias>` hoặc `@<agent.code>` trong câu nói tự nhiên để xác định đúng AI mục tiêu.
     *
     * @return array{agentCode: ?string, token: ?string}
     */
    public function detectAgentMentionInText(string $content): array
    {
        if (! preg_match_all('/@([^\s,;!?]+)/u', $content, $matches)) {
            return ['agentCode' => null, 'token' => null];
        }

        foreach ($matches[1] as $rawToken) {
            $clean = trim((string) $rawToken);
            if ($clean === '') {
                continue;
            }

            $lower = Str::ascii(mb_strtolower($clean, 'UTF-8'));
            $compact = preg_replace('/[^a-z0-9_]+/', '', $lower) ?? $lower;
            if (isset(self::AGENT_ALIASES[$compact])) {
                return ['agentCode' => self::AGENT_ALIASES[$compact], 'token' => '@' . $clean];
            }

            if (preg_match('/^[a-z0-9_]+\.[a-z0-9._-]+$/i', $clean)) {
                return ['agentCode' => strtolower($clean), 'token' => '@' . $clean];
            }
        }

        return ['agentCode' => null, 'token' => null];
    }

    /**
     * CHỨC NĂNG: Ánh xạ alias `@domain` (có hoặc không dấu) sang mã `knowledge_domain` chuẩn.
     */
    public function resolveDomainAlias(string $token): ?string
    {
        $clean = ltrim(trim($token), '@');
        if ($clean === '') {
            return null;
        }

        $lower = Str::ascii(mb_strtolower($clean, 'UTF-8'));
        $normalized = preg_replace('/[^a-z0-9_]+/', '', $lower) ?? $lower;

        return self::DOMAIN_ALIASES[$normalized] ?? null;
    }

    /**
     * CHỨC NĂNG: Ánh xạ alias `@agent` sang mã `ai_agents.code`.
     */
    public function resolveAgentAlias(string $token): ?string
    {
        $clean = ltrim(trim($token), '@');
        if ($clean === '') {
            return null;
        }

        $lower = Str::ascii(mb_strtolower($clean, 'UTF-8'));
        $compact = preg_replace('/[^a-z0-9_]+/', '', $lower) ?? $lower;

        if (isset(self::AGENT_ALIASES[$compact])) {
            return self::AGENT_ALIASES[$compact];
        }

        if (preg_match('/^[a-z0-9][a-z0-9._-]*$/', $clean)) {
            return $clean;
        }

        return null;
    }

    protected function parseKnowledgeWrite(string $canonical, string $rawCmd, string $rest): StudioTrainCommandDto
    {
        [$domainHint, $body] = $this->extractLeadingAtDomain($rest);

        return new StudioTrainCommandDto(
            command: $canonical,
            rawCommand: $rawCmd,
            domainHint: $domainHint,
            body: $body,
            requiresLlm: true,
        );
    }

    protected function parseEdit(string $rawCmd, string $rest): StudioTrainCommandDto
    {
        $targetId = null;
        $body = $rest;

        if (preg_match('/^#?(\d+)(?:\s+(.*))?$/su', $rest, $m)) {
            $targetId = (int) $m[1];
            $body = trim((string) ($m[2] ?? ''));
        }

        return new StudioTrainCommandDto(
            command: StudioTrainCommandDto::CMD_EDIT,
            rawCommand: $rawCmd,
            targetId: $targetId,
            body: $body,
            requiresLlm: true,
        );
    }

    protected function parseOptionalIdCommand(string $canonical, string $rawCmd, string $rest): StudioTrainCommandDto
    {
        $targetId = null;
        if (preg_match('/^#?(\d+)\b/u', $rest, $m)) {
            $targetId = (int) $m[1];
        }

        return new StudioTrainCommandDto(
            command: $canonical,
            rawCommand: $rawCmd,
            targetId: $targetId,
            body: $rest,
            requiresLlm: false,
        );
    }

    protected function parseList(string $rawCmd, string $rest): StudioTrainCommandDto
    {
        [$domainHint, $body] = $this->extractLeadingAtDomain($rest);

        if ($domainHint === null && $rest !== '') {
            $firstWord = preg_split('/\s+/u', $rest, 2) ?: [];
            $maybeDomain = isset($firstWord[0]) ? $this->resolveDomainAlias($firstWord[0]) : null;
            if ($maybeDomain !== null) {
                $domainHint = $maybeDomain;
                $body = trim((string) ($firstWord[1] ?? ''));
            }
        }

        return new StudioTrainCommandDto(
            command: StudioTrainCommandDto::CMD_LIST,
            rawCommand: $rawCmd,
            domainHint: $domainHint,
            body: $body,
            requiresLlm: false,
        );
    }

    protected function parseTest(string $rawCmd, string $rest): StudioTrainCommandDto
    {
        $agentHint = null;
        $body = $rest;

        if (preg_match('/^@([^\s]+)(?:\s+(.*))?$/su', $rest, $m)) {
            $agentHint = $this->resolveAgentAlias($m[1]);
            $body = trim((string) ($m[2] ?? ''));
        }

        return new StudioTrainCommandDto(
            command: StudioTrainCommandDto::CMD_TEST,
            rawCommand: $rawCmd,
            agentHint: $agentHint,
            body: $body,
            requiresLlm: true,
        );
    }

    /**
     * @return array{0: ?string, 1: string}
     */
    protected function extractLeadingAtDomain(string $text): array
    {
        $trimmed = trim($text);
        if (! preg_match('/^@([^\s]+)(?:\s+(.*))?$/su', $trimmed, $m)) {
            return [null, $trimmed];
        }

        $domain = $this->resolveDomainAlias($m[1]);
        if ($domain === null) {
            return [null, $trimmed];
        }

        return [$domain, trim((string) ($m[2] ?? ''))];
    }
}
