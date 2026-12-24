<?php

namespace Modules\AiWorkflow\Services\Nodes;

use InvalidArgumentException;
use Modules\AiWorkflow\Enums\WorkflowNodeType;
use Modules\AiWorkflow\Services\Engine\WorkflowStateInterpolator;
use Modules\AiWorkflow\Services\Expression\SafeExpressionEvaluator;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\DTOs\WorkflowStepResultDto;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ thực thi `Condition Node` (Thuần PHP — `0 token`).
 * =====================================================================
 *
 * Đánh giá biểu thức điều kiện qua `SafeExpressionEvaluator` và rẽ sang
 * cổng `true` / `false` (hoặc cổng `case.key` khi cấu hình đa nhánh).
 * =====================================================================
 */
class ConditionNodeExecutor extends AbstractWorkflowNodeExecutor
{
    public function __construct(
        private readonly SafeExpressionEvaluator $evaluator,
        private readonly WorkflowStateInterpolator $interpolator,
    ) {}

    public function type(): string
    {
        return WorkflowNodeType::Condition->value;
    }

    public function executionMode(): string
    {
        return 'php';
    }

    public function defaultData(): array
    {
        return ['expression' => ''];
    }

    public function configSchema(): array
    {
        return [
            ['key' => 'expression', 'type' => 'expression', 'label' => 'Biểu thức điều kiện', 'required' => true],
        ];
    }

    public function allowedSourceHandles(array $data = []): array
    {
        $handles = ['true', 'false'];
        if (is_array($data['cases'] ?? null)) {
            foreach ($data['cases'] as $case) {
                $key = is_array($case) ? trim((string) ($case['key'] ?? '')) : '';
                if ($key !== '') {
                    $handles[] = $key;
                }
            }
        }

        return array_values(array_unique($handles));
    }

    public function validateData(array $data, bool $strict): array
    {
        $errors = [];
        $expression = (string) ($data['expression'] ?? '');
        $hasCases = is_array($data['cases'] ?? null) && $data['cases'] !== [];

        if (($strict && ! $hasCases) || trim($expression) !== '') {
            $exprError = $this->evaluator->validate($expression);
            if ($exprError !== null) {
                $errors[] = ['code' => 'invalid_expression', 'message' => $exprError];
            }
        }

        if ($hasCases) {
            foreach ($data['cases'] as $case) {
                $caseExpr = is_array($case) ? (string) ($case['expression'] ?? '') : '';
                if ($strict || trim($caseExpr) !== '') {
                    $caseErr = $this->evaluator->validate($caseExpr);
                    if ($caseErr !== null) {
                        $errors[] = ['code' => 'invalid_expression', 'message' => $caseErr];
                    }
                }
            }
        }

        return $errors;
    }

    public function execute(
        array $node,
        array $state,
        WorkflowDispatchInputDto $input,
        array $context = [],
    ): WorkflowStepResultDto {
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
        $vars = $this->interpolator->buildContextVariables($state, $input->messageText, $input->payload);

        try {
            if (is_array($data['cases'] ?? null) && $data['cases'] !== []) {
                foreach ($data['cases'] as $case) {
                    $caseKey = is_array($case) ? trim((string) ($case['key'] ?? '')) : '';
                    $caseExpr = is_array($case) ? trim((string) ($case['expression'] ?? '')) : '';
                    if ($caseKey !== '' && $caseExpr !== '' && $this->evaluator->evaluateBoolean($caseExpr, $vars)) {
                        return WorkflowStepResultDto::succeeded(
                            nextHandle: $caseKey,
                            output: ['matched_handle' => $caseKey, 'expression' => $caseExpr],
                        );
                    }
                }
            }

            $expression = trim((string) ($data['expression'] ?? ''));
            if ($expression === '') {
                return WorkflowStepResultDto::failed('Node điều kiện chưa cấu hình biểu thức `expression`.');
            }

            $matched = $this->evaluator->evaluateBoolean($expression, $vars);
            $handle = $matched ? 'true' : 'false';

            return WorkflowStepResultDto::succeeded(
                nextHandle: $handle,
                output: [
                    'expression'     => $expression,
                    'result'         => $matched,
                    'matched_handle' => $handle,
                ],
            );
        } catch (InvalidArgumentException|Throwable $e) {
            return WorkflowStepResultDto::failed('Lỗi đánh giá điều kiện: ' . $e->getMessage());
        }
    }
}
