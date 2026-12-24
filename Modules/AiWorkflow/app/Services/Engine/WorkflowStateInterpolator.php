<?php

namespace Modules\AiWorkflow\Services\Engine;

use Illuminate\Support\Arr;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Giải biến mẫu `{{ slots.qty }}`, `{{ state.lookup.price }}`,
 * `{{ message }}`, `{{ contact.phone }}` cho cấu hình tham số Tool / lời nhắn.
 * =====================================================================
 *
 * Bảo toàn kiểu dữ liệu gốc (`int`, `float`, `bool`, `array`) khi toàn bộ
 * chuỗi cấu hình là đúng 1 biểu thức `{{ path.to.var }}`.
 * =====================================================================
 */
class WorkflowStateInterpolator
{
    /**
     * Nội suy đệ quy một giá trị cấu hình (chuỗi hoặc mảng lồng nhau).
     *
     * @param  array<string, mixed>  $variables
     */
    public function interpolate(mixed $template, array $variables): mixed
    {
        if (is_array($template)) {
            $resolved = [];
            foreach ($template as $key => $item) {
                $resolved[$key] = $this->interpolate($item, $variables);
            }

            return $resolved;
        }

        if (! is_string($template) || ! str_contains($template, '{{')) {
            return $template;
        }

        // Trường hợp toàn bộ chuỗi là đúng 1 placeholder duy nhất -> giữ nguyên kiểu gốc.
        if (preg_match('/^\s*\{\{\s*([a-zA-Z0-9_.-]+)\s*\}\}\s*$/', $template, $singleMatch) === 1) {
            return $this->lookupPath($singleMatch[1], $variables);
        }

        return (string) preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_.-]+)\s*\}\}/',
            function (array $matches) use ($variables): string {
                $val = $this->lookupPath($matches[1], $variables);
                if ($val === null) {
                    return '';
                }
                if (is_bool($val)) {
                    return $val ? 'true' : 'false';
                }
                if (is_scalar($val)) {
                    return (string) $val;
                }

                return (string) json_encode($val, JSON_UNESCAPED_UNICODE);
            },
            $template,
        );
    }

    /**
     * Dựng gói biến ngữ cảnh thống nhất từ `state_json` và `input` để dùng chung
     * cho cả `WorkflowStateInterpolator` lẫn `SafeExpressionEvaluator`.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function buildContextVariables(array $state, ?string $messageText, array $payload = []): array
    {
        $slots = is_array($state['slots'] ?? null) ? $state['slots'] : [];
        $contact = is_array($payload['contact'] ?? null)
            ? $payload['contact']
            : (is_array($state['contact'] ?? null) ? $state['contact'] : []);

        return [
            'slots'   => $slots,
            'state'   => $state,
            'contact' => $contact,
            'message' => (string) ($messageText ?? ($state['last_message'] ?? '')),
        ];
    }

    /**
     * @param  array<string, mixed>  $variables
     */
    private function lookupPath(string $path, array $variables): mixed
    {
        return Arr::get($variables, trim($path));
    }
}
