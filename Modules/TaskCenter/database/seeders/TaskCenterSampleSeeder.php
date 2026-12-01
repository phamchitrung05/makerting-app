<?php

namespace Modules\TaskCenter\Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Modules\TaskCenter\Models\SystemTaskRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo dữ liệu tiến trình mẫu chuẩn hóa trong ngày hôm nay
 * (gồm 2 nhóm: Tiến trình AI & Tiến trình thường) cho TaskCenter.
 * =====================================================================
 */
class TaskCenterSampleSeeder extends Seeder
{
    public function run(): void
    {
        $timezone = (string) config('taskcenter.timezone', 'Asia/Ho_Chi_Minh');
        $dayKey = now($timezone)->format('Y-m-d');
        $now = now();

        $samples = $this->defineSamples($dayKey, $now);
        $activeSampleKeys = array_column($samples, 'dedupe_key');

        // Dọn dữ liệu mẫu cũ (gắn tiền tố [Mẫu] hoặc thuộc ngày trước) trước khi đồng bộ.
        SystemTaskRun::query()
            ->where('dedupe_key', 'like', 'sample:%')
            ->where(function ($query) use ($activeSampleKeys) {
                $query->whereNotIn('dedupe_key', $activeSampleKeys)
                    ->orWhere('title', 'like', '[Mẫu]%');
            })
            ->delete();

        foreach ($samples as $row) {
            SystemTaskRun::query()->updateOrCreate(
                ['dedupe_key' => $row['dedupe_key']],
                $row
            );
        }
    }

    /**
     * Danh sách dữ liệu mẫu chuẩn hóa theo schema system_task_runs.
     *
     * @return array<int, array<string, mixed>>
     */
    private function defineSamples(string $dayKey, Carbon $now): array
    {
        return [
            // --- Nhóm Tiến trình AI ---
            [
                'dedupe_key' => "sample:{$dayKey}:ai:analyze_dna",
                'module' => 'visualstyle',
                'task_type' => 'visual_style.analyze',
                'title' => 'Giải mã DNA ảnh — Phong cảnh Đà Nẵng hiện đại bên cầu Rồng lúc hoàng hôn',
                'status' => SystemTaskRun::STATUS_RUNNING,
                'progress' => 65,
                'started_at' => $now->copy()->subMinutes(1),
                'completed_at' => null,
                'error_code' => null,
                'error_message' => null,
                'meta_json' => [
                    'task_category' => 'ai',
                    'sample' => true,
                    'reference_media_id' => 72,
                    'last_message' => 'Đang trích xuất 5 phân vùng DNA & gợi ý danh mục/thẻ...',
                ],
            ],
            [
                'dedupe_key' => "sample:{$dayKey}:ai:dna_lab_done",
                'module' => 'visualstyle',
                'task_type' => 'visual_style.dna_lab',
                'title' => 'Thử DNA: Quán cà phê hiện đại bên phố lúc hoàng hôn',
                'status' => SystemTaskRun::STATUS_COMPLETED,
                'progress' => 100,
                'started_at' => $now->copy()->subMinutes(14),
                'completed_at' => $now->copy()->subMinutes(13),
                'error_code' => null,
                'error_message' => null,
                'meta_json' => [
                    'task_category' => 'ai',
                    'sample' => true,
                    'agent_code' => 'visual_style.art_director',
                    'aspect_ratio' => '16:9',
                    'last_message' => 'Đã tạo ảnh 1672×941 thành công và lưu vào thư mục dna-lab.',
                ],
            ],
            [
                'dedupe_key' => "sample:{$dayKey}:ai:article_failed",
                'module' => 'WritingStyle',
                'task_type' => 'ai_article.write',
                'title' => 'Viết bài SEO: Xu hướng thiết kế bao bì tối giản 2026',
                'status' => SystemTaskRun::STATUS_FAILED,
                'progress' => 40,
                'started_at' => $now->copy()->subMinutes(28),
                'completed_at' => $now->copy()->subMinutes(27),
                'error_code' => 'rate_limit',
                'error_message' => 'Vượt giới hạn tốc độ gọi model (HTTP 429), vui lòng thử lại sau 60 giây.',
                'meta_json' => [
                    'task_category' => 'ai',
                    'sample' => true,
                    'last_message' => 'Đang gọi model viết thân bài thì gặp giới hạn rate limit.',
                ],
            ],

            // --- Nhóm Tiến trình thường ---
            [
                'dedupe_key' => "sample:{$dayKey}:normal:video_render",
                'module' => 'VideoStudio',
                'task_type' => 'video_render',
                'title' => 'Render video Reels 1080×1920 — Chiến dịch Ra mắt Sản phẩm mới',
                'status' => SystemTaskRun::STATUS_RUNNING,
                'progress' => 72,
                'started_at' => $now->copy()->subMinutes(3),
                'completed_at' => null,
                'error_code' => null,
                'error_message' => null,
                'meta_json' => [
                    'task_category' => 'normal',
                    'sample' => true,
                    'resolution' => '1080x1920',
                    'fps' => 30,
                    'last_message' => 'Đang ghép phụ đề động & trộn nhạc nền (cảnh 4/5)...',
                ],
            ],
            [
                'dedupe_key' => "sample:{$dayKey}:normal:media_optimize",
                'module' => 'Media',
                'task_type' => 'media_optimize_batch',
                'title' => 'Tối ưu WebP & tạo thumbnail thư mục Sản phẩm',
                'status' => SystemTaskRun::STATUS_QUEUED,
                'progress' => 0,
                'started_at' => null,
                'completed_at' => null,
                'error_code' => null,
                'error_message' => null,
                'meta_json' => [
                    'task_category' => 'normal',
                    'sample' => true,
                    'files_total' => 24,
                    'last_message' => 'Đang chờ worker xử lý 24 tệp ảnh mới tải lên...',
                ],
            ],
            [
                'dedupe_key' => "sample:{$dayKey}:normal:social_publish",
                'module' => 'SocialPublisher',
                'task_type' => 'social_publish',
                'title' => 'Đăng bài tự động lên Fanpage & Instagram Business',
                'status' => SystemTaskRun::STATUS_COMPLETED,
                'progress' => 100,
                'started_at' => $now->copy()->subMinutes(45),
                'completed_at' => $now->copy()->subMinutes(44),
                'error_code' => null,
                'error_message' => null,
                'meta_json' => [
                    'task_category' => 'normal',
                    'sample' => true,
                    'channels' => ['Facebook Fanpage', 'Instagram Business'],
                    'last_message' => 'Đã xuất bản thành công trên 2/2 kênh.',
                ],
            ],
        ];
    }
}
