<?php

namespace Modules\WritingStyle\Services;

use Modules\Core\Contracts\WritingStyleProviderContract;
use Modules\WritingStyle\Enums\WritingContentType;
use Modules\WritingStyle\Models\WritingProfile;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Triển khai `WritingStyleProviderContract` để cung cấp
 * danh mục & khối prompt Văn phong cho `AiAgentStudio` (Tầng 2) qua `Core`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(WritingProfileSnapshotService): inject dịch vụ biên dịch snapshot DNA.
 * - listUsableProfiles(): trả danh sách hồ sơ `usable()` sắp xếp ưu tiên loại `agent` lên đầu.
 * - profileExistsAndUsable(int $id): kiểm tra tồn tại & `isUsable()`.
 * - renderPromptSection(int $profileId): xuất khối Markdown văn phong + câu neo giọng + chống rò rỉ.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : ID hồ sơ WritingProfile.
 * - OUTPUT: Mảng metadata UI, bool xác thực hoặc chuỗi prompt Markdown.
 * =====================================================================
 */
class CoreWritingStyleProvider implements WritingStyleProviderContract
{
    /**
     * CHỨC NĂNG: Khởi tạo provider với `WritingProfileSnapshotService`.
     * INPUT: WritingProfileSnapshotService $snapshots. OUTPUT: void.
     */
    public function __construct(
        protected readonly WritingProfileSnapshotService $snapshots,
    ) {}

    /**
     * CHỨC NĂNG: Trả danh sách Writing Profile khả dụng, ưu tiên loại `agent` hiển thị trước.
     * INPUT: không. OUTPUT: list<array{id: int, name: string, content_type: string, content_type_label: string}>.
     *
     * @return list<array{id: int, name: string, content_type: string, content_type_label: string}>
     */
    public function listUsableProfiles(): array
    {
        return WritingProfile::query()
            ->usable()
            ->orderByRaw("CASE WHEN content_type = 'agent' THEN 0 WHEN content_type = 'sales_consultation' THEN 1 ELSE 2 END")
            ->orderBy('name')
            ->get(['id', 'name', 'content_type'])
            ->map(static function (WritingProfile $profile): array {
                $enum = WritingContentType::tryFrom((string) $profile->content_type);

                return [
                    'id'                 => (int) $profile->id,
                    'name'               => (string) $profile->name,
                    'content_type'       => (string) $profile->content_type,
                    'content_type_label' => $enum?->label() ?? (string) $profile->content_type,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * CHỨC NĂNG: Kiểm tra hồ sơ văn phong theo ID có tồn tại và đang khả dụng hay không.
     * INPUT: int $id. OUTPUT: bool.
     */
    public function profileExistsAndUsable(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }

        $profile = WritingProfile::query()->find($id);

        return $profile !== null && $profile->isUsable();
    }

    /**
     * CHỨC NĂNG: Biên dịch khối Markdown hồ sơ giọng văn áp dụng cho AI Agent.
     * INPUT: int $profileId. OUTPUT: ?string.
     */
    public function renderPromptSection(int $profileId): ?string
    {
        if ($profileId <= 0) {
            return null;
        }

        $profile = WritingProfile::query()->find($profileId);
        if ($profile === null || ! $profile->isUsable()) {
            return null;
        }

        try {
            $snapshot = $this->snapshots->snapshot($profile);
            $lines = [
                "### HỒ SƠ VĂN PHONG MẶC ĐỊNH CỦA AGENT (WritingStyle #{$profile->id}: {$profile->name})",
            ];

            if (trim($snapshot->compiledSystemPrompt) !== '') {
                $lines[] = trim($snapshot->compiledSystemPrompt);
            }

            if ($snapshot->styleAnchors !== []) {
                $anchorExcerpts = array_map(
                    static fn (array $a): string => '- [' . ($a['role'] ?: 'mẫu') . '] ' . ($a['excerpt'] ?? ''),
                    array_slice($snapshot->styleAnchors, 0, 3)
                );
                $lines[] = "Đoạn neo nhịp điệu (chỉ học nhịp & cách trình bày, KHÔNG chép nguyên văn):\n" . implode("\n", $anchorExcerpts);
            }

            if ($snapshot->sourceSpecificItems !== []) {
                $lines[] = 'Dữ kiện riêng bài mẫu (KHÔNG được lặp lại): ' . implode(', ', $snapshot->sourceSpecificItems);
            }

            return implode("\n\n", $lines);
        } catch (Throwable) {
            return null;
        }
    }
}
