<?php

namespace Modules\AiAgentStudio\Services\Report;

use Carbon\CarbonImmutable;
use Modules\AiAgentStudio\Services\StudioUserPermissionChecker;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\ReportMetricRegistryContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ thực thi tổng hợp số liệu báo cáo đa module
 * (`ExecutiveSummaryExecutor`) cho Tool `studio.executive_summary`.
 * =====================================================================
 *
 * Hỗ trợ lọc theo từng domain (`order`, `omni_inbox`, `task_center`, `customer`)
 * và khoảng ngày tùy chọn (`from` / `to` dạng `YYYY-MM-DD`); nếu bỏ trống ngày
 * sẽ trả snapshot vận hành hiện tại kèm tổng hợp chung, đồng thời khóa quyền
 * Spatie (`guard = admin`) độc lập trên từng module.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(ReportMetricRegistryContract): inject Registry các nguồn số liệu.
 * - execute(array, AgentExecutionContextContract): kiểm quyền & tổng hợp từng section.
 * - resolveTargetKeys(mixed): chuẩn hóa danh sách domain cần báo cáo.
 * - parseDateBound(mixed, bool): phân tích mốc ngày `YYYY-MM-DD` thành `CarbonImmutable`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Tham số `domains`, `from`, `to` từ `ExecutiveSummaryTool` + `AgentExecutionContextContract`.
 * - OUTPUT: Mảng kết quả chuẩn `{ok, range, sections}` hoặc lỗi cấu trúc.
 * =====================================================================
 */
class ExecutiveSummaryExecutor
{
    public function __construct(
        protected readonly ReportMetricRegistryContract $registry,
    ) {}

    /**
     * CHỨC NĂNG: Chạy tổng hợp số liệu báo cáo từ các module đã đăng ký.
     *
     * @param  array<string, mixed>  $rawArgs
     * @return array<string, mixed>
     */
    public function execute(array $rawArgs, AgentExecutionContextContract $context): array
    {
        $from = $this->parseDateBound($rawArgs['from'] ?? null, startOfDay: true);
        if ($from === false) {
            return [
                'ok'      => false,
                'error'   => 'invalid_from_date',
                'message' => 'Tham số "from" phải có định dạng YYYY-MM-DD hợp lệ.',
            ];
        }

        $to = $this->parseDateBound($rawArgs['to'] ?? null, startOfDay: false);
        if ($to === false) {
            return [
                'ok'      => false,
                'error'   => 'invalid_to_date',
                'message' => 'Tham số "to" phải có định dạng YYYY-MM-DD hợp lệ.',
            ];
        }

        if ($from !== null && $to !== null && $from->greaterThan($to)) {
            return [
                'ok'      => false,
                'error'   => 'invalid_date_range',
                'message' => 'Ngày bắt đầu "from" không được lớn hơn ngày kết thúc "to".',
            ];
        }

        $targetKeys = $this->resolveTargetKeys($rawArgs['domains'] ?? null);
        $sections = [];

        foreach ($targetKeys as $key) {
            $provider = $this->registry->get($key);
            if ($provider === null) {
                $sections[$key] = [
                    'ok'      => false,
                    'error'   => 'domain_not_found',
                    'message' => "Chưa có nguồn số liệu báo cáo cho domain '{$key}'.",
                ];

                continue;
            }

            $permission = $provider->requiredPermission();
            if (! StudioUserPermissionChecker::allows($permission, $context)) {
                $sections[$key] = [
                    'ok'                  => false,
                    'error'               => 'permission_denied',
                    'required_permission' => $permission,
                    'message'             => "Người dùng hiện tại không có quyền '{$permission}' để xem báo cáo '{$provider->label()}'.",
                ];

                continue;
            }

            $sections[$key] = [
                'ok'      => true,
                'label'   => $provider->label(),
                'metrics' => $provider->summarize($from, $to),
            ];
        }

        return [
            'ok'    => true,
            'range' => [
                'from' => $from?->toDateString(),
                'to'   => $to?->toDateString(),
            ],
            'sections' => $sections,
        ];
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa danh sách khóa domain mục tiêu (`all` hoặc rỗng -> lấy toàn bộ Registry).
     *
     * @return list<string>
     */
    protected function resolveTargetKeys(mixed $rawDomains): array
    {
        if (is_string($rawDomains)) {
            $rawDomains = array_map('trim', explode(',', $rawDomains));
        }

        if (! is_array($rawDomains)) {
            return $this->registry->keys();
        }

        $requested = array_values(array_unique(array_filter(array_map(
            static fn ($item): string => strtolower(trim((string) $item)),
            $rawDomains
        ))));

        if ($requested === [] || in_array('all', $requested, true)) {
            return $this->registry->keys();
        }

        return $requested;
    }

    /**
     * CHỨC NĂNG: Phân tích chuỗi ngày `YYYY-MM-DD` sang `CarbonImmutable` (null nếu bỏ trống, false nếu sai định dạng).
     */
    protected function parseDateBound(mixed $raw, bool $startOfDay): CarbonImmutable|false|null
    {
        $clean = trim((string) ($raw ?? ''));
        if ($clean === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $clean) !== 1) {
            return false;
        }

        $tz = (string) config('app.timezone', 'Asia/Ho_Chi_Minh');
        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $clean, $tz);
        if ($parsed === false || $parsed->format('Y-m-d') !== $clean) {
            return false;
        }

        return $startOfDay ? $parsed->startOfDay() : $parsed->endOfDay();
    }
}
