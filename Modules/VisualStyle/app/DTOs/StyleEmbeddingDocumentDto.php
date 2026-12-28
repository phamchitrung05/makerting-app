<?php

namespace Modules\VisualStyle\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến (`readonly class`) đóng gói tài liệu văn
 * bản sạch 8 DNA đã loại trừ 100% `content_exclusions` chuẩn bị đưa vào
 * chỉ mục vector `visual_style_embeddings`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): khởi tạo snapshot tài liệu vector hóa kèm hash & metadata.
 * - isEmpty(): kiểm tra văn bản sạch sau lọc có rỗng không.
 * - toArray(): xuất mảng khóa snake_case phục vụ debug / audit / test.
 * =====================================================================
 */
readonly class StyleEmbeddingDocumentDto
{
    /**
     * CHỨC NĂNG: Khởi tạo DTO tài liệu chỉ mục 8 DNA bất biến.
     * INPUT : thông tin thực thể, chuỗi sạch đã loại `content_exclusions`, SHA-256 hash & metadata.
     * OUTPUT: Instance `StyleEmbeddingDocumentDto`. SIDE EFFECT: không.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $entityType,
        public int $entityId,
        public ?int $visualStyleId,
        public ?int $visualReferenceId,
        public ?int $styleVersionNumber,
        public ?string $designType,
        public string $indexedText,
        public string $contentHash,
        public array $metadata = [],
        public int $excludedTermsCount = 0,
    ) {}

    /**
     * CHỨC NĂNG: Kiểm tra tài liệu có nội dung hợp lệ để gọi Embedding hay không.
     * INPUT : không. OUTPUT: bool. SIDE EFFECT: không.
     */
    public function isEmpty(): bool
    {
        return trim($this->indexedText) === '';
    }

    /**
     * CHỨC NĂNG: Xuất toàn bộ thuộc tính DTO sang mảng khóa snake_case.
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'entity_type'          => $this->entityType,
            'entity_id'            => $this->entityId,
            'visual_style_id'      => $this->visualStyleId,
            'visual_reference_id'  => $this->visualReferenceId,
            'style_version_number' => $this->styleVersionNumber,
            'design_type'          => $this->designType,
            'indexed_text'         => $this->indexedText,
            'content_hash'         => $this->contentHash,
            'metadata'             => $this->metadata,
            'excluded_terms_count' => $this->excludedTermsCount,
        ];
    }
}
