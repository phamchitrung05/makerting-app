<?php

namespace Modules\AiAgentStudio\Registries;

use Modules\Core\Contracts\ReportMetricProviderContract;
use Modules\Core\Contracts\ReportMetricRegistryContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kho đăng ký các `ReportMetricProviderContract` đa module
 * phục vụ Tool tổng hợp báo cáo `studio.executive_summary`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(ReportMetricProviderContract): chuẩn hóa khóa chữ thường và lưu vào map.
 * - get(string): truy xuất provider theo khóa domain.
 * - all() / keys(): trả map đã sắp xếp theo khóa và danh sách khóa domain.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các instance `ReportMetricProviderContract` đăng ký lúc module `boot()`.
 * - OUTPUT: Kho tra cứu singleton cho `ReportMetricRegistryContract`.
 * =====================================================================
 */
class ReportMetricRegistry implements ReportMetricRegistryContract
{
    /** @var array<string, ReportMetricProviderContract> */
    protected array $providers = [];

    /**
     * CHỨC NĂNG: Đăng ký 1 provider số liệu theo khóa chuẩn hóa chữ thường.
     */
    public function register(ReportMetricProviderContract $provider): void
    {
        $key = strtolower(trim($provider->key()));
        if ($key === '') {
            return;
        }

        $this->providers[$key] = $provider;
    }

    /**
     * CHỨC NĂNG: Lấy provider theo khóa domain.
     */
    public function get(string $key): ?ReportMetricProviderContract
    {
        return $this->providers[strtolower(trim($key))] ?? null;
    }

    /**
     * CHỨC NĂNG: Trả toàn bộ danh sách provider đã sắp xếp theo khóa.
     *
     * @return array<string, ReportMetricProviderContract>
     */
    public function all(): array
    {
        ksort($this->providers);

        return $this->providers;
    }

    /**
     * CHỨC NĂNG: Trả về danh sách khóa domain đang có trong Registry.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        return array_keys($this->all());
    }
}
