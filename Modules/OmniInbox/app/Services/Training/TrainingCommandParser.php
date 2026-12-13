<?php

namespace Modules\OmniInbox\Services\Training;

use Illuminate\Support\Str;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ phân tích cú pháp lệnh `/` và `@tag` Bot trong
 * Phòng Train Zalo (`TrainingCommandParser`).
 * =====================================================================
 *
 * Hỗ trợ 9 lệnh chuẩn hóa + `@tag` giải thích (không phân biệt hoa/thường):
 * - Nhóm 0 tốn LLM: `/xoa #<id>`, `/list [domain|keyword]`, `/reset`, `/help`.
 * - Nhóm gọi LLM: `/qa` (`/day`), `/guide` (`/note`), `/rule`, `/sua #<id>`,
 *   `/test [@agent] <câu hỏi>`, và `@tag` Bot không kèm `/`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - parse()             : phân tích chuỗi tin nhắn thành `TrainingCommandDto|null`.
 * - isTrainingTrigger() : kiểm tra nhanh tin có phải lệnh `/` hoặc `@tag` Bot không.
 * - resolveDomainAlias(): ánh xạ `@shop`, `@tuvan`, `@thietke`, `@noibo` -> mã domain chuẩn.
 * - resolveAgentAlias() : ánh xạ `@tuvan`, `@thietke`, `@writer` -> mã `ai_agents.code`.
 * =====================================================================
 */
class TrainingCommandParser
{
    /** @var array<string, string> */
    private const COMMAND_ALIASES = [
        'qa'    => TrainingCommandDto::CMD_QA,
        'day'   => TrainingCommandDto::CMD_QA,
        'guide' => TrainingCommandDto::CMD_GUIDE,
        'note'  => TrainingCommandDto::CMD_GUIDE,
        'rule'  => TrainingCommandDto::CMD_RULE,
        'sua'   => TrainingCommandDto::CMD_EDIT,
        'xoa'   => TrainingCommandDto::CMD_DELETE,
        'list'  => TrainingCommandDto::CMD_LIST,
        'test'  => TrainingCommandDto::CMD_TEST,
        'reset' => TrainingCommandDto::CMD_RESET,
        'help'  => TrainingCommandDto::CMD_HELP,
    ];

    /** @var array<string, string> */
    private const DOMAIN_ALIASES = [
        'chung'              => 'chung_toan_shop',
        'shop'               => 'chung_toan_shop',
        'chungtoanshop'      => 'chung_toan_shop',
        'chung_toan_shop'    => 'chung_toan_shop',
        'tuvan'              => 'chuyen_mon_tu_van',
        'sale'               => 'chuyen_mon_tu_van',
        'sales'              => 'chuyen_mon_tu_van',
        'chuyenmontuvan'     => 'chuyen_mon_tu_van',
        'chuyen_mon_tu_van'  => 'chuyen_mon_tu_van',
        'thietke'            => 'chuyen_mon_thiet_ke',
        'design'             => 'chuyen_mon_thiet_ke',
        'in'                 => 'chuyen_mon_thiet_ke',
        'inan'               => 'chuyen_mon_thiet_ke',
        'chuyenmonthietke'   => 'chuyen_mon_thiet_ke',
        'chuyen_mon_thiet_ke'=> 'chuyen_mon_thiet_ke',
        'noibo'              => 'noi_bo_quan_ly',
        'quanly'             => 'noi_bo_quan_ly',
        'ql'                 => 'noi_bo_quan_ly',
        'admin'              => 'noi_bo_quan_ly',
        'noiboquanly'        => 'noi_bo_quan_ly',
        'noi_bo_quan_ly'     => 'noi_bo_quan_ly',
    ];

    /** @var array<string, string> */
    private const AGENT_ALIASES = [
        'tuvan'     => 'omni_inbox.sales_consultant',
        'sale'      => 'omni_inbox.sales_consultant',
        'sales'     => 'omni_inbox.sales_consultant',
        'cskh'      => 'omni_inbox.sales_consultant',
        'thietke'   => 'visual_style.art_director',
        'design'    => 'visual_style.art_director',
        'art'       => 'visual_style.art_director',
        'vietbai'   => 'writing_style.writer',
        'writer'    => 'writing_style.writer',
        'blog'      => 'writing_style.writer',
    ];

