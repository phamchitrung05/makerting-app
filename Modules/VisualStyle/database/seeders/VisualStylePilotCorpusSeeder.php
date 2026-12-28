<?php

namespace Modules\VisualStyle\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\VisualStyle\Services\Benchmark\VisualStylePilotDatasetService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Seeder nạp kho mẫu chuẩn Giai đoạn 3 (Task 3.1):
 * 6 nhóm phong cách × 5 ảnh tham chiếu = 30 mẫu chuẩn cho xưởng in.
 * =====================================================================
 *
 * Chạy idempotent qua:
 * `php artisan db:seed --class="Modules\VisualStyle\Database\Seeders\VisualStylePilotCorpusSeeder"`
 * =====================================================================
 */
class VisualStylePilotCorpusSeeder extends Seeder
{
    public function run(): void
    {
        /** @var VisualStylePilotDatasetService $service */
        $service = app(VisualStylePilotDatasetService::class);
        $result = $service->seedCorpus(syncEmbeddings: true);

        if ($this->command !== null) {
            $this->command->info(sprintf(
                'Đã nạp kho mẫu chuẩn VisualStyle Pilot: %d nhóm Style, %d ảnh tham chiếu, %d vector embedding.',
                count($result['styles']),
                $result['references_count'],
                $result['synced_embeddings'],
            ));
        }
    }
}
