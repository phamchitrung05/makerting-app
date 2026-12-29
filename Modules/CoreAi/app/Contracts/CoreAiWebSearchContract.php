<?php

namespace Modules\CoreAi\Contracts;

use Modules\CoreAi\DTOs\AiImageSearchRequestDto;
use Modules\CoreAi\DTOs\AiImageSearchResponseDto;
use Modules\CoreAi\DTOs\AiVisualLensRequestDto;
use Modules\CoreAi\DTOs\AiWebSearchRequestDto;
use Modules\CoreAi\DTOs\AiWebSearchResponseDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hợp đồng tìm kiếm Web, Hình ảnh & Thị giác (Google Lens)
 * dùng chung tại Tầng 1 (`Modules/CoreAi`).
 * =====================================================================
 *
 * Mọi module nghiệp vụ Tầng 2 & 3 (`VisualStyle`, `Blog`, `ContentPlanner`,
 * `YoutubeIntelligence`, `AiAgentStudio`) inject contract này thay vì gọi
 * trực tiếp HTTP/SDK tìm kiếm bên ngoài, đảm bảo quản lý tập trung API Key
 * mã hóa, chống SSRF và ghi nhận telemetry vào bảng `ai_runs`.
 * =====================================================================
 */
interface CoreAiWebSearchContract
{
    /**
     * CHỨC NĂNG: Kiểm tra hệ thống đã cấu hình API Key tìm kiếm hợp lệ chưa.
     * INPUT: không. OUTPUT: bool.
     */
    public function isConfigured(): bool;

    /**
     * CHỨC NĂNG: Tìm kiếm trang web / bài viết theo từ khóa (`/search`).
     * INPUT: AiWebSearchRequestDto $request. OUTPUT: AiWebSearchResponseDto.
     */
    public function searchWeb(AiWebSearchRequestDto $request): AiWebSearchResponseDto;

    /**
     * CHỨC NĂNG: Tìm kiếm hình ảnh theo chủ đề & bộ lọc domain (`/images`).
     * INPUT: AiImageSearchRequestDto $request. OUTPUT: AiImageSearchResponseDto.
     */
    public function searchImages(AiImageSearchRequestDto $request): AiImageSearchResponseDto;

    /**
     * CHỨC NĂNG: Tìm kiếm hình ảnh tương tự bằng thị giác (Google Lens `/lens`)
     *            từ một URL ảnh công khai (vd `https://i.pinimg.com/...`).
     * INPUT: AiVisualLensRequestDto $request. OUTPUT: AiImageSearchResponseDto.
     */
    public function searchVisualLens(AiVisualLensRequestDto $request): AiImageSearchResponseDto;
}