    /**
     * CHỨC NĂNG: Kiểm tra tin nhắn có bắt đầu bằng lệnh `/` hợp lệ hoặc `@tag` Bot hay không.
     * INPUT: string $content, bool $mentionsBot. OUTPUT: bool.
     */
    public function isTrainingTrigger(string $content, bool $mentionsBot = false): bool
    {
        return $this->parse($content, $mentionsBot) !== null;
    }

    /**
     * CHỨC NĂNG: Phân tích nội dung tin nhắn trong Phòng Train thành `TrainingCommandDto`.
     * INPUT: string $content, bool $mentionsBot. OUTPUT: ?TrainingCommandDto.
     */
    public function parse(string $content, bool $mentionsBot = false): ?TrainingCommandDto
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
                TrainingCommandDto::CMD_QA,
                TrainingCommandDto::CMD_GUIDE,
                TrainingCommandDto::CMD_RULE => $this->parseKnowledgeWrite($canonical, $rawCmd, $rest),
                TrainingCommandDto::CMD_EDIT => $this->parseEdit($rawCmd, $rest),
                TrainingCommandDto::CMD_DELETE => $this->parseDelete($rawCmd, $rest),
                TrainingCommandDto::CMD_LIST => $this->parseList($rawCmd, $rest),
                TrainingCommandDto::CMD_TEST => $this->parseTest($rawCmd, $rest),
                TrainingCommandDto::CMD_RESET => new TrainingCommandDto(
                    command: TrainingCommandDto::CMD_RESET,
                    rawCommand: $rawCmd,
                    requiresLlm: false,
                ),
                TrainingCommandDto::CMD_HELP => new TrainingCommandDto(
                    command: TrainingCommandDto::CMD_HELP,
                    rawCommand: $rawCmd,
                    requiresLlm: false,
                ),
                default => null,
            };
        }

        if ($mentionsBot) {
            return new TrainingCommandDto(
                command: TrainingCommandDto::CMD_MENTION,
                rawCommand: 'mention',
                body: $trimmed,
                requiresLlm: true,
            );
        }

        return null;
    }

    /**
     * CHỨC NĂNG: Ánh xạ alias `@domain` (có hoặc không dấu) sang mã `knowledge_domain` chuẩn.
     * INPUT: string $token. OUTPUT: ?string.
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
     * INPUT: string $token. OUTPUT: ?string.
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

    protected function parseKnowledgeWrite(string $canonical, string $rawCmd, string $rest): TrainingCommandDto
    {
        [$domainHint, $body] = $this->extractLeadingAtDomain($rest);

        return new TrainingCommandDto(
            command: $canonical,
            rawCommand: $rawCmd,
            domainHint: $domainHint,
            body: $body,
            requiresLlm: true,
        );
    }

    protected function parseEdit(string $rawCmd, string $rest): TrainingCommandDto
    {
        $targetId = null;
        $body = $rest;

        if (preg_match('/^#?(\d+)(?:\s+(.*))?$/su', $rest, $m)) {
            $targetId = (int) $m[1];
            $body = trim((string) ($m[2] ?? ''));
        }

        return new TrainingCommandDto(
            command: TrainingCommandDto::CMD_EDIT,
            rawCommand: $rawCmd,
            targetId: $targetId,
            body: $body,
            requiresLlm: true,
        );
    }

    protected function parseDelete(string $rawCmd, string $rest): TrainingCommandDto
    {
        $targetId = null;
        if (preg_match('/^#?(\d+)\b/u', $rest, $m)) {
            $targetId = (int) $m[1];
        }

        return new TrainingCommandDto(
            command: TrainingCommandDto::CMD_DELETE,
            rawCommand: $rawCmd,
            targetId: $targetId,
            body: $rest,
            requiresLlm: false,
        );
    }

    protected function parseList(string $rawCmd, string $rest): TrainingCommandDto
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

        return new TrainingCommandDto(
            command: TrainingCommandDto::CMD_LIST,
            rawCommand: $rawCmd,
            domainHint: $domainHint,
            body: $body,
            requiresLlm: false,
        );
    }

    protected function parseTest(string $rawCmd, string $rest): TrainingCommandDto
    {
        $agentHint = null;
        $body = $rest;

        if (preg_match('/^@([^\s]+)(?:\s+(.*))?$/su', $rest, $m)) {
            $agentHint = $this->resolveAgentAlias($m[1]);
            $body = trim((string) ($m[2] ?? ''));
        }

        return new TrainingCommandDto(
            command: TrainingCommandDto::CMD_TEST,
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
