<?php

namespace Modules\AiAgentStudio\Console\Commands;

use Illuminate\Console\Command;
use Modules\AiAgentStudio\Services\Learning\ScenarioDiscoveryService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Artisan Command chạy phân cụm HDBSCAN ban đêm để khám
 * phá các Tình huống ứng xử mới (`php artisan ai-learning:discover-scenarios`).
 * =====================================================================
 * Đặt đúng thư mục `app/Console/Commands/` để `AutomationCatalogService`
 * tự nhận diện và hiển thị trong tab Cài đặt -> Tự động hóa.
 * =====================================================================
 */
class DiscoverLearningScenariosCommand extends Command
{
    protected $signature = 'ai-learning:discover-scenarios
        {--domain=chuyen_mon_tu_van : Nhóm tri thức cần phân cụm}
        {--min-cluster=3 : Số episode tối thiểu trong 1 cụm HDBSCAN}
        {--min-boxes=3 : Số box Zalo độc lập tối thiểu để đề xuất 1 Thẻ Tình huống nháp}';

    protected $description = 'Chạy phân cụm HDBSCAN trên các mảnh tình huống chưa gán để đề xuất Thẻ Tình huống nháp chờ duyệt.';

    public function handle(ScenarioDiscoveryService $discovery): int
    {
        $result = $discovery->discover([
            'knowledge_domain'   => (string) $this->option('domain'),
            'min_cluster_size'   => max(2, (int) $this->option('min-cluster')),
            'min_distinct_boxes' => max(2, (int) $this->option('min-boxes')),
        ]);

        $this->info($result['message']);

        return self::SUCCESS;
    }
}
