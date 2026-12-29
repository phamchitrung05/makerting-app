<?php

namespace Modules\CoreAi\DTOs;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến biểu diễn 1 kết quả hình ảnh từ Image
 * Search hoặc Google Lens Visual Search.
 * =====================================================================
 */
readonly class AiImageSearchItemDto
{
    public function __construct(
        public string $title,
        public string $imageUrl,
        public int $imageWidth = 0,
        public int $imageHeight = 0,
        public string $thumbnailUrl = '',
        public int $thumbnailWidth = 0,
        public int $thumbnailHeight = 0,
        public string $source = '',
        public string $domain = '',
        public string $sourceLink = '',
        public int $position = 1,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'title'            => $this->title,
            'image_url'        => $this->imageUrl,
            'image_width'      => $this->imageWidth,
            'image_height'     => $this->imageHeight,
            'thumbnail_url'    => $this->thumbnailUrl !== '' ? $this->thumbnailUrl : $this->imageUrl,
            'thumbnail_width'  => $this->thumbnailWidth,
            'thumbnail_height' => $this->thumbnailHeight,
            'source'           => $this->source,
            'domain'           => $this->domain,
            'source_link'      => $this->sourceLink,
            'position'         => $this->position,
        ];
    }
}
