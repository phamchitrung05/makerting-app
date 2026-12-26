<?php

namespace Modules\OmniInbox\Ai\Rules;

use Modules\OmniInbox\Contracts\AgentRuleContract;
use Modules\OmniInbox\DTOs\AgentRuleContextDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ tổng hợp Quy tắc hành vi AI trong box chat
 * (`AgentRuleAssembler`) thuộc tầng `Modules\OmniInbox\Ai\Rules`.
 * =====================================================================
 *
 * Tiếp nhận danh sách các `AgentRuleContract` (đăng ký tập trung trong
 * `OmniInboxServiceProvider` hoặc truyền thêm lúc runtime), sắp xếp theo
 * `priority()` tăng dần, lọc các rule phù hợp ngữ cảnh (`appliesTo`) rồi
 * ghép thành mục `## 2. QUY TẮC & CHỈ DẪN HÀNH VI BOX CHAT` trong prompt.
 *
 * Kiến trúc mở rộng theo chuẩn Open-Closed: khi cần bổ sung các quy tắc mới
 * (Reply Quote, @mention, định dạng bong bóng chat, xử lý sticker/ảnh...)
 * chỉ cần tạo class mới trong `Ai/Rules/` và đăng ký qua `register()`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(AgentRuleContract $rule): đăng ký hoặc thay thế rule theo `key()`.
 * - rules(): trả danh sách rule đã sắp xếp theo `priority()` tăng dần.
 * - activeRuleKeys(AgentRuleContextDto $context): liệt kê mã các rule đang kích hoạt.
 * - formatSection(AgentRuleContextDto $context): biên dịch mục `## 2` hoàn chỉnh cho prompt.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Tập các `AgentRuleContract` và `AgentRuleContextDto`.
 * - OUTPUT: Chuỗi Markdown mục `## 2` sẵn sàng nối vào `AgentMemoryAssembler::buildPrompt()`.
 * =====================================================================
 */
class AgentRuleAssembler
{
    /** @var array<string, AgentRuleContract> */
    protected array $rules = [];

    /**
     * @param  iterable<int, AgentRuleContract>  $rules
     */
    public function __construct(iterable $rules = [])
    {
        foreach ($rules as $rule) {
            $this->register($rule);
        }
    }

    /**
     * CHỨC NĂNG: Đăng ký 1 quy tắc hành vi vào bộ tổng hợp (ghi đè nếu trùng `key()`).
     * INPUT: AgentRuleContract $rule. OUTPUT: self.
     */
    public function register(AgentRuleContract $rule): self
    {
        $this->rules[$rule->key()] = $rule;

        return $this;
    }

    /**
     * CHỨC NĂNG: Lấy danh sách toàn bộ quy tắc đã đăng ký, sắp xếp theo `priority()` tăng dần.
     * INPUT: không. OUTPUT: list<AgentRuleContract>.
     *
     * @return list<AgentRuleContract>
     */
    public function rules(): array
    {
        $sorted = array_values($this->rules);
        usort($sorted, static fn (AgentRuleContract $a, AgentRuleContract $b): int => $a->priority() <=> $b->priority());

        return $sorted;
    }

    /**
     * CHỨC NĂNG: Biên dịch 1 lượt duy nhất toàn bộ quy tắc phù hợp ngữ cảnh, trả đồng thời
     * khối Markdown mục `## 2` và danh sách `active_keys` (tránh chạy `render()` 2 lần mỗi lượt chat).
     * INPUT: AgentRuleContextDto $context.
     * OUTPUT: array{section: ?string, active_keys: list<string>}.
     *
     * @return array{section: ?string, active_keys: list<string>}
     */
    public function compile(AgentRuleContextDto $context): array
    {
        $blocks = [];
        $activeKeys = [];

        foreach ($this->rules() as $rule) {
            if (! $rule->appliesTo($context)) {
                continue;
            }

            $rendered = $rule->render($context);
            if (is_string($rendered) && trim($rendered) !== '') {
                $blocks[] = trim($rendered);
                $activeKeys[] = $rule->key();
            }
        }

        $section = $blocks !== []
            ? "## 2. QUY TẮC & CHỈ DẪN HÀNH VI BOX CHAT\n\n" . implode("\n\n", $blocks)
            : null;

        return [
            'section'     => $section,
            'active_keys' => $activeKeys,
        ];
    }

    /**
     * CHỨC NĂNG: Trả về danh sách `key()` của các quy tắc thực sự được kích hoạt trong ngữ cảnh hiện tại.
     * INPUT: AgentRuleContextDto $context. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function activeRuleKeys(AgentRuleContextDto $context): array
    {
        return $this->compile($context)['active_keys'];
    }

    /**
     * CHỨC NĂNG: Biên dịch toàn bộ quy tắc phù hợp ngữ cảnh thành mục `## 2. QUY TẮC & CHỈ DẪN HÀNH VI BOX CHAT`.
     * INPUT: AgentRuleContextDto $context. OUTPUT: ?string (null nếu không có rule nào phát sinh nội dung).
     */
    public function formatSection(AgentRuleContextDto $context): ?string
    {
        return $this->compile($context)['section'];
    }
}
