<?php

namespace Modules\AiWorkflow\Services\Nodes;

use InvalidArgumentException;
use Modules\AiWorkflow\Enums\WorkflowNodeType;
use Modules\AiWorkflow\Services\Engine\WorkflowStateInterpolator;
use Modules\AiWorkflow\Services\Expression\SafeExpressionEvaluator;
use Modules\AiWorkflow\Services\Nodes\Groups\AbstractPhpLogicNode;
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
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(), type(), defaultData(), configSchema().
 * - allowedSourceHandles(), validateData(), execute().
 * INPUT/OUTPUT CỦA CLASS (tổng thể): cấu hình/ngữ cảnh Workflow → metadata hoặc kết quả bước.
 */
class ConditionNodeExecutor extends AbstractPhpLogicNode
{
    /** INPUT: Các dịch vụ phụ thuộc và tùy chọn. OUTPUT: Đối tượng sẵn sàng thực thi. */
    public function __construct(
        private readonly SafeExpressionEvaluator $evaluator,
        private readonly WorkflowStateInterpolator $interpolator,
    ) {}

    /** INPUT: Không có. OUTPUT: Mã node ổn định lưu trong graph_json. */
    public function type(): string
    {
        return WorkflowNodeType::Condition->value;
    }

    /** INPUT: Không có. OUTPUT: Cấu hình mặc định để tạo node mới. */
    public function defaultData(): array
    {
        return ['expression' => ''];
    }

    /** INPUT: Không có. OUTPUT: Schema cấu hình node cho Canvas. */
    public function configSchema(): array
    {
        return [
            ['key' => 'expression', 'type' => 'expression', 'label' => 'Biểu thức điều kiện', 'required' => true],
        ];
    }

    /** INPUT: Cấu hình node. OUTPUT: Các cổng nguồn được phép nối. */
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

    /** INPUT: Cấu hình và cờ kiểm định chặt. OUTPUT: Lỗi biểu thức, khóa case trống hoặc trùng. */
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
            $caseKeys = [];
            foreach ($data['cases'] as $case) {
                $caseKey = is_array($case) && is_string($case['key'] ?? null) ? trim($case['key']) : '';
                if ($caseKey === '') {
                    $errors[] = ['code' => 'missing_case_key', 'message' => 'Mỗi nhánh điều kiện cần mã `key` không rỗng.'];
                } elseif (isset($caseKeys[$caseKey])) {
                    $errors[] = ['code' => 'duplicate_case_key', 'message' => "Trùng mã nhánh điều kiện `{$caseKey}`."];
                }
                $caseKeys[$caseKey] = true;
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

    /** INPUT: Node, state, sự kiện và ngữ cảnh. OUTPUT: Nhánh khớp; false khi chỉ có cases và không khớp. */
    public function execute(
        array $node,
        array $state,
        WorkflowDispatchInputDto $input,
        array $context = [],
    ): WorkflowStepResultDto {
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
        $hasCases = is_array($data['cases'] ?? null) && $data['cases'] !== [];
        $vars = $this->interpolator->buildContextVariables($state, $input->messageText, $input->payload);

        try {
            if ($hasCases) {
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
            if ($expression === '' && $hasCases) {
                return WorkflowStepResultDto::succeeded(
                    nextHandle: 'false',
                    output: ['result' => false, 'matched_handle' => 'false'],
                );
            }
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
